<?php

namespace App\Tests\Integration\Billing;

use App\Billing\MonthActions;
use App\Billing\MonthOverview;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Tests\DatabaseTestCase;

/**
 * Monatsabrechnung mit mehreren Flugzeugen, Plätzen und Kunden: Stand je Flugzeug und Shop (Schritt 1), Abgleich der
 * Landegebühren je Platz Zeile für Zeile (Schritt 2), Rechnungen mit markierten Problemen und „alle bereiten
 * abschließen" (Schritt 3). Bordbuch → „Monat prüfen" führt zurück zur Monatsübersicht. Dazu der Medical-Hinweis im Bordbuch.
 */
final class MonthOverviewTest extends DatabaseTestCase
{
    private int $cid;
    private int $planeA;
    private int $planeB;
    private int $pilotA;
    private int $pilotB;
    private int $charter;

    /** Der ganze Monat: zwei Flugzeuge, Heimatplatz + Platz mit Regel + Platz ohne Regel, Shop, zwei Kunden. */
    public function testWholeMonth(): void
    {
        $this->seed();
        $nov = new \DateTimeImmutable('2026-11-01');

        // Bordbuch: Flüge beider Flugzeuge erfassen
        $this->flights($this->planeA, [['2026-11-03', '0900', '0940', 'EDFV', 'EDRY', $this->pilotA], ['2026-11-03', '1030', '1110', 'EDRY', 'EDFV', $this->pilotA]]);
        $this->flights($this->planeB, [['2026-11-08', '1000', '1045', 'EDFV', 'EDFE', $this->pilotB], ['2026-11-08', '1200', '1240', 'EDFE', 'EDFV', $this->pilotB]]);
        $ac = $this->overview()->aircraft($this->cid, $nov);
        self::assertSame(['in Arbeit', 'in Arbeit'], array_column($ac, 'state'));
        self::assertSame(1, MonthOverview::steps($ac, $this->overview()->shop($this->cid, $nov), [], [])['current']);

        // „Monat prüfen" führt zurück zur Monatsübersicht
        foreach ([$this->planeA, $this->planeB] as $p) {
            $this->client->request('POST', '/web/abrechnung/flugbuch/pruefen', ['flugzeug' => $p, 'monat' => '2026-11', 'aktion' => 'pruefen']);
            self::assertResponseRedirects('/web/abrechnung/monat?monat=2026-11');
        }
        $this->clearEm();
        $ac = $this->overview()->aircraft($this->cid, $nov);
        self::assertSame(['geprüft', 'geprüft'], array_column($ac, 'state'), 'Flug ohne Landegebühr hält das Flugzeug nicht auf');
        self::assertSame(1, $ac[1]['pendingFee']);

        // Shop: Verkauf im Monat, erst nach Bestätigung ist Schritt 1 fertig
        $this->shopItem($this->pilotA, '2026-11-15', '20.00');
        $shop = $this->overview()->shop($this->cid, $nov);
        self::assertSame(['offen', 1], [$shop['state'], $shop['count']]);
        $this->client->request('POST', '/web/abrechnung/monat/shop', ['monat' => '2026-11', 'aktion' => 'bestaetigen']);
        $this->clearEm();
        self::assertSame('geprüft', $this->overview()->shop($this->cid, $nov)['state']);

        // Übersicht der Plätze: Heimatplatz nach Gebührenordnung, EDRY offen, EDFE ohne Betrag
        $af = array_column($this->overview()->airfields($this->cid, $nov), null, 'icao');
        self::assertSame(['EDFV', 'EDFE', 'EDRY'], array_keys($af));
        self::assertTrue($af['EDFV']['home']);
        self::assertSame('geprüft', $af['EDFV']['state']);
        self::assertSame(['offen', 11.90], [$af['EDRY']['state'], $af['EDRY']['gross']]);
        self::assertSame(1, $af['EDFE']['pending']);

        $this->client->request('GET', '/web/abrechnung/monat?monat=2026-11');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.fr-tabrow .fr-tab.on', '2 Flugplätze', 'ohne ?schritt= öffnet der Schritt, der dran ist');
        self::assertCount(1, $this->client->getCrawler()->filter('.fr-tabrow .fr-tab .fr-ic'), 'Schritt 1 erledigt: Haken am Reiter');

        // EDRY: Platz hat 14,00 statt 11,90 berechnet → landet beim Piloten, Platz geprüft ohne Unterschied
        $this->client->request('GET', '/web/abrechnung/monat/platz/EDRY?monat=2026-11');
        self::assertResponseIsSuccessful();
        $fEdry = $this->flightAt('EDRY');
        $this->client->request('POST', '/web/abrechnung/monat/platz/EDRY', ['monat' => '2026-11', 'aktion' => 'pruefen',
            'doc_number' => 'LG-1', 'doc_amount' => '14,00', 'betrag' => [$fEdry->getId() => '14,00']]);
        self::assertResponseRedirects('/web/abrechnung/monat?monat=2026-11');
        $this->clearEm();
        $fEdry = $this->flightAt('EDRY');
        self::assertSame([Flight::FEE_MANUAL, '11.76471'], [$fEdry->getLandingFeeState(), $fEdry->getLandingFee()]);
        $af = array_column($this->overview()->airfields($this->cid, $nov), null, 'icao');
        // netto auf Cent gerechnet: 14,00 brutto wird 11,76 + 19 % = 13,99 – 1 Cent Rundung gilt nicht als Unterschied
        self::assertSame(['geprüft', 13.99, null], [$af['EDRY']['state'], $af['EDRY']['gross'], $af['EDRY']['diff']]);

        // EDFE: ohne Betrag geht „Platz geprüft" nicht; mit Betrag wird der wartende Flug geprüft
        $fEdfe = $this->flightAt('EDFE');
        $this->client->request('POST', '/web/abrechnung/monat/platz/EDFE', ['monat' => '2026-11', 'aktion' => 'pruefen', 'betrag' => [$fEdfe->getId() => '']]);
        $this->clearEm();
        self::assertNotSame('geprüft', array_column($this->overview()->airfields($this->cid, $nov), null, 'icao')['EDFE']['state']);
        $this->client->request('POST', '/web/abrechnung/monat/platz/EDFE', ['monat' => '2026-11', 'aktion' => 'pruefen', 'betrag' => [$fEdfe->getId() => 'zwölf']]);
        self::assertSelectorTextContains('.fr-msg.err', 'kein Betrag');
        $this->client->request('POST', '/web/abrechnung/monat/platz/EDFE', ['monat' => '2026-11', 'aktion' => 'pruefen', 'betrag' => [$fEdfe->getId() => '8,50']]);
        $this->clearEm();
        $fEdfe = $this->flightAt('EDFE');
        self::assertSame([Flight::STATUS_CHECKED, Flight::FEE_MANUAL], [$fEdfe->getStatus(), $fEdfe->getLandingFeeState()]);
        $steps = $this->steps($nov);
        self::assertSame([[1, 2], 3], [$steps['done'], $steps['current']]);

        // Rechnungen: je Kunde eine über beide Flugzeuge und den Shop; Kunde ohne Anschrift ist markiert
        $this->client->request('POST', '/web/abrechnung/monat/rechnungen', ['monat' => '2026-11']);
        $this->clearEm();
        $inv = array_column($this->overview()->invoices($this->cid, $nov), null, 'account_id');
        self::assertCount(2, $inv);
        self::assertSame([], $inv[$this->pilotA]['problems']);
        self::assertSame(['Anschrift fehlt'], $inv[$this->pilotB]['problems']);
        self::assertSame(['2', '1'], [(string) $inv[$this->pilotA]['flights'], (string) $inv[$this->pilotA]['items']]);

        // Rechnung aus der Monatsabrechnung geöffnet: Menü bleibt bei Monatsabrechnung, Reiter neben den Schritten;
        // aus der Rechnungsliste geöffnet: Menü Rechnungen
        $invId = (int) $inv[$this->pilotA]['id'];
        $this->client->request('GET', '/web/abrechnung/rechnungen/' . $invId . '?von=monat');
        self::assertSelectorTextContains('.fr-tabrow', '1 Flugzeuge & Shop');
        self::assertSelectorTextContains('.fr-tabrow .fr-tab.on', 'Entwurf');
        self::assertSelectorTextContains('a.fr-nav.on', 'Monatsabrechnung');
        $this->client->request('GET', '/web/abrechnung/rechnungen/' . $invId);
        self::assertSelectorTextContains('.fr-tabrow', '1 Flugzeuge & Shop', 'ohne von= bleibt der zuletzt gewählte Zusammenhang');
        $this->client->request('GET', '/web/abrechnung/rechnungen/' . $invId . '?von=liste');
        self::assertSelectorTextNotContains('.fr-tabrow', '1 Flugzeuge & Shop');

        $this->client->request('GET', '/web/abrechnung/monat/platz/EDFE?monat=2026-11');
        $this->client->request('GET', '/web/abrechnung/monat?jahr=2026&mon=11');
        self::assertSelectorTextContains('.fr-pactions', 'Alle bereiten abschließen (1)');
        // geöffnete Plätze bleiben als Reiter stehen (mehrere gleichzeitig) und lassen sich mit × schließen
        $tabs = $this->client->getCrawler()->filter('.fr-tabrow .fr-tab')->each(static fn ($n) => trim(str_replace('×', '', $n->text())));
        self::assertContains('EDRY · November 2026', $tabs);
        self::assertContains('EDFE · November 2026', $tabs);
        $this->client->request('POST', '/web/reiter/schliessen', ['bereich' => 'monat', 'key' => 'PEDFE-2026-11', 'zurueck' => '/web/abrechnung/monat?monat=2026-11', 'aktiv' => '0']);
        $this->client->followRedirect();
        $tabs = $this->client->getCrawler()->filter('.fr-tabrow .fr-tab')->each(static fn ($n) => trim(str_replace('×', '', $n->text())));
        self::assertNotContains('EDFE · November 2026', $tabs);
        self::assertContains('EDRY · November 2026', $tabs);
        self::assertStringContainsString('Kunde ergänzen', $this->client->getResponse()->getContent());
        $this->snap('monat');
        $this->client->request('GET', '/web/abrechnung/monat/platz/EDRY?monat=2026-11');
        $this->snap('platz');

        $this->client->request('POST', '/web/abrechnung/monat/abschliessen', ['monat' => '2026-11']);
        $this->clearEm();
        $inv = array_column($this->overview()->invoices($this->cid, $nov), null, 'account_id');
        self::assertSame(['abgeschlossen', 'entwurf'], [$inv[$this->pilotA]['status'], $inv[$this->pilotB]['status']]);

        // nachträglich ein Shop-Verkauf im Monat: die Bestätigung gilt nicht mehr
        $this->shopItem($this->pilotA, '2026-11-20', '5.00');
        self::assertSame('geändert', $this->overview()->shop($this->cid, $nov)['state']);
    }

