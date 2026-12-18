<?php

namespace App\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\BillingRun;
use App\Entity\Billing\AccountItem;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Flight;
use App\Entity\Billing\Invoice;
use App\Entity\Billing\InvoiceLine;
use App\Entity\FresAccounts;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Abrechnungslauf und Entwürfe (Stufe 3a, docs/stufe3a-rechnungen-plan.md):
 *  - candidates(): geprüfte, noch keinem Beleg zugeordnete Flüge bis zum Stichtag, je Rechnungskonto mit Kosten;
 *  - createRun(): Entwürfe je Kunde (Sammelrechnung) bzw. je Flugtag; Positionen wie im Altsystem
 *    (Flug …, Fluglehrer: …, Landungen in …), Rabatt als Spalte in der Flugzeug-Position;
 *  - deleteDraft(), undoRun(), resetProbe(): alles zurück, Flüge wieder frei.
 * Probe-Funktionen erreichen nur FlyRes-Belege im Modus „probe" (Abfrage-Bedingung), nie Altbelege oder echte.
 */
final class InvoiceDrafts
{
    /** Bekommt Datenbank, Kostenrechnung, Flugbuch (Flugarten) und Audit-Log. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FlightCost $cost,
        private readonly FlightLog $log,
        private readonly AuditLogger $audit,
        private readonly InvoiceArchive $archive,
        private readonly ShopItems $shop,
        private readonly Ledger $ledger,
    ) {
    }

    /**
     * Abrechenbare Flüge und offene Shop-Verkäufe bis zum Stichtag je Rechnungskonto.
     * @return array<int, array{account: int, name: string, flights: list<Flight>, costs: array, ok: list<Flight>, problems: list<string>,
     *                          items: list<AccountItem>, net: float, gross: float, instructorMin: int, landings: int, collective: bool}>
     */
    public function candidates(int $cid, \DateTimeImmutable $cutoff): array
    {
        $flights = $this->em->createQueryBuilder()->select('f')->from(Flight::class, 'f')
            ->where('f.clientid = :c AND f.status = :s AND f.flightDate <= :d AND f.invoiceId IS NULL AND f.isDeleted = false')
            ->setParameter('c', $cid)->setParameter('s', Flight::STATUS_CHECKED)->setParameter('d', $cutoff->format('Y-m-d'))
            ->orderBy('f.flightDate')->addOrderBy('f.takeoffUtc')->getQuery()->getResult();
        $items = $this->shop->billable($cid, $cutoff);
        if (!$flights && !$items) {
            return [];
        }
        $costs = $flights ? $this->cost->forFlights($cid, $flights, FlightLog::typeKinds($this->log->typesById($cid))) : [];
        $names = $this->accountNames(array_merge(array_map(static fn (Flight $f) => $f->getBilledAccountId(), $flights), array_keys($items)));
        $collective = $this->collective(array_keys($names));

        $out = [];
        $init = static fn (int $acc) => ['account' => $acc, 'name' => $names[$acc] ?? ('Konto ' . $acc), 'flights' => [], 'ok' => [], 'problems' => [],
            'items' => [], 'net' => 0.0, 'gross' => 0.0, 'instructorMin' => 0, 'landings' => 0, 'collective' => $collective[$acc] ?? true, 'costs' => []];
        foreach ($items as $acc => $list) {
            $out[$acc] ??= $init($acc);
            foreach ($list as $i) {
                $out[$acc]['items'][] = $i;
                $out[$acc]['net'] += (float) $i->getNet();
                $out[$acc]['gross'] += round((float) $i->getNet() * (1 + (float) $i->getVatRate() / 100), 2);
            }
        }
        foreach ($flights as $f) {
            $acc = $f->getBilledAccountId();
            $out[$acc] ??= $init($acc);
            $c = $costs[$f->getId()];
            $out[$acc]['flights'][] = $f;
            $out[$acc]['costs'][$f->getId()] = $c;
            $problems = $c['missing'];
            if ($f->getLandingFeeState() === Flight::FEE_PENDING) {
                $problems[] = 'Landegebühr ausstehend';
            }
            if ($problems) {
                $out[$acc]['problems'][] = $f->getFlightDate()->format('d.m.') . ': ' . implode(', ', $problems);
                continue;
            }
            $out[$acc]['ok'][] = $f;
            $out[$acc]['net'] += $c['net'];
            $out[$acc]['gross'] += $c['gross'];
            $out[$acc]['instructorMin'] += $f->getInstructorMinutes();
            $out[$acc]['landings'] += $f->getLandings();
        }
        uasort($out, static fn ($a, $b) => strcoll($a['name'], $b['name']));

        return $out;
    }

