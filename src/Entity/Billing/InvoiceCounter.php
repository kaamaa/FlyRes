<?php

namespace App\Entity\Billing;

use Doctrine\ORM\Mapping as ORM;

/**
 * Zähler der Belegnummern je Mandant, Modus (probe/echt) und Jahr. Wird nur über InvoiceNumbers mit Zeilensperre
 * hochgezählt (lückenlos, keine Doppelten).
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_invoice_counter')]
class InvoiceCounter
{
    #[ORM\Id]
    #[ORM\Column(name: 'clientid', type: 'integer')]
    private int $clientid;

    #[ORM\Id]
    #[ORM\Column(name: 'mode', type: 'string', length: 5)]
    private string $mode;

    #[ORM\Id]
    #[ORM\Column(name: 'year', type: 'smallint')]
    private int $year;

    #[ORM\Column(name: 'last_no', type: 'integer')]
    private int $lastNo = 0;

    /** Legt einen Zähler an (nur für das Mapping; angelegt wird per SQL in InvoiceNumbers). */
    public function __construct(int $clientid, string $mode, int $year)
    {
        [$this->clientid, $this->mode, $this->year] = [$clientid, $mode, $year];
    }

    /** Liefert die zuletzt vergebene Nummer. */
    public function getLastNo(): int { return $this->lastNo; }
}
