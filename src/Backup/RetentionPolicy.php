<?php

namespace App\Backup;

/**
 * Welche Datenbank-Backups bleiben auf dem Server? Alle, die hoechstens den eingestellten Zeitraum
 * (Tage, Monate oder Jahre; System-Bereich, Reiter "Backup") aelter sind als das NEUESTE Backup.
 * Gerechnet ab dem neuesten Backup, nicht ab heute: Faellt das Backup eine Weile aus, bleiben die
 * alten Staende trotzdem liegen. Dateinamen: flyres-db-YYYY-MM-DD_HHMM[SS].sql.gz
 */
final class RetentionPolicy
{
    public const PATTERN = '/^flyres-db-(\d{4}-\d{2}-\d{2})_(\d{4,6})\.sql\.gz$/';

    /**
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
        $spec   = ['d' => 'D', 'm' => 'M', 'y' => 'Y'][$unit] ?? 'D';
        $cutoff = (new \DateTimeImmutable(max($dated)))->sub(new \DateInterval('P' . max(1, $amount) . $spec))->format('Y-m-d');

        return array_keys(array_filter($dated, fn ($d) => $d <= $cutoff));
    }
}
