<?php

namespace App\Tests\Integration;

use App\Entity\FresBooking;
use App\Entity\FresFIAvailability;
use App\Entity\FresLicencetype;
use App\Entity\FresNote;
use App\Entity\FresUserlicences;
use App\Tests\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Rauchtest: Jede wichtige Seite und jede Lese-API laedt als Admin ohne Fehler, und zwar mit
 * Daten in allen Tabellen (Buchung, Lizenz, Schulungszeit, Pinnwand). Faengt kaputtes Mapping,
 * fehlende Spalten und Template-Fehler ab, bevor sie auf Produktion landen.
 */
final class PagesSmokeTest extends DatabaseTestCase
{
    public static function pages(): array
    {
        $paths = [
            '/web', '/web/anleitung', '/web/buchungen', '/web/auslastung', '/web/tag',
            '/web/verfuegbarkeit', '/web/reservieren', '/web/lizenzen', '/web/lizenz/neu',
            '/web/meine-daten', '/web/lizenztypen', '/web/lizenztypen/nutzung', '/web/lizenztyp/neu',
            '/web/pinnwand', '/web/pinnwand/neu', '/web/schulungszeit/neu', '/web/schulungszeit/serie',
            '/web/schulungszeit/mehrfach', '/web/flugzeuge', '/web/flugzeug/neu', '/web/flugzeugtyp/neu',
            '/web/nutzer', '/web/mailverteiler', '/web/nutzer/neu', '/web/flight-planning',
            '/web/weight-balance', '/web/sunrise-sunset', '/web/system',
            '/api/me', '/api/fleet', '/api/fleet/day', '/api/aircraft', '/api/instructors', '/api/pilots',
            '/api/flightpurposes', '/api/airfields', '/api/bookings', '/api/availability',
            '/api/nextslots', '/api/tokens',
        ];

        return array_combine($paths, array_map(fn ($p) => [$p], $paths));
    }

    #[DataProvider('pages')]
    public function testPageLoads(string $path): void
    {
        $this->seedEverything();

        $this->client->request('GET', $path);
        $status = $this->client->getResponse()->getStatusCode();

        self::assertLessThan(500, $status, "$path liefert $status:\n"
            . mb_substr(strip_tags((string) $this->client->getResponse()->getContent()), 0, 1500));
        self::assertNotSame(404, $status, "$path nicht gefunden");
    }

    private function seedEverything(): void
    {
        $t     = $this->createTenant();
        $admin = $this->createUser($t, 'admin', ['ROLE_PILOT', 'ROLE_FI', 'ROLE_ADMIN']);
        $pilot = $this->createUser($t, 'pilot');
        $plane = $this->createAircraft($t);

        $b = new FresBooking();
        $b->setClientid($t->getId());
        $b->setAircraftid($plane->getId());
        $b->setFlightpurposeid(2);
        $b->setFlightinstructor($admin->getId());
        $b->setOwnerUserId($pilot->getId());
        $b->setCreatedByUserId($admin->getId());
        $b->setItemstart(new \DateTime('today 10:00'));
        $b->setItemstop(new \DateTime('today 12:00'));
        $b->setCreatedDate(new \DateTime());
        $b->setChangeddate(new \DateTime());
        $b->setDescription('Rauchtest');
        $b->setEmailinfoi('');
        $b->setEmailinfoe('');
        $b->setStatus(0);
        $this->em->persist($b);

        $type = new FresLicencetype();
        $type->setCategoryid(1);
        $type->setCategoryname('Lizenz');
        $type->setLongname('PPL(A)');
        $type->setDescription('Privatpilot');
        $type->setStatus('0');
        $this->em->persist($type);

        $l = new FresUserlicences();
        $l->setClientid($t->getId());
        $l->setUser($pilot);
        $l->setAccountid($pilot->getId());
        $l->setLicence($type);
        $l->setValidunlimited(false);
        $l->setValiduntil(new \DateTime('+20 days'));
        $l->setComment('');
        $l->setStatus('0');
        $this->em->persist($l);

        $a = new FresFIAvailability();
        $a->setClientid($t->getId());
        $a->setFlightinstructor($admin);
        $a->setItemstart(new \DateTime('today 08:00'));
        $a->setItemstop(new \DateTime('today 18:00'));
        $a->setStatus('0');
        $this->em->persist($a);

        $n = new FresNote();
        $n->setClientid($t->getId());
        $n->setCreatedbyuserid($admin->getId());
        $n->setCreateddate(new \DateTime());
        $n->setChangeddate(new \DateTime());
        $n->setValiduntil(new \DateTime('+7 days'));
        $n->setHeader('Rauchtest');
        $n->setDescription('Hallo');
        $n->setStatus('0');
        $this->em->persist($n);

        $this->em->flush();

        // Stammdaten, die auf Produktion immer gefuellt sind (Sonnenzeiten-Startwert: Worms, Flugplatzliste)
        $conn = $this->em->getConnection();
        $conn->executeStatement("INSERT INTO tools_countries (id, Country_Code, Country_Name, ICAO_Region, Timezone) VALUES (199, 'GM', 'Germany', 'ED', 'Europe/Berlin')");
        $conn->executeStatement("INSERT INTO tools_airports (id, Type, Airport_Code, ICAO, Airport, Airport_ICAO, Continent, sLat, sLong, ELEV, Country, TIME, Timezone)
            VALUES (89082, 'A', 'GM00052', 'EDFV', 'WORMS', 'WORMS EDFV (GERMANY)', '8', 'N49362344', 'E008220624', 295, 'GM', 'UTC+1(+2DT)', 'Europe/Berlin')");
        $conn->executeStatement("INSERT INTO FRes_airfield (airfield, kennung) VALUES ('Worms', 'EDFV')");

        $this->loginAs($admin);
    }
}
