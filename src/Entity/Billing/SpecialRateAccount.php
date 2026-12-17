<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/** Kunde einer Sonderpreis-Regel (Zuordnung Regel ↔ Konto). */
#[ORM\Entity]
#[ORM\Table(name: 'fres_special_rate_account')]
#[ORM\Index(name: 'idx_special_rate_account', columns: ['account_id'])]
class SpecialRateAccount
{
    #[ORM\Id]
    #[ORM\Column(name: 'special_rate_id', type: 'integer')]
    private int $specialRateId;

    #[ORM\Id]
    #[ORM\Column(name: 'account_id', type: 'integer')]
    private int $accountId;

    /** Ordnet einen Kunden einer Regel zu. */
    public function __construct(int $specialRateId, int $accountId)
    {
        $this->specialRateId = $specialRateId;
        $this->accountId     = $accountId;
    }

    /** Liefert die Regel. */
    public function getSpecialRateId(): int { return $this->specialRateId; }
    /** Liefert das Kundenkonto. */
    public function getAccountId(): int { return $this->accountId; }
}
