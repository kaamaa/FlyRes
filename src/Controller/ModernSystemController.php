<?php

namespace App\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * System-Diagnose fuer System-Administratoren (nur ROLE_SYSTEM_ADMIN).
 *
 * Bewusst eigener Controller (kein Mischen in ModernPreviewController), nutzt
 * aber dasselbe modern/layout.html.twig. Zeigt Laufzeit-Fakten zu PHP, OPcache,
 * APCu, Doctrine-Cache und Datenbank – also genau das, was zur Beurteilung von
 * "ist das Caching optimal?" gebraucht wird. phpinfo() laeuft ueber eine eigene
 * Route in einem iframe (eigenes <html>, darf das Layout nicht stoeren).
 */
class ModernSystemController extends AbstractController
{
    /** Diagnose-Uebersicht. */
    public function system(Request $request, EntityManagerInterface $em, \App\Service\LicenceTypeUsageProvider $lictypeUsage,
        \App\Backup\BackupSettings $backupSettings, \App\Backup\BackupLog $backupLog,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%app.public_url%')] string $publicUrl): Response
    {
        $controllerStart = microtime(true);   // fuer die Zeitmessung: Zeit bis hierher = Grundlast
        // Die komplette Diagnose ist ausschliesslich fuer Global-System-Admins.
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $allowed = ['system', 'db', 'backup', 'audit', 'lictype', 'error', 'mail', 'phpinfo'];
        $tab = (string) $request->query->get('tab', 'system');
        if (!in_array($tab, $allowed, true)) {
            $tab = 'system';
        }

        return $this->render('modern/system.html.twig', [
            'tab'          => $tab,
            'php'          => $this->collectPhp(),
            'opcache'      => $this->collectOpcache(),
            'apcu'         => $this->collectApcu(),
            'doctrine'     => $this->collectDoctrineCache($em),
            'deprecations' => $tab === 'system'  ? $this->readDeprecations()    : null,
            'timing'       => $tab === 'system'  ? $this->collectTiming($request, $em, $controllerStart) : null,
            'db'           => $tab === 'db'       ? $this->collectDatabase($em)  : null,
            'lictype'      => $tab === 'lictype'  ? $lictypeUsage->usage()       : null,
            'audit'        => $tab === 'audit'    ? $this->readAuditLog()        : null,
            'errors'       => $tab === 'error'    ? $this->readErrorLog()        : null,
            'maillog'      => $tab === 'mail'     ? $this->readMailLog()         : null,
            'backup'       => $tab === 'backup'   ? $this->collectBackup($backupSettings, $backupLog, $publicUrl) : null,
        ]);
    }

    /**
     * Einstellungen der Backup-Meldungen speichern (Reiter "Backup"). Nur Global-Admin.
     * POST -> CsrfOriginSubscriber.
     */
    public function backupSettingsSave(Request $request, \App\Backup\BackupSettings $settings, \App\Service\AuditLogger $audit): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $mail   = (string) $request->request->get('report_mail', '');
        $mode   = (string) $request->request->get('report_mode', '');
        $errors = $request->request->getBoolean('report_errors');
        $errs   = $settings->save($mail, $mode, $errors, $this->getUser()?->getUserIdentifier());

        if ($errs) {
            foreach ($errs as $e) {
                $this->addFlash('err', $e);
            }
        } else {
            $audit->log('backup.settings', ['mail' => trim($mail), 'mode' => $mode, 'errors' => $errors]);
            $this->addFlash('ok', 'Backup-Einstellungen gespeichert.');
        }

        return $this->redirectToRoute('modern_system', ['tab' => 'backup']);
    }

    /**
     * Neues Schluesselpaar: das Schloss (oeffentlich) wird gespeichert, der geheime Schluessel
     * nur EINMAL in dieser Antwort angezeigt und nirgends abgelegt. Gibt es schon ein Schloss,
     * muss bestaetigt werden, dass aeltere Backups weiter den alten Schluessel brauchen.
     */
    public function backupKeyGenerate(Request $request, \App\Backup\BackupSettings $settings, \App\Service\AuditLogger $audit): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        if ($settings->publicKey() !== '' && !$request->request->getBoolean('replace')) {
            $this->addFlash('err', 'Es gibt schon einen Schlüssel. Zum Ersetzen bitte den Haken setzen – ältere Backups lassen sich danach nur noch mit dem alten Schlüssel öffnen.');

            return $this->redirectToRoute('modern_system', ['tab' => 'backup']);
        }
        $replaced = $settings->publicKey() !== '';
        $keys = \App\Backup\BackupCrypto::keypair();
        $settings->setPublicKey($keys['public'], $this->getUser()?->getUserIdentifier());
        $audit->log('backup.key_created', ['replaced' => $replaced, 'fingerprint' => substr(hash('sha256', $keys['public']), 0, 12)]);