    /** Legt die Seite für die Sichtprüfung ab (nur mit UI_SNAP=1, var/reports/ui-snap/<name>.html). */
    private function snap(string $name): void
    {
        if (getenv('UI_SNAP')) {
            $dir = static::getContainer()->getParameter('kernel.project_dir') . '/var/reports/ui-snap';
            @mkdir($dir, 0775, true);
            file_put_contents($dir . '/' . $name . '.html', $this->client->getResponse()->getContent());
        }
    }

    /**
     * Plätze mit Rechnung (Abbuchungsauftrag): nur dort Landegebühr und Abgleich – auch am Heimatplatz; an anderen Plätzen
     * zahlt der Pilot vor Ort, der Flug wartet auf nichts. Merker in Stammdaten → Landegebühren.
     */
    public function testOnlyAirfieldsThatSendInvoices(): void
    {
        $this->seed();
        foreach (['EDFV', 'EDRY'] as $icao) {
            $this->client->request('POST', '/web/abrechnung/platz/rechnung', ['platz' => $icao, 'rechnung' => '1']);
            self::assertResponseRedirects();
        }
        $this->client->request('GET', '/web/abrechnung/stammdaten/landegebuehren?platz=EDRY');
        self::assertStringContainsString('EDRY schickt uns eine Rechnung', $this->client->getResponse()->getContent());

        $this->flights($this->planeB, [['2026-11-08', '1000', '1045', 'EDFV', 'EDFE', $this->pilotB], ['2026-11-08', '1200', '1240', 'EDFE', 'EDRY', $this->pilotB]]);
        $this->clearEm();
        self::assertSame(Flight::FEE_NONE, $this->flightAt('EDFE')->getLandingFeeState(), 'Egelsbach schickt keine Rechnung: Pilot zahlt vor Ort');
        self::assertSame(Flight::FEE_RULE, $this->flightAt('EDRY')->getLandingFeeState());
        $nov = new \DateTimeImmutable('2026-11-01');
        $af = array_column($this->overview()->airfields($this->cid, $nov), null, 'icao');
        self::assertSame(['EDRY'], array_keys($af), 'nur Plätze mit Rechnung (EDFV hier ohne Landung)');

        // Merker zurücknehmen: dann auch an EDRY keine Gebühr mehr (beim nächsten Speichern)
        $this->client->request('POST', '/web/abrechnung/platz/rechnung', ['platz' => 'EDRY', 'rechnung' => '0']);
        $this->clearEm();
        self::assertSame([], $this->overview()->airfields($this->cid, $nov));
    }

