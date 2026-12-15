<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Globale Einstellungen (Name -> Wert), gepflegt in der Web-Oberflaeche (System-Bereich).
 * Zugriff ueber App\Service\SettingsStore. Zugangsdaten gehoeren NICHT hierher (die stehen in .env),
 * weil diese Tabelle selbst im Backup landet.
 * Tabelle: sql/2026-12-einstellungen.sql
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_setting')]
class FresSetting
{
    #[ORM\Id]
    #[ORM\Column(name: 'name', type: 'string', length: 64)]
    private string $name;

    #[ORM\Column(name: 'value', type: 'text')]
    private string $value = '';

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'updated_by', type: 'string', length: 100, nullable: true)]
    private ?string $updatedBy = null;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getName(): string { return $this->name; }
    public function getValue(): string { return $this->value; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?string { return $this->updatedBy; }
}
