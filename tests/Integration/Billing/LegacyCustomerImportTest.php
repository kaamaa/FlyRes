<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\BillingConst;
use App\Entities\Users;
use App\Entity\FresAccounts;
use App\Legacy\CustomerImporter;
use App\Tests\DatabaseTestCase;

/** Übernahme der Altsystem-Kunden: verknüpft, legt Konten ohne Login an, wiederholbar, mandantensicher. */
final class LegacyCustomerImportTest extends DatabaseTestCase
{
    /** Liefert aufbereitete Kundendaten wie aus CustomerProposal. */
    private static function data(array $x = []): array
    {
        return $x + ['firstname' => 'Gerd', 'lastname' => 'Gast', 'email' => 'gast@example.org', 'salutation' => 'Herr', 'title' => null,
            'company' => null, 'street' => 'Weg 1', 'zip' => '60000', 'city' => 'Ort', 'country' => 'DE', 'birthDate' => '1980-01-02',
            'birthPlace' => null, 'vatId' => null, 'discountPct' => '5.00', 'invoiceByMail' => true, 'collectiveInvoice' => true, 'remark' => null];
    }

    /** Liefert einen Vorschlag: KNR 100 an ein Konto, 200 neu, 300 Firma neu, 400 mehrdeutig (ausgelassen). */
    private static function proposal(int $accountId): array
    {
        return ['customers' => [
            ['knr' => '100', 'status' => 'mail', 'accountId' => $accountId, 'data' => self::data(['firstname' => 'Pia'])],
            ['knr' => '200', 'status' => 'neu', 'accountId' => null, 'data' => self::data()],
            ['knr' => '300', 'status' => 'neu', 'accountId' => null, 'data' => self::data(['firstname' => null, 'lastname' => 'Werft GmbH', 'company' => 'Werft GmbH', 'email' => null])],
            ['knr' => '400', 'status' => 'mehrdeutig', 'accountId' => null, 'data' => self::data()],
            ['knr' => '500', 'status' => 'archiv', 'accountId' => null, 'data' => self::data(['firstname' => 'Alfred'])],
        ]];
    }