        $response = $this->render('modern/backup_key.html.twig', [
            'secret'      => $keys['secret'],
            'fingerprint' => substr(hash('sha256', $keys['public']), 0, 12),
            'created'     => new \DateTimeImmutable(),
            'replaced'    => $replaced,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** Verschluesselung ausschalten: Schloss entfernen, kuenftige Backups wieder unverschluesselt. */
    public function backupKeyRemove(\App\Backup\BackupSettings $settings, \App\Service\AuditLogger $audit): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $settings->clearPublicKey();
        $audit->log('backup.key_removed');
        $this->addFlash('ok', 'Verschlüsselung ausgeschaltet. Bereits verschlüsselte Backups brauchen weiter deinen Schlüssel.');

        return $this->redirectToRoute('modern_system', ['tab' => 'backup']);
    }

    /**
     * Startet "Mit Dropbox verbinden": zur Dropbox-Freigabeseite schicken (PKCE).
     * App key: fest eingebaute FlyRes-Backup-App (BackupSettings::DROPBOX_APP_KEY), wie bei Plesk.
     */
    public function backupDropboxConnect(Request $request, \App\Backup\DropboxApi $api, \App\Backup\BackupSettings $settings,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%app.public_url%')] string $publicUrl): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $appKey = trim((string) $request->request->get('app_key', '')) ?: $settings->dropboxAppKey();
        if (!preg_match('/^[a-z0-9]{8,40}$/', $appKey)) {
            $this->addFlash('err', 'Bitte den „App key" aus der Dropbox-App eintragen (Reiter Settings, Buchstaben und Ziffern).');

            return $this->redirectToRoute('modern_system', ['tab' => 'backup']);
        }
        $state    = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $request->getSession()->set('backup_dropbox_oauth', ['state' => $state, 'verifier' => $verifier, 'appKey' => $appKey]);

        return $this->redirect($api->authorizeUrl($appKey, self::dropboxRedirectUri($publicUrl), $state, $verifier));
    }

    /** Rueckkehr von Dropbox: Code gegen dauerhaften Zugang tauschen, Konto anzeigen. */
    public function backupDropboxCallback(Request $request, \App\Backup\DropboxApi $api, \App\Backup\BackupSettings $settings,
        \App\Service\AuditLogger $audit,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%app.public_url%')] string $publicUrl): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $session = $request->getSession();
        $pending = $session->get('backup_dropbox_oauth');
        $session->remove('backup_dropbox_oauth');
        $back = $this->redirectToRoute('modern_system', ['tab' => 'backup']);

        if ($request->query->get('error')) {
            $this->addFlash('err', 'Dropbox-Verbindung abgebrochen – es wurde nichts geändert.');

            return $back;
        }
        if (!is_array($pending) || !hash_equals($pending['state'], (string) $request->query->get('state', ''))) {
            $this->addFlash('err', 'Die Rückmeldung von Dropbox passt nicht zu dieser Sitzung. Bitte noch einmal „Mit Dropbox verbinden" klicken.');

            return $back;
        }
        try {
            $refresh = $api->exchangeCode($pending['appKey'], (string) $request->query->get('code', ''), $pending['verifier'], self::dropboxRedirectUri($publicUrl));
            $account = $api->accountLabel($api->accessToken($pending['appKey'], $refresh));
        } catch (\Throwable $e) {
            $this->addFlash('err', 'Dropbox-Verbindung fehlgeschlagen: ' . $e->getMessage());

            return $back;
        }
        $settings->setDropbox($pending['appKey'], $refresh, $account, $this->getUser()?->getUserIdentifier());
        $audit->log('backup.dropbox_connected', ['account' => $account]);
        $this->addFlash('ok', 'Dropbox ist verbunden' . ($account !== '' ? ' (' . $account . ')' : '') . '.');

        return $back;
    }

    /** Verbindung trennen: Zugang bei Dropbox widerrufen (so gut es geht) und hier loeschen. */
    public function backupDropboxDisconnect(\App\Backup\DropboxApi $api, \App\Backup\BackupSettings $settings, \App\Service\AuditLogger $audit): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        if ($settings->dropboxRefreshToken() !== '') {
            try {
                $api->revoke($api->accessToken($settings->dropboxAppKey(), $settings->dropboxRefreshToken()));
            } catch (\Throwable) {
                // schon widerrufen oder App geloescht – hier trotzdem trennen
            }
        }
        $settings->clearDropbox();
        $audit->log('backup.dropbox_disconnected');
        $this->addFlash('ok', 'Dropbox-Verbindung getrennt. Die Backups bleiben in deiner Dropbox liegen.');

        return $this->redirectToRoute('modern_system', ['tab' => 'backup']);
    }

