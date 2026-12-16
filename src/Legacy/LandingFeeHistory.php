<?php

namespace App\Legacy;

/**
 * Leitet frühere Landegebühr-Regeln aus den Landegebühr-Positionen der Altsystem-Rechnungen ab (Martin 2026-12-16:
 * Abgleich über alle Jahre). Je Platz, Flugzeug, Schulung/Charter und Tagesart (werktags, Samstag bis 13 Uhr,
 * Wochenende) entstehen Preisstufen wie bei den Flugpreisen; Einzelfälle zählen nicht. Gleiche Stufen werden
 * zusammengefasst (Schulung = Charter → eine Regel für beide; alle Tagesarten gleich → eine Regel für alle Tage).
 * Nur der Zeitraum vor der ersten vorhandenen Regel des Platzes – vorhandene Regeln bleiben unberührt. Werteobjekt.
 */
final class LandingFeeHistory
{
    /** Preise innerhalb dieser Spanne gelten als gleich. */
    private const TOL = 0.006;

    /** Tagesarten: Wochentage (ISO) und Uhrzeit-Grenze der Regel. */
    public const DAYS = ['wd' => ['12345', null], 'sa' => ['6', '13:00'], 'we' => ['67', null]];

    /** @var array<string, list<array{0: string, 1: string}>> "Platz|Flugzeug-ID|Art|Tagesart" => [Datum, Preis] */
    private array $items = [];

    /** Nimmt eine abgerechnete Landung auf (Ortszeit der Landung, Preisart school/charter, Preis netto je Landung). */
    public function add(string $airport, int $aircraftId, string $kind, \DateTimeImmutable $landingLocal, float $price): void
    {
        if (!in_array($kind, ['school', 'charter'], true) || $airport === '') {
            return;
        }
        $dc = self::dayClass($landingLocal);
        $this->items["{$airport}|{$aircraftId}|{$kind}|{$dc}"][] = [$landingLocal->format('Y-m-d'), (string) $price];
    }

    /** Tagesart der Landung: werktags, Samstag vor 13 Uhr, sonst Wochenende. */
    public static function dayClass(\DateTimeImmutable $local): string
    {
        $n = (int) $local->format('N');

        return $n <= 5 ? 'wd' : ($n === 6 && (int) $local->format('G') < 13 ? 'sa' : 'we');
    }

    /**
     * Baut die Regeln.
     *
     * @param array<string, string> $firstExisting Platz => erstes „gültig ab" der vorhandenen Regeln (davor wird ergänzt)
     * @return list<array{airport: string, aircraftId: int, rateKind: ?string, weekdays: string, timeTo: ?string, validFrom: string, validTo: ?string, price: string, count: int}>
     */
    public function build(array $firstExisting): array
    {
        // Stufen je Zelle, auf die Zeit vor den vorhandenen Regeln begrenzt
        $cells = [];
        foreach ($this->items as $key => $list) {
            [$ap, $aid, $kind, $dc] = explode('|', $key);
            $steps = PriceSteps::derive($list, 3, 2, self::TOL);
            $limit = $firstExisting[$ap] ?? null;
            $out   = [];
            foreach ($steps as $i => $s) {
                $from = $i === 0 ? substr($s['validFrom'], 0, 7) . '-01' : $s['validFrom'];
                if ($limit !== null && $from >= $limit) {
                    break;
                }
                $out[] = ['from' => $from, 'price' => $s['price'], 'count' => $s['count']];
            }
            foreach ($out as $i => &$s) {
                $next = $out[$i + 1]['from'] ?? $limit;
                $s['to'] = $next !== null ? (new \DateTimeImmutable($next))->modify('-1 day')->format('Y-m-d') : null;
            }
            unset($s);
            if ($out) {
                $cells["{$ap}|{$aid}"][$dc][$kind] = $out;
            }
        }

        $rules = [];
        foreach ($cells as $apAid => $byDay) {
            [$ap, $aid] = explode('|', $apAid);
            // je Tagesart: Schulung und Charter gleich → eine Regel für beide
            $perDay = [];
            foreach ($byDay as $dc => $byKind) {
                if (count($byKind) === 2 && self::sig($byKind['school']) === self::sig($byKind['charter'])) {
                    $perDay[$dc] = ['' => $byKind['school']];
                } else {
                    $perDay[$dc] = $byKind;
                }
            }
            // alle drei Tagesarten gleich → eine Regel für alle Tage; Samstag früh = Wochenende → nur Wochenende
            $sigs = array_map(static fn ($k) => serialize(array_map([self::class, 'sig'], $k)), $perDay);
            if (count($perDay) === 3 && count(array_unique($sigs)) === 1) {
                $groups = [['1234567', null, $perDay['wd']]];
            } else {
                if (isset($perDay['sa'], $perDay['we']) && $sigs['sa'] === $sigs['we']) {
                    unset($perDay['sa']);
                }
                $groups = [];
                foreach ($perDay as $dc => $byKind) {
                    $groups[] = [self::DAYS[$dc][0], self::DAYS[$dc][1], $byKind];
                }
            }
            foreach ($groups as [$wd, $timeTo, $byKind]) {
                foreach ($byKind as $kind => $steps) {
                    foreach ($steps as $s) {
                        $rules[] = ['airport' => $ap, 'aircraftId' => (int) $aid, 'rateKind' => $kind === '' ? null : $kind, 'weekdays' => $wd,
                            'timeTo' => $timeTo, 'validFrom' => $s['from'], 'validTo' => $s['to'], 'price' => $s['price'], 'count' => $s['count']];
                    }
                }
            }
        }
        usort($rules, static fn ($a, $b) => [$a['airport'], (int) $a['aircraftId'], $a['weekdays'], (string) $a['rateKind'], $a['validFrom']]
            <=> [$b['airport'], (int) $b['aircraftId'], $b['weekdays'], (string) $b['rateKind'], $b['validFrom']]);

        return $rules;
    }

    /** Vergleichsschlüssel einer Stufenfolge (Beginn und Preis). */
    private static function sig(array $steps): string
    {
        return implode(';', array_map(static fn ($s) => $s['from'] . '=' . $s['price'], $steps));
    }
}
