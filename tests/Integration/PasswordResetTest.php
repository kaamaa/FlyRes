<?php

namespace App\Tests\Integration;

use App\Entity\FresAccounts;
use App\Entity\FresApiToken;
use App\Entity\FresPasswordReset;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Mime\Email;

/** "Passwort vergessen" (src/Controller/PasswordResetController.php). */
final class PasswordResetTest extends DatabaseTestCase
{
    private const NEW_PASSWORD = 'Wolken über Rheinhessen';

    /** Eigene IP je Test: die Zaehler der Bremse liegen im Cache und ueberleben das Zurueckrollen. */
    private string $ip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ip = '10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
    }

    private function server(array $extra = []): array
    {
        return ['REMOTE_ADDR' => $this->ip, 'HTTP_ORIGIN' => 'http://localhost'] + $extra;
    }

    private function requestLink(string $client, string $username): string
    {
        $this->client->request('POST', '/web/passwort-vergessen', ['client' => $client, 'username' => $username], [], $this->server());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return (string) $this->client->getResponse()->getContent();
    }

    /** Link aus der zuletzt verschickten Reset-Mail. */
    private function linkFromMail(): string
    {
        $mails = array_values(array_filter(self::getMailerMessages(), fn ($m) => $m instanceof Email && str_contains((string) $m->getSubject(), 'zurücksetzen')));
        self::assertNotEmpty($mails, 'Reset-Mail verschickt');
        preg_match('~href="([^"]+/web/passwort-neu/[^"]+)"~', (string) end($mails)->getHtmlBody(), $m);
        self::assertNotEmpty($m, 'Link in der Mail');

        return html_entity_decode($m[1]);
    }

    private function openLink(string $link): void
    {
        $this->client->request('GET', parse_url($link, PHP_URL_PATH), [], [], $this->server());
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame('/web/passwort-neu', $this->client->getResponse()->headers->get('Location'));
        $this->client->request('GET', '/web/passwort-neu', [], [], $this->server());
    }

    private function submitNewPassword(string $pw, ?string $repeat = null): int
    {
        $this->client->request('POST', '/web/passwort-neu', ['password' => $pw, 'password_check' => $repeat ?? $pw], [], $this->server());

        return $this->client->getResponse()->getStatusCode();
    }

    private function passwordIs(FresAccounts $u, string $pw): bool
    {
        $this->em->clear();
        $this->em->getCache()?->evictEntityRegions();

        return static::getContainer()->get('security.user_password_hasher')
            ->isPasswordValid($this->em->find(FresAccounts::class, $u->getId()), $pw);
    }

    private function sentCount(): int
    {
        return count(array_filter(self::getMailerMessages(), fn ($m) => $m instanceof Email && str_contains((string) $m->getSubject(), 'zurücksetzen')));
    }

    // ------------------------------------------------------------------------

    public function testLoginPageLinksToForgotPassword(): void
    {
        $this->createTenant();
        $this->client->request('GET', '/login');
        self::assertStringContainsString('/web/passwort-vergessen', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/web/passwort-vergessen', [], [], $this->server());
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'ohne Anmeldung erreichbar');
    }

    public function testFullResetFlow(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $pilot = $this->createUser($t, 'pilot');
        $token = new FresApiToken($pilot, str_repeat('a', 64));
        $this->em->persist($token);
        $this->em->flush();

        $html = $this->requestLink('Fliegerclub', 'pilot');
        self::assertStringContainsString('Wenn es das Konto gibt', $html);
        self::assertSame(1, $this->sentCount());
        $mail = self::getMailerMessage();
        self::assertEmailAddressContains($mail, 'To', 'pilot@example.com');

        $link = $this->linkFromMail();
        self::assertStringStartsWith('https://flyres.flugschule-worms.de/web/passwort-neu/', $link, 'feste Adresse');
        $plain = basename(parse_url($link, PHP_URL_PATH));
        self::assertNull($this->em->getRepository(FresPasswordReset::class)->findOneBy(['tokenHash' => $plain]), 'Link nicht im Klartext gespeichert');

        $this->openLink($link);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('data-pw-strength', (string) $this->client->getResponse()->getContent());

        // Zu schwach / nicht gleich -> bleibt beim alten Passwort
        self::assertSame(200, $this->submitNewPassword('Sommer2026!'));
        self::assertStringContainsString('leicht zu erraten', html_entity_decode((string) $this->client->getResponse()->getContent()));
        self::assertSame(200, $this->submitNewPassword(self::NEW_PASSWORD, 'anders'));
        self::assertTrue($this->passwordIs($pilot, self::PASSWORD));

        // Gutes Passwort
        self::assertSame(200, $this->submitNewPassword(self::NEW_PASSWORD));
        self::assertStringContainsString('Dein neues Passwort ist gespeichert', (string) $this->client->getResponse()->getContent());
        self::assertTrue($this->passwordIs($pilot, self::NEW_PASSWORD));
        self::assertSame(0, $this->em->getRepository(FresApiToken::class)->count(['user' => $pilot->getId()]), 'App-Tokens abgemeldet');

        $changed = array_filter(self::getMailerMessages(), fn ($m) => str_contains((string) $m->getSubject(), 'wurde geändert'));
        self::assertCount(1, $changed, 'Info-Mail ueber die Aenderung');

        // Link ein zweites Mal -> ungueltig
        $this->client->request('GET', parse_url($link, PHP_URL_PATH), [], [], $this->server());
        $this->client->followRedirect();
        self::assertSame(410, $this->client->getResponse()->getStatusCode());
    }

    public function testSameAnswerButNoMailForUnknownLockedInactiveOrMailless(): void
    {
        $t      = $this->createTenant('Fliegerclub');
        $locked = $this->createUser($t, 'gesperrt');
        $locked->setIslocked(true);
        $nomail = $this->createUser($t, 'ohnemail');
        $nomail->setEmail('');
        $this->em->flush();
        $inactive = $this->createTenant('Ruhend');
        $this->createUser($inactive, 'schlaefer');
        $inactive->setActive(false);
        $this->em->flush();

        $known = $this->requestLink('Fliegerclub', 'gibtsnicht');
        foreach ([['Fliegerclub', 'gesperrt'], ['Fliegerclub', 'ohnemail'], ['Ruhend', 'schlaefer'], ['Unbekannt', 'pilot']] as [$c, $u]) {
            $html = $this->requestLink($c, $u);
            self::assertStringContainsString('Wenn es das Konto gibt', $html, "$c/$u");
        }
        self::assertStringContainsString('Wenn es das Konto gibt', $known);
        self::assertSame(0, $this->sentCount());
        self::assertSame(0, $this->em->getRepository(FresPasswordReset::class)->count([]));
    }

    public function testExpiredLinkIsRejected(): void
    {
        $t     = $this->createTenant('Fliegerclub');
        $pilot = $this->createUser($t, 'pilot');
        $this->requestLink('Fliegerclub', 'pilot');
        $link = $this->linkFromMail();
        $this->em->getConnection()->executeStatement('UPDATE fres_password_reset SET expires_at = NOW() - INTERVAL 1 MINUTE');

        $this->openLink($link);
        self::assertSame(410, $this->client->getResponse()->getStatusCode());
        self::assertSame(410, $this->submitNewPassword(self::NEW_PASSWORD));
        self::assertTrue($this->passwordIs($pilot, self::PASSWORD));
    }

    public function testNewPasswordInvalidatesOtherLinks(): void
    {
        $t = $this->createTenant('Fliegerclub');
        $this->createUser($t, 'pilot');
        $this->requestLink('Fliegerclub', 'pilot');
        $first = $this->linkFromMail();
        $this->requestLink('Fliegerclub', 'pilot');
        $second = $this->linkFromMail();
        self::assertNotSame($first, $second);

        $this->openLink($second);
        $this->submitNewPassword(self::NEW_PASSWORD);

        $this->openLink($first);
        self::assertSame(410, $this->client->getResponse()->getStatusCode());
    }

    public function testResetPageWithoutLinkIsRejected(): void
    {
        $this->client->request('GET', '/web/passwort-neu', [], [], $this->server());
        self::assertSame(410, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/web/passwort-neu/' . str_repeat('x', 43), [], [], $this->server());
        $this->client->followRedirect();
        self::assertSame(410, $this->client->getResponse()->getStatusCode());
    }

    public function testThrottlePerAccount(): void
    {
        $t = $this->createTenant('Fliegerclub');
        $this->createUser($t, 'pilot');

        // Mail-Zaehler sieht nur die jeweils letzte Anfrage
        for ($i = 1; $i <= 3; $i++) {
            $this->requestLink('Fliegerclub', 'pilot');
            self::assertSame(1, $this->sentCount(), "Anforderung $i");
        }
        $html = $this->requestLink('Fliegerclub', 'pilot');

        self::assertStringContainsString('mehrere Links angefordert', $html);
        self::assertSame(0, $this->sentCount(), '4. Anforderung ohne Mail');
    }

    public function testForgedHostHeaderDoesNotChangeLink(): void
    {
        $t = $this->createTenant('Fliegerclub');
        $this->createUser($t, 'pilot');
        // Angreifer schickt Host UND passenden Origin (sonst greift schon der CSRF-Schutz)
        $this->client->request('POST', 'http://angreifer.example/web/passwort-vergessen', ['client' => 'Fliegerclub', 'username' => 'pilot'], [],
            ['REMOTE_ADDR' => $this->ip, 'HTTP_ORIGIN' => 'http://angreifer.example']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        self::assertStringStartsWith('https://flyres.flugschule-worms.de/', $this->linkFromMail());
    }

    public function testCrossSiteFormPostIsBlocked(): void
    {
        $t = $this->createTenant('Fliegerclub');
        $this->createUser($t, 'pilot');
        $this->client->request('POST', '/web/passwort-vergessen', ['client' => 'Fliegerclub', 'username' => 'pilot'], [], ['REMOTE_ADDR' => $this->ip, 'HTTP_ORIGIN' => 'https://boese.example']);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame(0, $this->sentCount());
    }
}
