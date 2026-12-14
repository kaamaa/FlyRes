<?php
namespace App\Tests\Security;

use App\Entity\FresAccounts;
use App\Repository\UserRepository;
use App\Security\FresUserProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

/**
 * Laufende Sitzungen: geloeschte und gesperrte Nutzer werden beim Refresh jedes Requests
 * abgemeldet (docs/loeschmodell-plan.md, Phase 1), ebenso Nutzer deaktivierter Mandanten.
 */
class FresUserProviderTest extends TestCase
{
    private function user(): FresAccounts
    {
        $u = new FresAccounts();
        (new \ReflectionProperty(FresAccounts::class, 'id'))->setValue($u, 42);
        $u->setClientid(1);
        $u->setUsername('pilot');
        $u->setStatus('0');
        $u->setIslocked(false);
        return $u;
    }

    private function provider(?FresAccounts $found, bool $clientActive = true): FresUserProvider
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('isClientActive')->willReturn($clientActive);
        $repo->method('find')->willReturn($found);
        $repo->method('loadUserByIdentifier')->willReturn($found);
        return new FresUserProvider($repo);
    }

    public function testAktiverNutzerBleibtAngemeldet(): void
    {
        $u = $this->user();
        $this->assertSame($u, $this->provider($u)->refreshUser($u));
    }

    public function testGeloeschterNutzerWirdAbgemeldet(): void
    {
        $u = $this->user();
        $u->markDeleted(null);

        $this->expectException(UserNotFoundException::class);
        $this->provider($u)->refreshUser($u);
    }

    public function testGesperrterNutzerWirdAbgemeldet(): void
    {
        $u = $this->user();
        $u->setIslocked(true);

        $this->expectException(UserNotFoundException::class);
        $this->provider($u)->refreshUser($u);
    }

    public function testNutzerEinesDeaktiviertenMandantenWirdAbgemeldet(): void
    {
        $u = $this->user();

        $this->expectException(UserNotFoundException::class);
        $this->provider($u, false)->refreshUser($u);
    }

    public function testNichtMehrVorhandenerNutzerWirdAbgemeldet(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->provider(null)->refreshUser($this->user());
    }

    public function testUnbekannterLoginWirftStattNullZuliefern(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->provider(null)->loadUserByIdentifier('1:unbekannt');
    }
}
