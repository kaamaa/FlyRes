<?php

namespace App\Tests\Integration\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Security\Voter\BillingVoter;
use App\Tests\DatabaseTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

/**
 * Abrechnung nur fuer System-Admins des eigenen Mandanten, und BILLING nur bei eingeschalteter Abrechnung.
 */
final class BillingVoterTest extends DatabaseTestCase
{
    /** System-Admin darf einrichten, aber BILLING erst bei eingeschalteter Abrechnung. */
    public function testSystemAdminCanSetUpButNotUseWhileDisabled(): void
    {
        $t    = $this->createTenant();
        $user = $this->createUser($t, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);

        self::assertTrue($this->granted($user, BillingVoter::BILLING_SETUP));
        self::assertFalse($this->granted($user, BillingVoter::BILLING), 'ohne Eintrag ist die Abrechnung aus');

        $this->billing($t, false);
        self::assertFalse($this->granted($user, BillingVoter::BILLING), 'ausgeschaltet');
    }

    /** Eingeschaltet: System- und Global-Admin bekommen BILLING. */
    public function testSystemAndGlobalAdminWhenEnabled(): void
    {
        $t = $this->createTenant();
        $this->billing($t, true);

        self::assertTrue($this->granted($this->createUser($t, 'sysadmin', ['ROLE_SYSTEM_ADMIN']), BillingVoter::BILLING));
        self::assertTrue($this->granted($this->createUser($t, 'global', ['ROLE_GLOBAL_ADMIN']), BillingVoter::BILLING));
    }

    /** Admin, Fluglehrer und Pilot bekommen nie Abrechnungsrechte. */
    public function testLowerRolesNeverGetBilling(): void
    {
        $t = $this->createTenant();
        $this->billing($t, true);

        foreach (['ROLE_ADMIN', 'ROLE_FI', 'ROLE_PILOT'] as $role) {
            $u = $this->createUser($t, strtolower(substr($role, 5)), [$role]);
            self::assertFalse($this->granted($u, BillingVoter::BILLING), $role);
            self::assertFalse($this->granted($u, BillingVoter::BILLING_SETUP), $role);
        }
    }

    /** Eingeschaltete Abrechnung eines anderen Mandanten zählt nicht. */
    public function testEnabledForOtherTenantDoesNotCount(): void
    {
        $own   = $this->createTenant('Eigener Verein');
        $other = $this->createTenant('Anderer Verein');
        $this->billing($other, true);

        $user = $this->createUser($own, 'sysadmin', ['ROLE_SYSTEM_ADMIN']);
        self::assertFalse($this->granted($user, BillingVoter::BILLING));
    }

    /** Schaltet die Abrechnung für einen Mandanten an/aus und leert den Zwischenspeicher des Voters. */
    private function billing(FresClient $t, bool $enabled): void
    {
        $b = $this->em->find(ClientBilling::class, $t->getId()) ?? new ClientBilling($t->getId());
        $b->setEnabled($enabled)->touchBy('test');
        $this->em->persist($b);
        $this->em->flush();
        static::getContainer()->get(BillingVoter::class)->reset();
    }

    /** Fragt die Rechteprüfung für einen Nutzer und ein Recht. */
    private function granted(FresAccounts $user, string $attribute): bool
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return static::getContainer()->get(AccessDecisionManagerInterface::class)->decide($token, [$attribute]);
    }
}