    /** Ruecksprung-Adresse fuer Dropbox; muss in der Dropbox-App unter "Redirect URIs" stehen. */
    private static function dropboxRedirectUri(string $publicUrl): string
    {
        return rtrim($publicUrl, '/') . '/web/system/backup/dropbox-verbunden';
    }

    /** Einstellungen, Einrichtungsstand und letzte Laeufe fuer den Reiter "Backup". */
    private function collectBackup(\App\Backup\BackupSettings $settings, \App\Backup\BackupLog $log, string $publicUrl): array
    {
        $state = $log->load();
        $runs  = array_reverse(array_slice($state['runs'], -14));

        return [
            'mail'       => $settings->reportMail(),
            'mode'       => $settings->reportMode(),
            'errors'     => $settings->reportErrors(),
            'modes'      => \App\Backup\BackupSettings::REPORT_MODES,
            'lastChange' => $settings->lastChange(),
            'key'        => $settings->publicKey() !== '' ? [
                'meta'        => $settings->publicKeyMeta(),
                'fingerprint' => substr(hash('sha256', $settings->publicKey()), 0, 12),
            ] : null,
            'dropbox'    => [
                'connected'   => $settings->dropboxRefreshToken() !== '',
                'account'     => $settings->dropboxAccount(),
                'appKey'      => $settings->dropboxAppKey(),
                'meta'        => $settings->dropboxMeta(),
                'redirectUri' => self::dropboxRedirectUri($publicUrl),
            ],
            'extensions' => [
                'sodium' => extension_loaded('sodium'),
                'zlib'   => extension_loaded('zlib'),
                'curl'   => extension_loaded('curl'),
            ],
            'runs'       => $runs,
            'lastReport' => $state['lastReport'] ?? null,
        ];
    }

    /**
     * Liest die letzten Audit-Ereignisse aus den rotierenden Tagesdateien
     * (var/log/audit-YYYY-MM-DD.log, ein JSON-Objekt je Zeile). Neueste zuerst.
     *
     * @return array<int,array{time:string,event:string,actor:?string,clientid:?int,ip:?string,details:array}>
     */
    private function readAuditLog(int $limit = 200): array
    {
        $out = [];
        foreach ($this->readJsonRecords('audit', $limit) as $rec) {
            $ctx = is_array($rec['context'] ?? null) ? $rec['context'] : [];
            $out[] = [
                'time'     => $this->fmtLogTime($rec['datetime'] ?? ''),
                'event'    => (string) ($rec['message'] ?? ''),
                'actor'    => $ctx['actor'] ?? null,
                'clientid' => $ctx['clientid'] ?? null,
                'ip'       => $ctx['ip'] ?? null,
                'details'  => array_diff_key($ctx, array_flip(['actor', 'clientid', 'ip'])),
            ];
        }

        return $out;
    }

    /** Letzte Anwendungsfehler aus den rotierenden JSON-Dateien (var/log/error-*.log). */
    private function readErrorLog(int $limit = 150): array
    {
        $out = [];
        foreach ($this->readJsonRecords('error', $limit) as $rec) {
            $out[] = [
                'time'    => $this->fmtLogTime($rec['datetime'] ?? ''),
                'level'   => (string) ($rec['level_name'] ?? ''),
                'channel' => (string) ($rec['channel'] ?? ''),
                'message' => (string) ($rec['message'] ?? ''),
            ];
        }

        return $out;
    }