    /**
     * Platz mit eingekaufter Landepauschale (z. B. Walldürn): Gebühr geht an die Kunden, aber der Platz schickt keine
     * Rechnung – kein Abgleich, kein „Platz geprüft“; erledigt, sobald jede Landung eine Gebühr hat.
     */
    public function testFlatRateAirfieldNeedsNoInvoice(): void
    {
        $this->seed();
        $this->em->persist((new LandingFeeRule($this->cid, 'EDFE', new \DateTimeImmutable('2026-04-01'), '4.58333'))->setPriceBasis('netto')->setFlat(true)->touchBy('test'));
        $this->em->flush();
        $this->flights($this->planeB, [['2026-11-09', '1000', '1045', 'EDFV', 'EDFE', $this->pilotB]]);
        $this->clearEm();
        $nov = new \DateTimeImmutable('2026-11-01');
        $edfe = array_column($this->overview()->airfields($this->cid, $nov), null, 'icao')['EDFE'];
        self::assertTrue($edfe['flat']);
        self::assertSame(MonthOverview::STATE_DONE, $edfe['state'], 'Pauschale: ohne Rechnung erledigt');
        self::assertSame(5.45, $edfe['gross'], '4,58333 netto + 19 %');

        $this->client->request('GET', '/web/abrechnung/monat/platz/EDFE?monat=2026-11');
        $html = $this->client->getResponse()->getContent();
        self::assertStringContainsString('Pauschale – der Platz schickt keine Rechnung', $html);
        self::assertStringNotContainsString('Rechnungsnummer des Platzes', $html);
        self::assertStringNotContainsString('Platz geprüft', $html);
    }

