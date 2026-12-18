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
    /** Name der Preisgruppe, die automatisch für alle als Fluglehrer markierten Nutzer gilt (wenn sie aktiv ist und kein anderer Preis zugeordnet ist). */
    public const INSTRUCTORS = 'Fluglehrer';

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

    /** Legt eine Preisgruppe mit Namen an. */
    public function __construct(int $clientid, string $name)
    {
        $this->clientid = $clientid;
        $this->name     = $name;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert den Namen. */
    public function getName(): string { return $this->name; }
    /** Setzt den Namen. */
    public function setName(string $v): static { $this->name = $v; return $this; }
    /** Liefert die Sortierreihenfolge. */
    public function getSort(): int { return $this->sort; }
    /** Setzt die Sortierreihenfolge. */
    public function setSort(int $v): static { $this->sort = $v; return $this; }
    /** Liefert, ob der Eintrag aktiv ist. */
    public function isActive(): bool { return $this->active; }
    /** Legt fest, ob der Eintrag aktiv ist. */
    public function setActive(bool $v): static { $this->active = $v; return $this; }
}
