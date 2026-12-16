<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Früherer Kundenrabatt für einen Zeitraum (Rabatt-Geschichte, Martin 2026-12-16). Der aktuelle Rabatt steht in
 * AccountBilling; ein Eintrag hier gilt nur von valid_from (leer = von Anfang an) bis valid_to. Flüge außerhalb aller
 * Zeiträume bekommen den aktuellen Rabatt. Entsteht aus den Altsystem-Rechnungen und beim Ändern des Rabatts.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_account_discount')]
#[ORM\Index(name: 'idx_account_discount_lookup', columns: ['clientid', 'account_id', 'valid_to'])]
#[ORM\Index(name: 'idx_account_discount_account', columns: ['account_id'])]
#[ORM\HasLifecycleCallbacks]
class AccountDiscount
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'account_id', type: 'integer')]
    private int $accountId;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'valid_to', type: 'date_immutable')]
    private \DateTimeImmutable $validTo;

    #[ORM\Column(name: 'discount_pct', type: 'decimal', precision: 5, scale: 2)]
    private string $discountPct;

    #[ORM\Column(name: 'remark', type: 'string', length: 255, nullable: true)]
    private ?string $remark = null;

    /** Legt einen früheren Rabatt für einen Zeitraum an (von leer = von Anfang an). */
    public function __construct(int $clientid, int $accountId, ?\DateTimeImmutable $validFrom, \DateTimeImmutable $validTo, string $discountPct)
    {
        $this->clientid    = $clientid;
        $this->accountId   = $accountId;
        $this->validFrom   = $validFrom;
        $this->validTo     = $validTo;
        $this->discountPct = $discountPct;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Kundenkonto. */
    public function getAccountId(): int { return $this->accountId; }
    /** Liefert den Beginn (leer = von Anfang an). */
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    /** Liefert das Ende (einschließlich). */
    public function getValidTo(): \DateTimeImmutable { return $this->validTo; }
    /** Liefert den Rabatt in Prozent. */
    public function getDiscountPct(): string { return $this->discountPct; }
    /** Liefert die Bemerkung. */
    public function getRemark(): ?string { return $this->remark; }
    /** Setzt die Bemerkung. */
    public function setRemark(?string $v): static { $this->remark = $v; return $this; }

    /** Prüft, ob der Rabatt am Tag gilt. */
    public function covers(\DateTimeImmutable $day): bool
    {
        $d = $day->format('Y-m-d');

        return ($this->validFrom === null || $this->validFrom->format('Y-m-d') <= $d) && $d <= $this->validTo->format('Y-m-d');
    }
}
