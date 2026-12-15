<?php

namespace App\Tests\Unit;

use App\Backup\RetentionPolicy;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyTest extends TestCase
{
    public function testKeepsDailyWeeklyMonthly(): void
    {
        $names = [];
        $day = new \DateTimeImmutable('2026-12-15 03:00');
        for ($i = 0; $i < 500; $i++) {
            $names[] = 'flyres-db-' . $day->modify("-$i days")->format('Y-m-d_Hi') . '.sql.gz.enc';
        }
        $names[] = 'fremde-datei.txt';

        $delete = RetentionPolicy::toDelete($names);
        $keep   = array_values(array_diff($names, $delete));

        self::assertNotContains('fremde-datei.txt', $delete, 'fremde Dateien bleiben');
        self::assertContains('flyres-db-2026-12-15_0300.sql.gz.enc', $keep, 'neuestes bleibt');
        self::assertContains('flyres-db-2026-12-02_0300.sql.gz.enc', $keep, 'Tag 14');
        self::assertContains('flyres-db-2026-11-30_0300.sql.gz.enc', $keep, 'neuester Stand im November = Monatsstand');
        self::assertContains('flyres-db-2026-11-29_0300.sql.gz.enc', $keep, 'neuester Stand seiner Woche = Wochenstand');
        self::assertNotContains('flyres-db-2026-11-25_0300.sql.gz.enc', $keep, 'Mittwoch, weder Tages-, Wochen- noch Monatsstand');
        // 14 Tage + Wochen + Monate, ueberlappend -> deutlich unter 40
        self::assertLessThan(40, count($keep));
        self::assertGreaterThanOrEqual(14 + 12 - 3, count($keep) - 1);
        // aeltester behaltener Stand ca. 12 Monate zurueck
        $oldest = min(array_filter($keep, fn ($n) => str_starts_with($n, 'flyres-db-')));
        self::assertStringStartsWith('flyres-db-2026-01', $oldest);
    }

    public function testNothingToDeleteWhenFew(): void
    {
        self::assertSame([], RetentionPolicy::toDelete(['flyres-db-2026-12-15_0300.sql.gz.enc', 'flyres-db-2026-12-14_0300.sql.gz.enc']));
    }
}
