<?php

namespace App\Legacy;

/**
 * Stellt aus den Altsystem-Dateien (dBASE) einen Übernahme-Vorschlag für die Abrechnungs-Stammdaten zusammen:
 * Flugarten, Rollzeit-Regeln, Flugzeugpreise mit Historie (aus den Rechnungen abgeleitet), Lehrerpreis,
 * Artikel mit Preisen, Landegebühr-Regeln und MTOW der Flugzeuge.
 *
 * Nur lesend; das Ergebnis ist ein Array (als JSON speicherbar), das der Nutzer prüft und das danach
 * MasterDataImporter übernimmt. Personendaten werden nicht gelesen.
 */
final class MasterDataProposal
{
    /** Altsystem-Kennzeichen "SCHULCHART" der Flugart → FlyRes-Preisart. */
    private const KIND = ['S' => 'school', 'C' => 'charter'];

    /** Je Flugzeug die Preisstufen [school => [...], charter => [...]] (für die Lehrerpreis-Ableitung). */
    private array $schoolCharter = [];

    /** Datum, ab dem nur aktuelle Altsystem-Preise (ohne Rechnungsbeleg) gelten sollen. */
    private string $today;

    /**
     * @param string             $sourceDir     Altsystem-Hauptverzeichnis (mit flugart.DBF und Unterordner daten/)
     * @param array<string, int> $aircraftIds FlyRes-Flugzeuge des Mandanten: Kennung ohne "D-" => ID
     * @param array<string, ?int> $aircraftMtow FlyRes-MTOW je Kennung ohne "D-" (null = leer)
     * @param list<string>        $inactive    in FlyRes inaktive Flugzeuge (Kennung ohne "D-"), nur fuer Hinweise
     */
    public function __construct(
        private readonly string $sourceDir,
        private readonly array $aircraftIds,
        private readonly array $aircraftMtow = [],
        private readonly array $inactive = [],
        ?\DateTimeImmutable $today = null,
    ) {
        $this->today = ($today ?? new \DateTimeImmutable('today'))->format('Y-m-d');
    }

    /** Baut den kompletten Vorschlag. */
    public function build(): array
    {
        $warnings = [];
        $flightTypes = $this->flightTypes();
        $p = [
            'meta' => ['erstellt' => date('Y-m-d H:i'), 'quelle' => $this->sourceDir],
            'flightTypes' => $flightTypes,
            'taxiRules' => $this->taxiRules(),
        ];
        [$p['aircraftRates'], $p['aircraft'], $w1] = $this->aircraftRates();
        [$p['instructorRates'], $w2] = $this->instructorRates();
        [$p['articles'], $w3] = $this->articles();
        [$p['landingFees'], $w4] = $this->landingFees();
        $p['warnings'] = array_merge($warnings, $w1, $w2, $w3, $w4);

        return $p;
    }

    // ------------------------------------------------------------------ Flugarten, Rollzeit

    /** Flugarten aus flugart.DBF (Kürzel, Name, Schule/Charter, mit Lehrer, ohne Landegebühr). */
    private function flightTypes(): array
    {
        $out = [];
        $sort = 0;
        foreach ($this->read($this->sourceDir . '/flugart.DBF', ['FLUGART', 'FLUGNAME', 'SCHULCHART', 'SOLO', 'NOLANDEGEB']) as $r) {
            if ($r['FLUGART'] === '') {
                continue;
            }
            $kind = self::KIND[$r['SCHULCHART']] ?? 'none';
            $out[] = [
                'code' => strtoupper($r['FLUGART']), 'name' => $r['FLUGNAME'], 'rateKind' => $kind,
                'withInstructor' => $kind === 'school' && $r['SOLO'] !== 'T',
                'noLandingFee' => $r['NOLANDEGEB'] === 'T', 'sort' => $sort += 10,
                'hinweis' => $kind === 'none' ? 'Im Altsystem Sonderart „' . $r['SCHULCHART'] . '“ – als Pauschale ohne Flugzeugpreis übernommen.' : null,
            ];
        }

        return $out;
    }

