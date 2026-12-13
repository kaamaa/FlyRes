<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Loeschmodell (docs/loeschmodell-plan.md): logische Loeschung getrennt vom fachlichen Status.
 *
 * is_deleted ist die Wahrheit. deleted_at/deleted_by nur, wenn bekannt (Altdaten: NULL).
 * Spalten angelegt per sql/2026-12-loeschmodell-1-schema.sql.
 */
trait SoftDeletableTrait
{
    #[ORM\Column(name: 'is_deleted', type: 'boolean', nullable: false, options: ['default' => 0])]
    private bool $isDeleted = false;

    #[ORM\Column(name: 'deleted_at', type: 'datetime', nullable: true)]
    private ?\DateTime $deletedAt = null;

    #[ORM\Column(name: 'deleted_by', type: 'integer', nullable: true)]
    private ?int $deletedBy = null;

    public function isDeleted(): bool
    {
        return $this->isDeleted;
    }

    public function getDeletedAt(): ?\DateTime
    {
        return $this->deletedAt;
    }

    public function getDeletedBy(): ?int
    {
        return $this->deletedBy;
    }

    /** Als geloescht markieren; $byUserId = ausfuehrender Nutzer (falls bekannt). */
    public function markDeleted(?int $byUserId): void
    {
        $this->isDeleted = true;
        $this->deletedAt = new \DateTime();
        $this->deletedBy = $byUserId;
    }

    /** Loeschung aufheben (Wiederherstellen). */
    public function restoreDeleted(): void
    {
        $this->isDeleted = false;
        $this->deletedAt = null;
        $this->deletedBy = null;
    }
}
