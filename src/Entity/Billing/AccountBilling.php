<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Kundendaten zu einem FlyRes-Konto (1:1, Schluessel = account_id). Entscheidung 2026-12-15: keine eigene
 * Kundentabelle, sondern die Konten erweitern; technisch getrennt, damit das Login-Konto schlank bleibt.
 * access_type: pilot (wie heute), portal (nur Rechnungen ansehen, nicht buchbar), keiner (Altkunde).
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_account_billing')]
#[ORM\UniqueConstraint(name: 'uk_account_billing_number', columns: ['clientid', 'customer_number'])]
#[ORM\Index(name: 'idx_account_billing_client', columns: ['clientid', 'access_type'])]
#[ORM\HasLifecycleCallbacks]
class AccountBilling
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\Column(name: 'account_id', type: 'integer')]
    private int $accountId;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'customer_number', type: 'string', length: 20, nullable: true)]
    private ?string $customerNumber = null;

    #[ORM\Column(name: 'access_type', type: 'string', length: 10, options: ['default' => 'pilot'])]
    private string $accessType = BillingConst::ACCESS_PILOT;

    #[ORM\Column(name: 'salutation', type: 'string', length: 30, nullable: true)]
    private ?string $salutation = null;

    #[ORM\Column(name: 'title', type: 'string', length: 40, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(name: 'company', type: 'string', length: 128, nullable: true)]
    private ?string $company = null;

    #[ORM\Column(name: 'street', type: 'string', length: 100, nullable: true)]
    private ?string $street = null;

    #[ORM\Column(name: 'zip', type: 'string', length: 10, nullable: true)]
    private ?string $zip = null;

    #[ORM\Column(name: 'city', type: 'string', length: 60, nullable: true)]
    private ?string $city = null;

    #[ORM\Column(name: 'country', type: 'string', length: 2, nullable: true, options: ['fixed' => true])]
    private ?string $country = null;

    #[ORM\Column(name: 'birth_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $birthDate = null;

    #[ORM\Column(name: 'birth_place', type: 'string', length: 60, nullable: true)]
    private ?string $birthPlace = null;

    #[ORM\Column(name: 'vat_id', type: 'string', length: 20, nullable: true)]
    private ?string $vatId = null;

    #[ORM\ManyToOne(targetEntity: PriceGroup::class)]
    #[ORM\JoinColumn(name: 'price_group_id', referencedColumnName: 'id', nullable: true)]
    private ?PriceGroup $priceGroup = null;

    #[ORM\Column(name: 'discount_pct', type: 'decimal', precision: 5, scale: 2, options: ['default' => '0.00'])]
    private string $discountPct = '0.00';

    #[ORM\Column(name: 'invoice_by_mail', type: 'boolean', options: ['default' => 1])]
    private bool $invoiceByMail = true;

    #[ORM\Column(name: 'collective_invoice', type: 'boolean', options: ['default' => 1])]
    private bool $collectiveInvoice = true;

    #[ORM\Column(name: 'remark', type: 'text', nullable: true)]
    private ?string $remark = null;

    #[ORM\Column(name: 'fsm_customer_number', type: 'string', length: 6, nullable: true)]
    private ?string $fsmCustomerNumber = null;

    public function __construct(int $accountId, int $clientid)
    {
        $this->accountId = $accountId;
        $this->clientid  = $clientid;
    }

    public function getAccountId(): int { return $this->accountId; }
    public function getClientid(): int { return $this->clientid; }
    public function getCustomerNumber(): ?string { return $this->customerNumber; }
    public function setCustomerNumber(?string $v): static { $this->customerNumber = $v; return $this; }
    public function getAccessType(): string { return $this->accessType; }
    public function setAccessType(string $v): static { $this->accessType = BillingConst::assertIn($v, BillingConst::ACCESS_TYPES, 'access_type'); return $this; }
    public function getSalutation(): ?string { return $this->salutation; }
    public function setSalutation(?string $v): static { $this->salutation = $v; return $this; }
    public function getTitle(): ?string { return $this->title; }
    public function setTitle(?string $v): static { $this->title = $v; return $this; }
    public function getCompany(): ?string { return $this->company; }
    public function setCompany(?string $v): static { $this->company = $v; return $this; }
    public function getStreet(): ?string { return $this->street; }
    public function setStreet(?string $v): static { $this->street = $v; return $this; }
    public function getZip(): ?string { return $this->zip; }
    public function setZip(?string $v): static { $this->zip = $v; return $this; }
    public function getCity(): ?string { return $this->city; }
    public function setCity(?string $v): static { $this->city = $v; return $this; }
    public function getCountry(): ?string { return $this->country; }
    public function setCountry(?string $v): static { $this->country = $v === null ? null : strtoupper($v); return $this; }
    public function getBirthDate(): ?\DateTimeImmutable { return $this->birthDate; }
    public function setBirthDate(?\DateTimeImmutable $v): static { $this->birthDate = $v; return $this; }
    public function getBirthPlace(): ?string { return $this->birthPlace; }
    public function setBirthPlace(?string $v): static { $this->birthPlace = $v; return $this; }
    public function getVatId(): ?string { return $this->vatId; }
    public function setVatId(?string $v): static { $this->vatId = $v; return $this; }
    public function getPriceGroup(): ?PriceGroup { return $this->priceGroup; }
    public function setPriceGroup(?PriceGroup $v): static { $this->priceGroup = $v; return $this; }
    public function getDiscountPct(): string { return $this->discountPct; }
    public function setDiscountPct(string $v): static { $this->discountPct = $v; return $this; }
    public function isInvoiceByMail(): bool { return $this->invoiceByMail; }
    public function setInvoiceByMail(bool $v): static { $this->invoiceByMail = $v; return $this; }
    public function isCollectiveInvoice(): bool { return $this->collectiveInvoice; }
    public function setCollectiveInvoice(bool $v): static { $this->collectiveInvoice = $v; return $this; }
    public function getRemark(): ?string { return $this->remark; }
    public function setRemark(?string $v): static { $this->remark = $v; return $this; }
    public function getFsmCustomerNumber(): ?string { return $this->fsmCustomerNumber; }
    public function setFsmCustomerNumber(?string $v): static { $this->fsmCustomerNumber = $v; return $this; }
}
