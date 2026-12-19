<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\MonthCheck;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Änderungen im Monatsablauf: Shop bestätigen, Landegebühren eines Platzes abgleichen und als geprüft markieren,
 * Rechnungen des Monats erstellen und alle bereiten abschließen. Den Stand liefert MonthOverview.
 */
final class MonthActions
{
    /** Bekommt Datenbank, Monatsstand, Flugbuch, Entwürfe, Abschluss und Audit-Log. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MonthOverview $overview,
        private readonly FlightLog $log,
        private readonly InvoiceDrafts $drafts,
        private readonly DraftEditor $editor,
        private readonly InvoiceCloser $closer,
        private readonly AuditLogger $audit,
    ) {
    }

    /** Bestätigt den Shop für den Monat (mit dem aktuellen Stand) bzw. hebt die Bestätigung auf. */
    public function confirmShop(int $cid, \DateTimeImmutable $month, bool $on, string $user): void
    {
        $shop  = $this->overview->shop($cid, $month);
        $check = $this->overview->checkOrNew($cid, $month, MonthCheck::AREA_SHOP);
        $on ? $check->confirm($shop['count'], $shop['gross'], $user) : $check->reset();
        $check->touchBy($user);
        $this->em->flush();
        $this->audit->log($on ? 'billing.month.shop.confirm' : 'billing.month.shop.reset', ['month' => $month->format('Y-m'), 'count' => $shop['count'], 'gross' => $shop['gross']]);
    }

    /**
     * Übernimmt die Beträge laut Rechnung des Platzes (brutto je Flug) und Nummer/Betrag der Platzrechnung.
     * Nur abweichende Beträge werden gespeichert – als „manuell" am Flug, damit sie auf der Rechnung des Piloten landen.
     * Ein Flug, der nur auf seine Landegebühr gewartet hat, wird dabei „geprüft" (wenn das Flugzeug keine offene Reservierung mehr hat).
     *
     * @param array<int|string, string> $amounts Flug-ID => Betrag brutto (Text, z. B. „12,50")
     * @return array{changed: int, errors: list<string>}
     */
    public function saveAirfield(int $cid, \DateTimeImmutable $month, string $icao, array $amounts, ?string $docNumber, ?string $docAmount, string $user): array
    {
        $errors = [];
        $doc = null;
        if ($docAmount !== null && trim($docAmount) !== '') {
            $doc = self::money($docAmount);
            if ($doc === null) {
                $errors[] = sprintf('„%s" ist kein Betrag (Rechnung des Platzes).', $docAmount);
            }
        }
        $open    = $this->log->openBookingsByAircraft($cid, $month);
        $changed = 0;
        $todo    = [];
        foreach ($this->overview->landings($cid, $month, $icao) as $l) {
            $f  = $l['flight'];
            $in = trim((string) ($amounts[$f->getId()] ?? ''));
            if ($in === '' || !$l['editable']) {
                continue;
            }
            $g = self::money($in);
            if ($g === null || $g < 0) {
                $errors[] = sprintf('%s %s: „%s" ist kein Betrag.', $f->getFlightDate()->format('d.m.'), $f->getLandingUtc()->format('H:i'), $in);
                continue;
            }
            // FlyRes rechnet netto auf Cent; brutto kann deshalb 1 Cent vom getippten Betrag abweichen – das gilt als gleich
            if ($l['gross'] !== null && abs($g - $l['gross']) < 0.015) {
                continue;
            }
            $todo[] = [$l, $g];
        }
        if ($errors) {
            return ['changed' => 0, 'errors' => $errors];
        }
        foreach ($todo as [$l, $g]) {
            $f   = $l['flight'];
            $net = $g / (1 + $l['vat'] / 100);
            $f->setLandingFee(number_format($net, 5, '.', ''), Flight::FEE_MANUAL, $f->getLandingFeeRuleId());
            if ($l['pending'] && $f->getStatus() === Flight::STATUS_CAPTURED && ($open[$f->getAircraftId()] ?? 0) === 0) {
                $f->setStatus(Flight::STATUS_CHECKED);
            }
            $f->touchBy($user);
            $changed++;
        }
        $check = $this->overview->checkOrNew($cid, $month, MonthCheck::AREA_AIRFIELD, $icao);
        $check->setDoc($docNumber, $doc !== null ? number_format($doc, 2, '.', '') : null)->touchBy($user);
        $this->em->flush();
        $this->audit->log('billing.month.airfield.save', ['month' => $month->format('Y-m'), 'icao' => strtoupper($icao), 'changed' => $changed]);

        return ['changed' => $changed, 'errors' => []];
    }

