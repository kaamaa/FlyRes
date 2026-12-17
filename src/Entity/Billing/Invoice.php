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
#[ORM\Index(name: 'idx_invoice_status', columns: ['clientid', 'mode', 'status'])]
#[ORM\Index(name: 'idx_invoice_run', columns: ['run_id'])]
#[ORM\Index(name: 'idx_invoice_cancelled_by', columns: ['cancelled_by_id'])]
#[ORM\Index(name: 'idx_invoice_sent', columns: ['clientid', 'status', 'sent_at'])]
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
    public const SOURCE_FLYRES = 'flyres';

    /** Status: Entwurf (frei änderbar, ohne Nummer) bzw. abgeschlossen (Nummer, unveränderbar). */
    public const STATUS_DRAFT  = 'entwurf';
    public const STATUS_CLOSED = 'abgeschlossen';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'number', type: 'string', length: 20, nullable: true)]
    private ?string $number;

    #[ORM\Column(name: 'doc_type', type: 'string', length: 1, options: ['fixed' => true])]
    private string $docType;

    #[ORM\Column(name: 'status', type: 'string', length: 14, options: ['default' => 'abgeschlossen'])]
    private string $status = self::STATUS_CLOSED;

    #[ORM\Column(name: 'mode', type: 'string', length: 5, options: ['default' => 'echt'])]
    private string $mode = ClientBilling::MODE_REAL;

    #[ORM\Column(name: 'run_id', type: 'integer', nullable: true)]
    private ?int $runId = null;

    #[ORM\Column(name: 'invoice_date', type: 'date_immutable')]
    private \DateTimeImmutable $invoiceDate;

    #[ORM\Column(name: 'due_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $dueDate = null;

    #[ORM\Column(name: 'account_id', type: 'integer', nullable: true)]
    private ?int $accountId = null;

    #[ORM\Column(name: 'legacy_customer_number', type: 'string', length: 20, nullable: true)]
    private ?string $legacyCustomerNumber = null;

    #[ORM\Column(name: 'title', type: 'string', length: 60, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(name: 'subject', type: 'string', length: 255, nullable: true)]
    private ?string $subject = null;

    #[ORM\Column(name: 'header_text', type: 'text', length: 65535, nullable: true)]
    private ?string $headerText = null;

    #[ORM\Column(name: 'footer_text', type: 'text', length: 65535, nullable: true)]
    private ?string $footerText = null;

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

    /** Kontostand vor und nach diesem Beleg (beim Abschließen aus dem Kundenkonto, gedruckt wie im Altsystem). */
    #[ORM\Column(name: 'balance_before', type: 'decimal', precision: 12, scale: 2, nullable: true)]
    private ?string $balanceBefore = null;

    #[ORM\Column(name: 'balance_after', type: 'decimal', precision: 12, scale: 2, nullable: true)]
    private ?string $balanceAfter = null;

    #[ORM\Column(name: 'cancels_number', type: 'string', length: 20, nullable: true)]
    private ?string $cancelsNumber = null;

    #[ORM\Column(name: 'cancelled_by_id', type: 'integer', nullable: true)]
    private ?int $cancelledById = null;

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

    #[ORM\Column(name: 'closed_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(name: 'closed_by', type: 'string', length: 100, nullable: true)]
    private ?string $closedBy = null;

    /** Versand: wann, von wem, an wen und wie (mail/post); letzter Fehler beim Mailversand. */
    #[ORM\Column(name: 'sent_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    #[ORM\Column(name: 'sent_by', type: 'string', length: 100, nullable: true)]
    private ?string $sentBy = null;

    #[ORM\Column(name: 'sent_to', type: 'string', length: 254, nullable: true)]
    private ?string $sentTo = null;

    #[ORM\Column(name: 'sent_channel', type: 'string', length: 10, nullable: true)]
    private ?string $sentChannel = null;

    #[ORM\Column(name: 'send_error', type: 'string', length: 255, nullable: true)]
    private ?string $sendError = null;

    /** Haken „kontrolliert" (Entwurf): wann und von wem; jede Änderung am Entwurf nimmt ihn wieder weg. */
    #[ORM\Column(name: 'checked_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $checkedAt = null;

    #[ORM\Column(name: 'checked_by', type: 'string', length: 100, nullable: true)]
    private ?string $checkedBy = null;

    /** Legt einen Beleg mit Nummer (bei Entwürfen leer), Art und Datum an. */
    public function __construct(int $clientid, ?string $number, string $docType, \DateTimeImmutable $invoiceDate)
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
    /** Liefert die Belegnummer (leer bei Entwürfen). */
    public function getNumber(): ?string { return $this->number; }
    /** Liefert den Status (entwurf/abgeschlossen). */
    public function getStatus(): string { return $this->status; }
    /** Liefert, ob der Beleg noch ein Entwurf ist. */
    public function isDraft(): bool { return $this->status === self::STATUS_DRAFT; }
    /** Liefert den Modus (probe/echt). */
    public function getMode(): string { return $this->mode; }
    /** Liefert, ob es ein Probe-Beleg ist. */
    public function isProbe(): bool { return $this->mode === ClientBilling::MODE_PROBE; }
    /** Liefert den Abrechnungslauf. */
    public function getRunId(): ?int { return $this->runId; }
    /** Liefert die Fälligkeit. */
    public function getDueDate(): ?\DateTimeImmutable { return $this->dueDate; }
    /** Liefert den Kopftext. */
    public function getHeaderText(): ?string { return $this->headerText; }
    /** Liefert den Fußtext. */
    public function getFooterText(): ?string { return $this->footerText; }
    /** Setzt Kopf- und Fußtext (nur im Entwurf). */
    public function setTexts(?string $header, ?string $footer): static { $this->assertDraft(); $this->headerText = $header; $this->footerText = $footer; return $this; }
    /** Liefert den Storno-Beleg, der diesen aufhebt. */
    public function getCancelledById(): ?int { return $this->cancelledById; }
    /** Vermerkt den Storno-Beleg. */
    public function setCancelledById(?int $v): static { $this->cancelledById = $v; return $this; }
    /** Liefert den Zeitpunkt des Abschlusses. */
    public function getClosedAt(): ?\DateTimeImmutable { return $this->closedAt; }
    /** Liefert, wer abgeschlossen hat. */
    public function getClosedBy(): ?string { return $this->closedBy; }

    /** Liefert den Kontostand vor dem Beleg. */
    public function getBalanceBefore(): ?string { return $this->balanceBefore; }
    /** Liefert den Kontostand nach dem Beleg. */
    public function getBalanceAfter(): ?string { return $this->balanceAfter; }
    /** Setzt Kontostand alt/neu (nur im Entwurf, d. h. beim Abschließen vor close()). */
    public function setBalances(?string $before, ?string $after): static { $this->assertDraft(); $this->balanceBefore = $before; $this->balanceAfter = $after; return $this; }

    /** Liefert, wann der Entwurf als kontrolliert markiert wurde (null = nicht kontrolliert). */
    public function getCheckedAt(): ?\DateTimeImmutable { return $this->checkedAt; }
    /** Liefert, wer kontrolliert hat. */
    public function getCheckedBy(): ?string { return $this->checkedBy; }
    /** Liefert, ob der Entwurf kontrolliert ist. */
    public function isChecked(): bool { return $this->checkedAt !== null; }

    /** Setzt bzw. entfernt den Haken „kontrolliert" (nur im Entwurf). */
    public function markChecked(?string $by): static
    {
        $this->assertDraft();
        [$this->checkedAt, $this->checkedBy] = $by === null ? [null, null] : [new \DateTimeImmutable(), $by];

        return $this;
    }

    /** Legt einen FlyRes-Entwurf an (ohne Nummer, Herkunft flyres, Modus probe/echt). */
    public static function draft(int $clientid, string $docType, string $mode, \DateTimeImmutable $date, ?int $runId = null): self
    {
        $i = new self($clientid, null, $docType, $date);
        $i->status = self::STATUS_DRAFT;
        $i->mode   = $mode === ClientBilling::MODE_REAL ? ClientBilling::MODE_REAL : ClientBilling::MODE_PROBE;
        $i->source = self::SOURCE_FLYRES;
        $i->runId  = $runId;

        return $i;
    }

    /** Schließt den Entwurf ab: Nummer, Datum, Fälligkeit; danach unveränderbar. */
    public function close(string $number, \DateTimeImmutable $date, ?\DateTimeImmutable $due, string $by): static
    {
        $this->assertDraft();
        [$this->number, $this->invoiceDate, $this->dueDate, $this->status, $this->closedAt, $this->closedBy]
            = [$number, $date, $due, self::STATUS_CLOSED, new \DateTimeImmutable(), $by];

        return $this;
    }

    /** Vermerkt den Versand (per Mail an eine Adresse oder per Post); löscht einen alten Fehler. */
    public function markSent(string $channel, ?string $to, string $by): static
    {
        [$this->sentAt, $this->sentBy, $this->sentTo, $this->sentChannel, $this->sendError] = [new \DateTimeImmutable(), $by, $to, $channel, null];

        return $this;
    }

    /** Vermerkt einen fehlgeschlagenen Mailversand. */
    public function markSendError(string $error): static { $this->sendError = mb_substr($error, 0, 255); return $this; }
    /** Liefert, wann der Beleg versendet wurde. */
    public function getSentAt(): ?\DateTimeImmutable { return $this->sentAt; }
    /** Liefert, an wen der Beleg per Mail ging. */
    public function getSentTo(): ?string { return $this->sentTo; }
    /** Liefert den Versandweg (mail/post). */
    public function getSentChannel(): ?string { return $this->sentChannel; }
    /** Liefert den letzten Versandfehler. */
    public function getSendError(): ?string { return $this->sendError; }

    /** Belegarten, deren Summe dem Kunden gutgeschrieben wird (Positionen positiv, Summe negativ – wie im Altsystem). */
    public const CREDIT_TYPES = ['T', 'G', 'C'];

    /** Liefert, ob der Beleg eine Gutschrift bzw. ein Storno ist (Summe negativ). */
    public function isCredit(): bool { return in_array($this->docType, self::CREDIT_TYPES, true); }

    /** Verhindert Änderungen an abgeschlossenen Belegen. */
    public function assertDraft(): void
    {
        if ($this->status !== self::STATUS_DRAFT) {
            throw new \LogicException('Abgeschlossene Belege sind unveränderbar.');
        }
    }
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
