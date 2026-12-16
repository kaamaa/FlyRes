<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Regel fuer die Landegebuehr an einem Platz. Je nach Platz haengt die Gebuehr ab von Flugzeug oder
 * Gewichtsklasse (MTOW), Laermschutzklasse, Schule/Charter, Wochentag und Uhrzeit. Leere Bedingung =
 * gilt fuer alle. Bei mehreren passenden Regeln gilt die spezifischste. Ergebnis ist immer ein Vorschlag,
 * den die Buchhaltung aendern kann (Altsystem-Befund: viele Landegebuehren werden von Hand korrigiert).
 * weekdays: Ziffern 1 (Mo) … 7 (So). valid_to: letzter gueltiger Tag oder null.
 * superseded_at: ersetzte Regel – wird nicht geloescht, sondern nur markiert und vom Rechner uebersprungen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_landing_fee_rule')]
#[ORM\Index(name: 'idx_landing_fee_lookup', columns: ['clientid', 'airport_icao', 'valid_from'])]
#[ORM\Index(name: 'idx_landing_fee_aircraft', columns: ['aircraft_id'])]
#[ORM\HasLifecycleCallbacks]
class LandingFeeRule
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'airport_icao', type: 'string', length: 4, options: ['fixed' => true])]
    private string $airportIcao;

    #[ORM\Column(name: 'aircraft_id', type: 'integer', nullable: true)]
    private ?int $aircraftId = null;

    #[ORM\Column(name: 'mtow_from', type: 'integer', nullable: true)]
    private ?int $mtowFrom = null;

    #[ORM\Column(name: 'mtow_to', type: 'integer', nullable: true)]
    private ?int $mtowTo = null;

    #[ORM\Column(name: 'noise_class', type: 'string', length: 10, nullable: true)]
    private ?string $noiseClass = null;

    /** charter, school oder null (beide). */
    #[ORM\Column(name: 'rate_kind', type: 'string', length: 10, nullable: true)]
    private ?string $rateKind = null;

    #[ORM\Column(name: 'weekdays', type: 'string', length: 7, options: ['default' => '1234567'])]
    private string $weekdays = '1234567';

    #[ORM\Column(name: 'time_from', type: 'time_immutable', nullable: true)]
    private ?\DateTimeImmutable $timeFrom = null;

    #[ORM\Column(name: 'time_to', type: 'time_immutable', nullable: true)]
    private ?\DateTimeImmutable $timeTo = null;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable')]
    private \DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'valid_to', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    /** Betrag je Landung, bis 5 Nachkommastellen (Pauschalen wie 4,58333 €); gerundet wird erst auf der Rechnungszeile. */
    #[ORM\Column(name: 'price', type: 'decimal', precision: 12, scale: 5)]
    private string $price;

    #[ORM\Column(name: 'price_basis', type: 'string', length: 6, options: ['default' => 'netto'])]
    private string $priceBasis = BillingConst::PRICE_NET;

    #[ORM\Column(name: 'vat_rate', type: 'decimal', precision: 5, scale: 2, options: ['default' => '19.00'])]
    private string $vatRate = '19.00';

    #[ORM\Column(name: 'remark', type: 'string', length: 255, nullable: true)]
    private ?string $remark = null;

    /** Pauschale: eingekaufte Landepauschale des Platzes – gilt für alle Flugzeuge/Tage und geht allen anderen Regeln vor. */
    #[ORM\Column(name: 'is_flat', type: 'boolean', options: ['default' => 0])]
    private bool $flat = false;

    /** Zeitpunkt, ab dem die Regel durch eine Entgeltordnung ersetzt ist (bleibt als Nachweis stehen, rechnet nicht mehr mit). */
    #[ORM\Column(name: 'superseded_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $supersededAt = null;

    /** Wodurch die Regel ersetzt wurde, z. B. „Entgeltordnung EDFM ab 01.01.2026". */
    #[ORM\Column(name: 'superseded_note', type: 'string', length: 255, nullable: true)]
    private ?string $supersededNote = null;

    /** Legt eine Landegebühr-Regel für einen Platz ab einem Datum an; weitere Bedingungen per Setter. */
    public function __construct(int $clientid, string $airportIcao, \DateTimeImmutable $validFrom, string $price)
    {
        $this->clientid    = $clientid;
        $this->airportIcao = strtoupper($airportIcao);
        $this->validFrom   = $validFrom;
        $this->price       = $price;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert den Flugplatz (ICAO-Code). */
    public function getAirportIcao(): string { return $this->airportIcao; }
    /** Liefert die Flugzeug-ID (leer = alle Flugzeuge). */
    public function getAircraftId(): ?int { return $this->aircraftId; }
    /** Setzt die Flugzeug-ID (leer = alle Flugzeuge). */
    public function setAircraftId(?int $v): static { $this->aircraftId = $v; return $this; }
    /** Liefert das Mindestgewicht (MTOW, kg) der Regel. */
    public function getMtowFrom(): ?int { return $this->mtowFrom; }
    /** Liefert das Höchstgewicht (MTOW, kg) der Regel. */
    public function getMtowTo(): ?int { return $this->mtowTo; }
    /** Setzt die Gewichtsklasse (MTOW von/bis in kg, leer = offen). */
    public function setMtowRange(?int $from, ?int $to): static { $this->mtowFrom = $from; $this->mtowTo = $to; return $this; }
    /** Liefert die Lärmschutzklasse. */
    public function getNoiseClass(): ?string { return $this->noiseClass; }
    /** Setzt die Lärmschutzklasse. */
    public function setNoiseClass(?string $v): static { $this->noiseClass = $v; return $this; }
    /** Liefert die Preisart (charter/school, bei Flugarten auch none). */
    public function getRateKind(): ?string { return $this->rateKind; }
    /** Setzt die Preisart (charter/school, bei Flugarten auch none). */
    public function setRateKind(?string $v): static { $this->rateKind = $v === null ? null : BillingConst::assertIn($v, BillingConst::RATE_KINDS, 'rate_kind'); return $this; }
    /** Liefert die Wochentage als Ziffern 1 (Mo) bis 7 (So). */
    public function getWeekdays(): string { return $this->weekdays; }
    /** Setzt die Wochentage als Ziffern 1 (Mo) bis 7 (So). */
    public function setWeekdays(string $v): static { $this->weekdays = BillingConst::normalizeWeekdays($v); return $this; }
    /** Liefert die Uhrzeit, ab der die Regel gilt. */
    public function getTimeFrom(): ?\DateTimeImmutable { return $this->timeFrom; }
    /** Liefert die Uhrzeit, bis zu der die Regel gilt. */
    public function getTimeTo(): ?\DateTimeImmutable { return $this->timeTo; }
    /** Setzt das Zeitfenster (von/bis, leer = ganztägig). */
    public function setTimeRange(?\DateTimeImmutable $from, ?\DateTimeImmutable $to): static { $this->timeFrom = $from; $this->timeTo = $to; return $this; }
    /** Liefert das Datum, ab dem der Wert gilt. */
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    /** Liefert den letzten Tag der Gültigkeit (leer = unbegrenzt). */
    public function getValidTo(): ?\DateTimeImmutable { return $this->validTo; }
    /** Setzt den letzten Tag der Gültigkeit (leer = unbegrenzt). */
    public function setValidTo(?\DateTimeImmutable $v): static { $this->validTo = $v; return $this; }
    /** Liefert die Gebühr je Landung. */
    public function getPrice(): string { return $this->price; }
    /** Liefert ob die Gebühr netto oder brutto erfasst ist. */
    public function getPriceBasis(): string { return $this->priceBasis; }
    /** Setzt ob die Gebühr netto oder brutto erfasst ist. */
    public function setPriceBasis(string $v): static { $this->priceBasis = BillingConst::assertIn($v, BillingConst::PRICE_BASES, 'price_basis'); return $this; }
    /** Liefert den MwSt-Satz in Prozent. */
    public function getVatRate(): string { return $this->vatRate; }
    /** Setzt den MwSt-Satz in Prozent. */
    public function setVatRate(string $v): static { $this->vatRate = $v; return $this; }
    /** Liefert die Bemerkung. */
    public function getRemark(): ?string { return $this->remark; }
    /** Setzt die Bemerkung. */
    public function setRemark(?string $v): static { $this->remark = $v; return $this; }

    /** Liefert, ob die Regel eine Pauschale ist. */
    public function isFlat(): bool { return $this->flat; }
    /** Markiert die Regel als Pauschale (oder nicht). */
    public function setFlat(bool $v): static { $this->flat = $v; return $this; }
    /** Liefert den Zeitpunkt der Ersetzung (null = Regel ist in Kraft). */
    public function getSupersededAt(): ?\DateTimeImmutable { return $this->supersededAt; }
    /** Liefert, wodurch die Regel ersetzt wurde. */
    public function getSupersededNote(): ?string { return $this->supersededNote; }
    /** Liefert, ob die Regel ersetzt ist. */
    public function isSuperseded(): bool { return $this->supersededAt !== null; }
    /** Markiert die Regel als ersetzt (statt sie zu löschen). */
    public function supersede(string $note, ?\DateTimeImmutable $at = null): static
    {
        $this->supersededAt   = $at ?? new \DateTimeImmutable();
        $this->supersededNote = mb_substr($note, 0, 255);

        return $this;
    }
}