    /** Letzte Mail-Versand-Ereignisse aus var/log/mailerror.log (Zeilentext). Neueste zuerst. */
    private function readMailLog(int $limit = 150): array
    {
        $file = (string) $this->getParameter('kernel.logs_dir') . '/mailerror.log';
        if (!is_file($file)) {
            return [];
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $lines = array_slice($lines, -$limit);

        $out = [];
        foreach (array_reverse($lines) as $line) {   // Format: "Y-m-d H:i:s  <Text>"
            $out[] = [
                'time' => substr($line, 0, 19),
                'text' => ltrim(substr($line, 19)),
                'fail' => stripos($line, 'fehlgeschlagen') !== false || preg_match('/\b[1-9]\d* Fehler/', $line) === 1,
            ];
        }

        return $out;
    }

    /** Letzte Deprecation-Meldungen (Rohzeilen) aus var/log/<env>.deprecations.log. Neueste zuerst. */
    private function readDeprecations(int $limit = 20): array
    {
        $env  = (string) $this->getParameter('kernel.environment');
        $file = (string) $this->getParameter('kernel.logs_dir') . '/' . $env . '.deprecations.log';
        if (!is_file($file)) {
            return [];
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return array_reverse(array_slice($lines, -$limit));
    }

    /** Rohe JSON-Datensaetze aus rotierenden Log-Dateien (var/log/<prefix>-*.log), neueste zuerst. */
    private function readJsonRecords(string $prefix, int $limit): array
    {
        $dir = (string) $this->getParameter('kernel.logs_dir');
        $files = glob($dir . '/' . $prefix . '-*.log') ?: [];
        if (!$files && is_file($dir . '/' . $prefix . '.log')) {
            $files = [$dir . '/' . $prefix . '.log'];   // Fallback: nicht-rotierende Datei
        }
        rsort($files);                          // neueste Datei (Datum im Namen) zuerst
        $files = array_reverse(array_slice($files, 0, 3));   // 3 juengste Tage, chronologisch

        $lines = [];
        foreach ($files as $f) {
            $lines = array_merge($lines, @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        }
        $lines = array_slice($lines, -$limit);

        $out = [];
        foreach (array_reverse($lines) as $line) {
            $rec = json_decode($line, true);
            if (is_array($rec)) {
                $out[] = $rec;
            }
        }

        return $out;
    }

    /** Monolog-Datetime ("...T...") in "Y-m-d H:i:s" kuerzen. */
    private function fmtLogTime(mixed $dt): string
    {
        return substr(str_replace('T', ' ', (string) $dt), 0, 19);
    }

    /**
     * Passwort-Migration (Legacy-MD5 -> bcrypt) per Button, da kein CLI-Zugriff.
     * Nur Global-Admin (mandantenuebergreifend). POST -> durch den
     * CsrfOriginSubscriber gegen Cross-Origin geschuetzt. Logik bewusst inline
     * (keine eigene Klasse), damit kein zusaetzlicher Autoloader-Eintrag noetig ist.
     */
    public function passwordMigrate(Request $request, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $dryRun = $request->request->get('mode') !== 'run';
        $r = $this->pwMigrate($em, $dryRun);
        $r['dryRun'] = $dryRun;
        $this->addFlash('pwmigrate', $r);

        return $this->redirectToRoute('modern_system');
    }

    /**
     * Lizenztypen loeschen (Soft-Delete) im 3-Schritte-Ablauf. Nimmt die per
     * Listbox gewaehlten IDs entgegen. mode='dry' -> Vorschau (Schritt 2, es
     * wird nichts geaendert); mode='run' -> Ausfuehrung (Schritt 3): je Typ
     * die Flugzeugtyp-Anforderungen entfernen und status='geloescht' setzen,
     * atomar je Typ. Nur Global-Admin. POST -> CsrfOriginSubscriber.
     */
    public function licenceTypeDelete(Request $request, EntityManagerInterface $em, UserInterface $loggedin_user): Response
    {
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->request->all('ids')),
            static fn ($v) => $v > 0
        )));
        $mode = $request->request->get('mode');
        $conn = $em->getConnection();

        if (!$ids) {
            $this->addFlash('lictypedel', ['empty' => true]);
            return $this->redirectToRoute('modern_system');
        }

        // Detail je gewaehltem Typ (fuer Vorschau UND Ausfuehrung identisch).
        $items = [];
        foreach ($ids as $id) {
            $t = $conn->fetchAssociative('SELECT id, categoryname, longname, is_deleted FROM FRes_licenceType WHERE id = ?', [$id]);
            if (!$t) {
                continue;
            }
            // Konkrete Flugzeugtypen, die diesen Lizenztyp als Pflicht verlangen
            // (werden beim Loeschen entfernt) – mit Mandant, da mandantenuebergreifend.
            $reqNames = [];
            foreach ($conn->fetchAllAssociative(
                'SELECT at.shortname, at.clientid FROM FRes_aircraftType2Licences a2l '
                . 'LEFT JOIN FRes_aircraftType at ON at.id = a2l.aircrafttypeid '
                . 'WHERE a2l.licenceid = ? ORDER BY at.shortname',
                [$id]
            ) as $rr) {
                $reqNames[] = ($rr['shortname'] ?: '(unbekannt)') . ' [Mandant ' . $rr['clientid'] . ']';
            }

            $items[] = [
                'id'        => $id,
                'name'      => trim(($t['categoryname'] ? $t['categoryname'] . ': ' : '') . $t['longname']),
                'reqCount'  => count($reqNames),
                'reqNames'  => $reqNames,
                // Loeschmodell: Lizenzen geloeschter Nutzer zaehlen als "frueher" (wie LicenceTypeUsageProvider)
                'aktiv'     => (int) $conn->fetchOne("SELECT COUNT(*) FROM FRes_userLicences WHERE licenceid = ? AND is_deleted = 0 AND accountid NOT IN (SELECT id FROM FRes_accounts WHERE is_deleted = 1)", [$id]),
                'geloescht' => (int) $conn->fetchOne("SELECT COUNT(*) FROM FRes_userLicences WHERE licenceid = ? AND (is_deleted = 1 OR accountid IN (SELECT id FROM FRes_accounts WHERE is_deleted = 1))", [$id]),
                'already'   => ((int) $t['is_deleted'] === 1),
                'reqRemoved'=> 0,
                'done'      => false,
                'error'     => null,
            ];
        }

