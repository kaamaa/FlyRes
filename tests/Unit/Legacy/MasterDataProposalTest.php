<?php

namespace App\Tests\Unit\Legacy;

use App\Billing\LandingFeeCalculator;
use App\Entity\Billing\LandingFeeRule;
use App\Legacy\MasterDataProposal;
use App\Tests\Support\DbfWriter;
use PHPUnit\Framework\TestCase;

/** Prueft den Altsystem-Uebernahmevorschlag an kleinen, kuenstlichen Altsystem-Dateien. */
final class MasterDataProposalTest extends TestCase
{
    private string $dir;
    private array $p;

    /** Legt ein Mini-Altsystem an und baut den Vorschlag (EREC=1, EASH=2, ESGP=3; OLDX inaktiv). */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/altsystemtest_' . uniqid();
        $d = $this->dir . '/daten';
        DbfWriter::write($this->dir . '/flugart.DBF', ['FLUGART', 'FLUGNAME', 'SCHULCHART', 'SOLO', 'NOLANDEGEB'], [
            ['FLUGART' => 'A', 'FLUGNAME' => 'Ausbildung', 'SCHULCHART' => 'S', 'SOLO' => 'F'],
            ['FLUGART' => 'C', 'FLUGNAME' => 'Charterflug', 'SCHULCHART' => 'C'],
            ['FLUGART' => 'P', 'FLUGNAME' => 'Pilot für 1 Tag', 'SCHULCHART' => 'G', 'NOLANDEGEB' => 'T'],
        ]);

        // 25 Fluege im Januar (Rollzeit 3/2) und 25 im November (5/2), alle Ausbildung
        $flights = [];
        for ($i = 1; $i <= 50; $i++) {
            $nov = $i > 25;
            $flights[] = ['FLUGNR' => (string) $i, 'FLUGART' => 'A', 'DATUM' => $nov ? '20261110' : '20260115',
                'STARTZEIT' => '10:00', 'LANDEZEIT' => '11:00', 'OFFBLOCK' => $nov ? '09:55' : '09:57', 'ONBLOCK' => '11:02'];
        }
        DbfWriter::write("$d/flugbuch.DBF", ['FLUGNR', 'FLUGART', 'DATUM', 'STARTZEIT', 'LANDEZEIT', 'OFFBLOCK', 'ONBLOCK'], $flights);

        // Rechnungen: EREC Schule 2,5 im Januar, 2,9 ab April; Lehrer 3x 0 €, 1x 0,50 €; Artikel MECH 5x 45 €
        $pos = $heads = [];
        foreach ([['20260110', '2.5'], ['20260112', '2.5'], ['20260113', '2.5'], ['20260407', '2.9'], ['20260408', '2.9'], ['20260409', '2.9']] as $i => [$day, $ep]) {
            $pos[] = ['NR' => "R{$i}", 'PA' => 'F1', 'KENNUNG' => 'EREC', 'EP' => $ep, 'LEISTUNGSDATUM' => $day, 'FLUGNR' => (string) ($i + 1)];
        }
        foreach (['0', '0', '0', '0.5'] as $i => $ep) {
            $pos[] = ['NR' => 'R0', 'PA' => 'FT', 'EP' => $ep, 'LEISTUNGSDATUM' => '20260110'];
        }
        for ($i = 0; $i < 5; $i++) {
            $heads[] = ['NR' => "A{$i}", 'DATUM' => '2025060' . ($i + 1)];
            $pos[] = ['NR' => "A{$i}", 'PA' => 'AT', 'GEBKURZ' => 'MECH', 'EP' => '45', 'MWST' => '19.00'];
        }
        DbfWriter::write("$d/rechposi.DBF", ['NR', 'PA', 'KENNUNG', 'EP', 'LEISTUNGSDATUM', 'FLUGNR', 'GEBKURZ', 'MWST'], $pos);
        DbfWriter::write("$d/rechkopf.DBF", ['NR', 'DATUM'], $heads);

