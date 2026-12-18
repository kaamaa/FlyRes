<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Flugplatz, der der Flugschule eine Rechnung über die Landegebühren schickt (Abbuchungsauftrag). Nur an diesen Plätzen
 * berechnet FlyRes Landegebühren und gleicht sie im Monatsablauf mit der Rechnung des Platzes ab; an allen anderen zahlt
 * der Pilot vor Ort. Ist für einen Mandanten kein Platz eingetragen, gelten weiter allein die Gebührenregeln.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_billing_airfield')]
#[ORM\UniqueConstraint(name: 'uniq_billing_airfield', columns: ['clientid', 'icao'])]
#[ORM\HasLifecycleCallbacks]
class BillingAirfield
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'icao', type: 'string', length: 4, options: ['fixed' => true])]
    private string $icao;

    #[ORM\Column(name: 'name', type: 'string', length: 80, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(name: 'sends_invoice', type: 'boolean', options: ['default' => 1])]
    private bool $sendsInvoice = true;

    /** Legt den Platz für den Mandanten an. */
    public function __construct(int $clientid, string $icao, ?string $name = null)
    {
        $this->clientid = $clientid;
        $this->icao     = strtoupper($icao);
        $this->name     = $name;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert die ICAO-Kennung. */
    public function getIcao(): string { return $this->icao; }
    /** Liefert den Namen des Platzes. */
    public function getName(): ?string { return $this->name; }
    /** Liefert, ob der Platz eine Rechnung schickt. */
    public function isSendsInvoice(): bool { return $this->sendsInvoice; }

    /** Setzt, ob der Platz eine Rechnung schickt. */
    public function setSendsInvoice(bool $v): static
    {
        $this->sendsInvoice = $v;

        return $this;
    }

    /** Setzt den Namen. */
    public function setName(?string $v): static
    {
        $this->name = $v !== null && trim($v) !== '' ? trim($v) : null;

        return $this;
    }
}
