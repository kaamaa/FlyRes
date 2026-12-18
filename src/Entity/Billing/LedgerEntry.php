<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Buchung auf dem Kundenkonto (Kontokorrent wie das Hauptbuch des Altsystems): Rechnung (−Brutto), Zahlung (+),
 * Vortrag, Korrektur. Kontostand = Summe der gültigen Buchungen im Echtbetrieb (nie gespeichert).
 * Konto: account_id, bei Altkunden ohne FlyRes-Konto nur customer_number (Altsystem-Kundennummer).
 * Zahlungen werden nicht gelöscht, sondern storniert; Probe-Buchungen zählen nicht.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_ledger_entry')]
#[ORM\Index(name: 'idx_ledger_account', columns: ['clientid', 'account_id', 'entry_date'])]
#[ORM\Index(name: 'idx_ledger_customer', columns: ['clientid', 'customer_number'])]
#[ORM\Index(name: 'idx_ledger_invoice', columns: ['invoice_id'])]
#[ORM\Index(name: 'idx_ledger_account_id', columns: ['account_id'])]
#[ORM\UniqueConstraint(name: 'uniq_ledger_legacy', columns: ['clientid', 'legacy_key'])]
#[ORM\HasLifecycleCallbacks]
class LedgerEntry
{
    use BillingAuditTrait;

    public const KIND_INVOICE    = 'rechnung';
    public const KIND_PAYMENT    = 'zahlung';
    public const KIND_CARRY      = 'vortrag';
    public const KIND_CORRECTION = 'korrektur';

