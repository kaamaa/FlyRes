<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Artikel bzw. Leistung (Werkstatt, Shop, Gebuehren), Altsystem: gebuehr. Der Preis steht nicht hier, sondern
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

    /** Legt einen Artikel mit Kürzel und Namen an. */
    public function __construct(int $clientid, string $code, string $name)
    {
        $this->clientid = $clientid;
        $this->code     = $code;
        $this->name     = $name;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Kürzel. */
    public function getCode(): string { return $this->code; }
    /** Setzt das Kürzel. */
    public function setCode(string $v): static { $this->code = $v; return $this; }
    /** Liefert den Namen. */
    public function getName(): string { return $this->name; }
    /** Setzt den Namen. */
    public function setName(string $v): static { $this->name = $v; return $this; }
    /** Liefert die Einheit (Stk., Std., Liter …). */
    public function getUnit(): string { return $this->unit; }
    /** Setzt die Einheit (Stk., Std., Liter …). */
    public function setUnit(string $v): static { $this->unit = $v; return $this; }
    /** Liefert die Artikelgruppe. */
    public function getGroupName(): ?string { return $this->groupName; }
    /** Setzt die Artikelgruppe. */
    public function setGroupName(?string $v): static { $this->groupName = $v; return $this; }
    /** Liefert, ob der Eintrag aktiv ist. */
    public function isActive(): bool { return $this->active; }
    /** Legt fest, ob der Eintrag aktiv ist. */
    public function setActive(bool $v): static { $this->active = $v; return $this; }
}
