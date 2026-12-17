<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Position eines Belegs (Flugzeit, Lehrer, Landungen, Artikel, Text). Bei Flugpositionen mit Verweis auf den Flug.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_invoice_line')]
#[ORM\Index(name: 'idx_invoice_line_invoice', columns: ['invoice_id'])]
#[ORM\Index(name: 'idx_invoice_line_flight', columns: ['flight_id'])]
#[ORM\Index(name: 'idx_invoice_line_article', columns: ['article_id'])]
#[ORM\Index(name: 'idx_invoice_line_item', columns: ['account_item_id'])]
#[ORM\Index(name: 'idx_invoice_line_special', columns: ['special_rate_id'])]
class InvoiceLine
{
    /** Positionsarten des Altsystems => Bezeichnung. */
    public const KINDS = ['F1' => 'Flugzeug', 'FT' => 'Lehrer', 'LD' => 'Landungen', 'MA' => 'Artikel', 'AT' => 'Artikel', 'TE' => 'Text', 'ET' => 'Text'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'invoice_id', type: 'integer')]
    private int $invoiceId;

    #[ORM\Column(name: 'position', type: 'smallint')]
    private int $position;

    #[ORM\Column(name: 'kind', type: 'string', length: 4, nullable: true)]
    private ?string $kind = null;

    #[ORM\Column(name: 'text1', type: 'string', length: 120, nullable: true)]
    private ?string $text1 = null;

    #[ORM\Column(name: 'text2', type: 'string', length: 120, nullable: true)]
    private ?string $text2 = null;

    #[ORM\Column(name: 'quantity', type: 'decimal', precision: 12, scale: 3, nullable: true)]
    private ?string $quantity = null;

    #[ORM\Column(name: 'unit', type: 'string', length: 10, nullable: true)]
    private ?string $unit = null;

    #[ORM\Column(name: 'unit_price', type: 'decimal', precision: 12, scale: 5, nullable: true)]
    private ?string $unitPrice = null;

    /** Landegebühr je Landung laut Regel beim Erstellen des Entwurfs (Vergleich mit dem korrigierten Preis). */
    #[ORM\Column(name: 'rule_price', type: 'decimal', precision: 12, scale: 5, nullable: true)]
    private ?string $rulePrice = null;

    #[ORM\Column(name: 'discount_pct', type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $discountPct = null;

    #[ORM\Column(name: 'vat_rate', type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $vatRate = null;

    #[ORM\Column(name: 'net', type: 'decimal', precision: 12, scale: 2)]
    private string $net;

    #[ORM\Column(name: 'gross', type: 'decimal', precision: 12, scale: 2, nullable: true)]
    private ?string $gross = null;

    #[ORM\Column(name: 'service_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $serviceDate = null;

    #[ORM\Column(name: 'aircraft', type: 'string', length: 10, nullable: true)]
    private ?string $aircraft = null;

    #[ORM\Column(name: 'legacy_flight_no', type: 'integer', nullable: true)]
    private ?int $legacyFlightNo = null;

    #[ORM\Column(name: 'flight_id', type: 'integer', nullable: true)]
    private ?int $flightId = null;

    #[ORM\Column(name: 'article_id', type: 'integer', nullable: true)]
    private ?int $articleId = null;

    /** Shop-Verkauf, aus dem die Position stammt (Abrechnungslauf). */
    #[ORM\Column(name: 'account_item_id', type: 'integer', nullable: true)]
    private ?int $accountItemId = null;

    /** Sonderpreis-Regel, aus der der Flugzeugpreis der Zeile stammt. */
    #[ORM\Column(name: 'special_rate_id', type: 'integer', nullable: true)]
    private ?int $specialRateId = null;

    /** Im Entwurf von Hand geändert bzw. ergänzt: wann und von wem. */
    #[ORM\Column(name: 'edited_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $editedAt = null;

    #[ORM\Column(name: 'edited_by', type: 'string', length: 100, nullable: true)]
    private ?string $editedBy = null;

    /** Legt eine Position mit Nettobetrag an. */
    public function __construct(int $invoiceId, int $position, string $net)
    {
        $this->invoiceId = $invoiceId;
        $this->position  = $position;
        $this->net       = $net;
    }

    /** Setzt alle Angaben der Position auf einmal (Übernahme). */
    public function fill(?string $kind, ?string $text1, ?string $text2, ?string $quantity, ?string $unit, ?string $unitPrice,
        ?string $discountPct, ?string $vatRate, ?string $gross, ?\DateTimeImmutable $serviceDate, ?string $aircraft, ?int $legacyFlightNo, ?int $flightId): static
    {
        [$this->kind, $this->text1, $this->text2, $this->quantity, $this->unit, $this->unitPrice, $this->discountPct, $this->vatRate,
            $this->gross, $this->serviceDate, $this->aircraft, $this->legacyFlightNo, $this->flightId]
            = [$kind, $text1, $text2, $quantity, $unit, $unitPrice, $discountPct, $vatRate, $gross, $serviceDate, $aircraft, $legacyFlightNo, $flightId];

        return $this;
    }

    /** Liefert die Landegebühr je Landung laut Regel (nur Landungs-Positionen). */
    public function getRulePrice(): ?string { return $this->rulePrice; }
    /** Setzt die Landegebühr je Landung laut Regel. */
    public function setRulePrice(?string $v): static { $this->rulePrice = $v; return $this; }
    /** Liefert, wann die Position von Hand geändert wurde. */
    public function getEditedAt(): ?\DateTimeImmutable { return $this->editedAt; }
    /** Liefert, wer die Position von Hand geändert hat. */
    public function getEditedBy(): ?string { return $this->editedBy; }

    /**
     * Ändert eine Entwurfsposition von Hand (Text, Menge, Einheit, Einzelpreis, Rabatt, MwSt) und rechnet netto/brutto neu.
     * Netto = Menge × Einzelpreis × (1 − Rabatt), auf Cent.
     */
    public function edit(?string $text1, ?string $text2, string $quantity, ?string $unit, string $unitPrice, string $discountPct, string $vatRate, string $by): static
    {
        $net = round((float) $quantity * (float) $unitPrice * (1 - (float) $discountPct / 100), 2);
        [$this->text1, $this->text2, $this->quantity, $this->unit, $this->unitPrice, $this->discountPct, $this->vatRate]
            = [$text1, $text2, $quantity, $unit, $unitPrice, $discountPct, $vatRate];
        $this->net       = number_format($net, 2, '.', '');
        $this->gross     = number_format(round($net * (1 + (float) $vatRate / 100), 2), 2, '.', '');
        $this->editedAt  = new \DateTimeImmutable();
        $this->editedBy  = $by;

        return $this;
    }

    /** Setzt die Positionsnummer (nach Löschen/Ergänzen neu durchzählen). */
    public function setPosition(int $p): static { $this->position = $p; return $this; }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert den Beleg. */
    public function getInvoiceId(): int { return $this->invoiceId; }
    /** Liefert die laufende Nummer im Beleg. */
    public function getPosition(): int { return $this->position; }
    /** Liefert die Positionsart. */
    public function getKind(): ?string { return $this->kind; }
    /** Setzt die Art der Position (Artikel, freie Position, Textzeile). */
    public function setKind(?string $v): static { $this->kind = $v; return $this; }
    /** Liefert Textzeile 1. */
    public function getText1(): ?string { return $this->text1; }
    /** Liefert Textzeile 2. */
    public function getText2(): ?string { return $this->text2; }
    /** Liefert die Menge. */
    public function getQuantity(): ?string { return $this->quantity; }
    /** Liefert die Einheit. */
    public function getUnit(): ?string { return $this->unit; }
    /** Liefert den Einzelpreis netto. */
    public function getUnitPrice(): ?string { return $this->unitPrice; }
    /** Liefert den Rabatt in Prozent. */
    public function getDiscountPct(): ?string { return $this->discountPct; }
    /** Liefert den MwSt-Satz. */
    public function getVatRate(): ?string { return $this->vatRate; }
    /** Liefert den Nettobetrag. */
    public function getNet(): string { return $this->net; }
    /** Liefert den Bruttobetrag. */
    public function getGross(): ?string { return $this->gross; }
    /** Liefert das Leistungsdatum. */
    public function getServiceDate(): ?\DateTimeImmutable { return $this->serviceDate; }
    /** Liefert die Flugzeugkennung. */
    public function getAircraft(): ?string { return $this->aircraft; }
    /** Liefert die Flugnummer im Altsystem. */
    public function getLegacyFlightNo(): ?int { return $this->legacyFlightNo; }
    /** Liefert den Artikel. */
    public function getArticleId(): ?int { return $this->articleId; }
    /** Setzt den Artikel. */
    public function setArticleId(?int $v): static { $this->articleId = $v; return $this; }
    /** Liefert den Shop-Verkauf, aus dem die Position stammt. */
    public function getAccountItemId(): ?int { return $this->accountItemId; }
    /** Setzt den Shop-Verkauf, aus dem die Position stammt. */
    public function setAccountItemId(?int $v): static { $this->accountItemId = $v; return $this; }
    /** Liefert die Sonderpreis-Regel der Zeile. */
    public function getSpecialRateId(): ?int { return $this->specialRateId; }
    /** Setzt die Sonderpreis-Regel der Zeile. */
    public function setSpecialRateId(?int $v): static { $this->specialRateId = $v; return $this; }
    /** Liefert den Flug in FlyRes. */
    public function getFlightId(): ?int { return $this->flightId; }
}
