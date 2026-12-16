<?php

namespace App\Security\Voter;

use App\Entity\Billing\ClientBilling;
use App\Entity\FresAccounts;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Rechte fuer die Abrechnung (docs/stufe1-stammdaten-plan.md, Abschnitt 1).
 *
 *  - BILLING_SETUP: Abrechnung fuer den eigenen Mandanten einrichten bzw. einschalten.
 *                   Erlaubt fuer System-Admins (Global-Admins erben das).
 *  - BILLING:       alle Abrechnungsfunktionen (Stammdaten, spaeter Flugbuch, Rechnungen).
 *                   Erlaubt fuer System-Admins, und nur wenn die Abrechnung fuer den Mandanten
 *                   eingeschaltet ist (fres_client_billing.enabled).
 *
 * Spaeter soll das Recht auch einzelnen Konten (z. B. Buchhaltung, ROLE_BILLING) gegeben werden
 * koennen – dann aendert sich nur requiredRole(), Seiten und Controller bleiben gleich.
 * Mandant ist immer der des angemeldeten Kontos.
 */
final class BillingVoter extends Voter implements ResetInterface
{
    public const BILLING       = 'BILLING';
    public const BILLING_SETUP = 'BILLING_SETUP';

    private const REQUIRED_ROLE = 'ROLE_SYSTEM_ADMIN';

    /** @var array<int, bool> Mandant => Abrechnung an (je Request zwischengespeichert) */
    private array $enabled = [];

    /** Bekommt Rollenprüfung und Datenbankzugriff. */
    public function __construct(
        private readonly AccessDecisionManagerInterface $decisions,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Zuständig nur für die Rechte BILLING und BILLING_SETUP. */
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::BILLING || $attribute === self::BILLING_SETUP;
    }

    /** Entscheidet: System-Admin nötig; für BILLING muss zusätzlich die Abrechnung des eigenen Mandanten eingeschaltet sein. */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof FresAccounts || $user->getClientid() === null) {
            return false;
        }
        // Rollen-Hierarchie beachten (Global-Admin erbt System-Admin).
        if (!$this->decisions->decide($token, [self::REQUIRED_ROLE])) {
            $vote?->addReason('Abrechnung nur fuer System-Admins.');

            return false;
        }
        if ($attribute === self::BILLING_SETUP) {
            return true;
        }

        return $this->isEnabled((int) $user->getClientid());
    }

    /** Zwischenspeicher leeren (zwischen Requests, kernel.reset). */
    public function reset(): void
    {
        $this->enabled = [];
    }

    /** Liefert, ob die Abrechnung für den Mandanten eingeschaltet ist (je Request zwischengespeichert). */
    public function isEnabled(int $clientid): bool
    {
        return $this->enabled[$clientid] ??= (bool) $this->em->find(ClientBilling::class, $clientid)?->isEnabled();
    }
}
