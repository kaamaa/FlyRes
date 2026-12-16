<?php

namespace App\Legacy;

/**
 * Leitet die Preisgeschichte der Flüge aus den Rechnungspositionen des Altsystems ab (seit 2013), damit FlyRes alte
 * Flüge genauso berechnet wie das Altsystem:
 *  - Charterpreis je Flugzeug (Flugzeug-Positionen F1 von Charterflügen), alle Flugzeuge inkl. inaktiver
 *  - Lehrerpreis (für alle): im Altsystem steckt der Lehrer im Schulpreis (Lehrer-Position 0 €). Er ergibt sich als
 *    Schulpreis − Charterpreis am selben Tag, auf ganze Euro brutto je Stunde gerundet.
 *  - Schulpreis je Flugzeug nur dort, wo Schulpreis − Lehrerpreis nicht dem Charterpreis entspricht (einzelne Flugzeuge
 *    hatten einen anderen Aufschlag); dann alle Stufen dieses Flugzeugs, damit die Schul-Zeitreihe lückenlos ist.
 * Positionen mit Preis 0 (Eigner-/Werkstattflüge) zählen nicht. Werteobjekt je Lauf.
 */
final class PriceHistory
{
    /** Preise innerhalb dieser Spanne gelten als gleich (Rundung im Altsystem). */
    private const TOL = 0.0002;

    /** Mehrwertsteuer-Faktor für die Rundung des Lehrerpreises auf ganze Euro brutto je Stunde. */
    private const VAT = 1.19;

    /** @var array<string, list<array{0: string, 1: string}>> "Kennung|Art" => [Datum, Minutenpreis] */
    private array $items = [];

    /**
     * @param string                $dir      Altsystem-Hauptverzeichnis (mit daten/)
     * @param array<string, string> $kindOf   Flugart-Kürzel => Preisart (school/charter/none) aus FlyRes
     * @param array<string, int>    $aircraft Kennung ohne „D-" => Flugzeug-ID (alle des Mandanten)
     */
    public function __construct(private readonly string $dir, private readonly array $kindOf, private readonly array $aircraft)
    {
    }

    /**
     * Baut den Vorschlag: Charter- und Schulstufen je Flugzeug, Lehrerstufen, dazu Zähler für den Bericht.
     *
     * @return array{charter: list<array>, school: list<array>, instructor: list<array>, info: array<string, int|string>}
     */
    public function build(): array
    {
        $this->collect();

        // 1. Charter je Flugzeug
        $charter = [];
        foreach ($this->items as $key => $list) {
            [$k, $kind] = explode('|', $key);
            if ($kind === 'charter') {
                $charter[$k] = self::fromMonthStart(PriceSteps::derive($list, 3, 5, self::TOL));
            }
        }

        // 2. Lehrer = Schulpreis − Charterpreis am Tag (alle Flugzeuge zusammen), auf ganze Euro brutto/Std.
        $diffs = [];
        foreach ($this->items as $key => $list) {
            [$k, $kind] = explode('|', $key);
            if ($kind !== 'school' || empty($charter[$k])) {
                continue;
            }
            foreach ($list as [$d, $p]) {
                $c = self::priceOn($charter[$k], $d);
                if ($c !== null) {
                    $diffs[] = [$d, self::snap((float) $p - $c)];
                }
            }
        }
        $instructor = self::fromMonthStart(PriceSteps::derive($diffs, 20, 5, self::TOL));

        // 3. Schulpreis je Flugzeug, wo Schulpreis − Lehrer ≠ Charter
        $school = [];
        $deviating = [];
        foreach ($this->items as $key => $list) {
            [$k, $kind] = explode('|', $key);
            if ($kind !== 'school') {
                continue;
            }
            $net = [];
            foreach ($list as [$d, $p]) {
                $i = self::priceOn($instructor, $d) ?? 0.0;
                $net[] = [$d, number_format((float) $p - $i, 5, '.', '')];
            }
            $steps = self::fromMonthStart(PriceSteps::derive($net, 3, 5, self::TOL));
            foreach ($steps as $s) {
                $c = self::priceOn($charter[$k] ?? [], $s['validFrom']);
                if ($c === null || abs($c - (float) $s['price']) > self::TOL) {
                    $deviating[$k] = true;
                }
            }
            if (isset($deviating[$k])) {
                $school[$k] = $steps;
            }
        }

        $out = ['charter' => [], 'school' => [], 'instructor' => [], 'info' => []];
        foreach (['charter' => $charter, 'school' => $school] as $kind => $byAc) {
            ksort($byAc);
            foreach ($byAc as $k => $steps) {
                foreach ($steps as $s) {
                    $out[$kind][] = ['kennung' => $k, 'aircraftId' => $this->aircraft[$k] ?? null, 'rateKind' => $kind] + $s;
                }
            }
        }
        foreach ($instructor as $s) {
            $out['instructor'][] = $s + ['grossPerHour' => (int) round((float) $s['price'] * 60 * self::VAT)];
        }
        $out['info'] = ['positionen' => array_sum(array_map('count', $this->items)), 'flugzeuge' => count($charter),
            'abweichendeSchulpreise' => implode(', ', array_keys($school))];

        return $out;
    }

    /** Liest die Flugzeug-Positionen (F1, Preis > 0) mit Leistungsdatum und Preisart des Flugs. */
    private function collect(): void
    {
        $type = [];
        foreach ((new DbfReader($this->dir . '/daten/flugbuch.DBF'))->rows(['FLUGNR', 'FLUGART']) as $f) {
            $type[(int) $f['FLUGNR']] = $this->kindOf[strtoupper(trim((string) $f['FLUGART']))] ?? null;
        }
        foreach ((new DbfReader($this->dir . '/daten/rechposi.DBF'))->rows(['PA', 'EP', 'FLUGNR', 'KENNUNG', 'LEISTUNGSDATUM', 'DATUM']) as $p) {
            if (trim((string) $p['PA']) !== 'F1' || (float) $p['EP'] <= 0) {
                continue;
            }
            $kind = $type[(int) $p['FLUGNR']] ?? null;
            $k    = strtoupper(trim((string) $p['KENNUNG']));
            $d    = FlightSource::date(trim((string) $p['LEISTUNGSDATUM'])) ?: FlightSource::date(trim((string) $p['DATUM']));
            // Daten vor 2010 sind Tippfehler im Altsystem (Jahr 2000, 0202 …)
            if (!in_array($kind, ['school', 'charter'], true) || $d < '2010-01-01' || !isset($this->aircraft[$k])) {
                continue;
            }
            $this->items["{$k}|{$kind}"][] = [$d, (string) $p['EP']];
        }
    }

    /** Lässt die erste Stufe am Monatsersten beginnen (Flüge vor der ersten Rechnungsposition im selben Monat). */
    private static function fromMonthStart(array $steps): array
    {
        if ($steps) {
            $steps[0]['validFrom'] = substr($steps[0]['validFrom'], 0, 7) . '-01';
        }

        return $steps;
    }

    /** Preis der Stufe, die am Tag gilt (Stufen älteste zuerst), oder null vor der ersten Stufe. */
    public static function priceOn(array $steps, string $day): ?float
    {
        $p = null;
        foreach ($steps as $s) {
            if ($s['validFrom'] <= $day) {
                $p = (float) $s['price'];
            }
        }

        return $p;
    }

    /** Rundet einen Minutenpreis (netto) auf ganze Euro brutto je Stunde und rechnet zurück (5 Nachkommastellen). */
    private static function snap(float $perMin): string
    {
        return number_format(round($perMin * 60 * self::VAT) / self::VAT / 60, 5, '.', '');
    }
}
