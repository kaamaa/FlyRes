<?php

namespace App\Backup;

/**
 * Welche Datenbank-Backups bleiben? (Grossvater-Vater-Sohn)
 *  - die letzten 14 Tage (je Tag das neueste),
 *  - je Woche das neueste der letzten 8 Wochen,
 *  - je Monat das neueste der letzten 12 Monate.
 * Alles andere wird geloescht. Dateinamen: flyres-db-YYYY-MM-DD_HHMM.sql.gz[.enc]
 */
final class RetentionPolicy
{
    public const DAYS = 14;
    public const WEEKS = 8;
    public const MONTHS = 12;

    /**
     * @param list<string> $names Dateinamen im Backup-Ordner
     * @return list<string> zu loeschende Dateinamen (fremde Namen werden nie geloescht)
     */
    public static function toDelete(array $names): array
    {
        $dated = [];
        foreach ($names as $n) {
            if (preg_match('/^flyres-db-(\d{4}-\d{2}-\d{2})_(\d{4})\.sql\.gz(\.enc)?$/', $n, $m)) {
                $dated[$n] = new \DateTimeImmutable($m[1] . ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2));
            }
        }
        arsort($dated);   // neueste zuerst

        $keep = [];
        foreach ([['Y-m-d', self::DAYS], ['o-W', self::WEEKS], ['Y-m', self::MONTHS]] as [$format, $count]) {
            $seen = [];
            foreach ($dated as $name => $at) {
                $bucket = $at->format($format);
                if (!isset($seen[$bucket])) {
                    if (count($seen) >= $count) {
                        break;
                    }
                    $seen[$bucket] = true;
                    $keep[$name]   = true;
                }
            }
        }

        return array_values(array_filter(array_keys($dated), fn ($n) => !isset($keep[$n])));
    }
}
