<?php

namespace App\Tests\Integration;

use App\Entity\FresAccounts;
use App\Entity\FresPasswordReset;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Mime\Email;

/** Neue Nutzer per Einladungslink (Nutzerverwaltung) – oder wie bisher mit direkt vergebenem Passwort. */
final class UserInviteTest extends DatabaseTestCase
{
    private const NEW_PASSWORD = 'Wolken über Rheinhessen';

    private string $ip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ip = '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
    }

    private function server(): array
    {
        return ['REMOTE_ADDR' => $this->ip, 'HTTP_ORIGIN' => 'http://localhost'];
    }

    private function saveUser(array $fields): int
    {
        $this->client->request('POST', '/web/nutzer/speichern', $fields + [
            'id' => 0, 'firstname' => 'Neu', 'lastname' => 'Pilotin', 'username' => 'neupilotin', 'email' => 'neupilotin@example.com',
        ], [], $this->server());

        return $this->client->getResponse()->getStatusCode();
    }

    private function user(string $username): ?FresAccounts
    {
        $this->em->clear();
        $this->em->getCache()?->evictEntityRegions();

        return $this->em->getRepository(FresAccounts::class)->findOneBy(['username' => $username]);
    }

    /** @return list<Email> */
    private function mails(string $subjectPart): array
    {
        return array_values(array_filter(self::getMailerMessages(), fn ($m) => $m instanceof Email && str_contains((string) $m->getSubject(), $subjectPart)));
    }

    private function linkFrom(Email $mail): string
    {
        preg_match('~href="[^"]*(/web/passwort-neu/[^"]+)"~', (string) $mail->getHtmlBody(), $m);
        self::assertNotEmpty($m, 'Link in der Mail');

        return html_entity_decode($m[1]);
    }

    private function verify(string $username, string $password, string $client): int
    {
        $this->client->request('POST', '/api/verify', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $this->ip],
            json_encode(['username' => $username, 'password' => $password, 'client' => $client]));

        return $this->client->getResponse()->getStatusCode();
    }

    // ------------------------------------------------------------------------

    public function testNewUserByInviteSetsOwnPassword(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $admin = $this->createUser($t, 'chef', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $this->loginAs($admin);

        self::assertSame(302, $this->saveUser(['pw_mode' => 'invite']));
        $invites = $this->mails('Willkommen');
        self::assertCount(1, $invites, 'Einladungsmail');
        self::assertEmailAddressContains($invites[0], 'To', 'neupilotin@example.com');
        self::assertStringContainsString('neupilotin', (string) $invites[0]->getHtmlBody(), 'Benutzername in der Mail');
        self::assertStringContainsString('Fliegerclub', (string) $invites[0]->getHtmlBody(), 'Verein in der Mail');
        $link = $this->linkFrom($invites[0]);

        $new = $this->user('neupilotin');
        self::assertSame('', $new->getPassword(), 'noch kein Passwort');
        $row = $this->em->getRepository(FresPasswordReset::class)->findOneBy(['user' => $new->getId()]);
        self::assertSame('invite', $row->getPurpose());
        self::assertGreaterThan(new \DateTimeImmutable('+6 days'), $row->getExpiresAt(), '7 Tage gueltig');

        // Liste zeigt Hinweis und Bestaetigung
        $this->client->followRedirect();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Einladung offen', $html);
        self::assertStringContainsString('unterwegs', $html);

        // Anmelden geht noch nicht
        self::assertSame(401, $this->verify('neupilotin', 'irgendwas-geraten', 'Fliegerclub'));

        // Link oeffnen (eigene Sitzung wie der neue Nutzer)
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link, [], [], $this->server());
        $this->client->followRedirect();
        self::assertStringContainsString('Willkommen bei FlyRes', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/web/passwort-neu', ['password' => self::NEW_PASSWORD, 'password_check' => self::NEW_PASSWORD], [], $this->server());
        self::assertStringContainsString('willkommen an Bord', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $this->mails('wurde geändert'), 'keine "Passwort geaendert"-Mail beim ersten Passwort');

        self::assertSame(200, $this->verify('neupilotin', self::NEW_PASSWORD, 'Fliegerclub'));
        $this->loginAs($admin);
        $this->client->request('GET', '/web/nutzer');
        self::assertStringNotContainsString('Einladung offen', (string) $this->client->getResponse()->getContent());
    }

    public function testNewUserWithDirectPasswordStillWorks(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $admin = $this->createUser($t, 'chef', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $this->loginAs($admin);

        self::assertSame(302, $this->saveUser(['pw_mode' => 'set', 'password' => self::NEW_PASSWORD, 'password_check' => self::NEW_PASSWORD]));
        self::assertCount(0, $this->mails('Willkommen'));
        self::assertSame(200, $this->verify('neupilotin', self::NEW_PASSWORD, 'Fliegerclub'));
    }

    public function testOldFormWithoutModeAndPasswordMeansSet(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $admin = $this->createUser($t, 'chef', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $this->loginAs($admin);

        self::assertSame(302, $this->saveUser(['password' => self::NEW_PASSWORD, 'password_check' => self::NEW_PASSWORD]));
        self::assertSame(200, $this->verify('neupilotin', self::NEW_PASSWORD, 'Fliegerclub'));
    }

    public function testInviteNeedsSingleValidMailAndUnlockedAccount(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $admin = $this->createUser($t, 'chef', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $this->loginAs($admin);

        self::assertSame(200, $this->saveUser(['pw_mode' => 'invite', 'email' => 'a@example.com,b@example.com']));
        self::assertStringContainsString('genau eine gültige Mailadresse', html_entity_decode((string) $this->client->getResponse()->getContent()));
        self::assertSame(200, $this->saveUser(['pw_mode' => 'invite', 'islocked' => '1']));
        self::assertStringContainsString('gesperrtes Konto', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->user('neupilotin'), 'nicht gespeichert');
    }

    public function testLinkForExistingUserKeepsOldPasswordUntilUsed(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $admin = $this->createUser($t, 'chef', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $pilot = $this->createUser($t, 'pilot');
        $this->loginAs($admin);

        self::assertSame(302, $this->saveUser([
            'id' => $pilot->getId(), 'username' => 'pilot', 'email' => 'pilot@example.com', 'firstname' => 'Pilot', 'lastname' => 'Test',
            'pw_mode' => 'invite',
        ]));
        $mail = $this->mails('leg dein Passwort fest');
        self::assertCount(1, $mail);
        self::assertStringContainsString('neues Passwort', (string) $mail[0]->getHtmlBody(), 'Text fuer bestehendes Konto');
        self::assertSame(200, $this->verify('pilot', self::PASSWORD, 'Fliegerclub'), 'altes Passwort gilt weiter');

        // Direkt gesetztes Passwort entwertet die offene Einladung
        $link = $this->linkFrom($mail[0]);
        $this->saveUser([
            'id' => $pilot->getId(), 'username' => 'pilot', 'email' => 'pilot@example.com', 'firstname' => 'Pilot', 'lastname' => 'Test',
            'pw_mode' => 'set', 'password' => self::NEW_PASSWORD, 'password_check' => self::NEW_PASSWORD,
        ]);
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link, [], [], $this->server());
        $this->client->followRedirect();
        self::assertSame(410, $this->client->getResponse()->getStatusCode());
    }

    public function testKeepLeavesPasswordAlone(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $admin = $this->createUser($t, 'chef', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $pilot = $this->createUser($t, 'pilot');
        $this->loginAs($admin);

        self::assertSame(302, $this->saveUser([
            'id' => $pilot->getId(), 'username' => 'pilot', 'email' => 'pilot@example.com', 'firstname' => 'Pilot', 'lastname' => 'Test',
            'pw_mode' => 'keep',
        ]));
        self::assertCount(0, self::getMailerMessages());
        self::assertSame(200, $this->verify('pilot', self::PASSWORD, 'Fliegerclub'));
    }
}
