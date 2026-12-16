<?php

namespace App\Billing;

/**
 * Macht aus Eintraegen mit "gueltig ab" eine Zeitleiste: je Gruppe (z. B. Flugzeug + Preisart +
 * Preisgruppe) gilt ein Eintrag bis zum Tag vor dem naechsten. Daraus ergeben sich "gueltig bis",
 * der aktuelle Eintrag und kuenftige Eintraege – fuer Anzeige und Preisermittlung.
 */
final class PriceTimeline
{
    /**
     * Ordnet die Eintraege je Gruppe und berechnet Status und "gueltig bis".
     *
     * @template T of object
     * @param iterable<T>              $entries   Objekte mit getValidFrom(): \DateTimeImmutable
     * @param callable(T): string      $groupKey  Schluessel der Gruppe, in der sich Eintraege abloesen
     * @return array<string, list<array{entry: T, validTo: ?\DateTimeImmutable, status: string}>>
     *         je Gruppe neueste zuerst; status = aktuell | kuenftig | abgeloest
     */
    public static function build(iterable $entries, callable $groupKey, \DateTimeImmutable $today): array
    {
        $groups = [];
        foreach ($entries as $e) {
            $groups[$groupKey($e)][] = $e;
        }
        $today = $today->setTime(0, 0);

        $result = [];
        foreach ($groups as $key => $list) {
            usort($list, static fn ($a, $b) => $a->getValidFrom() <=> $b->getValidFrom());
            $rows    = [];
            $current = null;
            foreach ($list as $i => $e) {
                $next    = $list[$i + 1] ?? null;
                $validTo = $next?->getValidFrom()->modify('-1 day');
                $status  = $e->getValidFrom() > $today ? 'kuenftig' : 'abgeloest';
                if ($status === 'abgeloest') {
                    $current = $i;
                }
                $rows[$i] = ['entry' => $e, 'validTo' => $validTo, 'status' => $status];
            }
            if ($current !== null) {
                $rows[$current]['status'] = 'aktuell';
            }
            $result[$key] = array_reverse(array_values($rows));
        }
        ksort($result);

        return $result;
    }

    /**
     * Liefert den am Stichtag gueltigen Eintrag einer Liste (spaetestes valid_from <= Stichtag) oder null.
     *
     * @template T of object
     * @param iterable<T> $entries
     * @return T|null
     */
    public static function validOn(iterable $entries, \DateTimeImmutable $day): ?object
    {
        $day  = $day->setTime(0, 0);
        $best = null;
        foreach ($entries as $e) {
            if ($e->getValidFrom() <= $day && ($best === null || $e->getValidFrom() > $best->getValidFrom())) {
                $best = $e;
            }
        }

        return $best;
    }
}
