<?php

namespace App\Tests\Unit\Legacy;

use App\Legacy\CustomerProposal;
use App\Tests\Support\DbfWriter;
use PHPUnit\Framework\TestCase;

/** Prueft die Zuordnung von Altsystem-Kunden zu FlyRes-Konten an einem kuenstlichen Mini-Altsystem. */
final class CustomerProposalTest extends TestCase
{
    private string $dir;

    /** Konten: 1 Anna Alt (aktiv), 2 Bernd Berg (aktiv), 3 Carla Chor (geloescht), 4/5 teilen sich eine Mail. */
    private const ACCOUNTS = [
        ['id' => 1, 'firstname' => 'Anna', 'lastname' => 'Alt', 'email' => 'anna@example.org', 'deleted' => false],
        ['id' => 2, 'firstname' => 'Bernd', 'lastname' => 'Berg', 'email' => 'bernd@example.org', 'deleted' => false],
        ['id' => 3, 'firstname' => 'Carla', 'lastname' => 'Chor', 'email' => 'carla@example.org', 'deleted' => true],
        ['id' => 4, 'firstname' => 'Dora', 'lastname' => 'Dach', 'email' => 'familie@example.org', 'deleted' => false],
        ['id' => 5, 'firstname' => 'Emil', 'lastname' => 'Dach', 'email' => 'familie@example.org', 'deleted' => false],
        ['id' => 6, 'firstname' => 'Ohne', 'lastname' => 'Kunde', 'email' => null, 'deleted' => false],
    ];