    /**
     * Rollzeit-Regeln aus dem Flugbuch: je Monat der häufigste Abstand Offblock→Start und Landung→Onblock;
     * jeder Wechsel ergibt eine Regel ab dem Monatsersten.
     */
    private function taxiRules(): array
    {
        $min = static fn (string $t) => preg_match('/^(\d{1,2})[:.](\d{2})/', $t, $x) ? $x[1] * 60 + $x[2] : null;
        $byMonth = [];
        foreach ($this->read($this->daten('flugbuch'), ['DATUM', 'STARTZEIT', 'LANDEZEIT', 'OFFBLOCK', 'ONBLOCK']) as $r) {
            $d = self::date($r['DATUM']);
            [$s, $l, $o, $n] = [$min($r['STARTZEIT']), $min($r['LANDEZEIT']), $min($r['OFFBLOCK']), $min($r['ONBLOCK'])];
            if ($d === null || $s === null || $l === null || $o === null || $n === null || $s - $o <= 0) {
                continue;   // ohne Rollzuschlag vor dem Start (Weiterflug) nicht werten
            }
            $k = ($s - $o) . '/' . ($n - $l);
            $byMonth[substr($d, 0, 7)][$k] = ($byMonth[substr($d, 0, 7)][$k] ?? 0) + 1;
        }
        ksort($byMonth);
        $rules = [];
        $prev = null;
        foreach ($byMonth as $month => $c) {
            arsort($c);
            $top = array_key_first($c);
            if (array_sum($c) < 20 || $top === $prev) {
                continue;
            }
            [$b, $a] = array_map('intval', explode('/', $top));
            $rules[] = ['validFrom' => $month . '-01', 'before' => $b, 'after' => $a, 'fluege' => $c[$top]];
            $prev = $top;
        }

        return $rules;
    }

    // ------------------------------------------------------------------ Flugzeuge, Lehrer

