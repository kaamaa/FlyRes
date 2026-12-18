<?php

namespace App\Billing;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Auswertungen der Abrechnung. Rabatt gibt es nur bei Vorauszahlung (Martin 2026-12-17): „Rabatt ohne Guthaben" zeigt
 * Kunden mit eingetragenem Rabatt, deren Konto nicht im Plus ist; „Rabattkunden" zeigt alle Rabattkunden mit ihrem
 * Guthaben (= Rahmen, bis zu dem der nächste Lauf noch Rabatt gibt), kleinstes zuerst. Davor: „Rabatt ohne Guthaben" zeigt (Rabatt prüfen bzw. austragen); „Guthaben ohne Rabatt"
 * zeigt Kunden mit Guthaben ohne Rabatt (zur Kontrolle). Kontostand = echte, gültige Buchungen des Kundenkontos.
 */
final class Reports
{
    /** Verfügbare Auswertungen: Schlüssel => Titel. */
    public const REPORTS = [
        'rabattkunden'         => 'Rabattkunden',
        'rabatt-ohne-guthaben' => 'Rabatt ohne Guthaben',
        'guthaben-ohne-rabatt' => 'Guthaben ohne Rabatt',
    ];

    /** Bekommt die Datenbank. */
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Liefert die Zeilen einer Auswertung (Kunde, Kundennummer, Rabatt, Kontostand, letzte Zahlung, letzte Rechnung).
     * @return list<array{account: int, name: string, number: ?string, discount: float, balance: float, lastPayment: ?string, lastInvoice: ?string}>
     */
    public function rows(int $cid, string $report): array
    {
        $cond = match ($report) {
            'rabattkunden'         => 'b.discount_pct > 0',
            'rabatt-ohne-guthaben' => 'b.discount_pct > 0 AND COALESCE(k.balance, 0) < 0.005',
            'guthaben-ohne-rabatt' => 'b.discount_pct = 0 AND COALESCE(k.balance, 0) >= 0.005',
            default => throw new \InvalidArgumentException('Unbekannte Auswertung'),
        };
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT a.id, TRIM(CONCAT(COALESCE(a.lastname, ''), IF(COALESCE(a.firstname, '') = '', '', CONCAT(', ', a.firstname)))) AS name,
                    b.customer_number, b.discount_pct, COALESCE(k.balance, 0) AS balance, k.last_payment, k.last_invoice
               FROM fres_account_billing b JOIN FRes_accounts a ON a.id = b.account_id
               LEFT JOIN (SELECT account_id, SUM(IF(mode = 'echt' AND cancelled_at IS NULL, amount, 0)) AS balance,
                                 MAX(IF(kind = 'zahlung' AND mode = 'echt' AND cancelled_at IS NULL, entry_date, NULL)) AS last_payment,
                                 MAX(IF(kind = 'rechnung' AND mode = 'echt', entry_date, NULL)) AS last_invoice
                            FROM fres_ledger_entry WHERE clientid = ? AND account_id IS NOT NULL GROUP BY account_id) k ON k.account_id = a.id
              WHERE b.clientid = ? AND (a.is_deleted = 0 OR a.is_deleted IS NULL) AND {$cond}
              ORDER BY " . ($report === 'rabattkunden' ? 'COALESCE(k.balance, 0), a.lastname' : 'a.lastname, a.firstname'), [$cid, $cid]);

        return array_map(static fn (array $r) => ['account' => (int) $r['id'], 'name' => $r['name'], 'number' => $r['customer_number'],
            'discount' => (float) $r['discount_pct'], 'balance' => round((float) $r['balance'], 2), 'lastPayment' => $r['last_payment'],
            'lastInvoice' => $r['last_invoice']], $rows);
    }

    /** Die Zeilen als CSV (Semikolon, deutsche Zahlen, mit BOM für Excel). */
    public static function csv(array $rows): string
    {
        $num = static fn (float $v) => number_format($v, 2, ',', '');
        $out = "\u{FEFF}Kunde;Kundennummer;Rabatt %;Kontostand €;letzte Zahlung;letzte Rechnung\r\n";
        foreach ($rows as $r) {
            $out .= implode(';', [str_replace(';', ',', $r['name']), $r['number'] ?? '', $num($r['discount']), $num($r['balance']),
                $r['lastPayment'] ?? '', $r['lastInvoice'] ?? '']) . "\r\n";
        }

        return $out;
    }
}