    /** Erster Lauf legt an, zweiter überspringt; neue Konten sind gesperrt, ohne Passwort, Rolle und Mails. */
    public function testImportAndRepeat(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pia');
        $imp   = static::getContainer()->get(CustomerImporter::class);

        self::assertSame(['verknuepft' => 1, 'neu' => 2, 'archiv' => 0, 'archiv_neu' => 1, 'vorhanden' => 0, 'nummer_belegt' => 0], $imp->import($t->getId(), self::proposal($pilot->getId()), 'altsystem-import'));
        $this->em->clear();
        self::assertSame(['verknuepft' => 0, 'neu' => 0, 'archiv' => 0, 'archiv_neu' => 0, 'vorhanden' => 4, 'nummer_belegt' => 0], $imp->import($t->getId(), self::proposal($pilot->getId()), 'altsystem-import'));

        $b = $this->em->find(AccountBilling::class, $pilot->getId());
        self::assertSame(['100', '100', BillingConst::ACCESS_PILOT, 'DE', '1980-01-02', '5.00'],
            [$b->getCustomerNumber(), $b->getLegacyCustomerNumber(), $b->getAccessType(), $b->getCountry(), $b->getBirthDate()->format('Y-m-d'), $b->getDiscountPct()]);

        $new = $this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $t->getId(), 'username' => 'kunde-200']);
        self::assertNotNull($new);
        self::assertTrue((bool) $new->getIslocked());
        self::assertNull($new->getPassword());
        self::assertCount(0, $new->getFunction());
        self::assertSame([0, 0], [(int) $new->getGetbookingmails(), (int) $new->getGetlicencemails()]);
        self::assertSame(BillingConst::ACCESS_NONE, $this->em->find(AccountBilling::class, $new->getId())->getAccessType());

        $firm = $this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $t->getId(), 'username' => 'kunde-300']);
        self::assertSame([null, 'Werft GmbH'], [$firm->getFirstname(), $firm->getLastname()]);
        self::assertNull($this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $t->getId(), 'username' => 'kunde-400']));

        $arch = $this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $t->getId(), 'username' => 'kunde-500']);
        self::assertTrue($arch->isDeleted(), 'Archivkonto ist gelöscht (nur Historie)');
        self::assertTrue((bool) $arch->getIslocked());
        self::assertSame('500', $this->em->find(AccountBilling::class, $arch->getId())->getLegacyCustomerNumber());
    }

    /** Archiv: Kundendaten an ein vorhandenes gelöschtes Konto; das Konto bleibt gelöscht. */
    public function testArchiveToDeletedAccount(): void
    {
        $t   = $this->createTenant();
        $old = $this->createUser($t, 'frueher');
        $old->markDeleted(null);
        $this->em->flush();
        $p = ['customers' => [['knr' => '700', 'status' => 'archiv', 'accountId' => $old->getId(), 'data' => self::data()]]];

        $stats = static::getContainer()->get(CustomerImporter::class)->import($t->getId(), $p, 'altsystem-import');
        self::assertSame([1, 0], [$stats['archiv'], $stats['archiv_neu']]);
        $this->em->clear();
        self::assertTrue($this->em->find(FresAccounts::class, $old->getId())->isDeleted());
        self::assertSame(BillingConst::ACCESS_NONE, $this->em->find(AccountBilling::class, $old->getId())->getAccessType());
    }

    /** Konten ohne Login brechen die Seiten der Benutzerverwaltung nicht, und anmelden können sie sich nicht. */
    public function testPagesStillWorkAndNoLogin(): void
    {
        $t     = $this->createTenant();
        $admin = $this->createUser($t, 'admin', ['ROLE_PILOT', 'ROLE_FI', 'ROLE_SYSTEM_ADMIN']);
        static::getContainer()->get(CustomerImporter::class)->import($t->getId(), self::proposal($admin->getId()), 'altsystem-import');

        $this->loginAs($admin);
        foreach (['/web/nutzer', '/web/buchungen', '/web/reservieren', '/web'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $path);
        }

        $this->client->request('GET', '/logout');
        $this->client->request('POST', '/login', ['_username' => 'kunde-200', '_password' => '', 'clientid' => $t->getId()], [], ['HTTP_ORIGIN' => 'http://localhost']);
        $this->client->request('GET', '/web');
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode(), 'Konto ohne Login darf nicht hineinkommen');
    }

    /** Konten ohne Login erscheinen in keiner Nutzer-/Mail-Auswahl, nur in der Ansicht "Kunden ohne Login". */
    public function testAccountsWithoutLoginAreHiddenFromLists(): void
    {
        $t     = $this->createTenant();
        $admin = $this->createUser($t, 'admin', ['ROLE_PILOT', 'ROLE_FI', 'ROLE_SYSTEM_ADMIN']);
        static::getContainer()->get(CustomerImporter::class)->import($t->getId(), self::proposal($admin->getId()), 'altsystem-import');
        $this->em->clear();
        $guest = $this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $t->getId(), 'username' => 'kunde-200']);
        $cid   = $t->getId();

        self::assertNotContains($guest->getId(), Users::GetAllUsersForListbox($this->em, $cid));
        self::assertNotContains($guest->getId(), Users::GetAllUsersForMailListbox($this->em, $cid, Users::const_Buchungsmail));
        self::assertNotContains($guest->getId(), array_column(Users::GetAllUsers($this->em, $cid), 'id'));
        self::assertSame([], Users::GetUserlistByMailadresses($this->em, 'gast@example.org', $cid));
        self::assertContains($admin->getId(), Users::GetAllUsersForListbox($this->em, $cid), 'Konto mit Login bleibt sichtbar');

        $this->loginAs($this->em->find(FresAccounts::class, $admin->getId()));
        foreach (['/web/nutzer', '/web/mailverteiler'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $path);
            self::assertStringNotContainsString('Werft GmbH', (string) $this->client->getResponse()->getContent(), $path);
        }
        $this->client->request('GET', '/web/nutzer?anzeige=kunden');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Werft GmbH', $html);
        self::assertStringContainsString('Kundennr. 200', $html);
        self::assertStringNotContainsString('Kundennr. 100', $html, 'Konto mit Login gehört nicht in die Kundenansicht');
    }

    /** Ein Konto eines anderen Mandanten wird abgelehnt, nichts wird angelegt. */
    public function testRejectsForeignAccount(): void
    {
        $t     = $this->createTenant();
        $other = $this->createUser($this->createTenant('Anderer Verein'), 'fremd');
        try {
            static::getContainer()->get(CustomerImporter::class)->import($t->getId(), self::proposal($other->getId()), 'altsystem-import');
            self::fail('Fremdes Konto wurde nicht erkannt.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('gehört nicht zu Mandant', $e->getMessage());
        }
        self::assertCount(0, $this->em->getRepository(AccountBilling::class)->findBy(['clientid' => $t->getId()]));
        self::assertNull($this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $t->getId(), 'username' => 'kunde-200']));
    }
}