    /**
     * Flugzeugpreise je Flugzeug (nur Charter – der Lehrer wird getrennt berechnet, entschieden 2026-12-16):
     * Preisstufen aus den Flugzeug-Positionen (F1) der Rechnungen, Schule/Charter über die Flugart des Fluges.
     * Die Schulpreise werden nur gemerkt, um daraus den Lehrerpreis abzuleiten. Weicht der aktuelle Altsystem-Preis von der
     * letzten Stufe ab, kommt er als weitere Stufe ab heute dazu. Dazu MTOW, wo in FlyRes noch leer.
     *
     * @return array{0: list<array>, 1: list<array>, 2: list<string>}
     */
    private function aircraftRates(): array
    {
        $this->schoolCharter = [];
        $kindOf = [];
        foreach ($this->read($this->sourceDir . '/flugart.DBF', ['FLUGART', 'SCHULCHART']) as $r) {
            $kindOf[strtoupper($r['FLUGART'])] = self::KIND[$r['SCHULCHART']] ?? null;
        }
        $flightKind = [];
        foreach ($this->read($this->daten('flugbuch'), ['FLUGNR', 'FLUGART']) as $r) {
            if ($r['FLUGNR'] !== '') {
                $flightKind[(int) $r['FLUGNR']] = $kindOf[strtoupper($r['FLUGART'])] ?? null;
            }
        }
        $invoiceDate = $this->invoiceDates();

        $items = [];
        $unknown = 0;
        foreach ($this->read($this->daten('rechposi'), ['NR', 'PA', 'KENNUNG', 'EP', 'LEISTUNGSDATUM', 'FLUGNR']) as $r) {
            if ($r['PA'] !== 'F1' || (float) $r['EP'] <= 0) {
                continue;
            }
            $d = self::date($r['LEISTUNGSDATUM']) ?? ($invoiceDate[$r['NR']] ?? null);
            $kind = $flightKind[(int) $r['FLUGNR']] ?? null;
            if ($d === null || $kind === null) {
                $unknown++;
                continue;
            }
            $items[strtoupper($r['KENNUNG'])][$kind][] = [$d, $r['EP']];
        }

        $rates = $aircraft = $warn = [];
        $notInFlyRes = [];
        foreach ($this->read($this->daten('lfz'), ['KENNUNG', 'NAME', 'PREIS1', 'CHARTER1', 'SCHULEINH', 'CHARTEREINH', 'MTOW']) as $r) {
            $k = strtoupper($r['KENNUNG']);
            if (!isset($this->aircraftIds[$k])) {
                $notInFlyRes[] = $k;
                continue;
            }
            $id = $this->aircraftIds[$k];
            foreach (['school' => ['PREIS1', 'SCHULEINH'], 'charter' => ['CHARTER1', 'CHARTEREINH']] as $kind => [$field, $unit]) {
                if ($r[$unit] !== '' && stripos($r[$unit], 'min') !== 0) {
                    $warn[] = "D-{$k}: Preiseinheit „{$r[$unit]}“ statt Minute – bitte von Hand prüfen.";
                    continue;
                }
                $steps = PriceSteps::derive($items[$k][$kind] ?? []);
                $found = [];
                foreach ($steps as $s) {
                    $found[] = ['kennung' => $k, 'aircraftId' => $id, 'rateKind' => $kind, 'validFrom' => $s['validFrom'],
                        'pricePerMin' => $s['price'], 'quelle' => 'Rechnungen', 'positionen' => $s['count'], 'abweichungen' => $s['deviations']];
                }
                $current = (float) $r[$field] > 0 ? number_format((float) $r[$field], 5, '.', '') : null;
                $last = $steps ? end($steps)['price'] : null;
                if ($current !== null && $last === null) {
                    $found[] = ['kennung' => $k, 'aircraftId' => $id, 'rateKind' => $kind, 'validFrom' => '2000-01-01',
                        'pricePerMin' => $current, 'quelle' => 'Altsystem aktuell', 'positionen' => 0, 'abweichungen' => 0];
                }
                // Schulpreis = Charterpreis + Lehrer: übernommen wird nur Charter, Schule dient der Lehrerpreis-Ableitung
                $this->schoolCharter[$k][$kind] = $found;
                if ($kind === 'charter') {
                    array_push($rates, ...$found);
                }
                if ($current !== null && $last === null) {
                    // schon oben als Stufe übernommen
                } elseif ($current !== null && abs((float) $current - (float) $last) >= 0.0001) {
                    $warn[] = "D-{$k} " . ($kind === 'school' ? 'Schule' : 'Charter') . ": Altsystem-Stammpreis {$current} weicht von der letzten Rechnungsstufe {$last} ab – übernommen wird der Rechnungsstand.";
                }
            }
            $mtow = (int) $r['MTOW'];
            if ($mtow > 0 && ($this->aircraftMtow[$k] ?? null) === null) {
                $aircraft[] = ['kennung' => $k, 'aircraftId' => $id, 'mtowKg' => $mtow];
            }
        }
        $inactive = array_values(array_intersect($notInFlyRes, $this->inactive));
        $missing  = array_values(array_diff($notInFlyRes, $this->inactive));
        if ($inactive) {
            $warn[] = 'In FlyRes inaktiv, deshalb ohne Preise übernommen: ' . implode(', ', array_map(static fn ($k) => "D-{$k}", $inactive)) . '.';
        }
        if ($missing) {
            $warn[] = 'Im Altsystem, aber nicht in FlyRes (übersprungen): ' . implode(', ', $missing) . '.';
        }
        if ($unknown) {
            $warn[] = "{$unknown} Flugzeug-Positionen ohne Datum oder ohne Schule/Charter-Zuordnung (z. B. „Pilot für 1 Tag“) – nicht für Preisstufen gewertet.";
        }

        return [$rates, $aircraft, $warn];
    }

