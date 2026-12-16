<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Lehrerpreis pro Minute (netto), separat auf der Rechnung ausgewiesen (Martin 2026-12-16).
 * instructor_account_id = null: gilt fuer alle Lehrer; ein Eintrag je Lehrer geht vor.
 * Lehrerminuten = Blockzeit, Briefing zaehlt nicht.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_instructor_rate')]
#[ORM\Index(name: 'idx_instructor_rate_lookup', columns: ['clientid', 'instructor_account_id', 'valid_from'])]
#[ORM\Index(name: 'idx_instructor_rate_account', columns: ['instructor_account_id'])]
#[ORM\HasLifecycleCallbacks]
class InstructorRate
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'instructor_account_id', type: 'integer', nullable: true)]
    private ?int $instructorAccountId;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable')]
    private \DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'price_per_min', type: 'decimal', precision: 12, scale: 5)]
    private string $pricePerMin;

    #[ORM\Column(name: 'vat_rate', type: 'decimal', precision: 5, scale: 2, options: ['default' => '19.00'])]
    private string $vatRate = '19.00';

    #[ORM\Column(name: 'remark', type: 'string', length: 255, nullable: true)]
    private ?string $remark = null;

    public function __construct(int $clientid, ?int $instructorAccountId, \DateTimeImmutable $validFrom, string $pricePerMin, string $vatRate = '19.00')
    {
        $this->clientid            = $clientid;
        $this->instructorAccountId = $instructorAccountId;
        $this->validFrom           = $validFrom;
        $this->pricePerMin         = $pricePerMin;
        $this->vatRate             = $vatRate;
    }

    public function getId(): ?int { return $this->id; }
    public function getClientid(): int { return $this->clientid; }
    public function getInstructorAccountId(): ?int { return $this->instructorAccountId; }
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    public function getPricePerMin(): string { return $this->pricePerMin; }
    public function getVatRate(): string { return $this->vatRate; }
    public function getRemark(): ?string { return $this->remark; }
    public function setRemark(?string $v): static { $this->remark = $v; return $this; }
}
