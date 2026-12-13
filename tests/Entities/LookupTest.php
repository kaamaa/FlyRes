<?php
namespace App\Tests\Entities;

use App\Entities\Lookup;
use App\Entity\FresAircraft;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class LookupTest extends TestCase
{
    private function em(?FresAircraft $found): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturn($found);
        return $em;
    }

    private function plane(int $clientid): FresAircraft
    {
        $p = new FresAircraft();
        $p->setClientid($clientid);
        return $p;
    }

    public function testEigenerMandantWirdGefunden(): void
    {
        $p = $this->plane(1);
        $this->assertSame($p, Lookup::ById($this->em($p), FresAircraft::class, 1, 23));
    }

    /** Mandantentrennung: ein Datensatz eines anderen Mandanten darf nie zurueckkommen. */
    public function testFremderMandantLiefertNull(): void
    {
        $this->assertNull(Lookup::ById($this->em($this->plane(2)), FresAircraft::class, 1, 23));
    }

    public function testOhneIdKeineAbfrage(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('find');
        $this->assertNull(Lookup::ById($em, FresAircraft::class, 1, 0));
        $this->assertNull(Lookup::ById($em, FresAircraft::class, 1, null));
    }

    public function testNichtVorhandenLiefertNull(): void
    {
        $this->assertNull(Lookup::ById($this->em(null), FresAircraft::class, 1, 99));
    }
}
