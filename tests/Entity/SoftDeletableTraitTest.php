<?php
namespace App\Tests\Entity;

use App\Entity\FresAircraft;
use App\Entity\FresFIAvailability;
use App\Entity\FresNote;
use PHPUnit\Framework\TestCase;

/** Loeschmodell (docs/loeschmodell-plan.md): is_deleted/deleted_at/deleted_by. */
class SoftDeletableTraitTest extends TestCase
{
    public function testNeuesObjektIstNichtGeloescht(): void
    {
        $a = new FresAircraft();

        $this->assertFalse($a->isDeleted());
        $this->assertNull($a->getDeletedAt());
        $this->assertNull($a->getDeletedBy());
    }

    public function testMarkDeletedSetztFlagZeitpunktUndPerson(): void
    {
        $n = new FresNote();
        $n->markDeleted(12);

        $this->assertTrue($n->isDeleted());
        $this->assertInstanceOf(\DateTime::class, $n->getDeletedAt());
        $this->assertSame(12, $n->getDeletedBy());
    }

    public function testMarkDeletedOhnePersonErlaubt(): void
    {
        $f = new FresFIAvailability();
        $f->markDeleted(null);

        $this->assertTrue($f->isDeleted());
        $this->assertNull($f->getDeletedBy());
    }

    public function testRestoreDeletedSetztAllesZurueck(): void
    {
        $a = new FresAircraft();
        $a->markDeleted(3);
        $a->restoreDeleted();

        $this->assertFalse($a->isDeleted());
        $this->assertNull($a->getDeletedAt());
        $this->assertNull($a->getDeletedBy());
    }
}