    /**
     * Lehrerpreis: Im Altsystem steckt der Lehrer im Schulpreis des Flugzeugs (Lehrer-Positionen meist 0 €).
     * Abgeleitet wird er als Differenz letzter Schulpreis − dann gültiger Charterpreis je Flugzeug, in
     * € brutto/Std. auf ganze Euro gerundet; übernommen wird der häufigste Wert ab dem frühesten Datum,
     * an dem er gilt. Muss nach aircraftRates() laufen.
     *
     * @return array{0: list<array>, 1: list<string>}
     */
    private function instructorRates(): array
    {
        $diffs = [];
        foreach ($this->schoolCharter as $k => $kinds) {
            $school = $kinds['school'] ?? [];
            if (!$school || empty($kinds['charter'])) {
                continue;
            }
            $s = end($school);
            $c = null;
            foreach ($kinds['charter'] as $step) {
                if ($c === null || $step['validFrom'] <= $s['validFrom']) {
                    $c = $step;
                }
            }
            $gross = (int) round(((float) $s['pricePerMin'] - (float) $c['pricePerMin']) * 60 * 1.19);
            $diffs[$k] = ['gross' => $gross, 'from' => max($s['validFrom'], $c['validFrom'])];
        }

        $paid = $zero = 0;
        foreach ($this->read($this->daten('rechposi'), ['PA', 'EP']) as $r) {
            if ($r['PA'] === 'FT') {
                (float) $r['EP'] > 0 ? $paid++ : $zero++;
            }
        }
        $warn = $paid ? ["Lehrerzeit: {$paid} von " . ($paid + $zero) . ' Positionen hatten einen eigenen Preis – Einzelfälle, nicht übernommen.'] : [];
        if (!$diffs) {
            return [[], array_merge($warn, ['Kein Lehrerpreis ableitbar (keine Schul- und Charterpreise) – bitte von Hand anlegen.'])];
        }

        $count = array_count_values(array_column($diffs, 'gross'));
        arsort($count);
        $gross = (int) array_key_first($count);
        $with  = array_filter($diffs, static fn ($d) => $d['gross'] === $gross);
        $other = array_diff_key($diffs, $with);
        if ($other) {
            $warn[] = 'Lehrer-Aufschlag weicht ab bei ' . implode(', ', array_map(static fn ($k, $d) => "D-{$k} ({$d['gross']} €/Std.)", array_keys($other), $other))
                . " – übernommen wird {$gross} €/Std. brutto.";
        }

        return [[['validFrom' => min(array_column($with, 'from')), 'pricePerMin' => number_format($gross / 1.19 / 60, 5, '.', ''),
            'positionen' => count($with), 'hinweis' => "{$gross} € brutto/Std. – Differenz Schul- zu Charterpreis bei " . count($with) . ' Flugzeug(en); wird getrennt berechnet.']], $warn];
    }

    // ------------------------------------------------------------------ Artikel