        if ($mode !== 'run') {
            // Schritt 2: Vorschau – nichts aendern.
            $this->addFlash('lictypedel', ['dryRun' => true, 'ids' => array_column($items, 'id'), 'items' => $items]);
            return $this->redirectToRoute('modern_system');
        }

        // Schritt 3: ausfuehren – je Typ atomar (Anforderungen weg + soft-deaktivieren).
        foreach ($items as &$it) {
            if ($it['already']) {
                $it['done'] = true;
                continue;
            }
            $conn->beginTransaction();
            try {
                $it['reqRemoved'] = (int) $conn->executeStatement('DELETE FROM FRes_aircraftType2Licences WHERE licenceid = ?', [$it['id']]);
                // status uebergangsweise mitpflegen (Rueckfall auf alten Code)
                $conn->executeStatement(
                    "UPDATE FRes_licenceType SET is_deleted = 1, deleted_at = ?, deleted_by = ?, status = 'geloescht' WHERE id = ?",
                    [(new \DateTime())->format('Y-m-d H:i:s'), (int) $loggedin_user->getId(), $it['id']]
                );
                $conn->commit();
                $it['done'] = true;
            } catch (\Throwable $e) {
                $conn->rollBack();
                $it['error'] = $e->getMessage();
            }
        }
        unset($it);

