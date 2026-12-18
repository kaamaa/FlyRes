<?php

namespace App\Entity\Billing;

use App\Billing\FlightTimes;
use App\Billing\FlightTimesResult;
use App\Entity\SoftDeletableTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein geflogener Abschnitt aus dem Bordbuch (Stufe 2, docs/stufe2-flugbuch-plan.md).
 * Eingegeben werden Start und Landung in UTC; Offblock/Onblock, Flug-, Block- und Lehrerminuten rechnet
 * FlightTimes mit der Rollzeit-Regel aus und sie werden gespeichert (spätere Regeländerungen wirken nicht
 * zurück). Verweis auf die Reservierung ist optional; eine Reservierung kann mehrere Flüge haben.
 * Nie hart löschen (is_deleted); abgerechnete Flüge sind unveränderbar.
 * Die *_utc-Spalten enthalten UTC; Doctrine liest sie in der PHP-Zeitzone, die Getter geben sie deshalb als UTC zurück.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_flight')]
#[ORM\Index(name: 'idx_flight_aircraft_time', columns: ['clientid', 'aircraft_id', 'takeoff_utc'])]
#[ORM\Index(name: 'idx_flight_pilot_date', columns: ['clientid', 'pilot_account_id', 'flight_date'])]
#[ORM\Index(name: 'idx_flight_status', columns: ['clientid', 'status'])]
#[ORM\Index(name: 'idx_flight_booking', columns: ['booking_id'])]
#[ORM\Index(name: 'idx_flight_aircraft', columns: ['aircraft_id'])]
#[ORM\Index(name: 'idx_flight_type', columns: ['flight_type_id'])]
#[ORM\Index(name: 'idx_flight_pilot', columns: ['pilot_account_id'])]
#[ORM\Index(name: 'idx_flight_invoice_account', columns: ['invoice_account_id'])]
#[ORM\Index(name: 'idx_flight_invoice', columns: ['invoice_id'])]
#[ORM\Index(name: 'idx_flight_instructor', columns: ['instructor_account_id'])]
#[ORM\Index(name: 'idx_flight_landing_fee_rule', columns: ['landing_fee_rule_id'])]
#[ORM\UniqueConstraint(name: 'uniq_flight_legacy', columns: ['clientid', 'legacy_flight_no'])]
#[ORM\HasLifecycleCallbacks]
class Flight
{
    use BillingAuditTrait;
    use SoftDeletableTrait;

    public const STATUS_CAPTURED = 'erfasst';
    public const STATUS_CHECKED  = 'geprueft';
    public const STATUS_BLOCKED  = 'gesperrt';
    public const STATUS_BILLED   = 'abgerechnet';
    /** Bewusst nicht berechnet (Grund in no_charge_reason), z. B. Rundflug mit Gutschein, Werkstattflug. */
    public const STATUS_NO_CHARGE = 'ohnerechnung';
    public const STATUSES        = [self::STATUS_CAPTURED, self::STATUS_CHECKED, self::STATUS_BLOCKED, self::STATUS_BILLED, self::STATUS_NO_CHARGE];
    /** Gründe für „ohne Rechnung" => Anzeige. */
    public const NO_CHARGE_REASONS = [
        'gutschein' => 'Gutschein/bar (Rundflug, Pilot für 1 Tag)',
        'werkstatt' => 'Werkstattflug',
        'verein'    => 'Vereinskonto',
        'lehrer'    => 'Fluglehrerflug',
        'demo'      => 'Demo-/Sonderflug',
        'sonstiges' => 'Sonstiges (siehe Bemerkung)',
    ];

    public const FEE_RULE    = 'regel';
    public const FEE_MANUAL  = 'manuell';
    public const FEE_PENDING = 'ausstehend';
    public const FEE_NONE    = 'frei';
    public const FEE_STATES  = [self::FEE_RULE, self::FEE_MANUAL, self::FEE_PENDING, self::FEE_NONE];

