<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Beleg (Rechnung, Storno, Gutschrift, Barverkauf, Lieferschein, Angebot, Auftrag) mit Empfänger-Anschrift zum
 * Belegdatum und Summen. Die Dateien (PDF, E-Rechnungs-XML) liegen im Rechnungsarchiv, hier nur Pfad, SHA-256 und
 * Größe – einmal gesetzt, nie geändert (Unveränderbarkeit). Zunächst nur aus dem Altsystem übernommene Belege.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_invoice')]
#[ORM\UniqueConstraint(name: 'uniq_invoice_number', columns: ['clientid', 'number'])]
#[ORM\Index(name: 'idx_invoice_account', columns: ['clientid', 'account_id', 'invoice_date'])]
#[ORM\Index(name: 'idx_invoice_date', columns: ['clientid', 'invoice_date'])]
#[ORM\Index(name: 'idx_invoice_account_id', columns: ['account_id'])]
#[ORM\HasLifecycleCallbacks]
class Invoice
{
    use BillingAuditTrait;

    /** Belegarten (Kennbuchstabe wie im Altsystem) => Bezeichnung. */
    public const TYPES = [
        'R' => 'Rechnung', 'T' => 'Storno', 'G' => 'Gutschrift', 'B' => 'Barverkauf',
        'L' => 'Lieferschein', 'A' => 'Angebot', 'C' => 'Auftrag',
    ];

