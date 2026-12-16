<?php

namespace App\Tests\Unit\Legacy;

use App\Legacy\PriceHistory;
use App\Tests\Support\DbfWriter;
use PHPUnit\Framework\TestCase;

/**
 * Preisgeschichte aus Altsystem-Rechnungen: Charterstufen je Flugzeug, Lehrerpreis als Schul- minus Charterpreis
 * (auf ganze Euro brutto/Std.), eigener Schulpreis nur für Flugzeuge mit abweichendem Aufschlag; Preis 0 und
 * Tippfehler-Daten zählen nicht.
 */
final class PriceHistoryTest extends TestCase
{
    private string $dir;

    /** Legt Flugbuch und Rechnungspositionen an: AAAA (Aufschlag 30 €/Std.) und BBBB (Aufschlag 27 €/Std.). */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preisgeschichte_' . uniqid();
        $flights = $pos = [];
        $no = 0;
        $add = static function (string $k, string $art, string $day, string $ep) use (&$flights, &$pos, &$no): void {
            $no++;
            $flights[] = ['FLUGNR' => (string) $no, 'FLUGART' => $art];
            $pos[] = ['PA' => 'F1', 'EP' => $ep, 'FLUGNR' => (string) $no, 'KENNUNG' => $k, 'LEISTUNGSDATUM' => str_replace('-', '', $day), 'DATUM' => ''];
        };
        for ($i = 1; $i <= 5; $i++) {
            $add('AAAA', 'C', "2020-01-0{$i}", '1.00000');
            $add('AAAA', 'C', "2020-06-0{$i}", '1.20000');
            $add('BBBB', 'C', "2020-01-0{$i}", '2.00000');
        }
        for ($i = 1; $i <= 25; $i++) {
            $d = str_pad((string) min($i, 28), 2, '0', STR_PAD_LEFT);
            $add('AAAA', 'A', "2020-02-{$d}", '1.42017');
            $add('AAAA', 'A', "2020-07-{$d}", '1.62017');
            $add('BBBB', 'A', "2020-03-{$d}", '2.37815');
        }
        $add('AAAA', 'C', '2020-08-01', '0.00000');   // Eignerflug: zählt nicht
        $add('AAAA', 'C', '2000-08-01', '9.99999');   // Tippfehler-Datum: zählt nicht
        DbfWriter::write($this->dir . '/daten/flugbuch.DBF', ['FLUGNR', 'FLUGART'], $flights);
        DbfWriter::write($this->dir . '/daten/rechposi.DBF', ['PA', 'EP', 'FLUGNR', 'KENNUNG', 'LEISTUNGSDATUM', 'DATUM'], $pos);
    }

    /** Räumt die Testdateien weg. */
    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/daten/*.DBF') ?: []);
        @rmdir($this->dir . '/daten');
        @rmdir($this->dir);
    }

    /** Stufen, Lehrerpreis und abweichender Schulpreis. */
    public function testBuild(): void
    {
        $p = (new PriceHistory($this->dir, ['A' => 'school', 'C' => 'charter'], ['AAAA' => 1, 'BBBB' => 2]))->build();

        $charter = array_map(static fn ($s) => [$s['kennung'], $s['validFrom'], $s['price']], $p['charter']);
        self::assertSame([['AAAA', '2020-01-01', '1.00000'], ['AAAA', '2020-06-01', '1.20000'], ['BBBB', '2020-01-01', '2.00000']], $charter);

        self::assertCount(1, $p['instructor']);
        self::assertSame(['2020-02-01', '0.42017', 30], [$p['instructor'][0]['validFrom'], $p['instructor'][0]['price'], $p['instructor'][0]['grossPerHour']]);

        // BBBB: 2,37815 − 0,42017 = 1,95798 ≠ Charter 2,00 → eigener Schulpreis; AAAA passt zum Charterpreis
        self::assertSame([['BBBB', '2020-03-01', '1.95798']], array_map(static fn ($s) => [$s['kennung'], $s['validFrom'], $s['price']], $p['school']));
        self::assertSame('BBBB', $p['info']['abweichendeSchulpreise']);
    }
}
