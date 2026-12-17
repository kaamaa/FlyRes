<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

/*
 * SICHERHEIT: Tests duerfen NIE die echte Datenbank oder echte Mails erreichen.
 *
 * Im Testmodus laedt Symfony .env, .env.test und .env.test.local, aber NICHT .env.local.
 * In .env steht die PRODUKTIONS-Datenbank. Darum nehmen Tests die Datenbank ausschliesslich aus
 * TEST_DATABASE_URL (in .env.test.local, nicht im Repo). Erlaubt ist nur ein lokaler Server und ein
 * Datenbankname, der auf _test endet. Alles andere wird durch eine unerreichbare Adresse ersetzt.
 * Datenbank-Tests werden dann uebersprungen (siehe tests/DatabaseTestCase.php).
 */
(static function (): void {
    $disabled = 'mysql://none:none@127.0.0.1:1/flyres_test_disabled?serverVersion=8.0';
    $url      = $_SERVER['TEST_DATABASE_URL'] ?? $_ENV['TEST_DATABASE_URL'] ?? '';
    $parts    = $url !== '' ? parse_url($url) : false;
    $host     = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
    $dbName   = is_array($parts) ? ltrim($parts['path'] ?? '', '/') : '';

    $ok = in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)
        && preg_match('/_test$/', $dbName) === 1;

    $final = $ok ? $url : $disabled;
    foreach (['DATABASE_URL' => $final, 'MAILER_DSN' => 'null://null', 'MAIL_DOMAIN_CHECK' => '0', 'FLYRES_TEST_DB' => $ok ? '1' : '0'] as $k => $v) {
        $_SERVER[$k] = $_ENV[$k] = $v;
        putenv("$k=$v");
    }

    if (!$ok) {
        fwrite(STDERR, "\n[Tests] Keine Test-Datenbank konfiguriert (TEST_DATABASE_URL in .env.test.local, "
            . "lokal, Name endet auf _test). Datenbank-Tests werden uebersprungen.\n\n");
        return;
    }

    // Datenbank anlegen und Schema frisch aus dem Doctrine-Mapping bauen (inkl. Fremdschluessel,
    // src/Doctrine/SchemaForeignKeys.php). Das prueft nebenbei, dass das Mapping vollstaendig ist.
    $kernel = new App\Kernel('test', false);
    $kernel->boot();
    /** @var Doctrine\ORM\EntityManagerInterface $em */
    $em   = $kernel->getContainer()->get('doctrine')->getManager();
    $conn = $em->getConnection();

    $params = $conn->getParams();
    unset($params['dbname'], $params['path'], $params['url']);
    $server = Doctrine\DBAL\DriverManager::getConnection($params);
    $server->executeStatement('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $dbName)
        . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $server->close();

    $tool = new Doctrine\ORM\Tools\SchemaTool($em);
    $meta = $em->getMetadataFactory()->getAllMetadata();
    $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($conn->createSchemaManager()->listTableNames() as $table) {
        $conn->executeStatement('DROP TABLE `' . $table . '`');
    }
    $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    $tool->createSchema($meta);

    // Test-Rechnungsarchiv leeren: Die Datenbank beginnt jedes Mal neu (gleiche Mandanten-IDs), alte Dateien würden
    // sonst mit neuen Belegen kollidieren. Nur der Ordner im Test-Cache, nie var/invoices.
    $archive = $kernel->getCacheDir() . '/invoices';
    if (is_dir($archive) && str_contains($archive, '/cache/test/')) {
        (new Symfony\Component\Filesystem\Filesystem())->remove($archive);
    }

    $kernel->shutdown();
})();
