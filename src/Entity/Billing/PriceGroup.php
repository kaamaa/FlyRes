<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Preisgruppe je Mandant, z. B. Standard, Fluglehrer, Sonderpreis. Ein Kunde gehoert zu einer Gruppe;
 * fehlt fuer seine Gruppe ein Preis, gilt der Standardpreis (Preis ohne Gruppe).
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_price_group')]
#[ORM\UniqueConstraint(name: 'uk_price_group_name', columns: ['clientid', 'name'])]
#[ORM\HasLifecycleCallbacks]
class PriceGroup
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'name', type: 'string', length: 60)]
    private string $name;

    #[ORM\Column(name: 'sort', type: 'smallint', options: ['default' => 0])]
    private int $sort = 0;

    #[ORM\Column(name: 'active', type: 'boolean', options: ['default' => 1])]
    private bool $active = true;

    public function __construct(int $clientid, string $name)
    {
        $this->clientid = $clientid;
        $this->name     = $name;
    }

    public function getId(): ?int { return $this->id; }
    public function getClientid(): int { return $this->clientid; }
    public function getName(): string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getSort(): int { return $this->sort; }
    public function setSort(int $v): static { $this->sort = $v; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $v): static { $this->active = $v; return $this; }
}