    /**
     * Markiert die Landegebühren eines Platzes als geprüft – geht nur, wenn keine Landung mehr ohne Betrag ist.
     * @return array{ok: bool, message: string, diff: ?float}
     */
    public function confirmAirfield(int $cid, \DateTimeImmutable $month, string $icao, bool $on, string $user): array
    {
        $a = null;
        foreach ($this->overview->airfields($cid, $month) as $x) {
            $a = $x['icao'] === strtoupper($icao) ? $x : $a;
        }
        if ($a !== null && ($a['flat'] || $a['home']) && $on) {
            return ['ok' => true, 'message' => 'Dieser Platz schickt keine Rechnung (Pauschale) – er ist erledigt, sobald jede Landung eine Gebühr hat.', 'diff' => null];
        }
        $check = $this->overview->checkOrNew($cid, $month, MonthCheck::AREA_AIRFIELD, $icao);
        if (!$on) {
            $check->reset()->touchBy($user);
            $this->em->flush();

            return ['ok' => true, 'message' => 'Prüfung aufgehoben.', 'diff' => null];
        }
        if (!$a) {
            return ['ok' => false, 'message' => 'An diesem Platz gibt es im Monat keine Landungen.', 'diff' => null];
        }
        if ($a['pending'] > 0) {
            return ['ok' => false, 'message' => sprintf('Noch %d %s ohne Betrag – trag den Betrag laut Rechnung des Platzes ein.', $a['pending'], $a['pending'] === 1 ? 'Landung' : 'Landungen'), 'diff' => null];
        }
        $check->confirm($a['landings'], $a['gross'], $user)->touchBy($user);
        $this->em->flush();
        $this->audit->log('billing.month.airfield.confirm', ['month' => $month->format('Y-m'), 'icao' => $a['icao'], 'gross' => $a['gross']]);
        $diff = $check->getDocAmount() !== null ? round((float) $check->getDocAmount() - $a['gross'], 2) : null;
        if ($diff !== null && abs($diff) <= MonthOverview::roundingTolerance($a['flights'])) {
            $diff = 0.0;
        }

        return ['ok' => true, 'diff' => $diff, 'message' => sprintf('%s geprüft: %d %s, %s €%s.', $a['icao'], $a['landings'], $a['landings'] === 1 ? 'Landung' : 'Landungen',
            number_format($a['gross'], 2, ',', '.'),
            $diff !== null && abs($diff) >= 0.005 ? sprintf(' – Achtung, %s € Unterschied zur Rechnung des Platzes', number_format($diff, 2, ',', '.')) : '')];
    }

    /**
     * Erstellt die Entwürfe des Monats für alle abrechenbaren Kunden (Stichtag Monatsende).
     * @return array{run: ?int, invoices: int, flights: int}
     */
    public function createInvoices(int $cid, \DateTimeImmutable $month, string $user): array
    {
        $s = $this->em->find(ClientBilling::class, $cid);
        $accounts = array_keys(array_filter($this->overview->candidates($cid, $month), static fn ($c) => $c['ok'] || $c['items']));
        if (!$s || !$accounts) {
            return ['run' => null, 'invoices' => 0, 'flights' => 0];
        }

        return $this->drafts->createRun($cid, $s->getInvoiceMode(), MonthOverview::lastDay($month), $accounts, $user);
    }

    /**
     * Schließt alle Entwürfe des Monats ohne Problem ab (Rechnungen ohne Problem gelten als geprüft).
     * @return array{closed: int, failed: list<string>, skipped: int}
     */
    public function closeReady(int $cid, \DateTimeImmutable $month, string $user): array
    {
        $res = ['closed' => 0, 'failed' => [], 'skipped' => 0];
        foreach ($this->overview->invoices($cid, $month) as $i) {
            if ($i['status'] !== 'entwurf') {
                continue;
            }
            if ($i['problems']) {
                $res['skipped']++;
                continue;
            }
            if ($i['checked_at'] === null) {
                $this->editor->setChecked($cid, (int) $i['id'], true, $user);
            }
            $r = $this->closer->close($cid, (int) $i['id'], $user);
            $r['ok'] ? $res['closed']++ : $res['failed'][] = $i['name1'] . ': ' . $r['message'];
        }

        return $res;
    }

    /** Liest einen Betrag wie „1.234,50", „12,5" oder „12.50"; null = kein Betrag. */
    public static function money(string $in): ?float
    {
        $s = str_replace([' ', '€'], '', trim($in));
        if (str_contains($s, ',')) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        }

        return is_numeric($s) ? round((float) $s, 2) : null;
    }
}