    public const SOURCE_CAPTURED = 'erfasst';
    public const SOURCE_LEGACY   = 'altsystem';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'booking_id', type: 'integer', nullable: true)]
    private ?int $bookingId = null;

    #[ORM\Column(name: 'aircraft_id', type: 'integer')]
    private int $aircraftId;

    #[ORM\Column(name: 'flight_type_id', type: 'integer')]
    private int $flightTypeId;

    #[ORM\Column(name: 'pilot_account_id', type: 'integer')]
    private int $pilotAccountId;

    /** Rechnungsempfänger, wenn nicht der Pilot (z. B. Gast beim Rundflug, Halter beim Werkstattflug). */
    #[ORM\Column(name: 'invoice_account_id', type: 'integer', nullable: true)]
    private ?int $invoiceAccountId = null;

    #[ORM\Column(name: 'instructor_account_id', type: 'integer', nullable: true)]
    private ?int $instructorAccountId = null;

    /** Flugtag in Ortszeit des Startplatzes. */
    #[ORM\Column(name: 'flight_date', type: 'date_immutable')]
    private \DateTimeImmutable $flightDate;

    #[ORM\Column(name: 'takeoff_utc', type: 'datetime_immutable')]
    private \DateTimeImmutable $takeoffUtc;

    #[ORM\Column(name: 'landing_utc', type: 'datetime_immutable')]
    private \DateTimeImmutable $landingUtc;

    #[ORM\Column(name: 'offblock_utc', type: 'datetime_immutable')]
    private \DateTimeImmutable $offblockUtc;

    #[ORM\Column(name: 'onblock_utc', type: 'datetime_immutable')]
    private \DateTimeImmutable $onblockUtc;

    #[ORM\Column(name: 'flight_minutes', type: 'smallint')]
    private int $flightMinutes = 0;

    #[ORM\Column(name: 'block_minutes', type: 'smallint')]
    private int $blockMinutes = 0;

    #[ORM\Column(name: 'instructor_minutes', type: 'smallint', options: ['default' => 0])]
    private int $instructorMinutes = 0;

    /** Weiterflug ohne Abstellen: kein Rollzuschlag vor dem Start. */
    #[ORM\Column(name: 'continued', type: 'boolean', options: ['default' => 0])]
    private bool $continued = false;

    #[ORM\Column(name: 'dep_icao', type: 'string', length: 4, options: ['fixed' => true])]
    private string $depIcao;

    #[ORM\Column(name: 'arr_icao', type: 'string', length: 4, options: ['fixed' => true])]
    private string $arrIcao;

    #[ORM\Column(name: 'landings', type: 'smallint', options: ['default' => 1])]
    private int $landings = 1;

    /** Landegebühr netto je Landung (Vorschlag aus den Regeln oder von Hand). */
    #[ORM\Column(name: 'landing_fee', type: 'decimal', precision: 12, scale: 5, nullable: true)]
    private ?string $landingFee = null;

    #[ORM\Column(name: 'landing_fee_rule_id', type: 'integer', nullable: true)]
    private ?int $landingFeeRuleId = null;

    #[ORM\Column(name: 'landing_fee_state', type: 'string', length: 10, options: ['default' => 'regel'])]
    private string $landingFeeState = self::FEE_RULE;

    #[ORM\Column(name: 'status', type: 'string', length: 12, options: ['default' => 'erfasst'])]
    private string $status = self::STATUS_CAPTURED;

    #[ORM\Column(name: 'no_charge_reason', type: 'string', length: 20, nullable: true)]
    private ?string $noChargeReason = null;

    #[ORM\Column(name: 'source', type: 'string', length: 10, options: ['default' => 'erfasst'])]
    private string $source = self::SOURCE_CAPTURED;

    #[ORM\Column(name: 'legacy_flight_no', type: 'integer', nullable: true)]
    private ?int $legacyFlightNo = null;

    #[ORM\Column(name: 'legacy_invoice_no', type: 'string', length: 12, nullable: true)]
    private ?string $legacyInvoiceNo = null;

    #[ORM\Column(name: 'invoice_id', type: 'integer', nullable: true)]
    private ?int $invoiceId = null;

    #[ORM\Column(name: 'remark', type: 'string', length: 255, nullable: true)]
    private ?string $remark = null;

    /** Legt einen Flug an; Zeiten und Minuten setzt applyTimes() (siehe FlightTimes). */
    public function __construct(int $clientid, int $aircraftId, int $flightTypeId, int $pilotAccountId, string $depIcao, string $arrIcao)
    {
        $this->clientid       = $clientid;
        $this->aircraftId     = $aircraftId;
        $this->flightTypeId   = $flightTypeId;
        $this->pilotAccountId = $pilotAccountId;
        $this->depIcao        = strtoupper($depIcao);
        $this->arrIcao        = strtoupper($arrIcao);
    }

    /** Übernimmt das Ergebnis von FlightTimes::calculate() (Flugtag, UTC-Zeiten, Minuten). */
    public function applyTimes(FlightTimesResult $t): static
    {
        $this->flightDate        = $t->flightDate;
        $this->takeoffUtc        = $t->takeoffUtc;
        $this->landingUtc        = $t->landingUtc;
        $this->offblockUtc       = $t->offblockUtc;
        $this->onblockUtc        = $t->onblockUtc;
        $this->flightMinutes     = $t->flightMinutes;
        $this->blockMinutes      = $t->blockMinutes;
        $this->instructorMinutes = $t->instructorMinutes;
        $this->continued         = $t->continued;

        return $this;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert den Mandanten. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert die Reservierung (oder null). */
    public function getBookingId(): ?int { return $this->bookingId; }
    /** Setzt die Reservierung. */
    public function setBookingId(?int $v): static { $this->bookingId = $v; return $this; }
    /** Liefert das Flugzeug. */
    public function getAircraftId(): int { return $this->aircraftId; }
    /** Setzt das Flugzeug. */
    public function setAircraftId(int $v): static { $this->aircraftId = $v; return $this; }
    /** Liefert die Flugart. */
    public function getFlightTypeId(): int { return $this->flightTypeId; }
    /** Setzt die Flugart. */
    public function setFlightTypeId(int $v): static { $this->flightTypeId = $v; return $this; }
    /** Liefert den Piloten. */
    public function getPilotAccountId(): int { return $this->pilotAccountId; }
    /** Setzt den Piloten. */
    public function setPilotAccountId(int $v): static { $this->pilotAccountId = $v; return $this; }
    /** Liefert den abweichenden Rechnungsempfänger (null = Pilot). */
    public function getInvoiceAccountId(): ?int { return $this->invoiceAccountId; }
    /** Setzt den abweichenden Rechnungsempfänger. */
    public function setInvoiceAccountId(?int $v): static { $this->invoiceAccountId = $v; return $this; }
    /** Liefert, wer die Rechnung bekommt (Rechnungsempfänger oder Pilot). */
    public function getBilledAccountId(): int { return $this->invoiceAccountId ?? $this->pilotAccountId; }
    /** Liefert den Fluglehrer. */
    public function getInstructorAccountId(): ?int { return $this->instructorAccountId; }
    /** Setzt den Fluglehrer. */
    public function setInstructorAccountId(?int $v): static { $this->instructorAccountId = $v; return $this; }
    /** Liefert den Flugtag (Ortszeit). */
    public function getFlightDate(): \DateTimeImmutable { return $this->flightDate; }
    /** Liefert den Start (UTC). */
    public function getTakeoffUtc(): \DateTimeImmutable { return FlightTimes::asUtc($this->takeoffUtc); }
    /** Liefert die Landung (UTC). */
    public function getLandingUtc(): \DateTimeImmutable { return FlightTimes::asUtc($this->landingUtc); }
    /** Liefert Offblock (UTC). */
    public function getOffblockUtc(): \DateTimeImmutable { return FlightTimes::asUtc($this->offblockUtc); }
    /** Liefert Onblock (UTC). */
    public function getOnblockUtc(): \DateTimeImmutable { return FlightTimes::asUtc($this->onblockUtc); }
    /** Liefert die Flugminuten (Start bis Landung). */
    public function getFlightMinutes(): int { return $this->flightMinutes; }
    /** Liefert die Blockminuten (mit Rollzeit). */
    public function getBlockMinutes(): int { return $this->blockMinutes; }
    /** Liefert die Lehrerminuten. */
    public function getInstructorMinutes(): int { return $this->instructorMinutes; }
    /** Liefert, ob es ein Weiterflug ohne Abstellen ist. */
    public function isContinued(): bool { return $this->continued; }
    /** Liefert den Startplatz. */
    public function getDepIcao(): string { return $this->depIcao; }
    /** Setzt den Startplatz. */
    public function setDepIcao(string $v): static { $this->depIcao = strtoupper($v); return $this; }
    /** Liefert den Landeplatz. */
    public function getArrIcao(): string { return $this->arrIcao; }
    /** Setzt den Landeplatz. */
    public function setArrIcao(string $v): static { $this->arrIcao = strtoupper($v); return $this; }
    /** Liefert die Anzahl Landungen. */
    public function getLandings(): int { return $this->landings; }
    /** Setzt die Anzahl Landungen. */
    public function setLandings(int $v): static { $this->landings = max(0, $v); return $this; }
    /** Liefert die Landegebühr netto je Landung. */
    public function getLandingFee(): ?string { return $this->landingFee; }
    /** Liefert die Regel, aus der die Landegebühr stammt. */
    public function getLandingFeeRuleId(): ?int { return $this->landingFeeRuleId; }
    /** Liefert den Zustand der Landegebühr. */
    public function getLandingFeeState(): string { return $this->landingFeeState; }
    /** Setzt Landegebühr, Regel und Zustand gemeinsam. */
    public function setLandingFee(?string $fee, string $state, ?int $ruleId = null): static
    {
        if (!in_array($state, self::FEE_STATES, true)) {
            throw new \InvalidArgumentException("Unbekannter Zustand der Landegebühr: {$state}");
        }
        $this->landingFee       = $fee;
        $this->landingFeeState  = $state;
        $this->landingFeeRuleId = $ruleId;

        return $this;
    }
    /** Liefert den Status. */
    public function getStatus(): string { return $this->status; }
    /** Setzt den Status (abgerechnete Flüge nur über Storno der Rechnung). */
    public function setStatus(string $v): static
    {
        if (!in_array($v, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unbekannter Status: {$v}");
        }
        $this->status = $v;
        if ($v !== self::STATUS_NO_CHARGE) {
            $this->noChargeReason = null;
        }

        return $this;
    }
    /** Liefert den Grund für „ohne Rechnung" (oder null). */
    public function getNoChargeReason(): ?string { return $this->noChargeReason; }
    /** Setzt den Flug auf „ohne Rechnung" mit Grund bzw. nimmt das zurück (null → erfasst). */
    public function setNoCharge(?string $reason): static
    {
        if ($reason !== null && !isset(self::NO_CHARGE_REASONS[$reason])) {
            throw new \InvalidArgumentException("Unbekannter Grund: {$reason}");
        }
        $this->noChargeReason = $reason;
        if ($reason !== null) {
            $this->status = self::STATUS_NO_CHARGE;
        } elseif ($this->status === self::STATUS_NO_CHARGE) {
            $this->status = self::STATUS_CAPTURED;
        }

        return $this;
    }
    /** Liefert, ob der Flug noch geändert werden darf (nicht abgerechnet, in keinem Rechnungsentwurf, nicht gelöscht). */
    public function isEditable(): bool { return $this->status !== self::STATUS_BILLED && $this->invoiceId === null && !$this->isDeleted(); }

    /**
     * Liefert, ob der Flug in der Arbeitsliste bearbeitet werden kann: erfasst, geprüft, Klärung, ohne Rechnung – nicht,
     * wenn er abgerechnet ist oder in einem Rechnungsentwurf steht (geprüfte gehen beim Ändern zurück auf „erfasst").
     */
    public function isOpenForCapture(): bool
    {
        return in_array($this->status, [self::STATUS_CAPTURED, self::STATUS_CHECKED, self::STATUS_BLOCKED, self::STATUS_NO_CHARGE], true)
            && $this->invoiceId === null && !$this->isDeleted();
    }
    /** Liefert die Herkunft (erfasst/altsystem). */
    public function getSource(): string { return $this->source; }
    /** Setzt die Herkunft. */
    public function setSource(string $v): static { $this->source = $v; return $this; }
    /** Liefert den Entwurf bzw. die Rechnung, zu der der Flug gehört. */
    public function getInvoiceId(): ?int { return $this->invoiceId; }
    /** Setzt den Entwurf bzw. die Rechnung, zu der der Flug gehört. */
    public function setInvoiceId(?int $v): static { $this->invoiceId = $v; return $this; }
    /** Liefert die Flugnummer im Altsystem. */
    public function getLegacyFlightNo(): ?int { return $this->legacyFlightNo; }
    /** Setzt die Flugnummer im Altsystem. */
    public function setLegacyFlightNo(?int $v): static { $this->legacyFlightNo = $v; return $this; }
    /** Liefert die Rechnungsnummer im Altsystem. */
    public function getLegacyInvoiceNo(): ?string { return $this->legacyInvoiceNo; }
    /** Setzt die Rechnungsnummer im Altsystem. */
    public function setLegacyInvoiceNo(?string $v): static { $this->legacyInvoiceNo = $v; return $this; }
    /** Liefert die Bemerkung. */
    public function getRemark(): ?string { return $this->remark; }
    /** Setzt die Bemerkung. */
    public function setRemark(?string $v): static { $this->remark = $v === '' ? null : $v; return $this; }
}