    /**
     * Erzeugt einen Lauf mit Entwürfen für die gewählten Konten (nur Flüge ohne Hinweis).
     * @param list<int> $accounts
     * @return array{run: ?int, invoices: int, flights: int}
     */
    public function createRun(int $cid, string $mode, \DateTimeImmutable $cutoff, array $accounts, string $user): array
    {
        $cand = array_intersect_key($this->candidates($cid, $cutoff), array_flip($accounts));
        $cand = array_filter($cand, static fn ($c) => $c['ok'] || $c['items']);
        if (!$cand) {
            return ['run' => null, 'invoices' => 0, 'flights' => 0];
        }
        $conn = $this->em->getConnection();
        $res = $conn->transactional(function () use ($cid, $mode, $cutoff, $cand, $user) {
            $run = (new BillingRun($cid, $mode, $cutoff))->touchBy($user);
            $this->em->persist($run);
            $this->em->flush();
            $vat = (string) ($this->em->find(ClientBilling::class, $cid)?->getDefaultVatRate() ?? '19.00');
            $texts = $this->lineTexts($cid, array_merge(...array_map(static fn ($c) => $c['ok'], array_values($cand))));
            $types = $this->log->typesById($cid);
            $n = 0;
            $fl = 0;
            foreach ($cand as $acc => $c) {
                // Rabatt nur, solange Guthaben da ist: Rahmen = Kontostand vor der Rechnung (über alle Rechnungen des Laufs)
                $credit = max(0.0, $this->ledger->balanceOf($cid, $acc, null));
                $groups = $c['collective'] ? ['all' => $c['ok']] : [];
                if (!$c['collective']) {
                    foreach ($c['ok'] as $f) {
                        $groups[$f->getFlightDate()->format('Y-m-d')][] = $f;
                    }
                }
                $groups = $groups ?: ['shop' => []];
                $last = array_key_last($groups);
                foreach ($groups as $key => $flights) {
                    $inv = $this->newDraft($cid, $mode, $acc, $run->getId(), $user);
                    $lines = [];
                    foreach ($flights as $f) {
                        $rule = $this->log->ruleFeePerLanding($cid, $f, $types[$f->getFlightTypeId()] ?? null);
                        foreach ($this->flightLines($f, $c['costs'][$f->getId()], $texts, $vat, $rule) as $l) {
                            $lines[] = $l;
                        }
                    }
                    $credit = self::limitDiscountToCredit($lines, $credit);
                    // Shop-Verkäufe auf die (letzte) Rechnung des Kunden
                    $shop = $key === $last ? $c['items'] : [];
                    foreach ($shop as $i) {
                        $lines[] = self::itemLine($i);
                    }
                    $this->writeLines($inv, $lines);
                    foreach ($flights as $f) {
                        $f->setInvoiceId($inv->getId());
                        $fl++;
                    }
                    foreach ($shop as $i) {
                        $i->setInvoiceId($inv->getId());
                    }
                    $n++;
                }
            }
            $this->em->flush();

            return ['run' => $run->getId(), 'invoices' => $n, 'flights' => $fl];
        });
        $this->audit->log('invoice.run.create', ['run' => $res['run'], 'mode' => $mode, 'cutoff' => $cutoff->format('Y-m-d'), 'invoices' => $res['invoices'], 'flights' => $res['flights']]);

        return $res;
    }

    /**
     * Legt eine freie Einzelrechnung (z. B. Werkstatt) als leeren Entwurf für ein Konto an – ohne Flüge, ohne Lauf.
     * Positionen kommen danach im Entwurf dazu. Liefert die ID oder null, wenn es das Konto beim Mandanten nicht gibt.
     */
    public function createSingle(int $cid, int $accountId, string $user, string $docType = 'R'): ?int
    {
        if (!in_array($docType, ['R', 'G'], true)) {
            return null;
        }
        $ok = $this->em->getConnection()->fetchOne(
            'SELECT id FROM FRes_accounts WHERE id = ? AND clientid = ? AND (is_deleted = 0 OR is_deleted IS NULL)', [$accountId, $cid]);
        if (!$ok) {
            return null;
        }
        $mode = $this->em->find(ClientBilling::class, $cid)?->getInvoiceMode() ?? ClientBilling::MODE_PROBE;
        $inv = $this->newDraft($cid, $mode, $accountId, null, $user, $docType);
        $this->audit->log('invoice.single.create', ['invoice' => $inv->getId(), 'account' => $accountId, 'mode' => $mode, 'type' => $docType]);

        return $inv->getId();
    }