    /**
     * Monat aus dem Altsystem: Schritt 3 zeigt dessen Rechnungen (über das Leistungsdatum der Zeilen) nur zum Ansehen,
     * alle Schritte gelten als erledigt; Rechnungen anderer Monate erscheinen nicht.
     */
    public function testLegacyMonthShowsAltsystemInvoices(): void
    {
        $this->seed();
        $conn = $this->em->getConnection();
        foreach ([['A-100', '2026-11-06', '2026-10-05', '57.00'], ['A-200', '2026-12-10', '2026-11-03', '99.00']] as [$no, $date, $service, $gross]) {
            $conn->insert('fres_invoice', ['clientid' => $this->cid, 'number' => $no, 'doc_type' => 'R', 'status' => 'abgeschlossen', 'source' => 'altsystem',
                'invoice_date' => $date, 'name1' => 'Kunde ' . $no, 'net_total' => $gross, 'gross_total' => $gross, 'created_at' => '2026-12-01 00:00:00']);
            $conn->insert('fres_invoice_line', ['invoice_id' => $conn->lastInsertId(), 'position' => 1, 'kind' => 'F1', 'text1' => 'Flug', 'net' => $gross,
                'gross' => $gross, 'service_date' => $service, 'legacy_flight_no' => 1]);
        }
        $this->client->request('GET', '/web/abrechnung/monat?monat=2026-10');
        $html = $this->client->getResponse()->getContent();
        self::assertStringContainsString('Im Altsystem abgerechnet – 1 Rechnung', $html);
        self::assertStringContainsString('Kunde A-100', $html);
        self::assertStringNotContainsString('Kunde A-200', $html, 'Novemberleistung gehört nicht in den Oktober');
        self::assertStringContainsString('im Altsystem abgerechnet und versendet', $html);
        self::assertCount(4, $this->client->getCrawler()->filter('.fr-tabrow .fr-tab .fr-ic')->reduce(fn ($n) => !str_contains($n->closest('.fr-tab')->text(), '·')), 'alle vier Schritte mit Haken');
    }

