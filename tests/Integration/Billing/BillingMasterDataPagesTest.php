<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\BillingConst;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\PriceGroup;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAircraft;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Tests\DatabaseTestCase;

/**
 * Seite „Abrechnung → Stammdaten" (Stufe 1b): Rechte, Einschalten, Anlegen/Löschen von Preisen und
 * Regeln, Fehlermeldungen und Mandantentrennung – über echte Seitenaufrufe.
 */
final class BillingMasterDataPagesTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $sysadmin;
    private FresAircraft $plane;

    /** Legt Mandant, System-Admin und Flugzeug an und meldet den System-Admin an. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant   = $this->createTenant();
        $this->sysadmin = $this->createUser($this->tenant, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);
        $this->plane    = $this->createAircraft($this->tenant, 'D-EREC');
        $this->loginAs($this->sysadmin);
    }

    /** Ohne eingeschaltete Abrechnung: nur Einstellungen erreichbar, Menüpunkt sichtbar. */
    public function testOnlySettingsWhileDisabled(): void
    {
        self::assertSame(200, $this->get('/web/abrechnung/stammdaten'));
        self::assertStringContainsString('noch ausgeschaltet', $this->content());
        self::assertStringContainsString('href="/web/abrechnung/stammdaten"', $this->content(), 'Menüpunkt führt zu den Einstellungen');
        foreach (['preisgruppen', 'flugarten', 'flugzeuge', 'lehrer', 'rollzeit'] as $tab) {
            self::assertSame(403, $this->get('/web/abrechnung/stammdaten/' . $tab), $tab);
        }
    }

    /** Admin und Pilot kommen gar nicht hinein und sehen keinen Menüpunkt. */
    public function testLowerRolesAreDenied(): void
    {
        $this->enable();
        foreach (['ROLE_ADMIN', 'ROLE_PILOT'] as $role) {
            $this->loginAs($this->createUser($this->tenant, strtolower(substr($role, 5)), [$role]));
            self::assertSame(403, $this->get('/web/abrechnung/stammdaten'), $role);
            self::assertSame(403, $this->get('/web/abrechnung/stammdaten/flugzeuge'), $role);
            self::assertSame(403, $this->post('/web/abrechnung/flugzeugpreis/speichern', ['aircraft_id' => $this->plane->getId()]), $role);
            $this->get('/web');
            self::assertStringNotContainsString('/web/abrechnung/', $this->content(), $role);
        }
    }

    /** Einschalten über die Einstellungen gibt alle Reiter frei; alle laden fehlerfrei. */
    public function testEnableAndAllTabsLoad(): void
    {
        self::assertSame(302, $this->post('/web/abrechnung/einstellungen/speichern', [
            'enabled' => '1', 'sender_name' => 'Testverein e. V.', 'iban' => 'DE12 3456 7890 1234 5678 90',
            'payment_terms_days' => '14', 'number_format' => '{yy}{nnnn}', 'default_vat_rate' => '19,00',
        ]));
        $s = $this->em->find(ClientBilling::class, $this->tenant->getId());
        self::assertTrue($s->isEnabled());
        self::assertSame('DE12345678901234567890', $s->getIban());

        foreach (['einstellungen', 'preisgruppen', 'flugarten', 'flugzeuge', 'lehrer', 'rollzeit'] as $tab) {
            self::assertSame(200, $this->get('/web/abrechnung/stammdaten/' . $tab), $tab);
            self::assertSame(200, $this->get('/web/abrechnung/stammdaten/' . $tab . '?neu=1'), $tab . ' neu');
        }
    }

    /** Ungültige Einstellungen werden mit Meldung abgelehnt, Eingaben bleiben stehen. */
    public function testSettingsValidation(): void
    {
        self::assertSame(200, $this->post('/web/abrechnung/einstellungen/speichern', [
            'enabled' => '1', 'iban' => 'kaputt', 'payment_terms_days' => '14', 'number_format' => '{yy}', 'default_vat_rate' => '19',
        ]));
        self::assertStringContainsString('IBAN sieht nicht gültig aus', $this->content());
        self::assertStringContainsString('braucht einen Zähler', $this->content());
        self::assertStringContainsString('value="kaputt"', $this->content());
        self::assertNull($this->em->find(ClientBilling::class, $this->tenant->getId()));
    }

    /** Flugzeugpreis in deutscher Schreibweise anlegen, doppelt ablehnen, anzeigen und löschen. */
    public function testAircraftRateLifecycle(): void
    {
        $this->enable();
        $fields = ['aircraft_id' => $this->plane->getId(), 'rate_kind' => 'school', 'price_group_id' => 0,
                   'valid_from' => '2026-03-01', 'price_per_min' => '2,913', 'vat_rate' => '19', 'billing_basis' => 'block'];
        self::assertSame(302, $this->post('/web/abrechnung/flugzeugpreis/speichern', $fields));

        $r = $this->em->getRepository(AircraftRate::class)->findOneBy(['aircraftId' => $this->plane->getId()]);
        self::assertSame('2.91300', $r->getPricePerMin());
        self::assertSame('sysadmin', $r->getCreatedBy());

        self::assertSame(200, $this->post('/web/abrechnung/flugzeugpreis/speichern', $fields));
        self::assertStringContainsString('schon einen Preis', $this->content());

        $this->get('/web/abrechnung/stammdaten/flugzeuge');
        self::assertStringContainsString('2,91300', $this->content());
        self::assertStringContainsString('174,78', $this->content());

        self::assertSame(302, $this->post('/web/abrechnung/loeschen/flugzeugpreis/' . $r->getId()));
        $this->em->clear();
        self::assertNull($this->em->find(AircraftRate::class, $r->getId()));
    }

    /** Preis für eine Preisgruppe neben dem Standardpreis am selben Tag ist erlaubt. */
    public function testGroupPriceBesideStandard(): void
    {
        $this->enable();
        self::assertSame(302, $this->post('/web/abrechnung/preisgruppe/speichern', ['id' => 0, 'name' => 'Fluglehrer', 'sort' => '1', 'active' => '1']));
        $g = $this->em->getRepository(PriceGroup::class)->findOneBy(['clientid' => $this->tenant->getId()]);

        foreach ([0, $g->getId()] as $groupId) {
            self::assertSame(302, $this->post('/web/abrechnung/flugzeugpreis/speichern', [
                'aircraft_id' => $this->plane->getId(), 'rate_kind' => 'charter', 'price_group_id' => $groupId,
                'valid_from' => '2026-04-01', 'price_per_min' => '1,26', 'vat_rate' => '19', 'billing_basis' => 'block',
            ]), "Gruppe $groupId");
        }
        self::assertCount(2, $this->em->getRepository(AircraftRate::class)->findBy(['aircraftId' => $this->plane->getId()]));
    }

    /** Flugzeug, Preisgruppe und Löschen eines anderen Mandanten sind nicht erreichbar. */
    public function testOtherTenantIsInvisible(): void
    {
        $this->enable();
        $other      = $this->createTenant('Anderer Verein');
        $otherPlane = $this->createAircraft($other, 'D-EXXX');
        $otherGroup = (new PriceGroup($other->getId(), 'Fremd'))->touchBy('test');
        $this->em->persist($otherGroup);
        $otherRate = (new AircraftRate($other->getId(), $otherPlane->getId(), null, BillingConst::RATE_CHARTER, new \DateTimeImmutable('2026-01-01'), '1.00000'))->touchBy('test');
        $this->em->persist($otherRate);
        $this->em->flush();

        self::assertSame(200, $this->post('/web/abrechnung/flugzeugpreis/speichern', [
            'aircraft_id' => $otherPlane->getId(), 'rate_kind' => 'charter', 'price_group_id' => $otherGroup->getId(),
            'valid_from' => '2026-04-01', 'price_per_min' => '1', 'vat_rate' => '19', 'billing_basis' => 'block',
        ]));
        self::assertStringContainsString('Bitte wähle ein Flugzeug', $this->content());
        self::assertStringContainsString('gültige Preisgruppe', $this->content());

        self::assertSame(404, $this->post('/web/abrechnung/loeschen/flugzeugpreis/' . $otherRate->getId()));
        self::assertSame(404, $this->post('/web/abrechnung/preisgruppe/speichern', ['id' => $otherGroup->getId(), 'name' => 'X']));
        self::assertSame(404, $this->post('/web/abrechnung/flugzeug/' . $otherPlane->getId() . '/daten', ['mtow_kg' => '900']));

        $this->get('/web/abrechnung/stammdaten/flugzeuge');
        self::assertStringNotContainsString('D-EXXX', $this->content());
    }

    /** Flugart anlegen, Kürzel klein eingegeben wird groß, doppeltes Kürzel abgelehnt, bearbeiten. */
    public function testFlightTypes(): void
    {
        $this->enable();
        self::assertSame(302, $this->post('/web/abrechnung/flugart/speichern', [
            'id' => 0, 'code' => 'a', 'name' => 'Ausbildung', 'rate_kind' => 'charter', 'with_instructor' => '1',
            'flight_purpose_id' => 2, 'active' => '1',
        ]));
        $t = $this->em->getRepository(FlightType::class)->findOneBy(['clientid' => $this->tenant->getId()]);
        self::assertSame('A', $t->getCode());
        self::assertSame(2, $t->getFlightPurposeId());
        self::assertTrue($t->isWithInstructor());

        self::assertSame(200, $this->post('/web/abrechnung/flugart/speichern', ['id' => 0, 'code' => 'A', 'name' => 'Doppelt', 'rate_kind' => 'charter']));
        self::assertStringContainsString('schon vergeben', $this->content());

        self::assertSame(302, $this->post('/web/abrechnung/flugart/speichern', ['id' => $t->getId(), 'code' => 'A', 'name' => 'Ausbildung neu', 'rate_kind' => 'none']));
        $this->em->clear();
        $t = $this->em->find(FlightType::class, $t->getId());
        self::assertSame('Ausbildung neu', $t->getName());
        self::assertFalse($t->isActive(), 'Haken nicht gesetzt = inaktiv');
        self::assertSame('sysadmin', $t->getUpdatedBy());
    }

    /** Lehrerpreis für alle und für einen Lehrer; fremder Lehrer wird abgelehnt. */
    public function testInstructorRates(): void
    {
        $this->enable();
        $fi = $this->createUser($this->tenant, 'lehrer', ['ROLE_FI']);
        self::assertSame(302, $this->post('/web/abrechnung/lehrerpreis/speichern', ['instructor_account_id' => 0, 'valid_from' => '2026-01-01', 'price_per_min' => '0,63', 'vat_rate' => '19']));
        self::assertSame(302, $this->post('/web/abrechnung/lehrerpreis/speichern', ['instructor_account_id' => $fi->getId(), 'valid_from' => '2026-01-01', 'price_per_min' => '0,70', 'vat_rate' => '19']));
        self::assertCount(2, $this->em->getRepository(InstructorRate::class)->findBy(['clientid' => $this->tenant->getId()]));

        $pilot = $this->createUser($this->tenant, 'kein_lehrer');
        self::assertSame(200, $this->post('/web/abrechnung/lehrerpreis/speichern', ['instructor_account_id' => $pilot->getId(), 'valid_from' => '2026-01-01', 'price_per_min' => '1', 'vat_rate' => '19']));
        self::assertStringContainsString('Fluglehrer aus der Liste', $this->content());

        $this->get('/web/abrechnung/stammdaten/lehrer');
        self::assertStringContainsString('Alle Fluglehrer', $this->content());
        self::assertStringContainsString('37,80', $this->content());
    }

    /** Rollzeit-Regeln: alte (bis 2021) wird „abgelöst", neue „aktuell"; ICAO wird geprüft. */
    public function testTaxiRules(): void
    {
        $this->enable();
        self::assertSame(302, $this->post('/web/abrechnung/rollzeit/speichern', ['valid_from' => '2013-01-01', 'minutes_before' => '1', 'minutes_after' => '2']));
        self::assertSame(302, $this->post('/web/abrechnung/rollzeit/speichern', ['valid_from' => '2022-01-01', 'minutes_before' => '3', 'minutes_after' => '2']));
        self::assertSame(200, $this->post('/web/abrechnung/rollzeit/speichern', ['valid_from' => '2022-01-01', 'minutes_before' => '3', 'minutes_after' => '2', 'airport_icao' => 'EDF']));
        self::assertStringContainsString('kein ICAO-Code', $this->content());

        $this->get('/web/abrechnung/stammdaten/rollzeit?anzeige=alle');
        self::assertStringContainsString('abgelöst', $this->content());
        self::assertStringContainsString('+5 Min.', $this->content());
        self::assertStringContainsString('31.12.2021', $this->content());

        $rule = $this->em->getRepository(TaxiRule::class)->findOneBy(['clientid' => $this->tenant->getId(), 'minutesBefore' => 1]);
        self::assertSame(302, $this->post('/web/abrechnung/loeschen/rollzeit/' . $rule->getId()));
    }

    /** MTOW und Lärmschutzklasse am Flugzeug speichern. */
    public function testAircraftData(): void
    {
        $this->enable();
        self::assertSame(302, $this->post('/web/abrechnung/flugzeug/' . $this->plane->getId() . '/daten', ['mtow_kg' => '1111', 'noise_class' => 'Kap. 10']));
        $this->em->clear();
        self::assertSame(1111, $this->em->find(FresAircraft::class, $this->plane->getId())->getMtowKg());
    }

    // ------------------------------------------------------------------ Helfer

    /** Schaltet die Abrechnung für den Testmandanten direkt in der Datenbank ein. */
    private function enable(): void
    {
        $s = (new ClientBilling($this->tenant->getId()))->setEnabled(true)->touchBy('test');
        $this->em->persist($s);
        $this->em->flush();
    }

    /** Ruft eine Seite per GET auf und liefert den Status. */
    private function get(string $uri): int
    {
        $this->client->request('GET', $uri);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Schickt ein Formular per POST (mit Origin wie der Browser) und liefert den Status. */
    private function post(string $uri, array $fields = []): int
    {
        $this->client->request('POST', $uri, $fields, [], ['HTTP_ORIGIN' => 'http://localhost']);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Liefert den Inhalt der letzten Antwort. */
    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }
}
