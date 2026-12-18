<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Bestätigung eines Bereichs im Monatsablauf: „Shop für den Monat vollständig" bzw. „Landegebühren eines Platzes
 * geprüft". Merkt sich Anzahl und Betrag zum Zeitpunkt der Bestätigung – ändert sich danach etwas, gilt der Bereich
 * wieder als offen. Für Plätze zusätzlich Nummer und Betrag der Rechnung des Platzes.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_month_check')]
#[ORM\UniqueConstraint(name: 'uniq_month_check', columns: ['clientid', 'month', 'area', 'ref'])]
#[ORM\HasLifecycleCallbacks]
class MonthCheck
{
    use BillingAuditTrait;

    public const AREA_SHOP    = 'shop';
    public const AREA_AIRFIELD = 'platz';

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    /** Erster Tag des Monats. */
    #[ORM\Column(name: 'month', type: 'date_immutable')]
    private \DateTimeImmutable $month;

    #[ORM\Column(name: 'area', type: 'string', length: 10)]
    private string $area;

    /** ICAO-Kennung des Platzes; beim Shop leer. */
    #[ORM\Column(name: 'ref', type: 'string', length: 10, options: ['default' => ''])]
    private string $ref = '';

    #[ORM\Column(name: 'doc_number', type: 'string', length: 40, nullable: true)]
    private ?string $docNumber = null;

    #[ORM\Column(name: 'doc_amount', type: 'decimal', precision: 12, scale: 2, nullable: true)]
    private ?string $docAmount = null;

    #[ORM\Column(name: 'checked_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $checkedAt = null;

    #[ORM\Column(name: 'checked_by', type: 'string', length: 100, nullable: true)]
    private ?string $checkedBy = null;

    /** Anzahl (Verkäufe bzw. Landungen) bei der Bestätigung. */
    #[ORM\Column(name: 'checked_count', type: 'integer', nullable: true)]
    private ?int $checkedCount = null;

    /** Betrag brutto bei der Bestätigung. */
    #[ORM\Column(name: 'checked_amount', type: 'decimal', precision: 12, scale: 2, nullable: true)]
    private ?string $checkedAmount = null;

    /** Legt die Bestätigung für Mandant, Monat, Bereich und Platz an. */
    public function __construct(int $clientid, \DateTimeImmutable $month, string $area, string $ref = '')
    {
        $this->clientid = $clientid;
        $this->month    = $month->modify('first day of this month')->setTime(0, 0);
        $this->area     = $area;
        $this->ref      = strtoupper($ref);
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert den Monat (erster Tag). */
    public function getMonth(): \DateTimeImmutable { return $this->month; }
    /** Liefert den Bereich (shop/platz). */
    public function getArea(): string { return $this->area; }
    /** Liefert die ICAO-Kennung (Platz) bzw. leer. */
    public function getRef(): string { return $this->ref; }
    /** Liefert die Rechnungsnummer des Platzes. */
    public function getDocNumber(): ?string { return $this->docNumber; }
    /** Liefert den Rechnungsbetrag des Platzes (brutto). */
    public function getDocAmount(): ?string { return $this->docAmount; }
    /** Liefert, wann bestätigt wurde (null = nicht bestätigt). */
    public function getCheckedAt(): ?\DateTimeImmutable { return $this->checkedAt; }
    /** Liefert, wer bestätigt hat. */
    public function getCheckedBy(): ?string { return $this->checkedBy; }
    /** Liefert die Anzahl bei der Bestätigung. */
    public function getCheckedCount(): ?int { return $this->checkedCount; }
    /** Liefert den Betrag bei der Bestätigung. */
    public function getCheckedAmount(): ?string { return $this->checkedAmount; }

    /** Setzt Nummer und Betrag der Rechnung des Platzes. */
    public function setDoc(?string $number, ?string $amount): static
    {
        $this->docNumber = $number !== null && trim($number) !== '' ? trim($number) : null;
        $this->docAmount = $amount;

        return $this;
    }

    /** Bestätigt mit dem aktuellen Stand (Anzahl, Betrag brutto). */
    public function confirm(int $count, float $amount, string $user): static
    {
        $this->checkedAt     = new \DateTimeImmutable();
        $this->checkedBy     = $user;
        $this->checkedCount  = $count;
        $this->checkedAmount = number_format($amount, 2, '.', '');

        return $this;
    }

    /** Hebt die Bestätigung auf. */
    public function reset(): static
    {
        $this->checkedAt = $this->checkedBy = $this->checkedAmount = null;
        $this->checkedCount = null;

        return $this;
    }

    /** Liefert, ob bestätigt und seitdem unverändert (gleiche Anzahl, gleicher Betrag). */
    public function isValidFor(int $count, float $amount): bool
    {
        return $this->checkedAt !== null && $this->checkedCount === $count
            && abs((float) $this->checkedAmount - $amount) < 0.005;
    }
}
