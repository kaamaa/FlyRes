<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Artikel bzw. Leistung (Werkstatt, Shop, Gebuehren), FSM: gebuehr. Der Preis steht nicht hier, sondern
 * mit Gueltigkeit in fres_article_price.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_article')]
#[ORM\UniqueConstraint(name: 'uk_article_code', columns: ['clientid', 'code'])]
#[ORM\HasLifecycleCallbacks]
class Article
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'code', type: 'string', length: 25)]
    private string $code;

    #[ORM\Column(name: 'name', type: 'string', length: 120)]
    private string $name;

    #[ORM\Column(name: 'unit', type: 'string', length: 10, options: ['default' => 'Stk.'])]
    private string $unit = 'Stk.';

    #[ORM\Column(name: 'group_name', type: 'string', length: 40, nullable: true)]
    private ?string $groupName = null;

    #[ORM\Column(name: 'active', type: 'boolean', options: ['default' => 1])]
    private bool $active = true;

    public function __construct(int $clientid, string $code, string $name)
    {
        $this->clientid = $clientid;
        $this->code     = $code;
        $this->name     = $name;
    }

    public function getId(): ?int { return $this->id; }
    public function getClientid(): int { return $this->clientid; }
    public function getCode(): string { return $this->code; }
    public function setCode(string $v): static { $this->code = $v; return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getUnit(): string { return $this->unit; }
    public function setUnit(string $v): static { $this->unit = $v; return $this; }
    public function getGroupName(): ?string { return $this->groupName; }
    public function setGroupName(?string $v): static { $this->groupName = $v; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $v): static { $this->active = $v; return $this; }
}
