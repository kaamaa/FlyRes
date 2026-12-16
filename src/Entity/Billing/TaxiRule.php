<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Rollzeit-Zuschlag: Blockzeit = Flugzeit + minutes_before + minutes_after (Altsystem: Start-3, Landung+2).
 * Gilt ab valid_from; optional nur fuer einen Platz und/oder ein Flugzeug (spezifischere Regel geht vor).
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_taxi_rule')]
#[ORM\Index(name: 'idx_taxi_rule_lookup', columns: ['clientid', 'valid_from'])]
#[ORM\Index(name: 'idx_taxi_rule_aircraft', columns: ['aircraft_id'])]
#[ORM\HasLifecycleCallbacks]
class TaxiRule
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable')]
    private \DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'minutes_before', type: 'smallint')]
    private int $minutesBefore;

    #[ORM\Column(name: 'minutes_after', type: 'smallint')]
    private int $minutesAfter;

    #[ORM\Column(name: 'airport_icao', type: 'string', length: 4, nullable: true, options: ['fixed' => true])]
    private ?string $airportIcao = null;

    #[ORM\Column(name: 'aircraft_id', type: 'integer', nullable: true)]
    private ?int $aircraftId = null;

    #[ORM\Column(name: 'remark', type: 'string', length: 255, nullable: true)]
    private ?string $remark = null;

    /** Legt eine Rollzeit-Regel ab einem Datum an, optional nur für einen Platz oder ein Flugzeug. */
    public function __construct(int $clientid, \DateTimeImmutable $validFrom, int $minutesBefore, int $minutesAfter, ?string $airportIcao = null, ?int $aircraftId = null)
    {
        $this->clientid      = $clientid;
        $this->validFrom     = $validFrom;
        $this->minutesBefore = $minutesBefore;
        $this->minutesAfter  = $minutesAfter;
        $this->airportIcao   = $airportIcao === null ? null : strtoupper($airportIcao);
        $this->aircraftId    = $aircraftId;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Datum, ab dem der Wert gilt. */
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    /** Liefert die Rollminuten vor dem Start. */
    public function getMinutesBefore(): int { return $this->minutesBefore; }
    /** Liefert die Rollminuten nach der Landung. */
    public function getMinutesAfter(): int { return $this->minutesAfter; }
    /** Liefert den Flugplatz (ICAO-Code). */
    public function getAirportIcao(): ?string { return $this->airportIcao; }
    /** Liefert die Flugzeug-ID (leer = alle Flugzeuge). */
    public function getAircraftId(): ?int { return $this->aircraftId; }
    /** Liefert die Bemerkung. */
    public function getRemark(): ?string { return $this->remark; }
    /** Setzt die Bemerkung. */
    public function setRemark(?string $v): static { $this->remark = $v; return $this; }
}
