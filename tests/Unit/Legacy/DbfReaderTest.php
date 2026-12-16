<?php

namespace App\Tests\Unit\Legacy;

use App\Legacy\DbfReader;
use App\Tests\Support\DbfWriter;
use PHPUnit\Framework\TestCase;

/** Prueft das Lesen von dBASE-Dateien (Felder, Umlaute, geloeschte Saetze, Feldauswahl). */
final class DbfReaderTest extends TestCase
{
    /** Liest Felder und Saetze; Umlaute (cp1252) kommen als UTF-8, geloeschte Saetze fehlen. */
    public function testReadsRowsAndSkipsDeleted(): void
    {
        $path = sys_get_temp_dir() . '/dbfreader_' . uniqid() . '.DBF';
        DbfWriter::write($path, ['CODE', 'NAME', 'PREIS'], [
            ['CODE' => 'A', 'NAME' => 'Ölfilter', 'PREIS' => '19.33'],
            ['CODE' => 'B', 'NAME' => 'weg', 'PREIS' => '1', '_deleted' => '1'],
            ['CODE' => 'C', 'NAME' => 'Kühlwasser', 'PREIS' => ''],
        ]);
        try {
            $r = new DbfReader($path);
            self::assertSame(['CODE', 'NAME', 'PREIS'], array_column($r->fields(), 'name'));
            self::assertSame(3, $r->count());
            $rows = iterator_to_array($r->rows(), false);
            self::assertCount(2, $rows);
            self::assertSame(['CODE' => 'A', 'NAME' => 'Ölfilter', 'PREIS' => '19.33'], $rows[0]);
            self::assertSame('Kühlwasser', $rows[1]['NAME']);
            self::assertSame([['PREIS' => '19.33'], ['PREIS' => '']], iterator_to_array($r->rows(['preis']), false));
        } finally {
            @unlink($path);
        }
    }

    /** Eine fehlende Datei fuehrt zu einer verstaendlichen Fehlermeldung. */
    public function testMissingFile(): void
    {
        $this->expectExceptionMessage('Altsystem-Datei nicht lesbar');
        new DbfReader('/nicht/da.DBF');
    }
}