    /** Löscht einen Entwurf (beide Betriebsarten); seine Flüge werden wieder frei. */
    public function deleteDraft(int $cid, int $id): bool
    {
        $inv = $this->em->getRepository(Invoice::class)->findOneBy(['id' => $id, 'clientid' => $cid, 'status' => Invoice::STATUS_DRAFT, 'source' => Invoice::SOURCE_FLYRES]);
        if (!$inv) {
            return false;
        }
        $this->em->getConnection()->transactional(fn () => $this->remove($cid, [$id], false));
        $this->audit->log('invoice.draft.delete', ['invoice' => $id]);

        return true;
    }

    /**
     * Macht einen Lauf rückgängig: Entwürfe weg; abgeschlossene Probe-Belege weg und ihre Flüge wieder „geprüft".
     * Enthält der Lauf echte abgeschlossene Rechnungen, wird nichts getan (die gehen nur per Storno).
     * @return array{ok: bool, invoices: int, message: string}
     */
    public function undoRun(int $cid, int $runId): array
    {
        $conn = $this->em->getConnection();
        $real = (int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE clientid = ? AND run_id = ? AND status = 'abgeschlossen' AND mode = 'echt'", [$cid, $runId]);
        if ($real > 0) {
            return ['ok' => false, 'invoices' => 0, 'message' => 'Der Lauf enthält gültige Rechnungen – die lassen sich nur einzeln stornieren.'];
        }
        $ids = array_map('intval', $conn->fetchFirstColumn(
            "SELECT id FROM fres_invoice WHERE clientid = ? AND run_id = ? AND source = 'flyres' AND (status = 'entwurf' OR mode = 'probe')", [$cid, $runId]));
        // Probe-Stornos zu diesen Belegen gehen mit
        $ids = array_values(array_unique(array_merge($ids, array_map('intval', $conn->fetchFirstColumn(
            "SELECT cancelled_by_id FROM fres_invoice WHERE clientid = ? AND run_id = ? AND cancelled_by_id IS NOT NULL", [$cid, $runId])))));
        $conn->transactional(function () use ($cid, $ids, $runId, $conn) {
            $this->remove($cid, $ids, true);
            $conn->executeStatement('DELETE FROM fres_billing_run WHERE id = ? AND clientid = ? AND NOT EXISTS (SELECT 1 FROM fres_invoice WHERE run_id = ?)', [$runId, $cid, $runId]);
        });
        $this->audit->log('invoice.run.undo', ['run' => $runId, 'invoices' => count($ids)]);

        return ['ok' => true, 'invoices' => count($ids), 'message' => count($ids) . ' Belege des Laufs entfernt, ihre Flüge sind wieder offen.'];
    }

    /**
     * Setzt den Probebetrieb komplett zurück: alle Probe-Belege und Probe-Entwürfe weg, Flüge wieder „geprüft",
     * Probe-Läufe, Probe-Zähler und Probe-Buchungen auf den Kundenkonten gelöscht. Echte Belege und Altbelege bleiben unberührt.
     * @return int Anzahl entfernter Belege
     */
    public function resetProbe(int $cid): int
    {
        $conn = $this->em->getConnection();
        $ids = array_map('intval', $conn->fetchFirstColumn("SELECT id FROM fres_invoice WHERE clientid = ? AND source = 'flyres' AND mode = 'probe'", [$cid]));
        $conn->transactional(function () use ($cid, $ids, $conn) {
            $this->remove($cid, $ids, true);
            $conn->executeStatement("DELETE FROM fres_billing_run WHERE clientid = ? AND mode = 'probe'
                AND NOT EXISTS (SELECT 1 FROM fres_invoice i WHERE i.run_id = fres_billing_run.id)", [$cid]);
            $conn->executeStatement("DELETE FROM fres_invoice_counter WHERE clientid = ? AND mode = 'probe'", [$cid]);
            // Probe-Zahlungen auf den Kundenkonten
            $conn->executeStatement("DELETE FROM fres_ledger_entry WHERE clientid = ? AND mode = 'probe' AND source = 'flyres'", [$cid]);
        });
        $this->audit->log('invoice.probe.reset', ['invoices' => count($ids)]);

        return count($ids);
    }

    /**
     * Entfernt Belege samt Positionen; Flüge werden frei (und abgerechnete Probe-Flüge wieder „geprüft").
     * Sicherheitsnetz: nur FlyRes-Belege, die Entwurf oder Probe sind – alles andere bleibt unangetastet.
     * Dateien von Probe-Belegen (Ordner probe/) werden mit gelöscht; das Archiv selbst löscht nur dort.
     * @param list<int> $ids
     */
    private function remove(int $cid, array $ids, bool $includeClosedProbe): void
    {
        if (!$ids) {
            return;
        }
        $conn = $this->em->getConnection();
        $cond = $includeClosedProbe ? "(status = 'entwurf' OR mode = 'probe')" : "status = 'entwurf'";
        $ids = array_map('intval', $conn->fetchFirstColumn("SELECT id FROM fres_invoice WHERE clientid = ? AND source = 'flyres' AND {$cond} AND id IN (?)",
            [$cid, $ids], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]));
        if (!$ids) {
            return;
        }
        $t = [\Doctrine\DBAL\ArrayParameterType::INTEGER];
        $files = [];
        foreach ($conn->fetchAllAssociative("SELECT pdf_path, xml_path FROM fres_invoice WHERE id IN (?) AND mode = 'probe'", [$ids], $t) as $r) {
            foreach ([$r['pdf_path'], $r['xml_path']] as $p) {
                if ($p && str_starts_with($p, InvoiceArchive::PROBE_DIR)) {
                    $files[] = $p;
                }
            }
        }
        $conn->executeStatement("UPDATE fres_flight SET status = 'geprueft' WHERE invoice_id IN (?) AND status = 'abgerechnet'", [$ids], $t);
        $conn->executeStatement('UPDATE fres_flight SET invoice_id = NULL WHERE invoice_id IN (?)', [$ids], $t);
        $conn->executeStatement("DELETE FROM fres_ledger_entry WHERE invoice_id IN (?) AND mode = 'probe'", [$ids], $t);
        $this->shop->release($ids);   // Shop-Verkäufe wieder offen
        $conn->executeStatement('DELETE FROM fres_invoice_line WHERE invoice_id IN (?)', [$ids], $t);
        $conn->executeStatement('UPDATE fres_invoice SET cancelled_by_id = NULL WHERE cancelled_by_id IN (?)', [$ids], $t);
        $conn->executeStatement('DELETE FROM fres_invoice WHERE id IN (?)', [$ids], $t);
        foreach ($files as $p) {
            $this->archive->discardProbe($p);
        }
        $this->em->clear();
    }

    /** Legt einen leeren Entwurf für ein Konto an (Anschrift vorläufig aus den Stammdaten, beim Abschluss neu kopiert). */
    private function newDraft(int $cid, string $mode, int $acc, ?int $runId, string $user, string $docType = 'R'): Invoice
    {
        $inv = Invoice::draft($cid, $docType, $mode, new \DateTimeImmutable('today'), $runId)->setAccountId($acc);
        $this->applyAddress($inv, $acc);
        $inv->touchBy($user);
        $this->em->persist($inv);
        $this->em->flush();

        return $inv;
    }

    /** Übernimmt Name und Anschrift des Kontos in den Beleg. */
    public function applyAddress(Invoice $inv, int $acc): void
    {
        $a = $this->em->find(FresAccounts::class, $acc);
        $b = $this->em->find(AccountBilling::class, $acc);
        $person = trim(($a?->getFirstname() ?? '') . ' ' . ($a?->getLastname() ?? ''));
        $company = $b?->getCompany();
        $inv->setAddress($b?->getSalutation(), $company ?: $person, $company ? $person : null, null,
            $b?->getStreet(), $b?->getZip(), $b?->getCity(), $b?->getCountry());
        $inv->setLegacyCustomerNumber($b?->getCustomerNumber());
    }

    /**
     * Positionen eines Flugs wie im Altsystem: Flugzeit (mit Rabatt-Spalte), Fluglehrer, Landungen
     * (mit dem Regelpreis je Landung für die Kontrolle).
     * @return list<array<string, mixed>>
     */
    private function flightLines(Flight $f, array $c, array $texts, string $defaultVat, ?string $rulePrice = null): array
    {
        $date = $f->getFlightDate();
        $common = ['date' => $date, 'aircraft' => $texts['plane'][$f->getAircraftId()]['kennung'] ?? null, 'legacy' => $f->getLegacyFlightNo(), 'flight' => $f->getId()];
        $out = [];
        if ($c['aircraft']) {
            $a = $c['aircraft'];
            $p = $texts['plane'][$f->getAircraftId()] ?? ['short' => '?', 'name' => ''];
            $out[] = $common + ['kind' => 'F1', 'unit' => 'Min.', 'qty' => $a['minutes'], 'price' => $a['perMin'], 'vat' => $a['vat'],
                'discount' => $c['discount']['pct'] ?? 0, 'net' => round($a['net'] + ($c['discount']['aircraft'] ?? 0), 2), 'netFull' => $a['net'],
                'text1' => sprintf('Flug %s(%s) von %s (%s) nach', $p['short'], $p['name'], $f->getDepIcao(), $f->getTakeoffUtc()->format('H:i')),
                'text2' => sprintf('%s (%s)  am %s', $f->getArrIcao(), $f->getLandingUtc()->format('H:i'), $date->format('d.m.Y')),
                'special' => $a['special'] ?? null];
        }
        if ($c['instructor']) {
            $i = $c['instructor'];
            $out[] = $common + ['kind' => 'FT', 'unit' => 'Min.', 'qty' => $i['minutes'], 'price' => $i['perMin'], 'vat' => $i['vat'],
                'discount' => ($c['discount']['instructor'] ?? 0) != 0 ? $c['discount']['pct'] : 0, 'net' => round($i['net'] + ($c['discount']['instructor'] ?? 0), 2), 'netFull' => $i['net'], 'text1' => 'Fluglehrer: ' . ($texts['person'][$f->getInstructorAccountId() ?? 0] ?? ''), 'text2' => null];
        }
        if ($c['fee'] && $c['fee']['net'] != 0.0) {
            $qty = max(1, $f->getLandings());
            $out[] = $common + ['kind' => 'LD', 'unit' => 'Ldg.', 'qty' => $qty, 'price' => round($c['fee']['net'] / $qty, 5), 'vat' => $c['fee']['vat'],
                'discount' => 0, 'net' => $c['fee']['net'], 'rule' => $rulePrice, 'text1' => 'Landungen in ' . ($texts['airfield'][$f->getArrIcao()] ?? $f->getArrIcao()), 'text2' => null];
        }

        return $out;
    }

    /**
     * Vorauszahlungsrabatt (Martin/Petra 2026-12-18): Rabatt gibt es nur, solange Guthaben da ist – immer für ganze
     * Positionen. Die Positionen (Flugzeug, Lehrer) werden der Reihe nach geprüft: passt ihr Betrag mit Rabatt (brutto)
     * noch ins restliche Guthaben, bleibt der Rabatt und das Guthaben sinkt; sonst entfällt der Rabatt für diese
     * Position, und eine spätere, kleinere Position kann wieder hineinpassen. Positionen ohne Rabatt zählen nicht.
     * @param list<array<string, mixed>> $lines
     * @return float restliches Guthaben für die nächste Rechnung desselben Laufs
     */
    public static function limitDiscountToCredit(array &$lines, float $credit): float
    {
        foreach ($lines as &$l) {
            if ((float) $l['discount'] <= 0 || !isset($l['netFull'])) {
                continue;
            }
            $gross = round($l['net'] * (1 + $l['vat'] / 100), 2);
            if ($gross <= $credit + 0.005) {
                $credit = round($credit - $gross, 2);
            } else {
                $l['discount'] = 0;
                $l['net']      = $l['netFull'];
            }
        }
        unset($l);

        return $credit;
    }

    /** Position aus einem Shop-Verkauf (Artikel bzw. freie Position, mit Verkaufsdatum). */
    private static function itemLine(AccountItem $i): array
    {
        return ['kind' => $i->getArticleId() ? DraftEditor::KIND_ARTICLE : DraftEditor::KIND_FREE, 'text1' => $i->getText1(), 'text2' => $i->getText2(),
            'qty' => $i->getQuantity(), 'unit' => $i->getUnit(), 'price' => (float) $i->getUnitPrice(), 'discount' => $i->getDiscountPct(),
            'vat' => (float) $i->getVatRate(), 'net' => (float) $i->getNet(), 'date' => $i->getItemDate(), 'aircraft' => null, 'legacy' => null,
            'flight' => null, 'article' => $i->getArticleId(), 'item' => $i->getId()];
    }

    /** Schreibt die Positionen eines Entwurfs und rechnet die Summen (MwSt je Satz auf die Netto-Summe). */
    private function writeLines(Invoice $inv, array $lines): void
    {
        $byVat = [];
        foreach ($lines as $pos => $l) {
            $gross = round($l['net'] * (1 + $l['vat'] / 100), 2);
            $line = (new InvoiceLine((int) $inv->getId(), $pos + 1, number_format($l['net'], 2, '.', '')))
                ->fill($l['kind'], $l['text1'], $l['text2'], (string) $l['qty'], $l['unit'], number_format($l['price'], 5, '.', ''),
                    number_format((float) $l['discount'], 2, '.', ''), number_format($l['vat'], 2, '.', ''), number_format($gross, 2, '.', ''),
                    $l['date'], $l['aircraft'], $l['legacy'], $l['flight']);
            $line->setRulePrice($l['rule'] ?? null)->setArticleId($l['article'] ?? null)->setAccountItemId($l['item'] ?? null)->setSpecialRateId($l['special'] ?? null);
            $this->em->persist($line);
            $byVat[(string) $l['vat']] = ($byVat[(string) $l['vat']] ?? 0) + $l['net'];
        }
        [$net, $gross] = self::totals($byVat);
        $inv->setTotals(number_format($net, 2, '.', ''), number_format($gross, 2, '.', ''));
        $this->em->flush();
    }

    /**
     * Summen aus Netto je MwSt-Satz: netto = Summe, brutto = Summe je Satz gerundet (wie in der E-Rechnung).
     * @param array<string, float> $netByVat
     * @return array{0: float, 1: float}
     */
    public static function totals(array $netByVat): array
    {
        $net = 0.0;
        $gross = 0.0;
        foreach ($netByVat as $rate => $n) {
            $n = round($n, 2);
            $net += $n;
            $gross += $n + round($n * (float) $rate / 100, 2);
        }

        return [round($net, 2), round($gross, 2)];
    }

    /** Texte für die Positionen: Kennung kurz und Muster je Flugzeug, Nachname je Lehrer, Platzname je ICAO. */
    private function lineTexts(int $cid, array $flights): array
    {
        $conn = $this->em->getConnection();
        $plane = [];
        foreach ($conn->fetchAllAssociative('SELECT id, kennung, aircraft FROM FRes_aircraft WHERE clientid = ?', [$cid]) as $r) {
            $plane[(int) $r['id']] = ['kennung' => $r['kennung'], 'short' => preg_replace('/^D-/', '', (string) $r['kennung']), 'name' => (string) $r['aircraft']];
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn (Flight $f) => $f->getInstructorAccountId(), $flights))));
        $person = [];
        if ($ids) {
            foreach ($conn->fetchAllAssociative('SELECT id, lastname FROM FRes_accounts WHERE id IN (?)', [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $r) {
                $person[(int) $r['id']] = (string) $r['lastname'];
            }
        }
        $airfield = [];
        foreach ($conn->fetchAllAssociative('SELECT kennung, airfield FROM FRes_airfield') as $r) {
            $airfield[strtoupper((string) $r['kennung'])] = (string) $r['airfield'];
        }

        return ['plane' => $plane, 'person' => $person, 'airfield' => $airfield];
    }

    /** Anzeigenamen „Nachname, Vorname" je Konto. */
    private function accountNames(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, firstname, lastname FROM FRes_accounts WHERE id IN (?)', [$ids],
            [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $r) {
            $out[(int) $r['id']] = trim($r['lastname'] . ', ' . $r['firstname'], ', ');
        }

        return $out;
    }

    /** Einstellung „Sammelrechnung" je Konto (ohne Stammdaten: ja). */
    private function collective(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->em->find(AccountBilling::class, $id)?->isCollectiveInvoice() ?? true;
        }

        return $out;
    }
}