    /**
     * Artikel aus gebuehr.DBF; Preisstufen aus den Artikel-Positionen (AT/ET) der Rechnungen, wenn der
     * Artikel mindestens 5-mal verkauft wurde, sonst nur der aktuelle Altsystem-Preis. Aktiv = seit 2023 verkauft.
     *
     * @return array{0: list<array>, 1: list<string>}
     */
    private function articles(): array
    {
        $invoiceDate = $this->invoiceDates();
        $sales = [];
        foreach ($this->read($this->daten('rechposi'), ['NR', 'PA', 'GEBKURZ', 'EP', 'MWST']) as $r) {
            if (!in_array($r['PA'], ['AT', 'ET'], true) || $r['GEBKURZ'] === '' || (float) $r['EP'] <= 0) {
                continue;
            }
            $d = $invoiceDate[$r['NR']] ?? null;
            if ($d !== null) {
                $sales[mb_strtolower($r['GEBKURZ'])][] = [$d, $r['EP'], $r['MWST']];
            }
        }

        $out = $warn = $seen = [];
        $skipped = 0;
        foreach ($this->read($this->daten('gebuehr'), ['GEBKURZ', 'GEBNAME', 'PREIS', 'MWST', 'ME', 'GRUPPE']) as $r) {
            $code = trim($r['GEBKURZ']);
            $name = trim($r['GEBNAME']);
            if ($code === '' || $name === '') {
                $skipped++;
                continue;
            }
            $key = mb_strtolower($code);
            $list = $sales[$key] ?? [];
            if (isset($seen[$key])) {
                $warn[] = "Artikel-Kürzel „{$code}“ doppelt im Altsystem („{$name}“) – als „{$code}-2“ übernommen, Verkäufe zählen beim ersten.";
                $code = mb_substr($code, 0, 23) . '-2';
                $list = [];
            }
            $seen[$key] = true;

            $vat = $r['MWST'] !== '' ? number_format((float) $r['MWST'], 2, '.', '') : '19.00';
            $prices = [];
            if (count($list) >= 5) {
                $steps = PriceSteps::derive(array_map(static fn ($s) => [$s[0], $s[1]], $list), 2, 5, 0.01);
                foreach ($steps as $i => $s) {
                    $prices[] = ['validFrom' => $s['validFrom'], 'priceNet' => $s['price'],
                        'vat' => self::vatBetween($list, $s['validFrom'], $steps[$i + 1]['validFrom'] ?? '9999-12-31', $vat),
                        'quelle' => 'Rechnungen', 'positionen' => $s['count']];
                }
            }
            $current = number_format((float) $r['PREIS'], 5, '.', '');
            if ((float) $r['PREIS'] > 0 && !$prices) {
                $prices[] = ['validFrom' => $list ? min(array_column($list, 0)) : '2000-01-01',
                    'priceNet' => $current, 'vat' => $vat, 'quelle' => 'Altsystem aktuell', 'positionen' => 0];
            }
            $lastSale = $list ? max(array_column($list, 0)) : null;
            $out[] = [
                'code' => $code, 'name' => mb_substr($name, 0, 120), 'unit' => self::unit($r['ME']),
                'group' => $r['GRUPPE'] !== '' ? mb_substr($r['GRUPPE'], 0, 40) : null,
                'active' => $lastSale !== null && $lastSale >= '2023-01-01',
                'verkaeufe' => count($list), 'letzterVerkauf' => $lastSale, 'prices' => $prices,
            ];
        }
        if ($skipped) {
            $warn[] = "{$skipped} leere Artikelzeilen im Altsystem übersprungen.";
        }

        return [$out, $warn];
    }

    /** MwSt-Satz, der bei den Verkäufen von $from bis vor $to am häufigsten vorkam (sonst $default). */
    private static function vatBetween(array $list, string $from, string $to, string $default): string
    {
        $c = [];
        foreach ($list as [$d, , $v]) {
            if ($d >= $from && $d < $to && $v !== '') {
                $c[$v] = ($c[$v] ?? 0) + 1;
            }
        }
        arsort($c);

        return $c ? number_format((float) array_key_first($c), 2, '.', '') : $default;
    }

    /** Wandelt die Altsystem-Mengeneinheit in eine kurze FlyRes-Einheit. */
    private static function unit(string $me): string
    {
        return match (mb_strtolower(trim($me))) {
            '', 'stück', 'stk', 'stk.' => 'Stk.',
            'liter', 'l' => 'Liter',
            'std', 'std.', 'stunde' => 'Std.',
            default => mb_substr(trim($me), 0, 10),
        };
    }

    // ------------------------------------------------------------------ Landegebühren

