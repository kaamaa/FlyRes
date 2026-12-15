<?php

namespace App\Tests\Unit;

use App\Backup\RetentionPolicy;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyTest extends TestCase
{
    private static function daily(int $count, string $newest = '2026-12-15'): array
    {
        $names = [];
        for ($i = 0; $i < $count; $i++) {
            $names[] = 'flyres-db-' . (new \DateTimeImmutable($newest))->modify("-$i days")->format('Y-m-d') . '_0200.sql.gz';
        }

        return $names;
    }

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
        self::assertCount(16, $keep, '14 Tage + 1 von Hand + fremde Datei');
    }

    public function testMonthsAndYears(): void
    {
        $names = self::daily(800);
        $keepM = array_diff($names, RetentionPolicy::toDelete($names, 3, 'm'));
        self::assertSame('flyres-db-2026-09-16_0200.sql.gz', min($keepM), '3 Monate');

        $keepY = array_diff($names, RetentionPolicy::toDelete($names, 2, 'y'));
        self::assertSame('flyres-db-2024-12-16_0200.sql.gz', min($keepY), '2 Jahre');
    }

    public function testCountsFromNewestBackupNotFromToday(): void
    {
        // Backup lief einen Monat lang nicht: die alten Staende duerfen nicht verschwinden
        $names = self::daily(5, '2020-01-10');
        self::assertSame([], RetentionPolicy::toDelete($names, 7, 'd'));
        self::assertSame(['flyres-db-2020-01-07_0200.sql.gz', 'flyres-db-2020-01-06_0200.sql.gz'], RetentionPolicy::toDelete($names, 3, 'd'));
        self::assertSame([], RetentionPolicy::toDelete([], 1, 'd'));
    }
}