    /**
     * Geschäftszahlen auf der Startseite (System-Admin, Abrechnung an): letzter abgeschlossener Monat aus dem Altsystem,
     * Umsatz minus Storno gegen das Vorjahr; ein Admin ohne System-Admin-Recht sieht sie nicht.
     */
    public function testBusinessStatsOnDashboard(): void
    {
        $this->seed();
        $conn = $this->em->getConnection();
        $last = (new \DateTimeImmutable('first day of last month'))->setTime(0, 0);
        foreach ([['A-1', 'R', $last, '100.00', 60], ['A-2', 'T', $last, '10.00', 0], ['A-3', 'R', $last->modify('-12 months'), '80.00', 60]] as [$no, $type, $day, $net, $min]) {
            $conn->insert('fres_invoice', ['clientid' => $this->cid, 'number' => $no, 'doc_type' => $type, 'status' => 'abgeschlossen', 'source' => 'altsystem',
                'invoice_date' => $day->modify('+5 days')->format('Y-m-d'), 'name1' => 'Kunde', 'account_id' => $this->pilotA, 'net_total' => $type === 'T' ? '-' . $net : $net,
                'gross_total' => $net, 'created_at' => '2026-12-01 00:00:00']);
            $conn->insert('fres_invoice_line', ['invoice_id' => $conn->lastInsertId(), 'position' => 1, 'kind' => 'F1', 'text1' => 'Flug', 'net' => $net, 'gross' => $net,
                'quantity' => $min, 'aircraft' => 'EAAA', 'service_date' => $day->modify('+3 days')->format('Y-m-d'), 'legacy_flight_no' => 1]);
        }
        $this->client->request('GET', '/web');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Geschäftszahlen', $html);
        self::assertStringContainsString('90 €', $html, '100 € Rechnung minus 10 € Storno');
        self::assertStringContainsString('+12,5 %', $html, 'gegen 80 € ein Jahr früher');
        self::assertStringContainsString('EAAA', $html);
        self::assertStringContainsString('Schulung und Charter', $html);
        // Jahrestabellen auch als je 12 Monate bis zum letzten abgeschlossenen Monat
        $m = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
        self::assertStringContainsString('Je 12 Monate bis ' . $m[(int) $last->format('n') - 1], $html);
        $start = $last->modify('-11 months');
        self::assertStringContainsString($m[(int) $start->format('n') - 1] . ' ' . $start->format('Y') . ' – ' . $m[(int) $last->format('n') - 1] . ' ' . $last->format('Y'), $html);

        $plain = $this->createUser($this->em->find(\App\Entity\FresClient::class, $this->cid), 'chef', ['ROLE_PILOT', 'ROLE_ADMIN']);
        $this->loginAs($plain);
        $this->client->request('GET', '/web');
        self::assertStringNotContainsString('Geschäftszahlen', (string) $this->client->getResponse()->getContent());
    }