        DbfWriter::write("$d/lfz.DBF", ['KENNUNG', 'NAME', 'PREIS1', 'CHARTER1', 'SCHULEINH', 'CHARTEREINH', 'MTOW'], [
            ['KENNUNG' => 'EREC', 'PREIS1' => '2.9', 'CHARTER1' => '2.2', 'SCHULEINH' => 'Minute', 'CHARTEREINH' => 'Minute', 'MTOW' => '730'],
            ['KENNUNG' => 'OLDX', 'PREIS1' => '1.5'],
            ['KENNUNG' => 'GONE', 'PREIS1' => '1.5'],
        ]);
        DbfWriter::write("$d/gebuehr.DBF", ['GEBKURZ', 'GEBNAME', 'PREIS', 'MWST', 'ME', 'GRUPPE'], [
            ['GEBKURZ' => 'MECH', 'GEBNAME' => 'Mechaniker', 'PREIS' => '45', 'MWST' => '19.00', 'ME' => ''],
            ['GEBKURZ' => 'KART', 'GEBNAME' => 'Karte', 'PREIS' => '12.15', 'MWST' => '7.00', 'ME' => 'Stück', 'GRUPPE' => 'Karten'],
            ['GEBKURZ' => '', 'GEBNAME' => ''],
        ]);
        $ldg = [];
        foreach (['EREC', 'EASH', 'ESGP'] as $k) {
            $ldg[] = ['KENNUNG' => $k, 'ICAO' => 'EDFZ', 'LDGTYP' => 'ST', 'PREIS1' => '5.76', 'WTWE' => 'Wochentag'];
            $ldg[] = ['KENNUNG' => $k, 'ICAO' => 'EDFZ', 'LDGTYP' => 'CT', 'PREIS1' => '5.76', 'WTWE' => 'Wochentag'];
            $ldg[] = ['KENNUNG' => $k, 'ICAO' => 'EDFZ', 'LDGTYP' => 'ST', 'PREIS1' => $k === 'ESGP' ? '8.00' : '7.06', 'WTWE' => 'Wochenende'];
        }
        $ldg[] = ['KENNUNG' => 'GONE', 'ICAO' => 'EDFZ', 'LDGTYP' => 'ST', 'PREIS1' => '1', 'WTWE' => 'Wochentag'];
        DbfWriter::write("$d/ldgneu.DBF", ['KENNUNG', 'ICAO', 'LDGTYP', 'PREIS1', 'WTWE'], $ldg);

