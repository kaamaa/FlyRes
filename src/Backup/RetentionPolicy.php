<?php

namespace App\Backup;

/**
 * Welche Datenbank-Backups bleiben auf dem Server?
 *  - alle, die hoechstens den eingestellten Zeitraum (Tage, Monate oder Jahre; System-Bereich, Reiter "Backup")
 *    aelter sind als das NEUESTE Backup;
 *  - zusaetzlich das letzte Backup jedes Kalendermonats fuer MONTHLY_YEARS Jahre (Rechnungen stehen in der
 *    Datenbank und muessen lange nachvollziehbar bleiben).
 * Gerechnet ab dem neuesten Backup, nicht ab heute: Faellt das Backup eine Weile aus, bleiben die
 * alten Staende trotzdem liegen. Dateinamen: flyres-db-YYYY-MM-DD_HHMM[SS].sql.gz
 */
final class RetentionPolicy
{
    public const PATTERN = '/^flyres-db-(\d{4}-\d{2}-\d{2})_(\d{4,6})\.sql\.gz$/';

    /** So viele Jahre bleibt das letzte Backup jedes Monats liegen. */
    public const MONTHLY_YEARS = 10;

    /**
     * Liefert die Backups, die geloescht werden duerfen.
     * @param list<string> $names  Dateinamen im Backup-Ordner
     * @param int          $amount Anzahl (mind. 1)
     * @param string       $unit   d | m | y
     * @return list<string> zu loeschende Dateinamen (fremde Namen werden nie geloescht)
     */
    public static function toDelete(array $names, int $amount, string $unit = 'd'): array
    {
        $dated = [];
        foreach ($names as $n) {
            if (preg_match(self::PATTERN, $n, $m)) {
                $dated[$n] = $m[1];
            }
        }
        if (!$dated) {
            return [];
        }
        $newest = new \DateTimeImmutable(max($dated));
        $spec   = ['d' => 'D', 'm' => 'M', 'y' => 'Y'][$unit] ?? 'D';
        $cutoff = $newest->sub(new \DateInterval('P' . max(1, $amount) . $spec))->format('Y-m-d');
        $keep   = self::monthlyKeepers(array_keys($dated), $newest->sub(new \DateInterval('P' . self::MONTHLY_YEARS . 'Y'))->format('Y-m-d'));

        return array_values(array_filter(array_keys($dated), fn ($n) => $dated[$n] <= $cutoff && !isset($keep[$n])));
    }

    /**
     * Liefert je Kalendermonat das letzte Backup (Name sortiert = zeitlich), sofern nach $from.
     * @param list<string> $names
     * @return array<string, true>
     */
    public static function monthlyKeepers(array $names, string $from): array
    {
        $last = [];
        foreach ($names as $n) {
            if (preg_match(self::PATTERN, $n, $m) && $m[1] > $from) {
                $month = substr($m[1], 0, 7);
                if (!isset($last[$month]) || strcmp($n, $last[$month]) > 0) {
                    $last[$month] = $n;
                }
            }
        }

        return array_fill_keys(array_values($last), true);
    }
}