    /** Hinweis im Bordbuch: Medical am Flugtag abgelaufen (Flug ohne Lehrer), gültiges Medical ohne Hinweis. */
    public function testMedicalWarning(): void
    {
        $this->seed();
        $conn = $this->em->getConnection();
        $conn->insert('fres_licencetype', ['longname' => 'Medical Klasse 2', 'description' => '', 'categoryname' => 'Medical']);
        $type = (int) $conn->lastInsertId();
        $conn->insert('fres_userlicences', ['clientid' => $this->cid, 'accountid' => $this->pilotA, 'licenceid' => $type, 'validuntil' => '2026-11-05']);
        $this->flights($this->planeA, [['2026-11-03', '0900', '0940', 'EDFV', 'EDFV', $this->pilotA], ['2026-11-10', '0900', '0940', 'EDFV', 'EDFV', $this->pilotA]]);
        $this->clearEm();
        $flights = $this->em->getRepository(Flight::class)->findBy(['clientid' => $this->cid], ['takeoffUtc' => 'ASC']);
        $warn = static::getContainer()->get(\App\Billing\FlightChecks::class)->warnings($this->cid, $flights, [$this->charter => 'charter']);
        self::assertArrayNotHasKey($flights[0]->getId(), $warn, 'am 03.11. noch gültig');
        self::assertContains('Medical am Flugtag nicht gültig (lief bis 05.11.2026).', $warn[$flights[1]->getId()] ?? []);
    }

    /** Beträge wie Menschen sie tippen. */
    public function testMoney(): void
    {
        self::assertSame(1234.5, MonthActions::money('1.234,50'));
        self::assertSame(12.5, MonthActions::money('12,5 €'));
        self::assertSame(12.5, MonthActions::money('12.50'));
        self::assertNull(MonthActions::money('zwölf'));
    }

    /** Flüge eines Flugzeugs ohne Reservierung über das Bordbuch speichern ([Tag, Start, Landung, von, nach, Pilot]). */
    private function flights(int $plane, array $rows): void
    {
        $out = [];
        foreach ($rows as [$day, $t, $l, $dep, $arr, $pilot]) {
            $out[] = ['id' => '', 'booking' => '', 'date' => $day, 'takeoff' => $t, 'landing' => $l, 'dep' => $dep, 'arr' => $arr, 'landings' => '1',
                'type' => (string) $this->charter, 'pilot' => (string) $pilot, 'instructor' => '', 'invoice' => '', 'remark' => ''];
        }
        $this->client->request('POST', '/web/abrechnung/flugbuch/speichern', ['flugzeug' => $plane, 'monat' => '2026-11', 'rows' => $out]);
        self::assertResponseRedirects();
    }

    /** Der Flug mit Landung an einem Platz. */
    private function flightAt(string $icao): Flight
    {
        return $this->em->getRepository(Flight::class)->findOneBy(['clientid' => $this->cid, 'arrIcao' => $icao]);
    }

    /** Schritte des Monats nach aktuellem Stand. */
    private function steps(\DateTimeImmutable $m): array
    {
        $o = $this->overview();

        return MonthOverview::steps($o->aircraft($this->cid, $m), $o->shop($this->cid, $m), $o->airfields($this->cid, $m), $o->invoices($this->cid, $m));
    }

