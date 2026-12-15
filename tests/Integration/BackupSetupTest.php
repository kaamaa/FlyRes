<?php

namespace App\Tests\Integration;

use App\Backup\BackupCrypto;
use App\Backup\BackupSettings;
use App\Backup\DropboxApi;
use App\Tests\Backup\FakeDropboxApi;
use App\Tests\DatabaseTestCase;

/** Einrichtung im System-Bereich: Schluessel erzeugen, Dropbox verbinden/trennen. */
final class BackupSetupTest extends DatabaseTestCase
{
    private const ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    private function globalAdmin(): void
    {
        $t = $this->createTenant('Backupschule');
        $this->loginAs($this->createUser($t, 'global', ['ROLE_PILOT', 'ROLE_GLOBAL_ADMIN']));
    }

    private function settings(): BackupSettings
    {
        return static::getContainer()->get(BackupSettings::class);
    }

    private function fake(): FakeDropboxApi
    {
        return static::getContainer()->get(DropboxApi::class);
    }

    public function testSetupIsGlobalAdminOnly(): void
    {
        $t = $this->createTenant('Backupschule');
        $this->loginAs($this->createUser($t, 'sys', ['ROLE_PILOT', 'ROLE_SYSTEM_ADMIN']));
        foreach (['schluessel', 'schluessel-aus', 'dropbox-verbinden', 'dropbox-trennen'] as $action) {
            $this->client->request('POST', '/web/system/backup/' . $action, ['app_key' => 'abcdefgh12'], [], self::ORIGIN);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $action);
        }
        $this->client->request('GET', '/web/system/backup/dropbox-verbunden?state=x&code=y');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame('', $this->settings()->publicKey());
    }

    public function testKeyIsShownOnceAndOnlyThePublicPartIsStored(): void
    {
        $this->globalAdmin();
        $this->client->request('POST', '/web/system/backup/schluessel', [], [], self::ORIGIN);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $secret = trim($this->client->getCrawler()->filter('#bk_secret')->text());

        $public = $this->settings()->publicKey();
        self::assertNotSame('', $public);
        $stored = static::getContainer()->get('doctrine.dbal.default_connection')->fetchFirstColumn('SELECT value FROM fres_setting');
        foreach ($stored as $v) {
            self::assertStringNotContainsString($secret, (string) $v, 'geheimer Schluessel nie in der DB');
        }

        // Was mit dem gespeicherten Schloss verschlossen wird, oeffnet der angezeigte Schluessel
        $in = tempnam(sys_get_temp_dir(), 'k');
        $enc = tempnam(sys_get_temp_dir(), 'k');
        $out = tempnam(sys_get_temp_dir(), 'k');
        file_put_contents($in, 'Probe');
        BackupCrypto::encryptFile($in, $enc, $public);
        BackupCrypto::decryptFile($enc, $out, $secret);
        self::assertSame('Probe', file_get_contents($out));
        array_map('unlink', [$in, $enc, $out]);

        // Tab zeigt "eingerichtet", aber nie den geheimen Schluessel
        $this->client->request('GET', '/web/system?tab=backup');
        self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Schlüssel-Kennung', (string) $this->client->getResponse()->getContent());
    }

    public function testExistingKeyIsOnlyReplacedWithConfirmation(): void
    {
        $this->globalAdmin();
        $this->client->request('POST', '/web/system/backup/schluessel', [], [], self::ORIGIN);
        $first = $this->settings()->publicKey();

        $this->client->request('POST', '/web/system/backup/schluessel', [], [], self::ORIGIN);
        self::assertResponseRedirects('/web/system?tab=backup');
        self::assertSame($first, $this->settings()->publicKey(), 'ohne Haken nichts ersetzt');

        $this->client->request('POST', '/web/system/backup/schluessel', ['replace' => '1'], [], self::ORIGIN);
        self::assertResponseIsSuccessful();
        self::assertNotSame($first, $this->settings()->publicKey());
        self::assertStringContainsString('nur mit dem <b>alten</b> Schlüssel', (string) $this->client->getResponse()->getContent());
    }

    public function testConnectSendsToDropboxWithPkceAndPublicRedirect(): void
    {
        $this->globalAdmin();
        $this->client->request('POST', '/web/system/backup/dropbox-verbinden', ['app_key' => 'Falsch!'], [], self::ORIGIN);
        self::assertResponseRedirects('/web/system?tab=backup');

        $this->client->request('POST', '/web/system/backup/dropbox-verbinden', ['app_key' => 'abc123def456'], [], self::ORIGIN);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://www.dropbox.com/oauth2/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        self::assertSame('abc123def456', $q['client_id']);
        self::assertSame('offline', $q['token_access_type']);
        self::assertSame('S256', $q['code_challenge_method']);
        self::assertNotEmpty($q['state']);
        $public = static::getContainer()->getParameter('app.public_url');
        self::assertSame(rtrim($public, '/') . '/web/system/backup/dropbox-verbunden', $q['redirect_uri'], 'nie der Host-Header');
    }

    public function testConnectIsOneClickWithBuiltInAppKey(): void
    {
        $this->globalAdmin();
        $this->client->request('GET', '/web/system?tab=backup');
        self::assertSelectorNotExists('input[name=app_key]');

        $this->client->request('POST', '/web/system/backup/dropbox-verbinden', [], [], self::ORIGIN);
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $q);
        self::assertSame(BackupSettings::DROPBOX_APP_KEY, $q['client_id']);
    }

    public function testEncryptionCanBeSwitchedOff(): void
    {
        $this->globalAdmin();
        $this->client->request('POST', '/web/system/backup/schluessel', [], [], self::ORIGIN);
        self::assertNotSame('', $this->settings()->publicKey());

        $this->client->request('POST', '/web/system/backup/schluessel-aus', [], [], self::ORIGIN);
        self::assertResponseRedirects('/web/system?tab=backup');
        self::assertSame('', $this->settings()->publicKey());
    }

    public function testCallbackStoresConnectionOnlyForMatchingState(): void
    {
        $this->globalAdmin();
        $this->client->request('POST', '/web/system/backup/dropbox-verbinden', ['app_key' => 'abc123def456'], [], self::ORIGIN);
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $q);

        // fremder state -> nichts gespeichert, und der offene Vorgang ist verbraucht
        $this->client->request('GET', '/web/system/backup/dropbox-verbunden?state=falsch&code=c1');
        self::assertResponseRedirects('/web/system?tab=backup');
        self::assertSame('', $this->settings()->dropboxRefreshToken());
        $this->client->request('GET', '/web/system/backup/dropbox-verbunden?state=' . $q['state'] . '&code=c1');
        self::assertSame('', $this->settings()->dropboxRefreshToken(), 'state nur einmal gueltig');

        // neuer Versuch, passender state
        $this->client->request('POST', '/web/system/backup/dropbox-verbinden', ['app_key' => 'abc123def456'], [], self::ORIGIN);
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $q);
        $this->client->request('GET', '/web/system/backup/dropbox-verbunden?state=' . $q['state'] . '&code=c2');
        self::assertResponseRedirects('/web/system?tab=backup');
        self::assertSame('refresh-c2', $this->settings()->dropboxRefreshToken());
        self::assertSame('abc123def456', $this->settings()->dropboxAppKey());
        self::assertSame('Flugschule Test (dropbox@example.com)', $this->settings()->dropboxAccount());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.fr-msg.ok', 'Dropbox ist verbunden');
        self::assertStringContainsString('Flugschule Test (dropbox@example.com)', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('form[action$="dropbox-trennen"]');
    }

    public function testCancelAtDropboxChangesNothing(): void
    {
        $this->globalAdmin();
        $this->client->request('POST', '/web/system/backup/dropbox-verbinden', ['app_key' => 'abc123def456'], [], self::ORIGIN);
        $this->client->request('GET', '/web/system/backup/dropbox-verbunden?error=access_denied');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.fr-msg.err', 'abgebrochen');
        self::assertSame('', $this->settings()->dropboxRefreshToken());
    }

    public function testDisconnectRevokesAndKeepsAppKey(): void
    {
        $this->globalAdmin();
        $this->settings()->setDropbox('abc123def456', 'refresh-x', 'Konto', 'test');

        $this->client->request('POST', '/web/system/backup/dropbox-trennen', [], [], self::ORIGIN);
        self::assertResponseRedirects('/web/system?tab=backup');
        self::assertSame('', $this->settings()->dropboxRefreshToken());
        self::assertSame('abc123def456', $this->settings()->dropboxAppKey());
        self::assertNotEmpty(array_filter($this->fake()->calls, fn ($c) => str_ends_with($c['url'], '/auth/token/revoke')));
    }
}
