<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Shop-Verkauf: offene Position am Kundenkonto (Artikel oder Freitext), die der Abrechnungslauf bis zum Stichtag auf
 * die Monatsrechnung nimmt (invoice_id). Offen = ohne Beleg; nur offene Verkäufe lassen sich ändern oder löschen
 * (Löschen nur als Kennzeichen).
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_account_item')]
#[ORM\Index(name: 'idx_item_open', columns: ['clientid', 'invoice_id', 'item_date'])]
#[ORM\Index(name: 'idx_item_account', columns: ['account_id'])]
#[ORM\Index(name: 'idx_item_article', columns: ['article_id'])]
#[ORM\Index(name: 'idx_item_invoice', columns: ['invoice_id'])]
#[ORM\HasLifecycleCallbacks]
class AccountItem
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'account_id', type: 'integer')]
    private int $accountId;

    #[ORM\Column(name: 'item_date', type: 'date_immutable')]
    private \DateTimeImmutable $itemDate;

    #[ORM\Column(name: 'article_id', type: 'integer', nullable: true)]
    private ?int $articleId = null;

    #[ORM\Column(type: 'string', length: 120)]
    private string $text1 = '';

    #[ORM\Column(type: 'string', length: 120, nullable: true)]
    private ?string $text2 = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 3)]
    private string $quantity = '1.000';

    #[ORM\Column(type: 'string', length: 10, nullable: true)]
    private ?string $unit = null;

    #[ORM\Column(name: 'unit_price', type: 'decimal', precision: 14, scale: 5)]
    private string $unitPrice = '0.00000';

    #[ORM\Column(name: 'discount_pct', type: 'decimal', precision: 5, scale: 2, options: ['default' => '0.00'])]
    private string $discountPct = '0.00';

    #[ORM\Column(name: 'vat_rate', type: 'decimal', precision: 5, scale: 2)]
    private string $vatRate = '19.00';

    #[ORM\Column(type: 'decimal', precision: 12, scale: 2)]
    private string $net = '0.00';

    #[ORM\Column(name: 'invoice_id', type: 'integer', nullable: true)]
    private ?int $invoiceId = null;

    #[ORM\Column(name: 'is_deleted', type: 'boolean', options: ['default' => 0])]
    private bool $isDeleted = false;

    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(name: 'deleted_by', type: 'string', length: 100, nullable: true)]
    private ?string $deletedBy = null;

    /** Legt einen Verkauf für ein Kundenkonto an. */
    public function __construct(int $clientid, int $accountId, \DateTimeImmutable $itemDate)
    {
        $this->clientid  = $clientid;
        $this->accountId = $accountId;
        $this->itemDate  = $itemDate;
    }

    /**
     * Setzt Datum, Artikel, Text, Menge, Einheit, Einzelpreis (netto), Rabatt und MwSt; netto = Menge × Preis × (1 − Rabatt).
     * Nur solange der Verkauf offen ist.
     */
    public function fill(\DateTimeImmutable $date, ?int $articleId, string $text1, ?string $text2, string $qty, ?string $unit,
        string $price, string $discount, string $vat): static
    {
        $this->assertOpen();
        [$this->itemDate, $this->articleId, $this->text1, $this->text2, $this->quantity, $this->unit, $this->unitPrice, $this->discountPct, $this->vatRate]
            = [$date, $articleId, $text1, $text2, $qty, $unit, $price, $discount, $vat];
        $this->net = number_format(round((float) $qty * (float) $price * (1 - (float) $discount / 100), 2), 2, '.', '');

        return $this;
    }

    /** Kennzeichnet den (offenen) Verkauf als gelöscht. */
    public function delete(string $by): static
    {
        $this->assertOpen();
        [$this->isDeleted, $this->deletedAt, $this->deletedBy] = [true, new \DateTimeImmutable(), $by];

        return $this;
    }

    /** Verhindert Änderungen an Verkäufen, die schon auf einem Beleg stehen. */
    private function assertOpen(): void
    {
        if ($this->invoiceId !== null || $this->isDeleted) {
            throw new \LogicException('Der Verkauf steht schon auf einem Beleg oder ist gelöscht.');
        }
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert den Mandanten. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Kundenkonto. */
    public function getAccountId(): int { return $this->accountId; }
    /** Liefert das Verkaufsdatum. */
    public function getItemDate(): \DateTimeImmutable { return $this->itemDate; }
    /** Liefert den Artikel (oder null bei Freitext). */
    public function getArticleId(): ?int { return $this->articleId; }
    /** Liefert Textzeile 1. */
    public function getText1(): string { return $this->text1; }
    /** Liefert Textzeile 2. */
    public function getText2(): ?string { return $this->text2; }
    /** Liefert die Menge. */
    public function getQuantity(): string { return $this->quantity; }
    /** Liefert die Einheit. */
    public function getUnit(): ?string { return $this->unit; }
    /** Liefert den Einzelpreis netto. */
    public function getUnitPrice(): string { return $this->unitPrice; }
    /** Liefert den Rabatt in Prozent. */
    public function getDiscountPct(): string { return $this->discountPct; }
    /** Liefert den MwSt-Satz. */
    public function getVatRate(): string { return $this->vatRate; }
    /** Liefert den Nettobetrag. */
    public function getNet(): string { return $this->net; }
    /** Liefert den Beleg, auf dem der Verkauf steht (null = offen). */
    public function getInvoiceId(): ?int { return $this->invoiceId; }
    /** Setzt den Beleg (Abrechnungslauf) bzw. gibt den Verkauf wieder frei (null). */
    public function setInvoiceId(?int $v): static { $this->invoiceId = $v; return $this; }
    /** Liefert, ob der Verkauf gelöscht ist. */
    public function isDeleted(): bool { return $this->isDeleted; }
}
