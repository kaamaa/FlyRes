<?php

namespace App\Tests\Unit;

use App\Backup\RetentionPolicy;
use PHPUnit\Framework\TestCase;

/** Prüft, welche Datenbank-Backups gelöscht werden (Zeitraum + Monats-Backups für 10 Jahre). */
final class RetentionPolicyTest extends TestCase
{
    /** Liefert Namen täglicher Backups rückwärts ab $newest. */
    private static function daily(int $count, string $newest = '2026-12-15'): array
    {
        $names = [];
        for ($i = 0; $i < $count; $i++) {
            $names[] = 'flyres-db-' . (new \DateTimeImmutable($newest))->modify("-$i days")->format('Y-m-d') . '_0200.sql.gz';
        }

        return $names;
    }

    /** Tage als Zeitraum, fremde Dateien bleiben. */
    public function testDays(): void
    {
        $names   = self::daily(30);
        $names[] = 'flyres-db-2026-12-15_174512.sql.gz';   // zusaetzlich von Hand erstellt
        $names[] = 'fremde-datei.txt';

        $delete = RetentionPolicy::toDelete($names, 14, 'd');
        $keep   = array_values(array_diff($names, $delete));

        self::assertNotContains('fremde-datei.txt', $delete, 'fremde Dateien bleiben');
        self::assertContains('flyres-db-2026-12-15_174512.sql.gz', $keep, 'mehrere am selben Tag bleiben');
        self::assertContains('flyres-db-2026-12-02_0200.sql.gz', $keep, 'Tag 14');
        self::assertContains('flyres-db-2026-12-01_0200.sql.gz', $delete, 'Tag 15');
        self::assertContains('flyres-db-2026-11-30_0200.sql.gz', $keep, 'letztes Backup im November bleibt (Monats-Backup)');
        self::assertCount(17, $keep, '14 Tage + 1 von Hand + Monats-Backup November + fremde Datei');
    }

    /** Monate und Jahre als Zeitraum; Monats-Backups bleiben zusätzlich. */
    public function testMonthsAndYears(): void
    {
        $names = self::daily(800);
        $monthly = RetentionPolicy::monthlyKeepers($names, '2000-01-01');
        $keepM = array_diff($names, RetentionPolicy::toDelete($names, 3, 'm'), array_keys($monthly));
        self::assertSame('flyres-db-2026-09-16_0200.sql.gz', min($keepM), '3 Monate');

        $keepY = array_diff($names, RetentionPolicy::toDelete($names, 2, 'y'), array_keys($monthly));
        self::assertSame('flyres-db-2024-12-16_0200.sql.gz', min($keepY), '2 Jahre');
    }

    /** Das letzte Backup jedes Monats bleibt 10 Jahre, ältere gehen. */
    public function testMonthlyBackupsStayTenYears(): void
    {
        $names = [];
        for ($m = 0; $m < 12 * 12; $m++) {      // 12 Jahre, je zwei Backups pro Monat
            $first = (new \DateTimeImmutable('2026-12-01'))->modify("-$m months");
            $names[] = 'flyres-db-' . $first->format('Y-m-d') . '_0200.sql.gz';
            $names[] = 'flyres-db-' . $first->format('Y-m-') . '20_0200.sql.gz';
        }
        $keep = array_values(array_diff($names, RetentionPolicy::toDelete($names, 14, 'd')));
        self::assertContains('flyres-db-2026-12-20_0200.sql.gz', $keep, 'neuestes bleibt');
        self::assertNotContains('flyres-db-2026-12-01_0200.sql.gz', $keep, 'älter als 14 Tage, nicht Monatsletztes');
        self::assertContains('flyres-db-2026-11-20_0200.sql.gz', $keep, 'letztes im November');
        self::assertNotContains('flyres-db-2026-11-01_0200.sql.gz', $keep, 'nicht das letzte im Monat');
        self::assertContains('flyres-db-2017-01-20_0200.sql.gz', $keep, 'knapp 10 Jahre');
        self::assertNotContains('flyres-db-2016-11-20_0200.sql.gz', $keep, 'älter als 10 Jahre');
        self::assertCount(120, $keep, '120 Monatsletzte (Jan 2017 bis Dez 2026)');
    }

    /** Gerechnet ab dem neuesten Backup, nicht ab heute. */
    public function testCountsFromNewestBackupNotFromToday(): void
    {
        // Backup lief einen Monat lang nicht: die alten Staende duerfen nicht verschwinden
        $names = self::daily(5, '2020-01-10');
        self::assertSame([], RetentionPolicy::toDelete($names, 7, 'd'));
        self::assertSame(['flyres-db-2020-01-07_0200.sql.gz', 'flyres-db-2020-01-06_0200.sql.gz'], RetentionPolicy::toDelete($names, 3, 'd'));
        self::assertSame([], RetentionPolicy::toDelete([], 1, 'd'));
    }
}