    /**
     * Landegebühren aus ldgneu.DBF (je Flugzeug × Platz × Schule/Charter × Wochentag/Wochenende, netto).
     * Zusammengefasst: gleicher Preis an Werktag und Wochenende → täglich; gleicher Preis für Schule und
     * Charter → beide; je Platz der häufigste Preis als allgemeine Regel, abweichende Flugzeuge einzeln.
     *
     * @return array{0: list<array>, 1: list<string>}
     */
    private function landingFees(): array
    {
        $facts = [];      // [icao][kennung][kind][days] = Preis
        $skipped = $conflicts = 0;
        foreach ($this->read($this->daten('ldgneu'), ['KENNUNG', 'ICAO', 'LDGTYP', 'PREIS1', 'WTWE']) as $r) {
            $k = strtoupper($r['KENNUNG']);
            $icao = strtoupper(trim($r['ICAO']));
            $kind = ['ST' => 'school', 'CT' => 'charter'][$r['LDGTYP']] ?? null;
            if (!isset($this->aircraftIds[$k]) || !preg_match('/^[A-Z0-9]{4}$/', $icao) || $kind === null || (float) $r['PREIS1'] <= 0) {
                $skipped++;
                continue;
            }
            $days = ['Wochentag' => '12345', 'Wochenende' => '67'][$r['WTWE']] ?? '1234567';
            $price = number_format((float) $r['PREIS1'], 2, '.', '');
            $daysList = $days === '1234567' ? ['12345', '67'] : [$days];
            foreach ($daysList as $dd) {
                if (isset($facts[$icao][$k][$kind][$dd]) && $facts[$icao][$k][$kind][$dd] !== $price) {
                    $conflicts++;
                    continue;
                }
                $facts[$icao][$k][$kind][$dd] = $price;
            }
        }

        $rules = [];
        foreach ($facts as $icao => $byAc) {
            // je Zelle (Art|Tage) der haeufigste Preis = allgemeiner Preis (nur wenn mind. 2 Flugzeuge)
            $byCell = [];
            foreach ($byAc as $k => $byKind) {
                foreach ($byKind as $kind => $byDays) {
                    foreach ($byDays as $days => $price) {
                        $byCell["{$kind}|{$days}"][$price][] = $k;
                    }
                }
            }
            $general = [];
            $specific = [];   // [kennung][Art][Tage] = Preis (nur Abweichungen vom allgemeinen Preis)
            foreach ($byCell as $cell => $byPrice) {
                uasort($byPrice, static fn ($a, $b) => count($b) <=> count($a));
                [$kind, $days] = explode('|', $cell);
                $top = (string) array_key_first($byPrice);
                if (count($byPrice[$top]) >= 2) {
                    $general[$kind][$days] = $top;
                }
                foreach ($byPrice as $price => $acs) {
                    if (!isset($general[$kind][$days]) || (string) $price !== $general[$kind][$days]) {
                        foreach ($acs as $k) {
                            $specific[$k][$kind][$days] = (string) $price;
                        }
                    }
                }
            }
            foreach (self::mergeFacts($general) as $key => $price) {
                [$kind, $days] = explode('|', $key);
                $n = 0;
                foreach ($byAc as $byKind) {
                    $n += isset($byKind[$kind ?: 'school'][$days === '67' ? '67' : '12345']) ? 1 : 0;
                }
                $rules[] = self::rule($icao, null, null, $kind, $days, $price, $n);
            }
            foreach ($specific as $k => $byKind) {
                foreach (self::mergeFacts($byKind) as $key => $price) {
                    [$kind, $days] = explode('|', $key);
                    $rules[] = self::rule($icao, $k, $this->aircraftIds[$k], $kind, $days, $price, 1);
                }
            }
        }
        usort($rules, static fn ($a, $b) => [$a['icao'], $a['kennung'] ?? '', $a['rateKind'] ?? '', $a['weekdays']] <=> [$b['icao'], $b['kennung'] ?? '', $b['rateKind'] ?? '', $b['weekdays']]);
        $warn = ["Landegebühren: Stand der Altsystem-Tabelle, ohne Verlauf – gültig ab 01.01.2026 angesetzt. {$skipped} Zeilen für Flugzeuge, die in FlyRes fehlen oder inaktiv sind (oder leer), übersprungen."];
        if ($conflicts) {
            $warn[] = "Landegebühren: {$conflicts} widersprüchliche Doppelzeilen im Altsystem – jeweils der erste Preis übernommen.";
        }

        return [$rules, $warn];
    }

