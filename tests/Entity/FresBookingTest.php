<?php
namespace App\Tests\Entity;

use App\Entity\FresBooking;
use PHPUnit\Framework\TestCase;

/**
 * Inhaber/Ersteller/Aenderung/Storno (docs/buchung-inhaber-plan.md).
 * Die alten Spalten createdByUserID/changedByUserID muessen uebergangsweise mitgepflegt werden.
 */
class FresBookingTest extends TestCase
{
    private function legacy(FresBooking $b, string $prop): mixed
    {
        return (new \ReflectionProperty(FresBooking::class, $prop))->getValue($b);
    }

    public function testSetOwnerUserIdPflegtAltesFeldMit(): void
    {
        $b = new FresBooking();
        $b->setOwnerUserId(42);

        $this->assertSame(42, $b->getOwnerUserId());
        $this->assertSame(42, $this->legacy($b, 'createdbyuserid'));
    }

    public function testSetUpdatedByUserIdPflegtAltesFeldMit(): void
    {
        $b = new FresBooking();
        $b->setUpdatedByUserId(7);

        $this->assertSame(7, $b->getUpdatedByUserId());
        $this->assertSame(7, $this->legacy($b, 'changedbyuserid'));
    }

    public function testErstellerIstUnabhaengigVomInhaber(): void
    {
        $b = new FresBooking();
        $b->setOwnerUserId(42);
        $b->setCreatedByUserId(993);
        $b->setOwnerUserId(990);   // Inhaberwechsel beim Bearbeiten

        $this->assertSame(990, $b->getOwnerUserId());
        $this->assertSame(993, $b->getCreatedByUserId());
    }

    public function testMarkCancelledSetztZeitpunktUndPerson(): void
    {
        $b = new FresBooking();
        $b->markCancelled(5);

        $this->assertInstanceOf(\DateTime::class, $b->getCancelledAt());
        $this->assertSame(5, $b->getCancelledByUserId());
    }

    public function testZweitesStornoUeberschreibtErstesNicht(): void
    {
        $b = new FresBooking();
        $b->markCancelled(5);
        $first = $b->getCancelledAt();

        $b->markCancelled(9);

        $this->assertSame($first, $b->getCancelledAt());
        $this->assertSame(5, $b->getCancelledByUserId());
    }

    public function testNeueBuchungHatKeineStornoAngaben(): void
    {
        $b = new FresBooking();

        $this->assertNull($b->getCancelledAt());
        $this->assertNull($b->getCancelledByUserId());
        $this->assertNull($b->getCreatedByUserId());
    }
}
