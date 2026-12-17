<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Abrechnung je Mandant: an/aus, Absender und Bank fuer Rechnungen, Zahlungsziel, Nummernformat.
 * Genau eine Zeile je Mandant (Schluessel = clientid). Fehlt sie, ist die Abrechnung aus.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_client_billing')]
#[ORM\HasLifecycleCallbacks]
class ClientBilling
{
    /** Betriebsart der Rechnungsstellung: Probebetrieb (Testrechnungen, rückgängig machbar) bzw. Echtbetrieb. */
    public const MODE_PROBE = 'probe';
    public const MODE_REAL  = 'echt';

    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'enabled', type: 'boolean', options: ['default' => 0])]
    private bool $enabled = false;

    #[ORM\Column(name: 'invoice_mode', type: 'string', length: 5, options: ['default' => 'probe'])]
    private string $invoiceMode = self::MODE_PROBE;

    #[ORM\Column(name: 'test_mail', type: 'string', length: 254, nullable: true)]
    private ?string $testMail = null;

    /** Rechnungs-Mail: Betreff und Text mit Platzhaltern (leer = Standard), Kopie-Adresse (BCC). */
    #[ORM\Column(name: 'mail_subject', type: 'string', length: 200, nullable: true)]
    private ?string $mailSubject = null;

    #[ORM\Column(name: 'mail_text', type: 'text', nullable: true)]
    private ?string $mailText = null;

    #[ORM\Column(name: 'mail_bcc', type: 'string', length: 254, nullable: true)]
    private ?string $mailBcc = null;

    /** Kunden sehen „Mein Konto" (Kontostand, Kontoauszug, Rechnungen); aus = nur Vorschau für System-Admins. */
    #[ORM\Column(name: 'customer_portal', type: 'boolean', options: ['default' => 0])]
    private bool $customerPortal = false;

    #[ORM\Column(name: 'sender_name', type: 'string', length: 120, nullable: true)]
    private ?string $senderName = null;

    #[ORM\Column(name: 'sender_street', type: 'string', length: 100, nullable: true)]
    private ?string $senderStreet = null;

    #[ORM\Column(name: 'sender_zip', type: 'string', length: 10, nullable: true)]
    private ?string $senderZip = null;

    #[ORM\Column(name: 'sender_city', type: 'string', length: 60, nullable: true)]
    private ?string $senderCity = null;

    #[ORM\Column(name: 'sender_country', type: 'string', length: 2, options: ['fixed' => true, 'default' => 'DE'])]
    private string $senderCountry = 'DE';

    #[ORM\Column(name: 'sender_email', type: 'string', length: 254, nullable: true)]
    private ?string $senderEmail = null;

    #[ORM\Column(name: 'sender_phone', type: 'string', length: 40, nullable: true)]
    private ?string $senderPhone = null;

    #[ORM\Column(name: 'contact_name', type: 'string', length: 80, nullable: true)]
    private ?string $contactName = null;

    #[ORM\Column(name: 'vat_id', type: 'string', length: 20, nullable: true)]
    private ?string $vatId = null;

    #[ORM\Column(name: 'tax_number', type: 'string', length: 30, nullable: true)]
    private ?string $taxNumber = null;

    #[ORM\Column(name: 'bank_name', type: 'string', length: 80, nullable: true)]
    private ?string $bankName = null;

    #[ORM\Column(name: 'iban', type: 'string', length: 34, nullable: true)]
    private ?string $iban = null;

    #[ORM\Column(name: 'bic', type: 'string', length: 11, nullable: true)]
    private ?string $bic = null;

    #[ORM\Column(name: 'payment_terms_days', type: 'smallint', options: ['default' => 14])]
    private int $paymentTermsDays = 14;

    /** Platzhalter {yyyy}, {yy}, {nnnn} (fortlaufend, mit Nullen), z. B. "{yy}{nnnn}" -> 260001 wie im Altsystem. */
    #[ORM\Column(name: 'number_format', type: 'string', length: 30, options: ['default' => '{yy}{nnnn}'])]
    private string $numberFormat = '{yy}{nnnn}';

    #[ORM\Column(name: 'default_vat_rate', type: 'decimal', precision: 5, scale: 2, options: ['default' => '19.00'])]
    private string $defaultVatRate = '19.00';

    #[ORM\Column(name: 'footer_text', type: 'text', nullable: true)]
    private ?string $footerText = null;

    /** Lärmklassen des Mandanten, kommagetrennt (z. B. "UL, erhöht, normal") – Auswahl bei Flugzeug und Landegebühr-Regel. */
    #[ORM\Column(name: 'noise_classes', type: 'string', length: 255, nullable: true)]
    private ?string $noiseClasses = null;

    /** Legt die Abrechnungs-Einstellungen für einen Mandanten an (zunächst ausgeschaltet). */
    public function __construct(int $clientid)
    {
        $this->clientid = $clientid;
    }

    /** Liefert die Betriebsart der Rechnungsstellung (probe/echt). */
    public function getInvoiceMode(): string { return $this->invoiceMode; }
    /** Liefert, ob Rechnungen im Probebetrieb entstehen. */
    public function isProbe(): bool { return $this->invoiceMode !== self::MODE_REAL; }
    /** Setzt die Betriebsart (nur probe/echt). */
    public function setInvoiceMode(string $v): static
    {
        if (!in_array($v, [self::MODE_PROBE, self::MODE_REAL], true)) {
            throw new \InvalidArgumentException("Unbekannte Betriebsart: {$v}");
        }
        $this->invoiceMode = $v;

        return $this;
    }
    /** Liefert die Test-Adresse für Mails im Probebetrieb. */
    public function getTestMail(): ?string { return $this->testMail; }
    /** Setzt die Test-Adresse für Mails im Probebetrieb. */
    public function setTestMail(?string $v): static { $this->testMail = $v; return $this; }
    /** Liefert den Betreff der Rechnungs-Mail (leer = Standard). */
    public function getMailSubject(): ?string { return $this->mailSubject; }
    /** Liefert den Text der Rechnungs-Mail (leer = Standard). */
    public function getMailText(): ?string { return $this->mailText; }
    /** Liefert die Kopie-Adresse (BCC) für Rechnungs-Mails. */
    public function getMailBcc(): ?string { return $this->mailBcc; }
    /** Setzt Betreff, Text und Kopie-Adresse der Rechnungs-Mail. */
    public function setMailTemplate(?string $subject, ?string $text, ?string $bcc): static
    {
        [$this->mailSubject, $this->mailText, $this->mailBcc] = [$subject, $text, $bcc];

        return $this;
    }
    /** Liefert, ob Kunden „Mein Konto" sehen. */
    public function isCustomerPortal(): bool { return $this->customerPortal; }
    /** Schaltet „Mein Konto" für Kunden ein oder aus. */
    public function setCustomerPortal(bool $v): static { $this->customerPortal = $v; return $this; }

    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert, ob die Abrechnung für den Mandanten eingeschaltet ist. */
    public function isEnabled(): bool { return $this->enabled; }
    /** Legt fest, ob die Abrechnung für den Mandanten eingeschaltet ist. */
    public function setEnabled(bool $v): static { $this->enabled = $v; return $this; }
    /** Liefert den Namen des Absenders. */
    public function getSenderName(): ?string { return $this->senderName; }
    /** Setzt den Namen des Absenders. */
    public function setSenderName(?string $v): static { $this->senderName = $v; return $this; }
    /** Liefert die Straße des Absenders. */
    public function getSenderStreet(): ?string { return $this->senderStreet; }
    /** Setzt die Straße des Absenders. */
    public function setSenderStreet(?string $v): static { $this->senderStreet = $v; return $this; }
    /** Liefert die PLZ des Absenders. */
    public function getSenderZip(): ?string { return $this->senderZip; }
    /** Setzt die PLZ des Absenders. */
    public function setSenderZip(?string $v): static { $this->senderZip = $v; return $this; }
    /** Liefert den Ort des Absenders. */
    public function getSenderCity(): ?string { return $this->senderCity; }
    /** Setzt den Ort des Absenders. */
    public function setSenderCity(?string $v): static { $this->senderCity = $v; return $this; }
    /** Liefert das Land des Absenders (ISO-Code). */
    public function getSenderCountry(): string { return $this->senderCountry; }
    /** Setzt das Land des Absenders (ISO-Code). */
    public function setSenderCountry(string $v): static { $this->senderCountry = strtoupper($v); return $this; }
    /** Liefert die Mail-Adresse des Absenders. */
    public function getSenderEmail(): ?string { return $this->senderEmail; }
    /** Setzt die Mail-Adresse des Absenders. */
    public function setSenderEmail(?string $v): static { $this->senderEmail = $v; return $this; }
    /** Liefert die Telefonnummer des Absenders. */
    public function getSenderPhone(): ?string { return $this->senderPhone; }
    /** Setzt die Telefonnummer des Absenders. */
    public function setSenderPhone(?string $v): static { $this->senderPhone = $v; return $this; }
    /** Liefert den Ansprechpartner des Absenders (für die E-Rechnung). */
    public function getContactName(): ?string { return $this->contactName; }
    /** Setzt den Ansprechpartner des Absenders. */
    public function setContactName(?string $v): static { $this->contactName = $v; return $this; }
    /** Liefert die USt-IdNr.. */
    public function getVatId(): ?string { return $this->vatId; }
    /** Setzt die USt-IdNr.. */
    public function setVatId(?string $v): static { $this->vatId = $v; return $this; }
    /** Liefert die Steuernummer. */
    public function getTaxNumber(): ?string { return $this->taxNumber; }
    /** Setzt die Steuernummer. */
    public function setTaxNumber(?string $v): static { $this->taxNumber = $v; return $this; }
    /** Liefert den Namen der Bank. */
    public function getBankName(): ?string { return $this->bankName; }
    /** Setzt den Namen der Bank. */
    public function setBankName(?string $v): static { $this->bankName = $v; return $this; }
    /** Liefert die IBAN (ohne Leerzeichen, Großbuchstaben). */
    public function getIban(): ?string { return $this->iban; }
    /** Setzt die IBAN (ohne Leerzeichen, Großbuchstaben). */
    public function setIban(?string $v): static { $this->iban = $v === null ? null : strtoupper(str_replace(' ', '', $v)); return $this; }
    /** Liefert die BIC. */
    public function getBic(): ?string { return $this->bic; }
    /** Setzt die BIC. */
    public function setBic(?string $v): static { $this->bic = $v === null ? null : strtoupper(trim($v)); return $this; }
    /** Liefert das Zahlungsziel in Tagen. */
    public function getPaymentTermsDays(): int { return $this->paymentTermsDays; }
    /** Setzt das Zahlungsziel in Tagen. */
    public function setPaymentTermsDays(int $v): static { $this->paymentTermsDays = $v; return $this; }
    /** Liefert das Format der Rechnungsnummer. */
    public function getNumberFormat(): string { return $this->numberFormat; }
    /** Setzt das Format der Rechnungsnummer. */
    public function setNumberFormat(string $v): static { $this->numberFormat = $v; return $this; }
    /** Liefert den Standard-MwSt-Satz in Prozent. */
    public function getDefaultVatRate(): string { return $this->defaultVatRate; }
    /** Setzt den Standard-MwSt-Satz in Prozent. */
    public function setDefaultVatRate(string $v): static { $this->defaultVatRate = $v; return $this; }
    /** Liefert den Fußtext der Rechnung. */
    public function getFooterText(): ?string { return $this->footerText; }
    /** Setzt den Fußtext der Rechnung. */
    public function setFooterText(?string $v): static { $this->footerText = $v; return $this; }

    /** Liefert die Lärmklassen als Text (kommagetrennt). */
    public function getNoiseClasses(): ?string { return $this->noiseClasses; }

    /** Setzt die Lärmklassen (kommagetrennt, leere Einträge und Doppelte werden entfernt). */
    public function setNoiseClasses(?string $v): static
    {
        $list = self::splitNoiseClasses($v);
        $this->noiseClasses = $list ? implode(', ', $list) : null;

        return $this;
    }

    /** Liefert die Lärmklassen als Liste. */
    public function noiseClassList(): array { return self::splitNoiseClasses($this->noiseClasses); }

    /** Zerlegt eine kommagetrennte Liste, ohne Leere und Doppelte (Groß-/Kleinschreibung egal). */
    public static function splitNoiseClasses(?string $v): array
    {
        $out = [];
        foreach (explode(',', (string) $v) as $x) {
            $x = trim($x);
            if ($x !== '' && !in_array(mb_strtolower($x), array_map('mb_strtolower', $out), true)) {
                $out[] = $x;
            }
        }

        return $out;
    }
}
