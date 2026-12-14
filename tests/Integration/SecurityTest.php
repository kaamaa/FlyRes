<?php

namespace App\Tests\Integration;

use App\Entity\FresClient;
use App\Entity\FresLicencetype;
use App\Tests\DatabaseTestCase;

/**
 * Sicherheits-Paket 1 (2026-12-14): Brute-Force-Bremse der JSON-Logins, Schutz hoeher berechtigter
 * Konten, Sicherheits-Header, deaktivierte Mandanten, globale Lizenztypen.
 */
final class SecurityTest extends DatabaseTestCase
{
    /** Eigene IP je Test: Die Zaehler der Bremse liegen im Cache und ueberleben das Zurueckrollen. */
    private string $ip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ip = '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
    }

    private function jsonLogin(string $path, string $username, string $password, string $client): array
    {
        $this->client->request('POST', $path, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR'  => $this->ip,
        ], json_encode(['username' => $username, 'password' => $password, 'client' => $client]));
        $r = $this->client->getResponse();

        return [$r->getStatusCode(), json_decode((string) $r->getContent(), true)];
    }

    /** Formular-POST wie aus dem Browser (gleiche Herkunft, sonst greift der CSRF-Schutz). */
    private function post(string $path, array $fields): int
    {
        $this->client->request('POST', $path, $fields, [], ['HTTP_ORIGIN' => 'http://localhost']);

        return $this->client->getResponse()->getStatusCode();
    }

    private function get(string $path): int
    {
        $this->client->request('GET', $path);

        return $this->client->getResponse()->getStatusCode();
    }

    // ------------------------------------------------- 1. Brute-Force-Bremse

    public function testApiLoginIsThrottledAfterFiveFailures(): void
    {
        $t = $this->createTenant('Bremsverein');
        $this->createUser($t, 'pilot');

        for ($i = 1; $i <= 5; $i++) {
            self::assertSame(401, $this->jsonLogin('/api/login', 'pilot', 'falsch' . $i, 'Bremsverein')[0], "Versuch $i");
        }
        [$status, $body] = $this->jsonLogin('/api/login', 'pilot', self::PASSWORD, 'Bremsverein');

        self::assertSame(429, $status, 'Auch das richtige Passwort wird nach 5 Fehlversuchen gebremst');
        self::assertSame('too_many_attempts', $body['error']);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
    }

    public function testApiVerifyIsThrottledAfterFiveFailures(): void
    {
        $t = $this->createTenant('Bremsverein');
        $this->createUser($t, 'pilot');

        for ($i = 1; $i <= 5; $i++) {
            $this->jsonLogin('/api/verify', 'pilot', 'falsch' . $i, 'Bremsverein');
        }
        self::assertSame(429, $this->jsonLogin('/api/verify', 'pilot', self::PASSWORD, 'Bremsverein')[0]);
    }

    public function testSuccessfulLoginResetsCounter(): void
    {
        $t = $this->createTenant('Bremsverein');
        $this->createUser($t, 'pilot');

        for ($i = 1; $i <= 4; $i++) {
            $this->jsonLogin('/api/verify', 'pilot', 'falsch', 'Bremsverein');
        }
        self::assertSame(200, $this->jsonLogin('/api/verify', 'pilot', self::PASSWORD, 'Bremsverein')[0]);
        for ($i = 1; $i <= 4; $i++) {
            self::assertSame(401, $this->jsonLogin('/api/verify', 'pilot', 'falsch', 'Bremsverein')[0], "nach Reset, Versuch $i");
        }
    }

    public function testThrottleIsPerUserSoOthersCanStillLogIn(): void
    {
        $t = $this->createTenant('Bremsverein');
        $this->createUser($t, 'opfer');
        $this->createUser($t, 'kollege');

        for ($i = 1; $i <= 5; $i++) {
            $this->jsonLogin('/api/verify', 'opfer', 'falsch', 'Bremsverein');
        }
        self::assertSame(200, $this->jsonLogin('/api/verify', 'kollege', self::PASSWORD, 'Bremsverein')[0]);
    }

    // ---------------------------------- 2. Konten mit hoeheren Rechten schuetzen

    public function testSystemAdminCannotTouchGlobalAdmin(): void
    {
        $t      = $this->createTenant();
        $global = $this->createUser($t, 'global', ['ROLE_PILOT', 'ROLE_GLOBAL_ADMIN']);
        $sys    = $this->createUser($t, 'sysadmin', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $pilot  = $this->createUser($t, 'pilot');
        $this->loginAs($sys);

        self::assertSame(403, $this->get('/web/nutzer/' . $global->getId()), 'Bearbeiten-Formular');
        self::assertSame(403, $this->post('/web/nutzer/speichern', [
            'id' => $global->getId(), 'firstname' => 'X', 'lastname' => 'Y', 'username' => 'global',
            'email' => 'global@example.com', 'password' => 'Uebernommen-1', 'password_check' => 'Uebernommen-1',
        ]), 'Speichern mit neuem Passwort');
        self::assertSame(403, $this->post('/web/nutzer/loeschen', ['id' => $global->getId()]), 'Loeschen');

        $reloaded = $this->reloadUser($global->getId());
        self::assertFalse($reloaded->isDeleted(), 'Global-Admin nicht geloescht');
        self::assertTrue(static::getContainer()->get('security.user_password_hasher')->isPasswordValid($reloaded, self::PASSWORD),
            'Passwort unveraendert');

        // Normale Konten bleiben bearbeitbar
        self::assertSame(200, $this->get('/web/nutzer/' . $pilot->getId()));
        $this->client->request('GET', '/web/nutzer');
        self::assertStringNotContainsString('/web/nutzer/' . $global->getId() . '"', (string) $this->client->getResponse()->getContent(),
            'Kein Bearbeiten-Link auf den Global-Admin in der Liste');
    }

    public function testGlobalAdminCanEditGlobalAdmin(): void
    {
        $t  = $this->createTenant();
        $g1 = $this->createUser($t, 'global1', ['ROLE_PILOT', 'ROLE_GLOBAL_ADMIN']);
        $g2 = $this->createUser($t, 'global2', ['ROLE_PILOT', 'ROLE_GLOBAL_ADMIN']);
        $this->loginAs($g1);

        self::assertSame(200, $this->get('/web/nutzer/' . $g2->getId()));
    }

    // ------------------------------------------------------ 3. Sicherheits-Header

    public function testSecurityHeadersAreSet(): void
    {
        $this->createTenant();
        $this->client->request('GET', '/login');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $h = $this->client->getResponse()->headers;

        self::assertStringContainsString("frame-ancestors 'self' https://www.flugschule-worms.de", (string) $h->get('Content-Security-Policy'));
        self::assertSame('nosniff', $h->get('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $h->get('Referrer-Policy'));
    }

    // ---------------------------------------------------- 4. deaktivierter Mandant

    public function testUsersOfDeactivatedTenantCannotLogIn(): void
    {
        $t = $this->createTenant('Ruhend');
        $this->createUser($t, 'pilot');
        self::assertSame(200, $this->jsonLogin('/api/verify', 'pilot', self::PASSWORD, 'Ruhend')[0], 'aktiv: geht');

        $this->deactivate($t);

        self::assertSame(403, $this->jsonLogin('/api/verify', 'pilot', self::PASSWORD, 'Ruhend')[0], '/api/verify');
        self::assertSame(403, $this->jsonLogin('/api/login', 'pilot', self::PASSWORD, 'Ruhend')[0], '/api/login');
    }

    public function testRunningSessionEndsWhenTenantIsDeactivated(): void
    {
        $t     = $this->createTenant('Ruhend');
        $pilot = $this->createUser($t, 'pilot');
        $this->loginAs($pilot);
        self::assertSame(200, $this->get('/api/me'), 'Sitzung laeuft');

        $this->deactivate($t);

        self::assertSame(401, $this->get('/api/me'), 'Sitzung endet');
    }

    // ------------------------------------------------------- 5. globale Lizenztypen

    public function testOnlyGlobalAdminMaintainsLicenceTypes(): void
    {
        $t      = $this->createTenant();
        $sys    = $this->createUser($t, 'sysadmin', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']);
        $global = $this->createUser($t, 'global', ['ROLE_PILOT', 'ROLE_GLOBAL_ADMIN']);
        $type   = new FresLicencetype();
        $type->setCategoryid(1);
        $type->setCategoryname('Lizenz');
        $type->setLongname('PPL(A)');
        $type->setDescription('Privatpilot');
        $type->setStatus('0');
        $this->em->persist($type);
        $this->em->flush();

        $this->loginAs($sys);
        self::assertSame(200, $this->get('/web/lizenztypen'), 'Ansehen bleibt erlaubt');
        self::assertSame(403, $this->get('/web/lizenztyp/neu'));
        self::assertSame(403, $this->get('/web/lizenztyp/' . $type->getId()));
        self::assertSame(403, $this->get('/web/lizenztypen/nutzung'));
        self::assertSame(403, $this->post('/web/lizenztyp/speichern', [
            'id' => $type->getId(), 'longname' => 'Umbenannt', 'categoryname' => 'Lizenz', 'categoryid' => 1, 'description' => 'x',
        ]));
        $this->em->clear();
        self::assertSame('PPL(A)', $this->em->find(FresLicencetype::class, $type->getId())->getLongname());

        $this->loginAs($global);
        self::assertSame(200, $this->get('/web/lizenztyp/neu'));
        self::assertSame(200, $this->get('/web/lizenztypen/nutzung'));
    }

    // -------------------------------------------------------------- Passwortregeln

    public function testWeakPasswordIsRejectedStrongAccepted(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $pilot = $this->createUser($t, 'pilot');
        $this->loginAs($pilot);
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $form = fn (string $pw) => [
            'firstname' => 'Paula', 'lastname' => 'Pilotin', 'email' => 'pilot@example.com',
            'password' => $pw, 'password_check' => $pw,
        ];

        foreach (['Sommer2026!', 'Fliegerclub-1', 'Paula12345'] as $weak) {
            self::assertSame(200, $this->post('/web/meine-daten/speichern', $form($weak)), $weak);
            self::assertMatchesRegularExpression('/leicht zu erraten|eigenen Daten/', html_entity_decode((string) $this->client->getResponse()->getContent()), $weak);
            self::assertTrue($hasher->isPasswordValid($this->reloadUser($pilot->getId()), self::PASSWORD),
                "$weak darf nicht gespeichert werden");
        }

        $this->post('/web/meine-daten/speichern', $form('Wolken über Rheinhessen'));
        self::assertTrue($hasher->isPasswordValid($this->reloadUser($pilot->getId()), 'Wolken über Rheinhessen'));
    }

    public function testPasswordFieldCarriesStrengthMeterConfig(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $pilot = $this->createUser($t, 'pilot');
        $this->loginAs($pilot);
        $this->client->request('GET', '/web/meine-daten');
        $html = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('data-pw-strength', $html);
        self::assertStringContainsString('Fliegerclub', $html, 'Vereinsname fuer die Anzeige');
        self::assertStringContainsString('password-strength.js', $html);
    }

    /** Frisch aus der DB (am Second-Level-Cache vorbei). */
    private function reloadUser(int $id): \App\Entity\FresAccounts
    {
        $this->em->clear();
        $this->em->getCache()?->evictEntityRegions();

        return $this->em->find(\App\Entity\FresAccounts::class, $id);
    }

    private function deactivate(FresClient $t): void
    {
        $this->em->getConnection()->executeStatement('UPDATE FRes_client SET active = 0 WHERE id = ?', [$t->getId()]);
        $this->em->clear();
        $this->em->getCache()?->evictEntityRegions();
    }
}
