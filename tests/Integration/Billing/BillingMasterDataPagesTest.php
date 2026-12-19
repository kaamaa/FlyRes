<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
use App\Entity\Billing\LandingFeeRule;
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
        foreach (['sonderpreise', 'flugarten', 'flugzeuge', 'lehrer', 'rollzeit', 'landegebuehren', 'artikel', 'kunden'] as $tab) {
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
            'payment_terms_days' => '14', 'number_format' => '{yy}{nnnn}', 'default_vat_rate' => '19,00', 'test_mail' => 'test@example.com',
        ]));
        $s = $this->em->find(ClientBilling::class, $this->tenant->getId());
        self::assertTrue($s->isEnabled());
        self::assertSame('DE12345678901234567890', $s->getIban());
        self::assertSame(['test@example.com', 'probe', true], [$s->getTestMail(), $s->getInvoiceMode(), $s->isProbe()], 'Start im Probebetrieb');
        $this->get('/web/abrechnung/stammdaten/einstellungen');
        self::assertStringContainsString('Probebetrieb.', $this->content());

        foreach (['einstellungen', 'flugarten', 'flugzeuge', 'lehrer', 'rollzeit', 'landegebuehren', 'artikel'] as $tab) {
            self::assertSame(200, $this->get('/web/abrechnung/stammdaten/' . $tab), $tab);
            self::assertSame(200, $this->get('/web/abrechnung/stammdaten/' . $tab . '?neu=1'), $tab . ' neu');
        }
        // alter Reiter Sonderpreise führt zu den Flugzeugpreisen (alle Flugzeugpreise an einer Stelle)
        self::assertSame(302, $this->get('/web/abrechnung/stammdaten/sonderpreise'));
        self::assertStringEndsWith('/web/abrechnung/stammdaten/flugzeuge', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /** Ungültige Einstellungen werden mit Meldung abgelehnt, Eingaben bleiben stehen. */
    public function testSettingsValidation(): void
    {
        self::assertSame(200, $this->post('/web/abrechnung/einstellungen/speichern', [
            'enabled' => '1', 'iban' => 'kaputt', 'payment_terms_days' => '14', 'number_format' => '{yy}', 'default_vat_rate' => '19', 'test_mail' => 'kein-mail',
        ]));
        self::assertStringContainsString('Test-Adresse für den Probebetrieb ist ungültig', $this->content());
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
        $g = (new PriceGroup($this->tenant->getId(), 'Fluglehrer'))->touchBy('test');
        $this->em->persist($g);
        $this->em->flush();

        foreach ([0, $g->getId()] as $groupId) {
            self::assertSame(302, $this->post('/web/abrechnung/flugzeugpreis/speichern', [
                'aircraft_id' => $this->plane->getId(), 'rate_kind' => 'charter', 'price_group_id' => $groupId,
                'valid_from' => '2026-04-01', 'price_per_min' => '1,26', 'vat_rate' => '19', 'billing_basis' => 'block',
            ]), "Gruppe $groupId");
        }
        self::assertCount(2, $this->em->getRepository(AircraftRate::class)->findBy(['aircraftId' => $this->plane->getId()]));
    }

    /**
     * Gruppenpreis brutto je Stunde eingeben (FlyRes rechnet €/Min netto), beenden: danach gilt der Preis für alle;
     * der Preis für alle selbst lässt sich nicht beenden.
     */
    public function testGroupPriceGrossAndEnd(): void
    {
        $this->enable();
        $g = (new PriceGroup($this->tenant->getId(), 'Fluglehrer'))->touchBy('test');
        $this->em->persist($g);
        $this->em->flush();
        self::assertSame(200, $this->get('/web/abrechnung/stammdaten/flugzeuge?neu=1'));
        self::assertStringContainsString('Preis pro Stunde (brutto, €)', $this->content());
        foreach ([0 => '145,00', $g->getId() => '95,00'] as $groupId => $gross) {
            self::assertSame(302, $this->post('/web/abrechnung/flugzeugpreis/speichern', [
                'aircraft_id' => $this->plane->getId(), 'rate_kind' => 'charter', 'price_group_id' => $groupId,
                'valid_from' => '2026-01-01', 'price_per_hour_gross' => $gross, 'vat_rate' => '19', 'billing_basis' => 'block',
            ]));
        }
        $repo  = $this->em->getRepository(AircraftRate::class);
        $group = $repo->findOneBy(['aircraftId' => $this->plane->getId(), 'priceGroup' => $g]);
        $all   = $repo->findOneBy(['aircraftId' => $this->plane->getId(), 'priceGroup' => null]);
        self::assertSame('1.33053', $group->getPricePerMin(), '95 € brutto/h = 1,33053 €/Min netto');

        self::assertSame(200, $this->post('/web/abrechnung/flugzeugpreis/' . $all->getId() . '/beenden', ['valid_to' => '2026-06-30']));
        self::assertStringContainsString('Preis für alle kannst du nicht beenden', $this->content());
        self::assertSame(200, $this->post('/web/abrechnung/flugzeugpreis/' . $group->getId() . '/beenden', ['valid_to' => '2025-12-01']));
        self::assertStringContainsString('nicht vor dem Beginn', $this->content());
        self::assertSame(302, $this->post('/web/abrechnung/flugzeugpreis/' . $group->getId() . '/beenden', ['valid_to' => '2026-06-30']));
        $this->em->clear();
        $rates = $this->em->getRepository(AircraftRate::class)->findBy(['aircraftId' => $this->plane->getId(), 'rateKind' => 'charter']);
        self::assertSame($group->getId(), \App\Billing\PriceTimeline::validOn(array_filter($rates, static fn ($r) => $r->getPriceGroup()), new \DateTimeImmutable('2026-06-30'))?->getId());
        self::assertNull(\App\Billing\PriceTimeline::validOn(array_filter($rates, static fn ($r) => $r->getPriceGroup()), new \DateTimeImmutable('2026-07-01')), 'danach kein Gruppenpreis mehr');
        $this->get('/web/abrechnung/stammdaten/flugzeuge?anzeige=alle');
        self::assertStringContainsString('01.01.2026 – 30.06.2026', $this->content());

        // Ansicht „Für wen“: je Personenkreis eine Tabelle über alle Flugzeuge
        self::assertSame(200, $this->get('/web/abrechnung/stammdaten/flugzeuge?sicht=gruppen&anzeige=alle'));
        $html = $this->content();
        self::assertStringContainsString('Alle (Normalpreis)', $html);
        self::assertStringContainsString('Gruppe Fluglehrer', $html);
        self::assertStringContainsString('Einzelne Kunden (Sonderpreise)', $html);
        self::assertStringContainsString('145,00', $html);
        self::assertStringContainsString('95,00', $html);

        // Auswahl bietet die Gruppe an; gewählt → nur Gruppenpreise, kein Normalpreis
        self::assertStringContainsString('gruppe=' . $g->getId(), $html);
        $this->get('/web/abrechnung/stammdaten/flugzeuge?anzeige=alle&gruppe=' . $g->getId());
        $html = $this->content();
        self::assertStringContainsString('Preise der Gruppe Fluglehrer', $html);
        self::assertStringContainsString('95,00', $html);
        self::assertStringNotContainsString('145,00', $html);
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

    /** Lehrerpreis für alle, für einen Lehrer und für Lehrer + Schüler; fremder Lehrer bzw. Schüler ohne Lehrer wird abgelehnt. */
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

        // nur für einen Schüler: braucht einen Lehrer
        self::assertSame(200, $this->post('/web/abrechnung/lehrerpreis/speichern', ['instructor_account_id' => 0, 'pilot_account_id' => $pilot->getId(), 'valid_from' => '2026-01-01', 'price_per_min' => '0', 'vat_rate' => '19']));
        self::assertStringContainsString('braucht einen bestimmten Fluglehrer', $this->content());
        self::assertSame(302, $this->post('/web/abrechnung/lehrerpreis/speichern', ['instructor_account_id' => $fi->getId(), 'pilot_account_id' => $pilot->getId(), 'valid_from' => '2026-01-01', 'price_per_min' => '0', 'vat_rate' => '19']));
        self::assertSame($pilot->getId(), $this->em->getRepository(InstructorRate::class)->findOneBy(['pricePerMin' => '0.00000'])?->getPilotAccountId());

        $this->get('/web/abrechnung/stammdaten/lehrer');
        self::assertStringContainsString('Alle Fluglehrer', $this->content());
        self::assertStringContainsString('<th>Schüler</th>', $this->content());
        // Lehrer ohne Fluglehrer-Rolle (z. B. Rolle später entzogen): Name statt Nummer
        $this->em->persist((new InstructorRate($this->tenant->getId(), $pilot->getId(), new \DateTimeImmutable('2026-01-01'), '0.50000'))->touchBy('test'));
        $this->em->flush();
        $this->get('/web/abrechnung/stammdaten/lehrer');
        self::assertStringContainsString('derzeit ohne Fluglehrer-Rolle', $this->content());
        self::assertStringNotContainsString('Konto #' . $pilot->getId(), $this->content());
        $this->get('/web/abrechnung/stammdaten/lehrer?neu=1');
        self::assertStringContainsString('Nur für Schüler', $this->content());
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

    /** Landegebühr-Regeln anlegen, prüfen, im Testfeld berechnen, als Vorlage nutzen und löschen. */
    public function testLandingFees(): void
    {
        $this->enable();
        $this->plane->setMtowKg(1111);
        $this->em->flush();
        $base = ['airport_icao' => 'edfz', 'price_basis' => 'netto', 'vat_rate' => '19', 'valid_from' => '2026-01-01'];

        // werktags 10 €, am Wochenende 14 € brutto
        self::assertSame(302, $this->post('/web/abrechnung/landegebuehr/speichern', $base + ['price' => '10,00', 'weekdays' => ['1', '2', '3', '4', '5']]));
        self::assertSame(302, $this->post('/web/abrechnung/landegebuehr/speichern', ['price' => '14,00', 'price_basis' => 'brutto', 'weekdays' => ['6', '7'], 'remark' => 'Wochenende'] + $base));
        $rules = $this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $this->tenant->getId()]);
        self::assertCount(2, $rules);
        self::assertSame('EDFZ', $rules[0]->getAirportIcao());
        self::assertSame('12345', $rules[0]->getWeekdays());

        // Fehler: kein Wochentag, Flugzeug und Gewicht zugleich, bis vor ab
        self::assertSame(200, $this->post('/web/abrechnung/landegebuehr/speichern', $base + ['price' => '1', 'aircraft_id' => $this->plane->getId(), 'mtow_from' => '900', 'valid_to' => '2025-01-01']));
        self::assertStringContainsString('mindestens einen Wochentag', $this->content());
        self::assertStringContainsString('nicht beides', $this->content());
        self::assertStringContainsString('nicht vor „gültig ab“', $this->content());

        // Testfeld: Mittwoch und Samstag
        $this->get('/web/abrechnung/stammdaten/landegebuehren?t_platz=EDFZ&t_flugzeug=' . $this->plane->getId() . '&t_art=school&t_datum=2026-06-17&t_zeit=14:00');
        self::assertStringContainsString('10,00 € netto', $this->content());
        $this->get('/web/abrechnung/stammdaten/landegebuehren?t_platz=EDFZ&t_flugzeug=' . $this->plane->getId() . '&t_art=school&t_datum=2026-06-20&t_zeit=14:00');
        self::assertStringContainsString('11,76 € netto', $this->content());
        self::assertStringContainsString('14,00 € brutto', $this->content());
        $this->get('/web/abrechnung/stammdaten/landegebuehren?t_platz=EDXX&t_flugzeug=' . $this->plane->getId() . '&t_datum=2026-06-20&t_zeit=14:00');
        self::assertStringContainsString('passt keine Regel', $this->content());

        // Filter nach Platz und Vorlage
        $this->get('/web/abrechnung/stammdaten/landegebuehren?platz=EDFZ');
        self::assertStringContainsString('2 Regeln', $this->content());
        $weekend = $this->em->getRepository(LandingFeeRule::class)->findOneBy(['remark' => 'Wochenende']);
        $this->get('/web/abrechnung/stammdaten/landegebuehren?vorlage=' . $weekend->getId());
        self::assertStringContainsString('value="14,00"', $this->content());

        // ersetzte Regel: nur unter „Auch abgelaufene und ersetzte" sichtbar und im Testfeld nicht mehr gerechnet
        $this->em->getConnection()->executeStatement("UPDATE fres_landing_fee_rule SET superseded_at = NOW(), superseded_note = 'Entgeltordnung EDFZ ab 01.04.2026' WHERE id = ?", [$weekend->getId()]);
        $this->get('/web/abrechnung/stammdaten/landegebuehren?platz=EDFZ');
        self::assertStringContainsString('1 Regel', $this->content());
        $this->get('/web/abrechnung/stammdaten/landegebuehren?platz=EDFZ&ersetzte=1');
        self::assertStringContainsString('2 Regeln', $this->content());
        self::assertStringContainsString('Entgeltordnung EDFZ ab 01.04.2026', $this->content());
        $this->get('/web/abrechnung/stammdaten/landegebuehren?t_platz=EDFZ&t_flugzeug=' . $this->plane->getId() . '&t_art=school&t_datum=2026-06-20&t_zeit=14:00');
        self::assertStringContainsString('passt keine Regel', $this->content());

        // abgelaufene Regel ("gueltig bis" vorbei): gilt nicht mehr, nur unter „Auch abgelaufene und ersetzte" sichtbar
        self::assertSame(302, $this->post('/web/abrechnung/landegebuehr/speichern', ['price' => '9,00', 'weekdays' => ['1'], 'valid_from' => '2020-01-01', 'valid_to' => '2020-12-31', 'remark' => 'Alt 2020'] + $base));
        $this->get('/web/abrechnung/stammdaten/landegebuehren?platz=EDFZ');
        self::assertStringContainsString('1 Regel', $this->content());
        self::assertStringNotContainsString('Alt 2020', $this->content());
        self::assertStringContainsString('Auch abgelaufene und ersetzte (2)', $this->content());
        $this->get('/web/abrechnung/stammdaten/landegebuehren?platz=EDFZ&ersetzte=1');
        self::assertStringContainsString('3 Regeln', $this->content());
        self::assertStringContainsString('Alt 2020', $this->content());
        $old = $this->em->getRepository(LandingFeeRule::class)->findOneBy(['remark' => 'Alt 2020']);
        self::assertSame(302, $this->post('/web/abrechnung/loeschen/landegebuehr/' . $old->getId()));

        self::assertSame(302, $this->post('/web/abrechnung/loeschen/landegebuehr/' . $weekend->getId()));
        self::assertCount(1, $this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $this->tenant->getId()]));
    }

    /** Pauschale (Walldürn): 5 Nachkommastellen, Bedingungen werden ignoriert, geht genaueren Regeln vor. */
    public function testFlatLandingFee(): void
    {
        $this->enable();
        $base = ['airport_icao' => 'EDEW', 'price_basis' => 'netto', 'vat_rate' => '19', 'weekdays' => ['1', '2', '3', '4', '5', '6', '7']];
        // genauere Regel nur für dieses Flugzeug
        self::assertSame(302, $this->post('/web/abrechnung/landegebuehr/speichern', $base + ['price' => '6,72', 'valid_from' => '2026-01-01', 'aircraft_id' => $this->plane->getId()]));
        // Pauschale mit (zu ignorierenden) Bedingungen
        self::assertSame(302, $this->post('/web/abrechnung/landegebuehr/speichern', ['price' => '4,58333', 'valid_from' => '2026-06-01', 'valid_to' => '2026-12-31',
            'is_flat' => '1', 'aircraft_id' => $this->plane->getId(), 'weekdays' => ['1'], 'rate_kind' => 'school'] + $base));
        $flat = $this->em->getRepository(LandingFeeRule::class)->findOneBy(['clientid' => $this->tenant->getId(), 'flat' => true]);
        self::assertSame('4.58333', $flat->getPrice());
        self::assertNull($flat->getAircraftId());
        self::assertNull($flat->getRateKind());
        self::assertSame('1234567', $flat->getWeekdays());

        $url = '/web/abrechnung/stammdaten/landegebuehren?t_platz=EDEW&t_flugzeug=' . $this->plane->getId() . '&t_art=charter&t_zeit=10:00&t_datum=';
        $this->get($url . '2026-07-04');
        self::assertStringContainsString('4,58 € netto', $this->content(), 'Pauschale geht der Flugzeug-Regel vor');
        self::assertStringContainsString('5,45 € brutto', $this->content());
        $this->get($url . '2027-01-04');
        self::assertStringContainsString('6,72 € netto', $this->content(), 'nach Ablauf der Pauschale wieder die Regel');

        $this->get('/web/abrechnung/stammdaten/landegebuehren?platz=EDEW');
        self::assertStringContainsString('Pauschale', $this->content());
        self::assertStringContainsString('4,58333', $this->content());

        $this->em->clear();
        $rules = $this->em->getRepository(LandingFeeRule::class)->findBy(['clientid' => $this->tenant->getId()]);
        $res = \App\Billing\LandingFeeCalculator::calculate($rules, new \DateTimeImmutable('2026-07-04 10:00'), 'charter', $this->plane->getId(), null, null);
        self::assertSame('4.58333', $res['netExact'], 'ungerundet für die Rechnungszeile');
    }

    /** Lärmklassen: Liste in den Einstellungen, Auswahl beim Flugzeug, Wert außerhalb der Liste abgelehnt. */
    public function testNoiseClasses(): void
    {
        $base = ['enabled' => '1', 'payment_terms_days' => '14', 'number_format' => '{yy}{nnnn}', 'default_vat_rate' => '19'];
        self::assertSame(200, $this->post('/web/abrechnung/einstellungen/speichern', $base + ['noise_classes' => 'UL, vielzulangername']));
        self::assertStringContainsString('ist zu lang', $this->content());
        self::assertSame(302, $this->post('/web/abrechnung/einstellungen/speichern', $base + ['noise_classes' => ' UL, erhöht,, normal, ul ']));
        $this->em->clear();
        self::assertSame(['UL', 'erhöht', 'normal'], $this->em->find(ClientBilling::class, $this->tenant->getId())->noiseClassList());

        $url = '/web/abrechnung/flugzeug/' . $this->plane->getId() . '/daten';
        self::assertSame(302, $this->post($url, ['mtow_kg' => '730', 'noise_class' => 'erhöht']));
        self::assertSame(200, $this->post($url, ['mtow_kg' => '730', 'noise_class' => 'Kap. 10']));
        self::assertStringContainsString('aus der Liste', $this->content());
        // direkt aus der Datenbank (der Doctrine-Zwischenspeicher im Test kennt den neuen Stand nicht)
        self::assertSame('erhöht', $this->em->getConnection()->fetchOne('SELECT noise_class FROM FRes_aircraft WHERE id = ?', [$this->plane->getId()]));

        $this->get('/web/abrechnung/stammdaten/flugzeuge');
        self::assertStringContainsString('<option value="erhöht" selected>', $this->content());
        $this->get('/web/abrechnung/stammdaten/landegebuehren?neu=1');
        self::assertStringContainsString('alle Klassen', $this->content());
    }

    /** Artikel mit erstem Preis anlegen, Kürzel eindeutig, neuer Preis, Liste mit heutigem Preis, Suche. */
    public function testArticles(): void
    {
        $this->enable();
        self::assertSame(302, $this->post('/web/abrechnung/artikel/speichern', [
            'id' => 0, 'code' => 'MECH', 'name' => 'Mechanikerstunde', 'unit' => 'Std.', 'group_name' => 'Werkstatt',
            'active' => '1', 'price_net' => '45,00', 'valid_from' => '2024-01-01', 'vat_rate' => '19',
        ]));
        $a = $this->em->getRepository(Article::class)->findOneBy(['clientid' => $this->tenant->getId()]);
        self::assertSame('Werkstatt', $a->getGroupName());
        self::assertCount(1, $this->em->getRepository(ArticlePrice::class)->findBy(['article' => $a]));

        self::assertSame(200, $this->post('/web/abrechnung/artikel/speichern', ['id' => 0, 'code' => 'MECH', 'name' => 'Doppelt', 'unit' => 'Std.']));
        self::assertStringContainsString('schon vergeben', $this->content());

        self::assertSame(302, $this->post('/web/abrechnung/artikelpreis/speichern', ['article_id' => $a->getId(), 'price_group_id' => 0, 'valid_from' => '2026-04-01', 'price_net' => '49', 'vat_rate' => '19']));
        self::assertSame(200, $this->post('/web/abrechnung/artikelpreis/speichern', ['article_id' => $a->getId(), 'price_group_id' => 0, 'valid_from' => '2026-04-01', 'price_net' => '50', 'vat_rate' => '19']));
        self::assertStringContainsString('schon einen Preis', $this->content());

        $this->get('/web/abrechnung/stammdaten/artikel');
        self::assertStringContainsString('49,00 €', $this->content());
        self::assertStringContainsString('58,31 €', $this->content(), 'Liste zeigt auch brutto');
        $this->get('/web/abrechnung/stammdaten/artikel?q=mech');
        self::assertStringContainsString('Mechanikerstunde', $this->content());
        $this->get('/web/abrechnung/stammdaten/artikel?q=karte');
        self::assertStringContainsString('Keine passenden Artikel', $this->content());
        // Filter Status: aktiv/inaktiv
        $this->get('/web/abrechnung/stammdaten/artikel?status=aktiv');
        self::assertStringContainsString('Mechanikerstunde', $this->content());
        self::assertStringContainsString('<option value="inaktiv"', $this->content(), 'Status-Filter wird angezeigt');
        $this->get('/web/abrechnung/stammdaten/artikel?status=inaktiv');
        self::assertStringContainsString('Keine passenden Artikel', $this->content());
        $this->em->getConnection()->executeStatement('UPDATE fres_article SET active = 0 WHERE id = ?', [$a->getId()]);
        $this->get('/web/abrechnung/stammdaten/artikel?status=inaktiv');
        self::assertStringContainsString('Mechanikerstunde', $this->content());
        $this->get('/web/abrechnung/stammdaten/artikel?status=aktiv');
        self::assertStringContainsString('Keine passenden Artikel', $this->content());
        $this->em->getConnection()->executeStatement('UPDATE fres_article SET active = 1 WHERE id = ?', [$a->getId()]);

        $this->get('/web/abrechnung/stammdaten/artikel?bearbeiten=' . $a->getId());
        self::assertStringContainsString('abgelöst', $this->content());
        self::assertStringContainsString('58,31 €', $this->content(), '49 € netto = 58,31 € brutto');

        $p = $this->em->getRepository(ArticlePrice::class)->findOneBy(['article' => $a, 'priceNet' => '49.00000']);
        self::assertSame(302, $this->post('/web/abrechnung/loeschen/artikelpreis/' . $p->getId()));
        self::assertStringContainsString('bearbeiten=' . $a->getId(), (string) $this->client->getResponse()->headers->get('Location'));
    }

    /** Artikel und Landegebühren anderer Mandanten sind nicht erreichbar. */
    public function testOtherTenantArticlesAndFees(): void
    {
        $this->enable();
        $other   = $this->createTenant('Anderer Verein');
        $article = (new Article($other->getId(), 'FREMD', 'Fremder Artikel'))->touchBy('test');
        $rule    = (new LandingFeeRule($other->getId(), 'EDXX', new \DateTimeImmutable('2026-01-01'), '5.00'))->touchBy('test');
        $this->em->persist($article);
        $this->em->persist($rule);
        $this->em->flush();

        self::assertSame(404, $this->post('/web/abrechnung/artikel/speichern', ['id' => $article->getId(), 'code' => 'X', 'name' => 'X', 'unit' => 'Stk.']));
        self::assertSame(404, $this->post('/web/abrechnung/artikelpreis/speichern', ['article_id' => $article->getId()]));
        self::assertSame(404, $this->post('/web/abrechnung/loeschen/landegebuehr/' . $rule->getId()));
        $this->get('/web/abrechnung/stammdaten/artikel');
        self::assertStringNotContainsString('FREMD', $this->content());
        $this->get('/web/abrechnung/stammdaten/landegebuehren');
        self::assertStringNotContainsString('EDXX', $this->content());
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
