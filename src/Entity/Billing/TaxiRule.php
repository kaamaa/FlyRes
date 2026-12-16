<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Rollzeit-Zuschlag: Blockzeit = Flugzeit + minutes_before + minutes_after (FSM: Start-3, Landung+2).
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

    public function __construct(int $clientid, \DateTimeImmutable $validFrom, int $minutesBefore, int $minutesAfter, ?string $airportIcao = null, ?int $aircraftId = null)
    {
        $this->clientid      = $clientid;
        $this->validFrom     = $validFrom;
        $this->minutesBefore = $minutesBefore;
        $this->minutesAfter  = $minutesAfter;
        $this->airportIcao   = $airportIcao === null ? null : strtoupper($airportIcao);
        $this->aircraftId    = $aircraftId;
    }

    public function getId(): ?int { return $this->id; }
    public function getClientid(): int { return $this->clientid; }
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    public function getMinutesBefore(): int { return $this->minutesBefore; }
    public function getMinutesAfter(): int { return $this->minutesAfter; }
    public function getAirportIcao(): ?string { return $this->airportIcao; }
    public function getAircraftId(): ?int { return $this->aircraftId; }
    public function getRemark(): ?string { return $this->remark; }
    public function setRemark(?string $v): static { $this->remark = $v; return $this; }
}
