<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Sonderpreis-Regel: ab einem Tag kostet ein Flugzeug für bestimmte Kunden (SpecialRateAccount) diesen Preis statt des
 * normalen Flugzeugpreises – bei Charter- und Schulungsflügen (der Lehrer kommt bei Schulung dazu). Kommt später ein
 * Kunde dazu, gibt es eine neue Regel. Löschen nur als Kennzeichen; Rechnungen tragen ihre Preise fest.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_special_rate')]
#[ORM\Index(name: 'idx_special_rate_lookup', columns: ['clientid', 'aircraft_id', 'valid_from'])]
#[ORM\Index(name: 'idx_special_rate_aircraft', columns: ['aircraft_id'])]
#[ORM\UniqueConstraint(name: 'uniq_special_rate_legacy', columns: ['legacy_rate_id'])]
#[ORM\HasLifecycleCallbacks]
class SpecialRate
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'aircraft_id', type: 'integer')]
    private int $aircraftId;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable')]
    private \DateTimeImmutable $validFrom;

    /** Letzter Gültigkeitstag (beendet), null = offen. */
    #[ORM\Column(name: 'valid_to', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    #[ORM\Column(name: 'price_per_min', type: 'decimal', precision: 12, scale: 5)]
    private string $pricePerMin;

    #[ORM\Column(name: 'vat_rate', type: 'decimal', precision: 5, scale: 2, options: ['default' => '19.00'])]
    private string $vatRate = '19.00';

    #[ORM\Column(name: 'legacy_rate_id', type: 'integer', nullable: true)]
    private ?int $legacyRateId = null;

    #[ORM\Column(name: 'is_deleted', type: 'boolean', options: ['default' => 0])]
    private bool $isDeleted = false;

    #[ORM\Column(name: 'deleted_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(name: 'deleted_by', type: 'string', length: 100, nullable: true)]
    private ?string $deletedBy = null;

    /** Legt eine Regel an (Preis je Minute netto). */
    public function __construct(int $clientid, int $aircraftId, \DateTimeImmutable $validFrom, string $pricePerMin, string $vatRate = '19.00')
    {
        $this->clientid    = $clientid;
        $this->aircraftId  = $aircraftId;
        $this->validFrom   = $validFrom;
        $this->pricePerMin = $pricePerMin;
        $this->vatRate     = $vatRate;
    }

    /** Markiert die Regel als gelöscht (bleibt gespeichert). */
    public function delete(string $by): static
    {
        [$this->isDeleted, $this->deletedAt, $this->deletedBy] = [true, new \DateTimeImmutable(), $by];

        return $this;
    }

    /** Beendet die Regel: gilt bis einschließlich $to (nicht vor dem ersten Gültigkeitstag). */
    public function end(\DateTimeImmutable $to): static
    {
        if ($to < $this->validFrom) {
            throw new \InvalidArgumentException('Ende vor Beginn.');
        }
        $this->validTo = $to;

        return $this;
    }

    /** Liefert den letzten Gültigkeitstag oder null (offen). */
    public function getValidTo(): ?\DateTimeImmutable { return $this->validTo; }
    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert den Mandanten. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Flugzeug. */
    public function getAircraftId(): int { return $this->aircraftId; }
    /** Liefert den ersten Gültigkeitstag. */
    public function getValidFrom(): \DateTimeImmutable { return $this->validFrom; }
    /** Liefert den Preis je Minute netto. */
    public function getPricePerMin(): string { return $this->pricePerMin; }
    /** Liefert den MwSt-Satz. */
    public function getVatRate(): string { return $this->vatRate; }
    /** Liefert, ob die Regel gelöscht ist. */
    public function isDeleted(): bool { return $this->isDeleted; }
}
