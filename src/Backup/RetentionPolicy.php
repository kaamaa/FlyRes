<?php

namespace App\Backup;

/**
 * Welche Datenbank-Backups bleiben auf dem Server? Alle Dateien der letzten N Tage, an denen
 * ueberhaupt ein Backup entstand (einstellbar im System-Bereich, Reiter "Backup").
 * Gezaehlt werden Backup-TAGE, nicht Kalendertage: Faellt das Backup eine Woche lang aus, bleiben
 * die alten Staende trotzdem liegen. Mehrere Backups an einem Tag (z. B. "Backup jetzt erstellen"
 * vor einem Update) bleiben alle. Dateinamen: flyres-db-YYYY-MM-DD_HHMM[SS].sql.gz
 */
final class RetentionPolicy
{
    public const PATTERN = '/^flyres-db-(\d{4}-\d{2}-\d{2})_(\d{4,6})\.sql\.gz$/';

    /**
     * @param list<string> $names Dateinamen im Backup-Ordner
     * @return list<string> zu loeschende Dateinamen (fremde Namen werden nie geloescht)
     */
    public static function toDelete(array $names, int $days): array
    {
        $byDate = [];
        foreach ($names as $n) {
            if (preg_match(self::PATTERN, $n, $m)) {
                $byDate[$m[1]][] = $n;
            }
        }
        krsort($byDate);   // neueste Tage zuerst

        return array_merge([], ...array_slice(array_values($byDate), max(1, $days)));
    }
}
