<?php

namespace App\Tests\Integration;

use App\Entity\FresFIAvailability;
use App\Entity\FresLicencetype;
use App\Entity\FresUserlicences;
use App\Tests\DatabaseTestCase;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Das Doctrine-Mapping beschreibt die Datenbank vollstaendig (docs/fremdschluessel.md, Nachtrag).
 * Die Test-Datenbank wird aus dem Mapping gebaut, deshalb prueft dieser Test, dass dabei die
 * echten Fremdschluessel und Indizes entstehen und keine falschen UNIQUE-Indizes.
 *
 * Gegen die echte lokale Datenbank prueft: php bin/console doctrine:schema:validate --env=dev
 */
final class SchemaMappingTest extends DatabaseTestCase
{
    public function testSchemaFromMappingIsStable(): void
    {
        $tool = new SchemaTool($this->em);
        $sql  = $tool->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata());

        self::assertSame([], $sql, "Mapping und erzeugtes Schema weichen ab:\n" . implode("\n", $sql));
    }

    public function testForeignKeysExist(): void
    {
        $fks = $this->em->getConnection()->fetchFirstColumn(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
              WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
        );
        foreach ([
            'fk_booking_clientid', 'fk_booking_aircraftid', 'fk_booking_owner_user_id',
            'fk_booking_cancelled_by_user_id', 'fk_accounts_clientid', 'fk_aircraft_aircrafttype',
            'fk_userlicences_clientid',
            // Abrechnung, Stammdaten
            'fk_client_billing_clientid', 'fk_aircraft_rate_aircraft', 'fk_instructor_rate_account',
            'fk_landing_fee_aircraft', 'fk_account_billing_account', 'fk_flight_type_flightpurpose',
        ] as $name) {
            self::assertContains($name, $fks);
        }
        // 26 in der Datenbank (sql/2026-12-fremdschluessel-2-schema.sql + API-Tokens)
        self::assertGreaterThanOrEqual(26, count($fks));
    }

    /** Frueher OneToOne -> Doctrine haette UNIQUE(accountid) angelegt: nur eine Lizenz je Pilot. */
    public function testPilotCanHoldSeveralLicences(): void
    {
        $t     = $this->createTenant();
        $pilot = $this->createUser($t, 'pilot');

        foreach (['PPL', 'Medical'] as $i => $name) {
            $type = new FresLicencetype();
            $type->setCategoryid($i + 1);
            $type->setCategoryname($name);
            $type->setLongname($name);
            $type->setDescription($name);
            $type->setStatus('0');
            $this->em->persist($type);

            $l = new FresUserlicences();
            $l->setClientid($t->getId());
            $l->setUser($pilot);
            $l->setAccountid($pilot->getId());
            $l->setLicence($type);
            $l->setValidunlimited(true);
            $l->setComment('');
            $l->setStatus('0');
            $this->em->persist($l);
        }
        $this->em->flush();

        $count = $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM FRes_userLicences WHERE accountid = ?', [$pilot->getId()]
        );
        self::assertSame(2, (int) $count);
    }

    /** Frueher OneToOne -> UNIQUE(flightinstructor): nur ein Verfuegbarkeits-Eintrag je Fluglehrer. */
    public function testInstructorCanHaveSeveralAvailabilityEntries(): void
    {
        $t  = $this->createTenant();
        $fi = $this->createUser($t, 'fi', ['ROLE_PILOT', 'ROLE_FI']);

        foreach (['+1 day', '+2 days'] as $day) {
            $a = new FresFIAvailability();
            $a->setClientid($t->getId());
            $a->setFlightinstructor($fi);
            $a->setItemstart(new \DateTime("$day 08:00"));
            $a->setItemstop(new \DateTime("$day 12:00"));
            $a->setStatus('0');
            $this->em->persist($a);
        }
        $this->em->flush();

        $count = $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM fres_fi_availability WHERE flightinstructor = ?', [$fi->getId()]
        );
        self::assertSame(2, (int) $count);
    }
}
