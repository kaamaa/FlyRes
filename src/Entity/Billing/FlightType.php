<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Flugart (Altsystem: FLUGART), z. B. A = Ausbildung, S = Solo, C = Charter, R = Rundflug, W = Werkstatt.
 * Legt fest, welcher Flugzeugpreis gilt und ob ein Lehrer/Landegebuehren berechnet werden.
 * flight_purpose_id: Flugzweck der Reservierung, aus dem die Flugart beim Erfassen vorbelegt wird.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_flight_type')]
#[ORM\UniqueConstraint(name: 'uk_flight_type_code', columns: ['clientid', 'code'])]
#[ORM\Index(name: 'idx_flight_type_purpose', columns: ['flight_purpose_id'])]
#[ORM\HasLifecycleCallbacks]
class FlightType
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'code', type: 'string', length: 4)]
    private string $code;

    #[ORM\Column(name: 'name', type: 'string', length: 60)]
    private string $name;

    #[ORM\Column(name: 'rate_kind', type: 'string', length: 10, options: ['default' => 'charter'])]
    private string $rateKind = BillingConst::RATE_CHARTER;

    #[ORM\Column(name: 'with_instructor', type: 'boolean', options: ['default' => 0])]
    private bool $withInstructor = false;

    #[ORM\Column(name: 'no_landing_fee', type: 'boolean', options: ['default' => 0])]
    private bool $noLandingFee = false;

    #[ORM\Column(name: 'flight_purpose_id', type: 'integer', nullable: true)]
    private ?int $flightPurposeId = null;

    #[ORM\Column(name: 'sort', type: 'smallint', options: ['default' => 0])]
    private int $sort = 0;

    #[ORM\Column(name: 'active', type: 'boolean', options: ['default' => 1])]
    private bool $active = true;

    /** Legt eine Flugart an; das Kürzel wird großgeschrieben. */
    public function __construct(int $clientid, string $code, string $name)
    {
        $this->clientid = $clientid;
        $this->code     = strtoupper($code);
        $this->name     = $name;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Kürzel. */
    public function getCode(): string { return $this->code; }
    /** Setzt das Kürzel. */
    public function setCode(string $v): static { $this->code = strtoupper($v); return $this; }
    /** Liefert den Namen. */
    public function getName(): string { return $this->name; }
    /** Setzt den Namen. */
    public function setName(string $v): static { $this->name = $v; return $this; }
    /** Liefert die Preisart (charter/school, bei Flugarten auch none). */
    public function getRateKind(): string { return $this->rateKind; }
    /** Setzt die Preisart (charter/school, bei Flugarten auch none). */
    public function setRateKind(string $v): static { $this->rateKind = BillingConst::assertIn($v, BillingConst::FLIGHT_RATE_KINDS, 'rate_kind'); return $this; }
    /** Liefert, ob bei dieser Flugart ein Lehrer berechnet wird. */
    public function isWithInstructor(): bool { return $this->withInstructor; }
    /** Legt fest, ob bei dieser Flugart ein Lehrer berechnet wird. */
    public function setWithInstructor(bool $v): static { $this->withInstructor = $v; return $this; }
    /** Liefert, ob für diese Flugart keine Landegebühr berechnet wird. */
    public function isNoLandingFee(): bool { return $this->noLandingFee; }
    /** Legt fest, ob für diese Flugart keine Landegebühr berechnet wird. */
    public function setNoLandingFee(bool $v): static { $this->noLandingFee = $v; return $this; }
    /** Liefert den Flugzweck der Reservierung, aus dem diese Flugart vorbelegt wird. */
    public function getFlightPurposeId(): ?int { return $this->flightPurposeId; }
    /** Setzt den Flugzweck der Reservierung, aus dem diese Flugart vorbelegt wird. */
    public function setFlightPurposeId(?int $v): static { $this->flightPurposeId = $v; return $this; }
    /** Liefert die Sortierreihenfolge. */
    public function getSort(): int { return $this->sort; }
    /** Setzt die Sortierreihenfolge. */
    public function setSort(int $v): static { $this->sort = $v; return $this; }
    /** Liefert, ob der Eintrag aktiv ist. */
    public function isActive(): bool { return $this->active; }
    /** Legt fest, ob der Eintrag aktiv ist. */
    public function setActive(bool $v): static { $this->active = $v; return $this; }
}