    /** Legt piloten, flugbuch und rechkopf an. */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/altsystemkunden_' . uniqid();
        $p = static fn (string $knr, string $vor, string $name, string $mail = '', array $x = []) => ['KUNDENNR' => $knr, 'VORNAME' => $vor, 'NAME' => $name, 'EADRESSE' => $mail] + $x;
        DbfWriter::write($this->dir . '/daten/piloten.DBF',
            ['KUNDENNR', 'ANREDE', 'TITEL', 'NAME', 'VORNAME', 'BEZ2', 'STRASSE', 'PLZ', 'ORT', 'LAND', 'EADRESSE', 'EADRESSE2', 'GEBUTAG', 'GEBUORT',
             'USTID', 'RABATT', 'RNGMAIL', 'SAMMEL', 'BEMERKUNG', 'HINWEIS', 'RECHNAME', 'RECHNAME2', 'RECHSTR', 'RECHPLZ', 'RECHORT', 'RECHLAND'], [
                $p('100', 'Anna', 'Alt', 'ANNA@example.org ', ['ANREDE' => 'Frau', 'STRASSE' => 'Weg 1', 'PLZ' => '60000', 'ORT' => 'Ort', 'LAND' => 'D', 'RNGMAIL' => 'T', 'SAMMEL' => 'T', 'RABATT' => '5.00', 'GEBUTAG' => '19800102']),
                $p('101', 'Bernd', 'Berg', 'alt@example.org', ['ANREDE' => 'Herrn', 'LAND' => 'CH', 'RECHNAME' => 'Berg GmbH', 'RECHSTR' => 'Str. 2']),
                $p('102', 'Carla', 'Chor', 'carla@example.org'),
                $p('103', 'Dora', 'Dach', 'familie@example.org'),
                $p('104', 'Fritz', 'Fremd', 'familie@example.org'),
                $p('105', '', 'Werft GmbH', 'bernd@example.org', ['ANREDE' => 'Firma']),
                $p('106', 'Gustav', 'Gestern'),
                $p('107', 'Anna', 'Alt', 'anna@example.org'),
                $p('108', 'Bernd', 'Berg'),
                $p('109', 'Carla', 'Chor'),
            ]);
        DbfWriter::write($this->dir . '/daten/flugbuch.DBF', ['KUNDENNR', 'DATUM'], [
            ['KUNDENNR' => '100', 'DATUM' => '20260301'], ['KUNDENNR' => '102', 'DATUM' => '20250501'],
            ['KUNDENNR' => '104', 'DATUM' => '20250601'], ['KUNDENNR' => '106', 'DATUM' => '20190101'],
            ['KUNDENNR' => '107', 'DATUM' => '20180101'], ['KUNDENNR' => '108', 'DATUM' => '20260701'],
            ['KUNDENNR' => '109', 'DATUM' => '20170101'],
        ]);
        DbfWriter::write($this->dir . '/daten/rechkopf.DBF', ['KUNDE', 'DATUM'], [
            ['KUNDE' => '105', 'DATUM' => '20250801'], ['KUNDE' => '101', 'DATUM' => '20250101'],
        ]);
    }

    /** Raeumt die Testdateien weg. */
    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/daten/*.DBF'));
        @rmdir($this->dir . '/daten');
        @rmdir($this->dir);
    }

    /** Liefert den Vorschlag als [KNR => Kunde]. */
    private function build(array $decisions = [], bool $archive = false): array
    {
        $p = (new CustomerProposal($this->dir, self::ACCOUNTS, '2024-01-01', $decisions, $archive))->build();

        return array_column($p['customers'], null, 'knr') + ['_ohne' => $p['kontenOhneKunde']];
    }

    /** Alle Faelle der automatischen Zuordnung. */
    public function testAutomaticMatching(): void
    {
        $c = $this->build();
        self::assertSame(['mail', 1], [$c['100']['status'], $c['100']['accountId']], 'Mail, Gross-/Kleinschreibung egal');
        self::assertSame('alt', $c['107']['status'], 'zweite Kundennr. derselben Person, vor dem Stichtag aktiv');
        self::assertSame(['name', 2], [$c['108']['status'], $c['108']['accountId']], 'Name, zuletzt aktiv');
        self::assertSame(['konflikt', [2]], [$c['101']['status'], $c['101']['kandidaten']], 'zweite Kundennr., seit Stichtag aktiv');
        self::assertSame(['neu', [3]], [$c['102']['status'], $c['102']['geloeschteKonten']], 'nur geloeschtes Konto: neues Konto');
        self::assertSame(['mail', 4], [$c['103']['status'], $c['103']['accountId']], 'geteilte Mail, Name entscheidet');
        self::assertSame(['mehrdeutig', [4, 5]], [$c['104']['status'], $c['104']['kandidaten']]);
        self::assertSame('neu', $c['105']['status'], 'Firma nicht ueber die Mail an Person haengen');
        self::assertSame('alt', $c['106']['status']);
        self::assertSame([['id' => 5, 'name' => 'Emil Dach'], ['id' => 6, 'name' => 'Ohne Kunde']], $c['_ohne']);
    }

    /** Archiv (Historie): Altkunden mit Flügen an ihr gelöschtes Konto bzw. neues Konto; zweite Kundennummern bleiben alt. */
    public function testArchive(): void
    {
        $c = $this->build([], true);
        self::assertSame(['archiv', null], [$c['106']['status'], $c['106']['accountId']], 'kein Konto: neues gelöschtes Konto');
        self::assertSame(['archiv', 3], [$c['109']['status'], $c['109']['accountId']], 'gelöschtes Konto derselben Person');
        self::assertSame('alt', $c['107']['status'], 'zweite Kundennummer einer Person mit Konto');
        self::assertSame('alt', $this->build()['109']['status'], 'ohne --archiv unverändert');
    }

    /** Kundendaten werden fuer fres_account_billing aufbereitet. */
    public function testBillingData(): void
    {
        $c = $this->build();
        $d = $c['100']['data'];
        self::assertSame(['Frau', 'Weg 1', '60000', 'DE', '1980-01-02', '5.00', true, true],
            [$d['salutation'], $d['street'], $d['zip'], $d['country'], $d['birthDate'], $d['discountPct'], $d['invoiceByMail'], $d['collectiveInvoice']]);
        self::assertSame(['Herr', 'CH', false], [$c['101']['data']['salutation'], $c['101']['data']['country'], $c['101']['data']['invoiceByMail']]);
        self::assertStringContainsString('Rechnungsanschrift laut Altsystem: Berg GmbH, Str. 2', $c['101']['data']['remark']);
        self::assertSame([null, 'Werft GmbH', 'Werft GmbH'], [$c['105']['data']['firstname'], $c['105']['data']['lastname'], $c['105']['data']['company']]);
    }

    /** Entscheidungen gehen vor: zuordnen, neu, auslassen; unbekanntes Konto bleibt offen. */
    public function testDecisions(): void
    {
        $c = $this->build(['zuordnen' => ['104' => 5, '101' => 99], 'neu' => ['106'], 'auslassen' => ['100']]);
        self::assertSame(['entschieden', 5], [$c['104']['status'], $c['104']['accountId']]);
        self::assertSame('mehrdeutig', $c['101']['status']);
        self::assertSame('neu', $c['106']['status']);
        self::assertSame('ausgelassen', $c['100']['status']);
        self::assertSame(['mail', 1], [$c['107']['status'], $c['107']['accountId']], 'Konto 1 ist wieder frei');
    }
}
