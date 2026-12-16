<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Wer hat wann angelegt/geaendert – fuer alle Stammdaten der Abrechnung.
 * Die Zeitstempel setzen die Lifecycle-Callbacks; "von wem" setzt der aufrufende Code (Benutzername).
 * Klassen mit diesem Trait brauchen #[ORM\HasLifecycleCallbacks].
 */
trait BillingAuditTrait
{
    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'created_by', type: 'string', length: 100, nullable: true)]
    private ?string $createdBy = null;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(name: 'updated_by', type: 'string', length: 100, nullable: true)]
    private ?string $updatedBy = null;

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt ??= new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getCreatedBy(): ?string { return $this->createdBy; }
    public function getUpdatedAt(): ?\DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?string { return $this->updatedBy; }

    /** Benutzername des Bearbeiters; beim Anlegen "created_by", danach "updated_by". */
    public function touchBy(?string $username): static
    {
        if (!isset($this->createdAt)) {
            $this->createdBy = $username;
        } else {
            $this->updatedBy = $username;
        }

        return $this;
    }
}
