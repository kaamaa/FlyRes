<?php

namespace App\Legacy;

/**
 * Leitet aus abgerechneten Einzelpreisen (Datum + Preis) die Preisstufen mit "gültig ab" ab.
 *
 * Vorgehen: je Monat gilt der haeufigste Preis. Wechselt dieser, beginnt eine neue Stufe – aber nur,
 * wenn der neue Preis mindestens $minCount-mal vorkommt (sonst Einzelfall: Rabatt, Korrektur).
 * "Gültig ab" ist der Monatserste, wenn im Wechselmonat vor dem ersten neuen Preis kein alter mehr
 * vorkam, sonst der Tag der ersten Position mit dem neuen Preis.
 * Positionen, die nicht zur jeweils gültigen Stufe passen, werden als Abweichungen gezählt.
 */
final class PriceSteps
{
    /**
     * Liefert die Preisstufen, aelteste zuerst.
     *
     * @param list<array{0: string, 1: string}> $items Paare [Datum JJJJ-MM-TT, Preis als Dezimalstring]
     * @param float $tolerance Preise, die weniger als das auseinanderliegen, gelten als gleich (Rundungsvarianten)
     * @return list<array{validFrom: string, price: string, count: int, deviations: int, firstSeen: string, lastSeen: string}>
     */
    public static function derive(array $items, int $minCount = 3, int $scale = 5, float $tolerance = 0.0001): array
    {
        if (!$items) {
            return [];
        }
        $norm = [];
        foreach ($items as [$date, $price]) {
            $norm[] = [$date, number_format((float) $price, $scale, '.', '')];
        }
        usort($norm, static fn ($a, $b) => $a[0] <=> $b[0]);

        // Haeufigkeit je Preis gesamt und je Monat
        $total = $byMonth = [];
        foreach ($norm as [$d, $p]) {
            $total[$p] = ($total[$p] ?? 0) + 1;
            $byMonth[substr($d, 0, 7)][$p] = ($byMonth[substr($d, 0, 7)][$p] ?? 0) + 1;
        }

        // Folge der Monatspreise; Preise unter der Mindestanzahl zaehlen nicht als Stufe
        $steps = [];
        foreach ($byMonth as $month => $counts) {
            arsort($counts);
            $top = null;
            foreach ($counts as $p => $c) {
                if ($total[$p] >= $minCount) {
                    $top = $p;
                    break;
                }
            }
            if ($top === null || ($steps && end($steps)['price'] === $top)) {
                continue;
            }
            $steps[] = ['month' => $month, 'price' => $top];
        }
        $steps = self::dropFlickers(self::mergeClose($steps, $tolerance));
        if (!$steps) {
            return [];   // kein Preis kommt oft genug vor
        }

        // Stufen, denen am Ende zu wenige Positionen zugeordnet sind, entfallen (neu rechnen)
        do {
            $result = self::assign($norm, $steps, $tolerance);
            $weak = null;
            foreach ($result as $i => $r) {
                if (count($result) > 1 && $r['count'] < $minCount) {
                    $weak = $i;
                    break;
                }
            }
            if ($weak !== null) {
                array_splice($steps, $weak, 1);
                $steps = self::dropFlickers(self::mergeClose($steps, $tolerance));
            }
        } while ($weak !== null);

        return $result;
    }

    /**
     * Bestimmt Gültig-ab, Anzahl und Abweichungen je Stufe.
     *
     * @param list<array{0: string, 1: string}> $norm sortierte Positionen
     * @param list<array{month: string, price: string}> $steps
     */
    private static function assign(array $norm, array $steps, float $tolerance): array
    {
        $result = [];
        foreach ($steps as $i => $s) {
            $first = null;
            $oldBefore = false;
            foreach ($norm as [$d, $p]) {
                if (substr($d, 0, 7) !== $s['month']) {
                    continue;
                }
                if (abs((float) $p - (float) $s['price']) < $tolerance) {
                    $first = $d;
                    break;
                }
                if ($i > 0 && abs((float) $p - (float) $steps[$i - 1]['price']) < $tolerance) {
                    $oldBefore = true;
                }
            }
            $result[] = [
                'validFrom' => $i === 0 || $oldBefore ? $first : $s['month'] . '-01',
                'price' => $s['price'], 'count' => 0, 'deviations' => 0, 'firstSeen' => $first, 'lastSeen' => $first,
            ];
        }
        foreach ($norm as [$d, $p]) {
            $idx = null;
            foreach ($result as $i => $r) {
                if ($d >= $r['validFrom']) {
                    $idx = $i;
                }
            }
            $idx ??= 0;
            if (abs((float) $p - (float) $result[$idx]['price']) < $tolerance) {
                $result[$idx]['count']++;
                $result[$idx]['lastSeen'] = max($result[$idx]['lastSeen'], $d);
            } else {
                $result[$idx]['deviations']++;
            }
        }

        return $result;
    }

    /**
     * Fasst aufeinanderfolgende Stufen mit (fast) gleichem Preis zusammen; die ältere bleibt.
     *
     * @param list<array{month: string, price: string}> $steps
     * @return list<array{month: string, price: string}>
     */
    private static function mergeClose(array $steps, float $tolerance): array
    {
        $out = [];
        foreach ($steps as $s) {
            if ($out && abs((float) end($out)['price'] - (float) $s['price']) < $tolerance) {
                continue;
            }
            $out[] = $s;
        }

        return $out;
    }

    /**
     * Entfernt kurze Ausreisser in der Monatsfolge: eine Stufe, die nach einem Monat zum vorherigen
     * Preis zurueckkehrt (A → B → A), war kein Preiswechsel, sondern Einzelfaelle.
     *
     * @param list<array{month: string, price: string}> $steps
     * @return list<array{month: string, price: string}>
     */
    private static function dropFlickers(array $steps): array
    {
        $changed = true;
        while ($changed) {
            $changed = false;
            for ($i = 1; $i < count($steps) - 1; $i++) {
                if ($steps[$i - 1]['price'] === $steps[$i + 1]['price']) {
                    array_splice($steps, $i, 2);
                    $changed = true;
                    break;
                }
            }
        }

        return $steps;
    }
}
