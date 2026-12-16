<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Flugzeugpreis pro Minute (netto) ab einem Datum. Nie ueberschreiben: Ein neuer Preis ist eine neue
 * Zeile mit spaeterem valid_from; der alte gilt bis zum Vortag. So entsteht die Preishistorie.
 * Massgeblich ist das Flugdatum. price_group = null: Standardpreis.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_aircraft_rate')]
#[ORM\Index(name: 'idx_aircraft_rate_lookup', columns: ['aircraft_id', 'rate_kind', 'valid_from'])]
#[ORM\Index(name: 'idx_aircraft_rate_client', columns: ['clientid'])]
#[ORM\HasLifecycleCallbacks]
class AircraftRate
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'aircraft_id', type: 'integer')]
    private int $aircraftId;

    #[ORM\ManyToOne(targetEntity: PriceGroup::class)]
    #[ORM\JoinColumn(name: 'price_group_id', referencedColumnName: 'id', nullable: true)]
    private ?PriceGroup $priceGroup = null;

    #[ORM\Column(name: 'rate_kind', type: 'string', length: 10)]
    private string $rateKind;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable')]
    private \DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'price_per_min', type: 'decimal', precision: 12, scale: 5)]
    private string $pricePerMin;

    #[ORM\Column(name: 'vat_rate', type: 'decimal', precision: 5, scale: 2, options: ['default' => '19.00'])]
    private string $vatRate = '19.00';

    #[ORM\Column(name: 'billing_basis', type: 'string', length: 10, options: ['default' => 'block'])]
    private string $billingBasis = BillingConst::BASIS_BLOCK;

    #[ORM\Column(name: 'remark', type: 'string', length: 255, nullable: true)]
    private ?string $remark = null;

    public function __construct(int $clientid, int $aircraftId, ?PriceGroup $group, string $rateKind, \DateTimeImmutable $validFrom, string $pricePerMin, string $vatRate = '19.00')
    {
        $this->clientid    = $clientid;
        $this->aircraftId  = $aircraftId;
        $this->priceGroup  = $group;
        $this->rateKind    = BillingConst::assertIn($rateKind, BillingConst::RATE_KINDS, 'rate_kind');
        $this->validFrom   = $validFrom;
        $this->pricePerMin = $pricePerMin;
        $this->vatRate     = $vatRate;
    }

    public function getId(): ?int { return $this->id; }
    public function getClientid(): int { return $this->clientid; }
    public function getAircraftId(): int { return $this->aircraftId; }
    public function getPriceGroup(): ?PriceGroup { return $this->priceGroup; }
    public function getRateKind(): string { return $this->rateKind; }
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    public function getPricePerMin(): string { return $this->pricePerMin; }
    public function getVatRate(): string { return $this->vatRate; }
    public function getBillingBasis(): string { return $this->billingBasis; }
    public function setBillingBasis(string $v): static { $this->billingBasis = BillingConst::assertIn($v, BillingConst::BILLING_BASES, 'billing_basis'); return $this; }
    public function getRemark(): ?string { return $this->remark; }
    public function setRemark(?string $v): static { $this->remark = $v; return $this; }
}
