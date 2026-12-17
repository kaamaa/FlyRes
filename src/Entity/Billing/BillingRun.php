<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Abrechnungslauf: erzeugt aus den geprüften Flügen bis zu einem Stichtag die Entwürfe. Merkt sich Modus und
 * Stichtag, damit „Lauf rückgängig" (Probebetrieb) seine Belege findet.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_billing_run')]
#[ORM\Index(name: 'idx_billing_run_client', columns: ['clientid', 'mode'])]
#[ORM\HasLifecycleCallbacks]
class BillingRun
{
    use BillingAuditTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'mode', type: 'string', length: 5)]
    private string $mode;

    #[ORM\Column(name: 'cutoff_date', type: 'date_immutable')]
    private \DateTimeImmutable $cutoffDate;

    /** Legt einen Lauf mit Modus und Stichtag an. */
    public function __construct(int $clientid, string $mode, \DateTimeImmutable $cutoffDate)
    {
        $this->clientid   = $clientid;
        $this->mode       = $mode;
        $this->cutoffDate = $cutoffDate;
    }

    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert die Mandanten-ID. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert den Modus (probe/echt). */
    public function getMode(): string { return $this->mode; }
    /** Liefert den Stichtag. */
    public function getCutoffDate(): \DateTimeImmutable { return $this->cutoffDate; }
}
