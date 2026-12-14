<?php

namespace App\Tests;

use App\Entity\FresAccounts;
use App\Entity\FresAircraft;
use App\Entity\FresAircrafttype;
use App\Entity\FresBooking;
use App\Entity\FresClient;
use App\Entity\FresFlightpurpose;
use App\Entity\FresFunction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Basis fuer Tests mit echter Datenbank (lokal: flyres_test, siehe tests/bootstrap.php).
 *
 * Jeder Test laeuft in einer Transaktion, die danach zurueckgerollt wird (DAMA). Jeder Test baut
 * sich seine Daten selbst, Reihenfolge und Vorbelegung spielen keine Rolle.
 * Ohne konfigurierte Test-Datenbank werden diese Tests uebersprungen, nie gegen eine andere DB.
 */
abstract class DatabaseTestCase extends WebTestCase
{
    protected KernelBrowser $client;
    protected EntityManagerInterface $em;

    /** Rollen wie in FRes_function auf Produktion (Prioritaet: hoeher = mehr Rechte). */
    private const ROLES = [
        'ROLE_GUEST'        => ['Gast', 1],
        'ROLE_PILOT'        => ['Pilot', 2],
        'ROLE_FI'           => ['Fluglehrer', 3],
        'ROLE_ADMIN'        => ['Administrator', 4],
        'ROLE_SYSTEM_ADMIN' => ['System-Administrator', 5],
        'ROLE_GLOBAL_ADMIN' => ['Global-Administrator', 6],
    ];

    /** Passwort aller Test-Nutzer (echter Hash ueber den Hasher der Anwendung). */
    protected const PASSWORD = 'Testpasswort-123';

    /** @var array<string, FresFunction> */
    private array $functions = [];

    protected function setUp(): void
    {
        if (($_SERVER['FLYRES_TEST_DB'] ?? '0') !== '1') {
            self::markTestSkipped('Keine Test-Datenbank konfiguriert (siehe tests/bootstrap.php).');
        }

        $this->client = static::createClient();
        $this->em     = static::getContainer()->get(EntityManagerInterface::class);
        // Der Second-Level-Cache ueberlebt das Zurueckrollen, darum vor jedem Test leeren.
        $this->em->getCache()?->evictEntityRegions();
        $this->em->getCache()?->evictCollectionRegions();
        $this->em->getCache()?->evictQueryRegions();
        // Ebenso die Zaehler der Login-/Reset-Bremse (RateLimiter): Die Test-DB wird bei jedem Lauf neu
        // gebaut, Vereine bekommen also wieder dieselben IDs und damit dieselben Bremsen-Schluessel.
        static::getContainer()->get('cache.rate_limiter')->clear();

        $this->seedFlightPurposes();
    }

    // --------------------------------------------------------------- Testdaten

    protected function createTenant(string $name = 'Testverein'): FresClient
    {
        $c = new FresClient();
        $c->setName($name);
        $c->setActive(true);
        $c->setNextslotsDays(14);
        $this->em->persist($c);
        $this->em->flush();

        return $c;
    }

    /** @param list<string> $roles Schluessel aus self::ROLES */
    protected function createUser(FresClient $tenant, string $username, array $roles = ['ROLE_PILOT']): FresAccounts
    {
        $u = new FresAccounts();
        $u->setClientid($tenant->getId());
        $u->setUsername($username);
        $u->setFirstname(ucfirst($username));
        $u->setLastname('Test');
        // example.com hat DNS-Eintraege; Users::IsMailAdressValid prueft per checkdnsrr
        $u->setEmail($username . '@example.com');
        $u->setPassword(static::getContainer()->get('security.user_password_hasher')->hashPassword($u, self::PASSWORD));
        $u->setIslocked(false);
        $u->setStatus('0');
        $u->setGetbookingmails(1);
        $u->setGetlicencemails(0);
        $u->setGeticsattachment(0);
        $u->setFiparallelbookings(false);
        $u->setFiallwaysavailable(1);
        $u->setFibookableifonrequest(true);
        $u->setFunction(new \Doctrine\Common\Collections\ArrayCollection(
            array_map(fn (string $r) => $this->function($r), $roles)
        ));
        $this->em->persist($u);
        $this->em->flush();

        return $u;
    }

    protected function createAircraft(FresClient $tenant, string $kennung = 'D-ETST', int $advanceDays = 0): FresAircraft
    {
        $type = new FresAircrafttype();
        $type->setClientid($tenant->getId());
        $type->setShortname('C172');
        $type->setLongname('Cessna 172');
        $type->setStatus('0');
        $this->em->persist($type);
        $this->em->flush();

        $a = new FresAircraft();
        $a->setClientid($tenant->getId());
        $a->setAircraft('C172');
        $a->setKennung($kennung);
        $a->setStatus('0');
        $a->setAircrafttype($type->getId());
        $a->setAdvancebooking($advanceDays);
        $this->em->persist($a);
        $this->em->flush();

        return $a;
    }

    protected function loginAs(FresAccounts $user): void
    {
        $this->client->loginUser($user, 'main');
    }

    /**
     * JSON-Request an die API, wie die PWA ihn schickt (gleicher Host im Origin-Header).
     *
     * @return array{0: int, 1: mixed} Status und dekodierter Body
     */
    protected function api(string $method, string $uri, ?array $body = null, array $headers = []): array
    {
        $this->client->request($method, $uri, [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN'  => 'http://localhost',
        ], $headers), $body === null ? null : json_encode($body));
        $res = $this->client->getResponse();

        return [$res->getStatusCode(), json_decode((string) $res->getContent(), true)];
    }

    /** Buchung frisch aus der Datenbank (ohne Identity-Map/Cache). */
    protected function reloadBooking(int $id): FresBooking
    {
        $this->em->clear();
        $this->em->getCache()?->evictEntityRegions();
        $b = $this->em->find(FresBooking::class, $id);
        self::assertNotNull($b, "Buchung $id nicht gefunden");

        return $b;
    }

    // ------------------------------------------------------------------ intern

    private function function(string $role): FresFunction
    {
        if (!isset($this->functions[$role])) {
            [$name, $prio] = self::ROLES[$role];
            $f = new FresFunction();
            $f->setFunction($name);
            $f->setRole($role);
            $f->setPriority($prio);
            $this->em->persist($f);
            $this->em->flush();
            $this->functions[$role] = $f;
        }

        return $this->functions[$role];
    }

    /** Flugzwecke mit festen IDs; der Code fragt 2 (Schulung mit FI) und 5 (Solo) direkt ab. */
    private function seedFlightPurposes(): void
    {
        $conn = $this->em->getConnection();
        foreach ([1 => 'Privatflug', 2 => 'Schulung', 3 => 'Werkstatt', 4 => 'Sonstiges', 5 => 'Solo'] as $id => $name) {
            $conn->executeStatement(
                'INSERT INTO FRes_flightPurpose (id, flightPurpose, color) VALUES (?, ?, ?)',
                [$id, $name, '#336699']
            );
        }
    }
}
