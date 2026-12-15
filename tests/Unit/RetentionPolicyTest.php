<?php

namespace App\Tests\Unit;

use App\Backup\RetentionPolicy;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyTest extends TestCase
{
    public function testKeepsAllFilesOfTheNewestBackupDays(): void
    {
        $names = [];
        $day = new \DateTimeImmutable('2026-12-15 02:00');
        for ($i = 0; $i < 30; $i++) {
            $names[] = 'flyres-db-' . $day->modify("-$i days")->format('Y-m-d_Hi') . '.sql.gz';
        }
        $names[] = 'flyres-db-2026-12-15_174512.sql.gz';   // zusaetzlich von Hand erstellt
        $names[] = 'fremde-datei.txt';

        $delete = RetentionPolicy::toDelete($names, 14);
        $keep   = array_values(array_diff($names, $delete));

        self::assertNotContains('fremde-datei.txt', $delete, 'fremde Dateien bleiben');
        self::assertContains('flyres-db-2026-12-15_174512.sql.gz', $keep, 'mehrere am selben Tag bleiben');
        self::assertContains('flyres-db-2026-12-02_0200.sql.gz', $keep, 'Tag 14');
        self::assertContains('flyres-db-2026-12-01_0200.sql.gz', $delete, 'Tag 15');
        self::assertCount(16, $keep, '14 Tage + 1 von Hand + fremde Datei');
    }

    public function testCountsBackupDaysNotCalendarDays(): void
    {
        // Backup lief einen Monat lang nicht: die alten Staende duerfen nicht verschwinden
        $names  = ['flyres-db-2026-12-15_0200.sql.gz', 'flyres-db-2026-11-10_0200.sql.gz', 'flyres-db-2026-11-09_0200.sql.gz'];
        self::assertSame([], RetentionPolicy::toDelete($names, 3));
        self::assertSame(['flyres-db-2026-11-09_0200.sql.gz'], RetentionPolicy::toDelete($names, 2));
        self::assertSame(['flyres-db-2026-11-10_0200.sql.gz', 'flyres-db-2026-11-09_0200.sql.gz'], RetentionPolicy::toDelete($names, 0), 'mind. 1 Tag');
    }
}