    /** Zahlungsarten => Bezeichnung. */
    public const METHODS = ['ueberweisung' => 'Überweisung', 'bar' => 'Bar', 'lastschrift' => 'Lastschrift', 'karte' => 'Karte', 'sonstige' => 'Sonstige'];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'account_id', type: 'integer', nullable: true)]
    private ?int $accountId = null;

    #[ORM\Column(name: 'customer_number', type: 'string', length: 20, nullable: true)]
    private ?string $customerNumber = null;

    #[ORM\Column(name: 'entry_date', type: 'date_immutable')]
    private \DateTimeImmutable $entryDate;

    #[ORM\Column(name: 'kind', type: 'string', length: 10)]
    private string $kind;

    #[ORM\Column(name: 'method', type: 'string', length: 12, nullable: true)]
    private ?string $method = null;

    /** Betrag mit Vorzeichen: + erhöht das Guthaben (Zahlung), − verringert es (Rechnung). */
    #[ORM\Column(name: 'amount', type: 'decimal', precision: 12, scale: 2)]
    private string $amount;

    #[ORM\Column(name: 'text', type: 'string', length: 255, nullable: true)]
    private ?string $text = null;

    /** Belegnummer, z. B. R260123 oder K26086. */
    #[ORM\Column(name: 'reference', type: 'string', length: 30, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(name: 'invoice_id', type: 'integer', nullable: true)]
    private ?int $invoiceId = null;

    #[ORM\Column(name: 'mode', type: 'string', length: 5, options: ['default' => 'echt'])]
    private string $mode = ClientBilling::MODE_REAL;

    #[ORM\Column(name: 'source', type: 'string', length: 12, options: ['default' => 'flyres'])]
    private string $source = Invoice::SOURCE_FLYRES;

    /** Schlüssel der Altsystem-Buchung (Import wiederholbar). */
    #[ORM\Column(name: 'legacy_key', type: 'string', length: 40, nullable: true)]
    private ?string $legacyKey = null;

    #[ORM\Column(name: 'cancelled_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'cancelled_by', type: 'string', length: 100, nullable: true)]
    private ?string $cancelledBy = null;

    #[ORM\Column(name: 'cancel_reason', type: 'string', length: 255, nullable: true)]
    private ?string $cancelReason = null;

    /** Legt eine Buchung an (Mandant, Art, Datum, Betrag mit Vorzeichen, Modus). */
    public function __construct(int $clientid, string $kind, \DateTimeImmutable $date, string $amount, string $mode)
    {
        if (!in_array($kind, [self::KIND_INVOICE, self::KIND_PAYMENT, self::KIND_CARRY, self::KIND_CORRECTION], true)) {
            throw new \InvalidArgumentException("Unbekannte Buchungsart: {$kind}");
        }
        $this->clientid  = $clientid;
        $this->kind      = $kind;
        $this->entryDate = $date;
        $this->amount    = $amount;
        $this->mode      = $mode === ClientBilling::MODE_PROBE ? ClientBilling::MODE_PROBE : ClientBilling::MODE_REAL;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Konto. */
    public function getAccountId(): ?int { return $this->accountId; }
    /** Liefert die Kundennummer (Altsystem). */
    public function getCustomerNumber(): ?string { return $this->customerNumber; }
    /** Setzt Konto und Kundennummer. */
    public function setCustomer(?int $accountId, ?string $customerNumber): static { $this->accountId = $accountId; $this->customerNumber = $customerNumber; return $this; }
    /** Liefert das Buchungsdatum. */
    public function getEntryDate(): \DateTimeImmutable { return $this->entryDate; }
    /** Liefert die Art (rechnung/zahlung/vortrag/korrektur). */
    public function getKind(): string { return $this->kind; }
    /** Liefert die Zahlungsart. */
    public function getMethod(): ?string { return $this->method; }
    /** Liefert den Betrag mit Vorzeichen. */
    public function getAmount(): string { return $this->amount; }
    /** Liefert den Buchungstext. */
    public function getText(): ?string { return $this->text; }
    /** Liefert die Belegnummer. */
    public function getReference(): ?string { return $this->reference; }
    /** Liefert den verknüpften Beleg. */
    public function getInvoiceId(): ?int { return $this->invoiceId; }
    /** Setzt Zahlungsart, Text, Belegnummer und verknüpften Beleg. */
    public function describe(?string $method, ?string $text, ?string $reference, ?int $invoiceId): static
    {
        if ($method !== null && !isset(self::METHODS[$method])) {
            throw new \InvalidArgumentException("Unbekannte Zahlungsart: {$method}");
        }
        [$this->method, $this->text, $this->reference, $this->invoiceId] = [$method, $text, $reference, $invoiceId];

        return $this;
    }
    /** Liefert den Modus (probe/echt). */
    public function getMode(): string { return $this->mode; }
    /** Liefert die Herkunft (altsystem/flyres). */
    public function getSource(): string { return $this->source; }
    /** Markiert die Buchung als aus dem Altsystem übernommen (mit Schlüssel). */
    public function fromLegacy(string $key): static { $this->source = 'altsystem'; $this->legacyKey = $key; return $this; }
    /** Liefert den Altsystem-Schlüssel. */
    public function getLegacyKey(): ?string { return $this->legacyKey; }
    /** Liefert, wann storniert wurde. */
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    /** Liefert, wer storniert hat. */
    public function getCancelledBy(): ?string { return $this->cancelledBy; }
    /** Liefert den Storno-Grund. */
    public function getCancelReason(): ?string { return $this->cancelReason; }

    /** Storniert eine in FlyRes erfasste Zahlung oder Ausbuchung (bleibt sichtbar, zählt nicht mehr). */
    public function cancel(string $reason, string $by): static
    {
        if ($this->cancelledAt !== null || $this->source !== Invoice::SOURCE_FLYRES || !in_array($this->kind, [self::KIND_PAYMENT, self::KIND_CORRECTION], true)) {
            throw new \LogicException('Nur in FlyRes erfasste, noch gültige Zahlungen und Ausbuchungen lassen sich stornieren.');
        }
        [$this->cancelledAt, $this->cancelledBy, $this->cancelReason] = [new \DateTimeImmutable(), $by, mb_substr($reason, 0, 255)];

        return $this;
    }
}