        $this->p = (new MasterDataProposal($this->dir, ['EREC' => 1, 'EASH' => 2, 'ESGP' => 3], ['EREC' => null, 'EASH' => 600], ['OLDX']))->build();
    }

    /** Raeumt die Testdateien weg. */
    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,daten/}*.DBF', GLOB_BRACE) as $f) {
            unlink($f);
        }
        @rmdir($this->dir . '/daten');
        @rmdir($this->dir);
    }

    /** Flugarten mit Preisart, Lehrer und Sonderart als Pauschale. */
    public function testFlightTypes(): void
    {
        $f = array_column($this->p['flightTypes'], null, 'code');
        self::assertSame(['school', true], [$f['A']['rateKind'], $f['A']['withInstructor']]);
        self::assertSame('charter', $f['C']['rateKind']);
        self::assertSame(['none', true], [$f['P']['rateKind'], $f['P']['noLandingFee']]);
    }

    /** Rollzeit-Wechsel werden je Monat erkannt. */
    public function testTaxiRules(): void
    {
        self::assertSame([['2026-01-01', 3, 2], ['2026-11-01', 5, 2]],
            array_map(static fn ($t) => [$t['validFrom'], $t['before'], $t['after']], $this->p['taxiRules']));
    }

    /** Nur Charterpreise (ohne Rechnung aus dem Altsystem-Stamm), Lehrerpreis aus der Differenz, MTOW nur wo leer. */
    public function testAircraftRatesAndMtow(): void
    {
        $r = array_map(static fn ($x) => [$x['kennung'], $x['rateKind'], $x['validFrom'], $x['pricePerMin'], $x['quelle']], $this->p['aircraftRates']);
        self::assertSame([['EREC', 'charter', '2000-01-01', '2.20000', 'Altsystem aktuell']], $r, 'nur Charter, Schule = Charter + Lehrer');
        // Lehrer = letzter Schulpreis 2,90 − Charter 2,20 = 0,70 €/Min = 49,98 → 50 € brutto/Std.
        self::assertSame([['2026-04-01', '0.70028']], array_map(static fn ($x) => [$x['validFrom'], $x['pricePerMin']], $this->p['instructorRates']));
        self::assertSame([['kennung' => 'EREC', 'aircraftId' => 1, 'mtowKg' => 730]], $this->p['aircraft']);
        $w = implode("\n", $this->p['warnings']);
        self::assertStringContainsString('inaktiv, deshalb ohne Preise übernommen: D-OLDX', $w);
        self::assertStringContainsString('nicht in FlyRes (übersprungen): GONE', $w);
        self::assertStringContainsString('Lehrerzeit: 1 von 4', $w);
        self::assertStringContainsString('50 € brutto/Std.', $this->p['instructorRates'][0]['hinweis']);
    }

    /** Artikel: Verlauf aus Rechnungen, unverkaufte mit Stammpreis und inaktiv, leere Zeilen weg. */
    public function testArticles(): void
    {
        $a = array_column($this->p['articles'], null, 'code');
        self::assertCount(2, $a);
        self::assertSame([['2025-06-01', '45.00000', '19.00', 'Rechnungen']],
            array_map(static fn ($x) => [$x['validFrom'], $x['priceNet'], $x['vat'], $x['quelle']], $a['MECH']['prices']));
        self::assertTrue($a['MECH']['active']);
        self::assertFalse($a['KART']['active']);
        self::assertSame(['Stk.', 'Karten', '2000-01-01', '7.00'], [$a['KART']['unit'], $a['KART']['group'], $a['KART']['prices'][0]['validFrom'], $a['KART']['prices'][0]['vat']]);
    }

    /** Landegebühren werden zusammengefasst und ergeben für jede Altsystem-Zeile wieder den Altsystem-Preis. */
    public function testLandingFeesAreMergedAndExact(): void
    {
        $rules = array_map(static fn ($r) => [$r['kennung'], $r['rateKind'], $r['weekdays'], $r['price']], $this->p['landingFees']);
        self::assertEqualsCanonicalizing([
            [null, null, '12345', '5.76'],
            [null, 'school', '67', '7.06'],
            ['ESGP', 'school', '67', '8.00'],
        ], $rules);

        $entities = [];
        foreach ($this->p['landingFees'] as $i => $r) {
            $e = (new LandingFeeRule(1, $r['icao'], new \DateTimeImmutable($r['validFrom']), $r['price']))
                ->setAircraftId($r['aircraftId'])->setRateKind($r['rateKind'])->setWeekdays($r['weekdays']);
            (new \ReflectionProperty($e, 'id'))->setValue($e, $i + 1);
            $entities[] = $e;
        }
        $at = static fn (string $d) => new \DateTimeImmutable("$d 12:00");
        foreach ([[1, 'school', '2026-06-17', 5.76], [3, 'charter', '2026-06-17', 5.76], [2, 'school', '2026-06-20', 7.06], [3, 'school', '2026-06-20', 8.0]] as [$id, $kind, $day, $expected]) {
            self::assertEquals($expected, LandingFeeCalculator::calculate($entities, $at($day), $kind, $id, null, null)['net'], "Flugzeug {$id} {$kind} {$day}");
        }
    }
}
