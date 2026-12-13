<?php
namespace App\Tests\Entities;

use App\Entities\Licenses;
use App\Entities\SoftDelete;
use App\Entities\Users;
use App\Entity\FresAccounts;
use PHPUnit\Framework\TestCase;

/** Hilfsfunktionen aus Loeschmodell und Nulldaten-Bereinigung (12/2026). */
class LoeschmodellHelperTest extends TestCase
{
    private function account(string $username): FresAccounts
    {
        $u = new FresAccounts();
        $u->setUsername($username);
        return $u;
    }

    public function testSoftDeleteFilter(): void
    {
        $this->assertSame('b.isDeleted = false', SoftDelete::notDeleted('b'));
        $this->assertSame('a.is_deleted = 0', SoftDelete::notDeletedSql('a'));
    }

    public function testOriginalLoginAusAltemLoeschmuster(): void
    {
        $u = $this->account('geloescht_22.12.2025_10:36_madams');

        $this->assertTrue(Users::HasOldDeletedLogin($u));
        $this->assertSame('madams', Users::GetOriginalUsername($u));
    }

    public function testLoginMitUnterstrichImNamenBleibtVollstaendig(): void
    {
        $u = $this->account('geloescht_01.01.2024_10:00_zz_p5_alt');

        $this->assertSame('zz_p5_alt', Users::GetOriginalUsername($u));
    }

    public function testNormalerLoginBleibtUnveraendert(): void
    {
        $u = $this->account('jfetzer');

        $this->assertFalse(Users::HasOldDeletedLogin($u));
        $this->assertSame('jfetzer', Users::GetOriginalUsername($u));
    }

    public function testLoginDerNurMitGeloeschtBeginntIstKeinAltmuster(): void
    {
        $this->assertFalse(Users::HasOldDeletedLogin($this->account('geloescht_ohne_datum')));
    }

    public function testIsDeletedNutztFlagNichtStatus(): void
    {
        $u = $this->account('pilot');
        $u->setStatus('geloescht');           // nur Status-Text: gilt nicht als geloescht
        $this->assertFalse(Users::isDeleted($u));

        $u->markDeleted(null);
        $this->assertTrue(Users::isDeleted($u));
    }

    public function testAltePlatzhalterFuerUnbegrenztGeltenAlsLeer(): void
    {
        $this->assertNull(Licenses::ChangeValidUntil_Null(null));
        $this->assertNull(Licenses::ChangeValidUntil_Null(\DateTime::createFromFormat('Y-m-d', '0000-01-01')));

        $echt = new \DateTime('2027-12-31');
        $this->assertSame($echt, Licenses::ChangeValidUntil_Null($echt));
    }
}