    /** Liefert den Monatsstand-Dienst. */
    private function overview(): MonthOverview
    {
        return static::getContainer()->get(MonthOverview::class);
    }

    /** Leert beide EntityManager (Test und Anfrage), damit frisch gelesen wird. */
    private function clearEm(): void
    {
        $this->em->clear();
        static::getContainer()->get('doctrine')->getManager()->clear();
    }

    /** Legt einen Shop-Verkauf (netto, 19 %) an. */
    private function shopItem(int $acc, string $day, string $net): void
    {
        $this->em->getConnection()->insert('fres_account_item', ['clientid' => $this->cid, 'account_id' => $acc, 'item_date' => $day, 'text1' => 'Karte',
            'quantity' => '1.000', 'unit_price' => $net, 'vat_rate' => '19.00', 'net' => $net, 'created_at' => '2026-11-30 10:00:00']);
    }

    /** Mandant mit Abrechnung (Probebetrieb), Regeln für EDFV und EDRY (nicht EDFE), zwei Flugzeuge, zwei Kunden. */
    private function seed(): void
    {
        $t = $this->createTenant();
        $this->cid = $cid = $t->getId();
        $admin = $this->createUser($t, 'petra', ['ROLE_PILOT', 'ROLE_ADMIN', 'ROLE_SYSTEM_ADMIN']);
        $a = $this->createUser($t, 'anna');
        $b = $this->createUser($t, 'bernd');
        [$this->pilotA, $this->pilotB] = [$a->getId(), $b->getId()];
        $pa = $this->createAircraft($t, 'D-EAAA');
        $pb = $this->createAircraft($t, 'D-EBBB');
        [$this->planeA, $this->planeB] = [$pa->getId(), $pb->getId()];
        $charter = (new FlightType($cid, 'C', 'Charter'))->setRateKind('charter')->touchBy('test');
        foreach ([(new ClientBilling($cid))->setEnabled(true)->setTestMail('test@example.com')->setSenderName('Testverein e. V.')
                     ->setSenderStreet('Am Flugplatz 1')->setSenderZip('67547')->setSenderCity('Worms')->setSenderEmail('info@example.com')
                     ->setSenderPhone('06241 1234')->setContactName('Petra Test')->setIban('DE02120300000000202051')->setTaxNumber('44/123/45678')->touchBy('test'),
                  $charter,
                  (new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable('2026-01-01'), '10.00000'))->setPriceBasis('netto')->touchBy('test'),
                  (new LandingFeeRule($cid, 'EDRY', new \DateTimeImmutable('2026-01-01'), '10.00000'))->setPriceBasis('netto')->touchBy('test'),
                  new TaxiRule($cid, new \DateTimeImmutable('2021-02-01'), 3, 2),
                  (new AircraftRate($cid, $pa->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('test'),
                  (new AircraftRate($cid, $pb->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '1.50000'))->touchBy('test'),
                  (new AccountBilling($a->getId(), $cid))->setCustomerNumber('1001')->setInvoiceByMail(true)->setStreet('Hauptstr. 1')->setZip('67547')->setCity('Worms'),
                  (new AccountBilling($b->getId(), $cid))->setCustomerNumber('1002')] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
        $this->charter = $charter->getId();
        $conn = $this->em->getConnection();
        $conn->insert('FRes_airfield', ['airfield' => 'Worms', 'kennung' => 'EDFV']);
        $conn->insert('FRes_booking', ['airfieldID' => (int) $conn->lastInsertId(), 'clientid' => $cid, 'aircraftID' => $pa->getId(),
            'itemstart' => '2026-10-10 10:00:00', 'itemstop' => '2026-10-10 12:00:00', 'status' => '0', 'createdDate' => '2026-10-01 08:00:00',
            'owner_user_id' => $a->getId(), 'createdByUserID' => $a->getId()]);   // Heimatplatz-Ermittlung
        $this->loginAs($admin);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
    }
}