    public const SOURCE_LEGACY = 'altsystem';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'number', type: 'string', length: 20)]
    private string $number;

    #[ORM\Column(name: 'doc_type', type: 'string', length: 1, options: ['fixed' => true])]
    private string $docType;

    #[ORM\Column(name: 'invoice_date', type: 'date_immutable')]
    private \DateTimeImmutable $invoiceDate;

    #[ORM\Column(name: 'account_id', type: 'integer', nullable: true)]
    private ?int $accountId = null;

    #[ORM\Column(name: 'legacy_customer_number', type: 'string', length: 20, nullable: true)]
    private ?string $legacyCustomerNumber = null;

    #[ORM\Column(name: 'title', type: 'string', length: 60, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(name: 'subject', type: 'string', length: 255, nullable: true)]
    private ?string $subject = null;

    #[ORM\Column(name: 'salutation', type: 'string', length: 30, nullable: true)]
    private ?string $salutation = null;

    #[ORM\Column(name: 'name1', type: 'string', length: 120, nullable: true)]
    private ?string $name1 = null;

    #[ORM\Column(name: 'name2', type: 'string', length: 120, nullable: true)]
    private ?string $name2 = null;

    #[ORM\Column(name: 'attention', type: 'string', length: 60, nullable: true)]
    private ?string $attention = null;

    #[ORM\Column(name: 'street', type: 'string', length: 120, nullable: true)]
    private ?string $street = null;

    #[ORM\Column(name: 'zip', type: 'string', length: 20, nullable: true)]
    private ?string $zip = null;

    #[ORM\Column(name: 'city', type: 'string', length: 80, nullable: true)]
    private ?string $city = null;

    #[ORM\Column(name: 'country', type: 'string', length: 5, nullable: true)]
    private ?string $country = null;

    #[ORM\Column(name: 'net_total', type: 'decimal', precision: 12, scale: 2)]
    private string $netTotal = '0.00';

    #[ORM\Column(name: 'gross_total', type: 'decimal', precision: 12, scale: 2)]
    private string $grossTotal = '0.00';

    #[ORM\Column(name: 'cancels_number', type: 'string', length: 20, nullable: true)]
    private ?string $cancelsNumber = null;

    #[ORM\Column(name: 'source', type: 'string', length: 12, options: ['default' => 'altsystem'])]
    private string $source = self::SOURCE_LEGACY;

    #[ORM\Column(name: 'pdf_path', type: 'string', length: 255, nullable: true)]
    private ?string $pdfPath = null;

    #[ORM\Column(name: 'pdf_sha256', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $pdfSha256 = null;

    #[ORM\Column(name: 'pdf_bytes', type: 'integer', nullable: true)]
    private ?int $pdfBytes = null;

    #[ORM\Column(name: 'xml_path', type: 'string', length: 255, nullable: true)]
    private ?string $xmlPath = null;

    #[ORM\Column(name: 'xml_sha256', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $xmlSha256 = null;

    #[ORM\Column(name: 'xml_bytes', type: 'integer', nullable: true)]
    private ?int $xmlBytes = null;

    /** Legt einen Beleg mit Nummer, Art und Datum an. */
    public function __construct(int $clientid, string $number, string $docType, \DateTimeImmutable $invoiceDate)
    {
        if (!isset(self::TYPES[$docType])) {
            throw new \InvalidArgumentException("Unbekannte Belegart: {$docType}");
        }
        $this->clientid    = $clientid;
        $this->number      = $number;
        $this->docType     = $docType;
        $this->invoiceDate = $invoiceDate;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert die Belegnummer. */
    public function getNumber(): string { return $this->number; }
    /** Liefert die Belegart (Kennbuchstabe). */
    public function getDocType(): string { return $this->docType; }
    /** Liefert die Bezeichnung der Belegart. */
    public function getDocTypeLabel(): string { return self::TYPES[$this->docType]; }
    /** Liefert das Belegdatum. */
    public function getInvoiceDate(): \DateTimeImmutable { return $this->invoiceDate; }
    /** Setzt Art und Datum (nur bei der Übernahme, solange der Beleg aus dem Altsystem kommt). */
    public function setTypeAndDate(string $docType, \DateTimeImmutable $date): static
    {
        if (!isset(self::TYPES[$docType])) {
            throw new \InvalidArgumentException("Unbekannte Belegart: {$docType}");
        }
        $this->docType = $docType;
        $this->invoiceDate = $date;

        return $this;
    }
    /** Liefert das Kundenkonto (leer = ohne Konto, z. B. Barverkauf). */
    public function getAccountId(): ?int { return $this->accountId; }
    /** Setzt das Kundenkonto. */
    public function setAccountId(?int $v): static { $this->accountId = $v; return $this; }
    /** Liefert die Kundennummer im Altsystem. */
    public function getLegacyCustomerNumber(): ?string { return $this->legacyCustomerNumber; }
    /** Setzt die Kundennummer im Altsystem. */
    public function setLegacyCustomerNumber(?string $v): static { $this->legacyCustomerNumber = $v; return $this; }
    /** Liefert die Überschrift (z. B. „Flugrechnung"). */
    public function getTitle(): ?string { return $this->title; }
    /** Liefert den Betreff. */
    public function getSubject(): ?string { return $this->subject; }
    /** Setzt Überschrift und Betreff. */
    public function setTitleSubject(?string $title, ?string $subject): static { $this->title = $title; $this->subject = $subject; return $this; }
    /** Liefert die Anrede. */
    public function getSalutation(): ?string { return $this->salutation; }
    /** Liefert Namenszeile 1. */
    public function getName1(): ?string { return $this->name1; }
    /** Liefert Namenszeile 2. */
    public function getName2(): ?string { return $this->name2; }
    /** Liefert „zu Händen". */
    public function getAttention(): ?string { return $this->attention; }
    /** Liefert die Straße. */
    public function getStreet(): ?string { return $this->street; }
    /** Liefert die PLZ. */
    public function getZip(): ?string { return $this->zip; }
    /** Liefert den Ort. */
    public function getCity(): ?string { return $this->city; }
    /** Liefert das Land. */
    public function getCountry(): ?string { return $this->country; }

    /** Setzt die Empfänger-Anschrift (Stand zum Belegdatum). */
    public function setAddress(?string $salutation, ?string $name1, ?string $name2, ?string $attention, ?string $street, ?string $zip, ?string $city, ?string $country): static
    {
        [$this->salutation, $this->name1, $this->name2, $this->attention, $this->street, $this->zip, $this->city, $this->country]
            = [$salutation, $name1, $name2, $attention, $street, $zip, $city, $country];

        return $this;
    }

    /** Liefert die Nettosumme. */
    public function getNetTotal(): string { return $this->netTotal; }
    /** Liefert die Bruttosumme. */
    public function getGrossTotal(): string { return $this->grossTotal; }
    /** Setzt Netto- und Bruttosumme. */
    public function setTotals(string $net, string $gross): static { $this->netTotal = $net; $this->grossTotal = $gross; return $this; }
    /** Liefert die Nummer des Belegs, den dieser storniert. */
    public function getCancelsNumber(): ?string { return $this->cancelsNumber; }
    /** Setzt die Nummer des stornierten Belegs. */
    public function setCancelsNumber(?string $v): static { $this->cancelsNumber = $v; return $this; }
    /** Liefert die Herkunft (altsystem). */
    public function getSource(): string { return $this->source; }
    /** Liefert den Archivpfad des PDFs. */
    public function getPdfPath(): ?string { return $this->pdfPath; }
    /** Liefert die SHA-256-Prüfsumme des PDFs. */
    public function getPdfSha256(): ?string { return $this->pdfSha256; }
    /** Liefert die Größe des PDFs in Byte. */
    public function getPdfBytes(): ?int { return $this->pdfBytes; }
    /** Liefert den Archivpfad der E-Rechnungs-XML. */
    public function getXmlPath(): ?string { return $this->xmlPath; }
    /** Liefert die SHA-256-Prüfsumme der XML. */
    public function getXmlSha256(): ?string { return $this->xmlSha256; }
    /** Liefert die Größe der XML in Byte. */
    public function getXmlBytes(): ?int { return $this->xmlBytes; }

    /** Hängt das PDF an – nur einmal; dieselbe Datei erneut ist erlaubt, eine andere nicht (Unveränderbarkeit). */
    public function attachPdf(string $path, string $sha256, int $bytes): static
    {
        self::assertOnce($this->pdfSha256, $sha256, 'PDF');
        [$this->pdfPath, $this->pdfSha256, $this->pdfBytes] = [$path, $sha256, $bytes];

        return $this;
    }

    /** Hängt die E-Rechnungs-XML an – nur einmal (wie attachPdf). */
    public function attachXml(string $path, string $sha256, int $bytes): static
    {
        self::assertOnce($this->xmlSha256, $sha256, 'XML');
        [$this->xmlPath, $this->xmlSha256, $this->xmlBytes] = [$path, $sha256, $bytes];

        return $this;
    }

    /** Verhindert, dass eine schon hinterlegte Datei durch eine andere ersetzt wird. */
    private static function assertOnce(?string $old, string $new, string $what): void
    {
        if ($old !== null && $old !== $new) {
            throw new \LogicException("{$what} ist schon hinterlegt und darf nicht ersetzt werden.");
        }
    }
}
