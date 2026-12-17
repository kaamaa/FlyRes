<?php

namespace App\Twig;

use App\Billing\CustomerAccount;
use App\Entity\FresAccounts;
use App\Security\Voter\BillingVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig-Funktion fr_my_account(): ob der Menüpunkt „Mein Konto" für den Angemeldeten erscheint
 * (Abrechnung an und Kundensicht freigegeben; System-Admins mit Abrechnung sehen ihn als Vorschau).
 */
final class MyAccountExtension extends AbstractExtension
{
    /** Bekommt Anmeldung und Kundensicht. */
    public function __construct(private readonly Security $security, private readonly CustomerAccount $account)
    {
    }

    /** Meldet die Funktion fr_my_account an. */
    public function getFunctions(): array
    {
        return [new TwigFunction('fr_my_account', [$this, 'visible'])];
    }

    /** Liefert, ob „Mein Konto" für den angemeldeten Nutzer sichtbar ist. */
    public function visible(): bool
    {
        $u = $this->security->getUser();
        if (!$u instanceof FresAccounts || $u->getClientid() === null || !$this->security->isGranted('ROLE_PILOT')) {
            return false;
        }

        return $this->account->visibleFor((int) $u->getClientid(), $this->security->isGranted(BillingVoter::BILLING));
    }
}