    /**
     * Fasst die Landegebühren eines Flugzeugs an einem Platz zusammen.
     *
     * @param array<string, array<string, string>> $byKind [Art][Tage] => Preis
     * @return array<string, string> "Art|Tage" => Preis; Art "" = Schule und Charter
     */
    private static function mergeFacts(array $byKind): array
    {
        // Werktag und Wochenende gleich → täglich
        $f = [];
        foreach ($byKind as $kind => $byDays) {
            if (isset($byDays['12345'], $byDays['67']) && $byDays['12345'] === $byDays['67']) {
                $byDays = ['1234567' => $byDays['12345']];
            }
            foreach ($byDays as $d => $p) {
                $f[$kind][$d] = $p;
            }
        }
        // Schule und Charter gleich → beide
        $out = [];
        foreach (['1234567', '12345', '67'] as $d) {
            $s = $f['school'][$d] ?? null;
            $c = $f['charter'][$d] ?? null;
            if ($s !== null && $s === $c) {
                $out["|{$d}"] = $s;
                continue;
            }
            if ($s !== null) {
                $out["school|{$d}"] = $s;
            }
            if ($c !== null) {
                $out["charter|{$d}"] = $c;
            }
        }

        return $out;
    }

    /** Liefert eine Landegebühr-Regel des Vorschlags. */
    private static function rule(string $icao, ?string $kennung, ?int $aircraftId, string $kind, string $days, string $price, int $aircraftCount): array
    {
        return ['icao' => $icao, 'kennung' => $kennung, 'aircraftId' => $aircraftId, 'rateKind' => $kind === '' ? null : $kind,
            'weekdays' => $days, 'price' => $price, 'validFrom' => '2026-01-01', 'flugzeuge' => $aircraftCount];
    }

    // ------------------------------------------------------------------ Helfer

    /** @var array<string, string>|null Rechnungsnummer => Rechnungsdatum (zwischengespeichert) */
    private ?array $invoiceDates = null;

    /** @return array<string, string> Rechnungsnummer => Rechnungsdatum JJJJ-MM-TT */
    private function invoiceDates(): array
    {
        if ($this->invoiceDates === null) {
            $this->invoiceDates = [];
            foreach ($this->read($this->daten('rechkopf'), ['NR', 'DATUM']) as $r) {
                if (($d = self::date($r['DATUM'])) !== null) {
                    $this->invoiceDates[$r['NR']] = $d;
                }
            }
        }

        return $this->invoiceDates;
    }

    /** Wandelt ein dBASE-Datum (JJJJMMTT) in JJJJ-MM-TT; unplausible Daten (vor $minYear, Zukunft) → null. */
    public static function date(string $v, int $minYear = 2005): ?string
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || $m[1] < $minYear || $m[1] > (int) date('Y') + 1) {
            return null;
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** Liefert den Pfad einer Tabelle im Altsystem-Unterordner daten/. */
    private function daten(string $table): string
    {
        return $this->sourceDir . '/daten/' . $table . '.DBF';
    }

    /** Liest eine Altsystem-Tabelle satzweise (nur die genannten Felder). */
    private function read(string $path, array $fields): \Generator
    {
        return (new DbfReader($path))->rows($fields);
    }
}
