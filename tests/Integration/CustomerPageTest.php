<?php

namespace App\Tests\Integration;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\ClientBilling;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Mime\Email;

/**
 * Die eine Kundenseite (CustomerController) und das Mail-Paket: Kunden mit und ohne Login, feste Kundennummer,
 * Mailadressen gelten erst nach dem Bestätigungslink, keine neuen doppelten Hauptadressen, zweite Adresse mit
 * Häkchen für Rechnungen/Buchungsmails, „Meine Daten“ als zweite Ansicht derselben Seite.
 */
final class CustomerPageTest extends DatabaseTestCase
{
    private FresClient $tenant;
    private FresAccounts $admin;

    /** Mandant mit eingeschalteter Abrechnung und System-Admin. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->createTenant('Fliegerclub');
        $this->admin  = $this->createUser($this->tenant, 'chef', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $this->em->persist((new ClientBilling($this->tenant->getId()))->setEnabled(true)->touchBy('test'));
        $this->em->flush();
        $this->loginAs($this->admin);
    }

    /** Neuer Kunde ohne Login: Nummer automatisch, gesperrt, Mail unbestätigt bis zum Klick; Rechnung bis dahin per Post. */
    public function testCustomerWithoutLoginAndMailConfirmation(): void
    {
        $db = $this->em->getConnection();
        $this->get('/web/abrechnung/stammdaten/kunden?neu=1');
        self::assertStringEndsWith('/web/nutzer/neu?login=0&von=kunden', (string) $this->client->getResponse()->headers->get('Location'));
        $this->get('/web/nutzer/neu?login=0&von=kunden');
        self::assertStringContainsString('wird beim Speichern vergeben', $this->content());

        self::assertSame(302, $this->post('/web/nutzer/speichern', ['id' => 0, 'von' => 'kunden', 'lastname' => 'Musterfirma GmbH',
            'email' => 'rechnung@example.org', 'city' => 'Worms', 'country' => 'de', 'discount_pct' => '5', 'invoice_by_mail' => '1', 'main_invoices' => '1',
            'customer_number' => '999']));
        $row = $db->fetchAssociative("SELECT a.id, a.islocked, a.password, a.email, b.customer_number, b.access_type, b.country, m.main_unverified
            FROM FRes_accounts a JOIN fres_account_billing b ON b.account_id = a.id LEFT JOIN fres_account_mail m ON m.account_id = a.id
            WHERE a.lastname = 'Musterfirma GmbH'");
        self::assertSame(['1', null, 'rechnung@example.org', '1', 'keiner', 'DE', '1'],
            [(string) $row['islocked'], $row['password'], $row['email'], $row['customer_number'], $row['access_type'], $row['country'], (string) $row['main_unverified']],
            'Nummer vergibt FlyRes (nicht das Formular), ohne Login gesperrt, Mail unbestätigt');
        $link = $this->verifyLink('rechnung@example.org');

        // Rechnung geht bis zur Bestätigung per Post
        $sender = static::getContainer()->get(\App\Billing\InvoiceSender::class);
        self::assertSame(['channel' => 'post', 'to' => null, 'reason' => 'Mail-Adresse noch nicht bestätigt'], $sender->recipient(['account_id' => $row['id']]));

        // Seite zeigt den Status; Kundennummer lässt sich nicht ändern
        $this->client->followRedirect();
        self::assertStringContainsString('Mail unbestätigt', $this->content());
        self::assertStringContainsString('kein Login', $this->content());
        self::assertSame(302, $this->post('/web/nutzer/speichern', ['id' => $row['id'], 'lastname' => 'Musterfirma GmbH', 'email' => 'rechnung@example.org',
            'customer_number' => '4711', 'discount_pct' => '8', 'invoice_by_mail' => '1', 'main_invoices' => '1']));
        self::assertSame('1', $db->fetchOne('SELECT customer_number FROM fres_account_billing WHERE account_id = ?', [$row['id']]));
        self::assertSame('5.00', $db->fetchOne('SELECT discount_pct FROM fres_account_discount WHERE account_id = ?', [$row['id']]), 'Rabatt-Geschichte');

        // Bestätigen: GET zeigt nur den Knopf, erst POST bestätigt (ohne Anmeldung)
        $this->client->getCookieJar()->clear();
        $this->get($link);
        self::assertStringContainsString('Adresse bestätigen', $this->content());
        self::assertSame('1', (string) $db->fetchOne('SELECT main_unverified FROM fres_account_mail WHERE account_id = ?', [$row['id']]));
        $this->post($link);
        self::assertStringContainsString('ist bestätigt', $this->content());
        self::assertSame('0', (string) $db->fetchOne('SELECT main_unverified FROM fres_account_mail WHERE account_id = ?', [$row['id']]));
        self::assertSame('rechnung@example.org', $sender->recipient(['account_id' => $row['id']])['to']);
        $this->post($link);
        self::assertStringContainsString('ungültig, abgelaufen oder wurde schon benutzt', $this->content());
    }

    /** Geänderte Adresse: die alte gilt bis zum Klick; doppelte Hauptadressen werden abgelehnt und in der Klärungsliste gezeigt. */
    public function testChangedMailKeepsOldUntilConfirmedAndNoDuplicates(): void
    {
        $db = $this->em->getConnection();
        $pilot = $this->createUser($this->tenant, 'pilot');
        $base = ['id' => $pilot->getId(), 'has_login' => '1', 'firstname' => 'Pilot', 'lastname' => 'Test', 'username' => 'pilot', 'pw_mode' => 'keep',
            'getbookingmails' => '1', 'invoice_by_mail' => '1', 'main_invoices' => '1'];

        self::assertSame(200, $this->post('/web/nutzer/speichern', $base + ['email' => 'CHEF@example.com']));
        self::assertStringContainsString('gehört schon zu Chef Test', $this->content());
        self::assertSame(200, $this->post('/web/nutzer/speichern', $base + ['email' => 'kaputt']));
        self::assertStringContainsString('ist nicht gültig', $this->content());

        self::assertSame(302, $this->post('/web/nutzer/speichern', $base + ['email' => 'neu@example.net']));
        self::assertSame('pilot@example.com', $db->fetchOne('SELECT email FROM FRes_accounts WHERE id = ?', [$pilot->getId()]), 'alte Adresse gilt weiter');
        $link = $this->verifyLink('neu@example.net');
        $this->client->followRedirect();
        self::assertStringContainsString('Bis zur Bestätigung gilt weiter pilot@example.com', $this->content());
        self::assertStringContainsString('wartet auf Bestätigung', $this->content());
        $this->get('/web/nutzer');
        self::assertStringContainsString('neue Mailadresse wartet', $this->content());

        // Eine andere Person kann die wartende Adresse nicht belegen
        $other = $this->createUser($this->tenant, 'andere');
        self::assertSame(200, $this->post('/web/nutzer/speichern', ['email' => 'neu@example.net', 'username' => 'andere', 'id' => $other->getId()] + $base));
        self::assertStringContainsString('gehört schon zu', $this->content());

        $this->post($link);
        self::assertSame('neu@example.net', $db->fetchOne('SELECT email FROM FRes_accounts WHERE id = ?', [$pilot->getId()]));

        // Altbestand: doppelte Adressen erscheinen in der Klärungsliste
        $db->executeStatement('UPDATE FRes_accounts SET email = ? WHERE id = ?', ['neu@example.net', $other->getId()]);
        $this->loginAs($this->admin);
        $this->get('/web/abrechnung/stammdaten/kunden?zugang=doppelt');
        self::assertStringContainsString('Klärungsliste', $this->content());
        self::assertStringContainsString('Andere Test', $this->content());
        self::assertStringNotContainsString('chef@example.com', $this->content(), 'eindeutige Adressen nicht in der Liste');
    }

    /** Login an/aus auf derselben Seite: abschalten sperrt, einschalten fragt Benutzername ab und schickt die Einladung. */
    public function testLoginSwitch(): void
    {
        $db = $this->em->getConnection();
        $pilot = $this->createUser($this->tenant, 'pilot');
        self::assertSame(302, $this->post('/web/nutzer/speichern', ['id' => $pilot->getId(), 'firstname' => 'Pilot', 'lastname' => 'Test',
            'email' => 'pilot@example.com']));
        self::assertSame(['1', 'keiner'], array_values(array_map('strval', $db->fetchAssociative(
            'SELECT a.islocked, b.access_type FROM FRes_accounts a JOIN fres_account_billing b ON b.account_id = a.id WHERE a.id = ?', [$pilot->getId()]))));

        // Wieder einschalten: Benutzername nötig, Einladung bestätigt die Adresse
        self::assertSame(200, $this->post('/web/nutzer/speichern', ['id' => $pilot->getId(), 'has_login' => '1', 'firstname' => 'Pilot', 'lastname' => 'Test',
            'email' => 'pilot@example.com', 'username' => '', 'pw_mode' => 'invite']));
        self::assertStringContainsString('Benutzernamen eingeben', $this->content());
        self::assertSame(302, $this->post('/web/nutzer/speichern', ['id' => $pilot->getId(), 'has_login' => '1', 'firstname' => 'Pilot', 'lastname' => 'Test',
            'email' => 'pilot@example.com', 'username' => 'pilot', 'pw_mode' => 'keep', 'getbookingmails' => '1']));
        self::assertSame(['0', 'pilot'], array_values(array_map('strval', $db->fetchAssociative(
            'SELECT a.islocked, b.access_type FROM FRes_accounts a JOIN fres_account_billing b ON b.account_id = a.id WHERE a.id = ?', [$pilot->getId()]))));

        // Neuer Kunde mit Login per Einladung: Adresse unbestätigt, mit dem Einladungslink bestätigt
        self::assertSame(302, $this->post('/web/nutzer/speichern', ['id' => 0, 'has_login' => '1', 'firstname' => 'Neu', 'lastname' => 'Pilotin',
            'username' => 'neupilotin', 'email' => 'neupilotin@example.com', 'pw_mode' => 'invite']));
        $id = (int) $db->fetchOne("SELECT id FROM FRes_accounts WHERE username = 'neupilotin'");
        self::assertSame('1', (string) $db->fetchOne('SELECT main_unverified FROM fres_account_mail WHERE account_id = ?', [$id]));
        self::assertCount(0, $this->mails('bestätige'), 'keine zusätzliche Bestätigungsmail – die Einladung reicht');
        self::assertNotFalse($db->fetchOne('SELECT customer_number FROM fres_account_billing WHERE account_id = ?', [$id]), 'Kundennummer gleich vergeben');
        preg_match('~(/web/passwort-neu/[^"]+)"~', (string) $this->mails('Willkommen')[0]->getHtmlBody(), $m);
        $this->client->getCookieJar()->clear();
        $this->get(html_entity_decode($m[1]));
        $this->post('/web/passwort-neu', ['password' => 'Wolken über Rheinhessen', 'password_check' => 'Wolken über Rheinhessen']);
        self::assertSame('0', (string) $db->fetchOne('SELECT main_unverified FROM fres_account_mail WHERE account_id = ?', [$id]));
    }

    /** Zweite Adresse: erst nach Bestätigung, dann je nach Häkchen für Rechnungen und Buchungsmails. */
    public function testSecondAddress(): void
    {
        $db = $this->em->getConnection();
        $pilot = $this->createUser($this->tenant, 'pilot');
        $base = ['id' => $pilot->getId(), 'has_login' => '1', 'firstname' => 'Pilot', 'lastname' => 'Test', 'username' => 'pilot', 'pw_mode' => 'keep',
            'email' => 'pilot@example.com', 'getbookingmails' => '1', 'invoice_by_mail' => '1'];
        self::assertSame(200, $this->post('/web/nutzer/speichern', $base));
        self::assertStringContainsString('mindestens eine Adresse Rechnungen', $this->content());
        self::assertSame(200, $this->post('/web/nutzer/speichern', $base + ['email2' => 'pilot@example.com']));
        self::assertStringContainsString('dieselbe wie die Hauptadresse', $this->content());

        // Die zweite Adresse darf auch bei anderen Konten stehen
        self::assertSame(302, $this->post('/web/nutzer/speichern', $base + ['email2' => 'chef@example.com', 'email2_invoices' => '1', 'email2_bookings' => '1']));
        $sender = static::getContainer()->get(\App\Billing\InvoiceSender::class);
        self::assertSame(['channel' => 'post', 'to' => null, 'reason' => 'zweite Mail-Adresse noch nicht bestätigt'], $sender->recipient(['account_id' => $pilot->getId()]));
        self::assertSame([], \App\Mail\MailAddresses::bookingCopies($this->em, [$pilot->getId()]));

        $this->post($this->verifyLink('chef@example.com'));
        self::assertSame('chef@example.com', $sender->recipient(['account_id' => $pilot->getId()])['to']);
        self::assertSame(['chef@example.com'], \App\Mail\MailAddresses::bookingCopies($this->em, [$pilot->getId()]));

        // beide Adressen bekommen die Rechnung
        $this->loginAs($this->admin);
        self::assertSame(302, $this->post('/web/nutzer/speichern', $base + ['email2' => 'chef@example.com', 'email2_invoices' => '1', 'main_invoices' => '1']));
        self::assertSame('pilot@example.com, chef@example.com', $sender->recipient(['account_id' => $pilot->getId()])['to']);
        self::assertSame([], \App\Mail\MailAddresses::bookingCopies($this->em, [$pilot->getId()]), 'Häkchen Buchungsmails entfernt');
        self::assertNotFalse($db->fetchOne('SELECT email2_verified_at FROM fres_account_mail WHERE account_id = ?', [$pilot->getId()]));
    }

    /** „Meine Daten“: dieselbe Seite; Abrechnung nur zum Ansehen, Anschrift selbst änderbar, neue Mail erst nach Klick. */
    public function testMyData(): void
    {
        $db = $this->em->getConnection();
        $pilot = $this->createUser($this->tenant, 'pilot');
        $this->em->persist((new AccountBilling((int) $pilot->getId(), $this->tenant->getId()))->setCustomerNumber('10001')->setAccessType('pilot')
            ->setInvoiceByMail(false)->touchBy('test'));
        $this->em->flush();
        $this->loginAs($pilot);
        $this->get('/web/meine-daten');
        foreach (['Person', 'Anschrift', 'Login', 'Abrechnung', '10001', 'per Post'] as $s) {
            self::assertStringContainsString($s, $this->content());
        }
        self::assertStringNotContainsString('name="discount_pct"', $this->content());
        self::assertStringNotContainsString('name="functions[]"', $this->content());

        $form = ['firstname' => 'Pilot', 'lastname' => 'Test', 'email' => 'pilot@example.com', 'street' => 'Neue Str. 5', 'zip' => '67547', 'city' => 'Worms',
            'country' => 'de', 'invoice_by_mail' => '1', 'discount_pct' => '50', 'customer_number' => '1'];
        self::assertSame(302, $this->post('/web/meine-daten/speichern', $form));
        self::assertSame(['Neue Str. 5', 'DE', '0', '0.00', '10001'], array_map('strval', array_values($db->fetchAssociative(
            'SELECT street, country, invoice_by_mail, discount_pct, customer_number FROM fres_account_billing WHERE account_id = ?', [$pilot->getId()]))));
        self::assertSame(200, $this->post('/web/meine-daten/speichern', ['country' => 'DEU'] + $form));
        self::assertStringContainsString('zwei Buchstaben', $this->content());

        self::assertSame(302, $this->post('/web/meine-daten/speichern', ['email' => 'pilot.neu@example.net'] + $form));
        self::assertSame('pilot@example.com', $db->fetchOne('SELECT email FROM FRes_accounts WHERE id = ?', [$pilot->getId()]));
        $this->verifyLink('pilot.neu@example.net');

        $this->loginAs($this->admin);
        $this->get('/web/nutzer/' . $pilot->getId());
        self::assertStringContainsString('Zuletzt vom Kunden selbst geändert', $this->content());
    }

    /**
     * Rabatt nur bei Vorauszahlung: Auswertung „Rabatt ohne Guthaben“ (auch als CSV); mit Guthaben fällt der Kunde heraus.
     * Frühere Rabatte lassen sich nacherfassen (keine Überschneidung, nur Vergangenheit) und wieder löschen.
     */
    public function testDiscountReportsAndHistory(): void
    {
        $db = $this->em->getConnection();
        $pilot = $this->createUser($this->tenant, 'pilot');
        $this->em->persist((new AccountBilling((int) $pilot->getId(), $this->tenant->getId()))->setCustomerNumber('10001')->setAccessType('pilot')
            ->setDiscountPct('5.00')->touchBy('test'));
        $this->em->flush();

        $this->get('/web/abrechnung/auswertungen');
        self::assertStringContainsString('Test, Pilot', $this->content());
        $this->get('/web/abrechnung/auswertungen/rabatt-ohne-guthaben?format=csv');
        self::assertStringStartsWith('text/csv', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('Test, Pilot;10001;5,00;0,00', (string) $this->client->getResponse()->getContent());
        $db->insert('fres_ledger_entry', ['clientid' => $this->tenant->getId(), 'account_id' => $pilot->getId(), 'entry_date' => '2026-12-01',
            'kind' => 'zahlung', 'amount' => '500.00', 'mode' => 'echt', 'created_at' => '2026-12-01 10:00:00']);
        $this->get('/web/abrechnung/auswertungen/rabatt-ohne-guthaben');
        self::assertStringNotContainsString('Test, Pilot', $this->content());
        self::assertSame(404, $this->get('/web/abrechnung/auswertungen/gibtsnicht'));

        // Rabatt-Geschichte nacherfassen
        $url = '/web/nutzer/' . $pilot->getId() . '/rabatt-historie';
        self::assertSame(302, $this->post($url, ['d_from' => '2026-07-01', 'd_to' => '2026-09-07', 'd_pct' => '5']));
        self::assertSame(['2026-07-01', '2026-09-07', '5.00'], array_values($db->fetchAssociative(
            'SELECT valid_from, valid_to, discount_pct FROM fres_account_discount WHERE account_id = ?', [$pilot->getId()])));
        $this->post($url, ['d_from' => '2026-09-01', 'd_to' => '2026-09-30', 'd_pct' => '5']);
        $this->client->followRedirect();
        self::assertStringContainsString('überschneidet sich', $this->content());
        $this->post($url, ['d_from' => '2026-10-01', 'd_to' => '2099-01-01', 'd_pct' => '5']);
        $this->client->followRedirect();
        self::assertStringContainsString('nur für die Vergangenheit', $this->content());
        self::assertStringContainsString('nacherfasst von chef', $this->content());
        $rid = (int) $db->fetchOne('SELECT id FROM fres_account_discount WHERE account_id = ?', [$pilot->getId()]);
        self::assertSame(302, $this->post($url . '/' . $rid . '/loeschen'));
        self::assertFalse($db->fetchOne('SELECT id FROM fres_account_discount WHERE account_id = ?', [$pilot->getId()]));
    }

    /** Fremde Mandanten und Piloten ohne Admin-Recht kommen nicht an die Kundenseite. */
    public function testAccess(): void
    {
        $stranger = $this->createUser($this->createTenant('Anderer Verein'), 'fremd');
        self::assertSame(404, $this->get('/web/nutzer/' . $stranger->getId()));
        self::assertSame(404, $this->post('/web/nutzer/speichern', ['id' => $stranger->getId(), 'lastname' => 'X']));
        $this->loginAs($this->createUser($this->tenant, 'nurpilot'));
        self::assertSame(403, $this->get('/web/nutzer/neu'));
        self::assertSame(403, $this->post('/web/nutzer/speichern', ['id' => 0, 'lastname' => 'X']));
    }

    // ------------------------------------------------------------------ Helfer

    /** Bestätigungslink aus der letzten Bestätigungsmail an diese Adresse. */
    private function verifyLink(string $to): string
    {
        $mails = array_values(array_filter($this->mails('bestätige'), static fn (Email $m) => $m->getTo()[0]->getAddress() === $to));
        self::assertNotEmpty($mails, 'Bestätigungsmail an ' . $to);
        preg_match('~href="[^"]*(/web/mail-bestaetigen/[^"]+)"~', (string) end($mails)->getHtmlBody(), $m);

        return html_entity_decode($m[1]);
    }

    /** @return list<Email> Mails, deren Betreff den Text enthält. */
    private function mails(string $subjectPart): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn ($m) => $m instanceof Email && str_contains((string) $m->getSubject(), $subjectPart)));
    }

    /** GET, liefert den Status. */
    private function get(string $uri): int
    {
        $this->client->request('GET', $uri);

        return $this->client->getResponse()->getStatusCode();
    }

    /** POST mit Origin wie der Browser, liefert den Status. */
    private function post(string $uri, array $fields = []): int
    {
        $this->client->request('POST', $uri, $fields, [], ['HTTP_ORIGIN' => 'http://localhost']);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Inhalt der letzten Antwort (Entities dekodiert). */
    private function content(): string
    {
        return html_entity_decode((string) $this->client->getResponse()->getContent());
    }
}