        $this->addFlash('lictypedel', ['dryRun' => false, 'items' => $items]);
        return $this->redirectToRoute('modern_system');
    }

    /** Rohe phpinfo()-Ausgabe (eigenes Dokument fuer das iframe). */
    public function phpinfo(): Response
    {
        // phpinfo() legt $_SERVER/$_ENV offen (APP_SECRET, DATABASE_URL, MAILER_DSN) –
        // daher nur fuer GLOBAL_ADMIN, nicht fuer den pro-Mandant-System-Admin.
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        ob_start();
        phpinfo();
        $html = (string) ob_get_clean();

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * Vollstaendiges SQL-Backup (Struktur + Daten ALLER Tabellen) als Download.
     * Der Export selbst steckt in App\Backup\SqlDumper (auch fuer das naechtliche app:backup).
     */
    public function backup(EntityManagerInterface $em, \App\Service\AuditLogger $audit): Response
    {
        // Der Dump umfasst die GESAMTE (mandantenuebergreifende) DB inkl. aller
        // Passwort-Hashes/E-Mails. ROLE_SYSTEM_ADMIN ist pro-Mandant -> hier
        // bewusst ROLE_GLOBAL_ADMIN, um die Mandantengrenze nicht zu brechen.
        $this->denyAccessUnlessGranted('ROLE_GLOBAL_ADMIN');

        $conn     = $em->getConnection();
        $filename = 'flyres-backup-' . date('Y-m-d_H-i-s') . '.sql';

        // Sensibler Vorgang: kompletter DB-Export -> protokollieren.
        $audit->log('backup.download', ['file' => $filename]);

        $response = new StreamedResponse(static function () use ($conn) {
            $out = fopen('php://output', 'wb');
            \App\Backup\SqlDumper::dump($conn, static function (string $s) use ($out) { fwrite($out, $s); });
            fclose($out);
        });

        $response->headers->set('Content-Type', 'application/sql; charset=utf-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $filename
        ));
        $response->headers->set('X-Accel-Buffering', 'no'); // nginx: nicht puffern
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    // ---------------------------------------------------------------- PHP ----

    private function collectPhp(): array
    {
        $ext = get_loaded_extensions();
        sort($ext, SORT_FLAG_CASE | SORT_STRING);
        $wanted = ['apcu', 'Zend OPcache', 'intl', 'pdo_mysql', 'mysqli', 'mbstring', 'gd', 'curl', 'openssl', 'zip', 'xml', 'json', 'sodium', 'zlib'];

        return [
            'version'        => PHP_VERSION,
            'sapi'           => PHP_SAPI,
            'os'             => PHP_OS . ' ' . php_uname('r'),
            'symfony'        => Kernel::VERSION,
            'env'            => $this->getParameter('kernel.environment'),
            'debug'          => $this->getParameter('kernel.debug') ? 'an' : 'aus',
            'timezone'       => date_default_timezone_get(),
            'servertime'     => date('Y-m-d H:i:s'),
            'memory_limit'   => ini_get('memory_limit'),
            'max_exec'       => ini_get('max_execution_time') . ' s',
            'upload_max'     => ini_get('upload_max_filesize'),
            'post_max'       => ini_get('post_max_size'),
            'display_errors' => ini_get('display_errors') ? 'an' : 'aus',
            'ext_present'    => array_values(array_filter($wanted, static fn ($e) => extension_loaded($e))),
            'ext_missing'    => array_values(array_filter($wanted, static fn ($e) => !extension_loaded($e))),
            'ext_all'        => $ext,
        ];
    }

    // ------------------------------------------------------- Zeitmessung ----

    /**
     * Zerlegt die Grundlast eines Requests: Zeit bis zum Controller (PHP-Start, Symfony-Kernel,
     * Routing, Sitzung, Anmeldung), Verbindungsaufbau zur Datenbank, Laufzeit einer Abfrage und
     * Dateizugriffe. Klaert, ob sich z. B. eine dauerhafte DB-Verbindung lohnen wuerde.
     */
    private function collectTiming(Request $request, EntityManagerInterface $em, float $controllerStart): array
    {
        $ms = static fn (float $sec): float => round($sec * 1000, 1);
        $out = [];

        $requestStart = (float) $request->server->get('REQUEST_TIME_FLOAT', $controllerStart);
        $out['boot'] = $ms($controllerStart - $requestStart);

        // Datenbank: Verbindung schliessen, dann Aufbau + erste Abfrage messen, danach reine Abfragen
        try {
            $conn = $em->getConnection();
            $conn->close();
            $t = microtime(true);
            $conn->executeQuery('SELECT 1')->fetchOne();
            $first = microtime(true) - $t;
            $runs = [];
            for ($i = 0; $i < 10; $i++) {
                $t = microtime(true);
                $conn->executeQuery('SELECT 1')->fetchOne();
                $runs[] = microtime(true) - $t;
            }
            sort($runs);
            $median = $runs[intdiv(count($runs), 2)];
            $out['db_first']   = $ms($first);
            $out['db_query']   = $ms($median);
            $out['db_query_min'] = $ms($runs[0]);
            $out['db_connect'] = $ms(max(0.0, $first - $median));
            $out['db_host']    = (string) ($conn->getParams()['host'] ?? '');
        } catch (\Throwable $e) {
            $out['db_error'] = $e->getMessage();
        }

        // Dateizugriffe: 200 x stat auf Dateien im vendor-Verzeichnis (ohne PHP-Stat-Cache)
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->getParameter('kernel.project_dir') . '/vendor/symfony/http-kernel', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) { $files[] = $f->getPathname(); }
            if (count($files) >= 200) { break; }
        }
        clearstatcache();
        $t = microtime(true);
        foreach ($files as $f) { @filemtime($f); }
        $out['fs_count'] = count($files);
        $out['fs_total'] = $ms(microtime(true) - $t);

        $out['realpath_used'] = $this->bytes(function_exists('realpath_cache_size') ? realpath_cache_size() : null);
        $out['realpath_max']  = (string) ini_get('realpath_cache_size');
        $out['open_basedir']  = (string) ini_get('open_basedir');

        return $out;
    }

    // ------------------------------------------------------------ OPcache ----

    private function collectOpcache(): array
    {
        // Erweiterung heisst "Zend OPcache" (nicht "opcache"). Aktiv-Status ueber
        // ini lesen – unabhaengig davon, ob der Host die Status-API gesperrt hat.
        $loaded  = extension_loaded('Zend OPcache') || extension_loaded('opcache');
        $key     = PHP_SAPI === 'cli' ? 'opcache.enable_cli' : 'opcache.enable';
        $enabled = $loaded && filter_var(ini_get($key), FILTER_VALIDATE_BOOLEAN);
        $api     = function_exists('opcache_get_status');

        if (!$loaded) {
            return ['loaded' => false, 'enabled' => false, 'api' => $api];
        }
        if (!$api) {
            // Status-API per disable_functions gesperrt (z.B. Shared Hosting) –
            // OPcache laeuft, nur die Detailwerte sind nicht auslesbar.
            return ['loaded' => true, 'enabled' => $enabled, 'api' => false];
        }

        $status = @opcache_get_status(false);
        $config = function_exists('opcache_get_configuration') ? @opcache_get_configuration() : null;
        if (!is_array($status)) {
            return ['loaded' => true, 'enabled' => $enabled, 'api' => true, 'nostatus' => true];
        }

        $mem  = $status['memory_usage'] ?? [];
        $stat = $status['opcache_statistics'] ?? [];
        $hits   = (int) ($stat['hits'] ?? 0);
        $misses = (int) ($stat['misses'] ?? 0);
        $total  = $hits + $misses;

        return [
            'loaded'     => true,
            'api'        => true,
            'enabled'    => (bool) ($status['opcache_enabled'] ?? $enabled),
            'used'       => $this->bytes($mem['used_memory'] ?? null),
            'free'       => $this->bytes($mem['free_memory'] ?? null),
            'wasted'     => $this->bytes($mem['wasted_memory'] ?? null),
            'hitrate'    => $total > 0 ? round($hits / $total * 100, 1) . ' %' : '–',
            'scripts'    => (int) ($stat['num_cached_scripts'] ?? 0),
            'maxscripts' => $config['directives']['opcache.max_accelerated_files'] ?? null,
            'jit'        => $status['jit']['enabled'] ?? null,
        ];
    }

    // --------------------------------------------------------------- APCu ----

    private function collectApcu(): array
    {
        $loaded  = extension_loaded('apcu');
        $enabled = $loaded && function_exists('apcu_enabled') && apcu_enabled();
        $out = ['loaded' => $loaded, 'enabled' => $enabled];

        if ($enabled && function_exists('apcu_sma_info')) {
            $sma = @apcu_sma_info(true);
            if (is_array($sma)) {
                $segSize = (int) ($sma['seg_size'] ?? 0);
                $segs    = (int) ($sma['num_seg'] ?? 1);
                $avail   = (int) ($sma['avail_mem'] ?? 0);
                $totalMem = $segSize * max(1, $segs);
                $out['total'] = $this->bytes($totalMem);
                $out['free']  = $this->bytes($avail);
                $out['used']  = $this->bytes($totalMem - $avail);
            }
        }
        if ($enabled && function_exists('apcu_cache_info')) {
            $info = @apcu_cache_info(true);
            if (is_array($info)) {
                $out['entries'] = (int) ($info['num_entries'] ?? 0);
                $out['hits']    = (int) ($info['num_hits'] ?? 0);
                $out['misses']  = (int) ($info['num_misses'] ?? 0);
            }
        }

        return $out;
    }

    // ----------------------------------------------------- Doctrine-Cache ----

    private function collectDoctrineCache(EntityManagerInterface $em): array
    {
        $cfg = $em->getConfiguration();

        $slcEnabled = false;
        $slcRegion  = null;
        try {
            $slc = $cfg->getSecondLevelCacheConfiguration();
            $slcEnabled = $slc !== null;
            if ($slc !== null) {
                $factory = $slc->getCacheFactory();
                // Region-Cache aus der Factory ziehen (Property-Name variiert je
                // Doctrine-Version) – zeigt, ob persistent oder ArrayAdapter.
                $ref = new \ReflectionObject($factory);
                foreach ($ref->getProperties() as $prop) {
                    $prop->setAccessible(true);
                    $val = $prop->getValue($factory);
                    if ($val instanceof \Psr\Cache\CacheItemPoolInterface) {
                        $slcRegion = $this->short(get_class($val));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Diagnose darf nie crashen
        }

        return [
            'metadata'    => $this->cacheClass($cfg, 'getMetadataCache'),
            'query'       => $this->cacheClass($cfg, 'getQueryCache'),
            'result'      => $this->cacheClass($cfg, 'getResultCache'),
            'slc_enabled' => $slcEnabled,
            'slc_region'  => $slcRegion,
            'slc_persistent' => $slcRegion !== null && stripos($slcRegion, 'Array') === false,
        ];
    }

    private function cacheClass(object $cfg, string $method): ?string
    {
        try {
            $cache = $cfg->{$method}();
            return $cache ? $this->short(get_class($cache)) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ----------------------------------------------------------- Datenbank ---

    private function collectDatabase(EntityManagerInterface $em): array
    {
        $conn = $em->getConnection();
        $out  = ['driver' => null, 'name' => null, 'version' => null, 'tables' => [], 'totalSize' => null, 'bookingIndexes' => [], 'error' => null];

        try {
            $params = $conn->getParams();
            $out['driver']  = $params['driver'] ?? get_class($conn->getDriver());
            $out['host']    = $params['host'] ?? null;
            $out['charset'] = $params['charset'] ?? null;
            $out['name']    = $conn->getDatabase();
            $out['version'] = (string) $conn->executeQuery('SELECT VERSION()')->fetchOne();

            $rows = $conn->executeQuery(
                'SELECT table_name AS n, engine AS e, table_rows AS r,
                        data_length AS d, index_length AS i, table_collation AS c
                 FROM information_schema.tables
                 WHERE table_schema = :db
                 ORDER BY (data_length + index_length) DESC',
                ['db' => $out['name']]
            )->fetchAllAssociative();

            $total = 0;
            foreach ($rows as $r) {
                $size = (int) ($r['d'] ?? 0) + (int) ($r['i'] ?? 0);
                $total += $size;
                $out['tables'][] = [
                    'name'      => $r['n'],
                    'engine'    => $r['e'],
                    'rows'      => (int) ($r['r'] ?? 0),
                    'data'      => $this->bytes((int) ($r['d'] ?? 0)),
                    'index'     => $this->bytes((int) ($r['i'] ?? 0)),
                    'size'      => $this->bytes($size),
                    'collation' => $r['c'],
                ];
            }
            $out['totalSize'] = $this->bytes($total);
            $out['tableCount'] = count($rows);

            // Indizes der heissen Buchungstabelle (fuer die Uebersichts-Performance relevant)
            $bookingTable = $em->getClassMetadata(\App\Entity\FresBooking::class)->getTableName();
            $out['bookingTable'] = $bookingTable;
            $idx = $conn->executeQuery('SHOW INDEX FROM ' . $bookingTable)->fetchAllAssociative();
            $grouped = [];
            foreach ($idx as $row) {
                $key = $row['Key_name'];
                $grouped[$key]['name']    = $key;
                $grouped[$key]['unique']  = ((int) $row['Non_unique']) === 0;
                $grouped[$key]['columns'][(int) $row['Seq_in_index']] = $row['Column_name'];
            }
            foreach ($grouped as &$g) {
                ksort($g['columns']);
                $g['columns'] = implode(', ', $g['columns']);
            }
            $out['bookingIndexes'] = array_values($grouped);
        } catch (\Throwable $e) {
            $out['error'] = $e->getMessage();
        }

        return $out;
    }

    // ------------------------------------------------ Passwort-Migration ----

    /**
     * Status: wie viele Konten schon bcrypt, wie viele noch Legacy-MD5 sind.
     *
     * @return array{total:int, bcrypt:int, md5:int}
     */
    private function pwStatus(EntityManagerInterface $em): array
    {
        $conn = $em->getConnection();
        $row = $conn->executeQuery(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN password LIKE '\$2%' THEN 1 ELSE 0 END) AS bcrypt,
                    SUM(CASE WHEN password REGEXP '^[a-f0-9]{32}$' THEN 1 ELSE 0 END) AS md5
             FROM fres_accounts"
        )->fetchAssociative();

        return [
            'total'  => (int) ($row['total'] ?? 0),
            'bcrypt' => (int) ($row['bcrypt'] ?? 0),
            'md5'    => (int) ($row['md5'] ?? 0),
        ];
    }

    /**
     * Migration rohes MD5 -> bcrypt(MD5), ohne Klartext, idempotent.
     *
     * bcrypt (Kosten 12) ist absichtlich langsam (~0,3 s/Hash). Bei vielen
     * Konten wuerde ein einziger Request in den nginx/PHP-Gateway-Timeout (504)
     * laufen. Daher pro Aufruf nur ein ZEITBUDGET abarbeiten; der Rest wird beim
     * naechsten Aufruf migriert (das Template setzt automatisch fort, bis 0).
     *
     * @return array{dryRun:bool, migrated:int, pending:int}
     */
    private function pwMigrate(EntityManagerInterface $em, bool $dryRun): array
    {
        $conn = $em->getConnection();

        // Anzahl noch offener (roher MD5) Konten – schnelle Zaehlung.
        $pending = (int) $conn->executeQuery(
            "SELECT COUNT(*) FROM fres_accounts WHERE password REGEXP '^[a-f0-9]{32}$'"
        )->fetchOne();

        if ($dryRun || $pending === 0) {
            return ['dryRun' => $dryRun, 'migrated' => 0, 'pending' => $pending];
        }

        // Nur noch nicht migrierte Konten laden und zeitbudgetiert abarbeiten.
        $rows = $conn->executeQuery(
            "SELECT id, password FROM fres_accounts WHERE password REGEXP '^[a-f0-9]{32}$'"
        )->fetchAllAssociative();

        $deadline = microtime(true) + 20.0;   // sicher unter dem Gateway-Timeout
        $migrated = 0;

        foreach ($rows as $row) {
            $new = password_hash(strtolower((string) $row['password']), PASSWORD_BCRYPT, ['cost' => 12]);
            $conn->executeStatement(
                'UPDATE fres_accounts SET password = :p WHERE id = :id',
                ['p' => $new, 'id' => $row['id']]
            );
            $migrated++;
            if (microtime(true) >= $deadline) {
                break;   // Rest beim naechsten (Auto-)Durchlauf
            }
        }

        return ['dryRun' => false, 'migrated' => $migrated, 'pending' => $pending - $migrated];
    }

    // -------------------------------------------------------------- Utils ----

    private function bytes($n): string
    {
        if ($n === null) {
            return '–';
        }
        $n = (float) $n;
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($n >= 1024 && $i < count($units) - 1) {
            $n /= 1024;
            $i++;
        }
        return ($i === 0 ? (int) $n : number_format($n, 1, ',', '.')) . ' ' . $units[$i];
    }

    /** Klassenname ohne Namespace. */
    private function short(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');
        return $pos === false ? $fqcn : substr($fqcn, $pos + 1);
    }
}
