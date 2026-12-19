<?php

namespace App\Controller;

use App\Billing\Customers;
use App\Billing\DraftEditor;
use App\Billing\InvoiceCancel;
use App\Billing\InvoiceDrafts;
use App\Billing\InvoiceSender;
use App\Entity\Billing\ClientBilling;
use App\Billing\Ledger;
use App\Billing\InvoiceArchive;
use App\Entity\Billing\Invoice;
use App\Security\Voter\BillingVoter;
use App\Service\AuditLogger;
use App\Service\OpenTabs;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Abrechnung → Rechnungen: Belegarchiv mit Liste, Ansicht und Download von PDF/XML aus dem Rechnungsarchiv.
 * Zunächst nur mit Recht BILLING (System-Admins). Die Belege sind schon je Kundenkonto zugeordnet; die Ansicht für
 * Kunden („Mein Konto") kommt später. Mandant immer der des angemeldeten Kontos.
 */
final class BillingInvoiceController extends AbstractController
{
    /** Belege je Seite. */
    private const PER_PAGE = 100;

    /** Sortierbare Spalten der Liste => SQL-Ausdrücke. */
    private const SORTS = [
        'nummer' => ['i.number'], 'art' => ['i.doc_type'], 'datum' => ['i.invoice_date'], 'empfaenger' => ['i.name1', 'i.name2'],
        'konto' => ['a.lastname', 'a.firstname'], 'netto' => ['i.net_total'], 'brutto' => ['i.gross_total'],
    ];

    use RemembersListQuery;

    /** Parameter der Liste, die beim Öffnen eines Belegs mitgegeben und beim Zurückkehren wiederhergestellt werden. */
    private const LIST_KEYS = ['jahr', 'art', 'q', 'seite', 'sort', 'dir'];

    /** Bekommt Datenbank, Rechnungsarchiv und Audit-Log. */
    public function __construct(
        private readonly Connection $conn,
        private readonly InvoiceArchive $archive,
        private readonly AuditLogger $audit,
        private readonly DraftEditor $editor,
        private readonly OpenTabs $tabs,
        private readonly InvoiceCancel $cancel,
        private readonly EntityManagerInterface $em,
        private readonly InvoiceSender $sender,
        private readonly \App\Billing\OpenItems $openItems,
    ) {
    }

    /** Zeigt die Belegliste mit Filtern (Jahr, Art, Suche) und Seiten. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        if ($back = $this->rememberListQuery($request, 'invoices', self::LIST_KEYS, 'modern_invoices')) {
            return $back;
        }
        $cid    = $this->clientid();
        $years  = array_map('intval', $this->conn->fetchFirstColumn(
            'SELECT DISTINCT YEAR(invoice_date) FROM fres_invoice WHERE clientid = ? ORDER BY 1 DESC', [$cid]));
        $year   = (string) $request->query->get('jahr', '');
        $type   = (string) $request->query->get('art', '');
        $search = trim((string) $request->query->get('q', ''));
        $page   = max(1, (int) $request->query->get('seite', 1));
        $sort   = (string) $request->query->get('sort', 'datum');
        $sort   = isset(self::SORTS[$sort]) ? $sort : 'datum';
        $dir    = $request->query->get('dir') === 'asc' ? 'asc' : ($request->query->get('dir') === 'desc' ? 'desc' : ($sort === 'datum' ? 'desc' : 'asc'));
        $order  = implode(', ', array_map(static fn ($c) => $c . ' ' . strtoupper($dir), self::SORTS[$sort])) . ', i.id ' . strtoupper($dir);

        $where  = ['i.clientid = ?', "i.status = 'abgeschlossen'"];   // Entwürfe stehen im Abrechnungslauf
        $params = [$cid];
        if (ctype_digit($year)) {
            $where[]  = 'i.invoice_date BETWEEN ? AND ?';
            array_push($params, $year . '-01-01', $year . '-12-31');
        }
        if (isset(Invoice::TYPES[$type])) {
            $where[]  = 'i.doc_type = ?';
            $params[] = $type;
        }
        // Suche wortweise: jedes Wort muss in Nummer, Name, Ort, Kundennummer oder Kontoname vorkommen (Reihenfolge egal;
        // ü/u macht die Datenbank gleich, „ue" wird zusätzlich als „ü" gesucht)
        foreach (preg_split('/[\s,]+/', $search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $alts = [];
            foreach (array_unique([$word, str_ireplace(['ae', 'oe', 'ue'], ['ä', 'ö', 'ü'], $word)]) as $w) {
                $like   = '%' . addcslashes($w, '%_\\') . '%';
                $alts[] = '(i.number LIKE ? OR i.name1 LIKE ? OR i.name2 LIKE ? OR i.city LIKE ? OR i.legacy_customer_number = ?'
                    . ' OR a.lastname LIKE ? OR a.firstname LIKE ?)';
                array_push($params, $like, $like, $like, $like, $w, $like, $like);
            }
            $where[] = '(' . implode(' OR ', $alts) . ')';
        }
        $from  = ' FROM fres_invoice i LEFT JOIN FRes_accounts a ON a.id = i.account_id WHERE ' . implode(' AND ', $where);
        $total = $this->conn->fetchAssociative('SELECT COUNT(*) AS n, COALESCE(SUM(i.gross_total), 0) AS gross' . $from, $params);
        $pages = max(1, (int) ceil($total['n'] / self::PER_PAGE));
        $page  = min($page, $pages);
        $rows  = $this->conn->fetchAllAssociative(
            'SELECT i.id, i.number, i.doc_type, i.mode, i.invoice_date, i.name1, i.name2, i.city, i.net_total, i.gross_total, i.account_id,
                    i.legacy_customer_number, i.pdf_path IS NOT NULL AS has_pdf, (i.xml_path IS NOT NULL AND i.doc_type <> \'L\') AS has_xml,
                    a.firstname, a.lastname' . $from
            . ' ORDER BY ' . $order . ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);

        return $this->render('modern/billing/invoices.html.twig', [
            'rows' => $rows, 'years' => $years, 'year' => $year, 'type' => $type, 'search' => $search, 'types' => Invoice::TYPES,
            'page' => $page, 'pages' => $pages, 'total' => (int) $total['n'], 'totalGross' => (float) $total['gross'],
            'sort' => $sort, 'dir' => $dir, 'listQuery' => self::listQuery($request->query->all()),
            'openTabs' => $this->openTabs(null),
        ]);
    }

    /**
     * „Neue Rechnung": Kunde suchen (wortweise, Umlaute egal) und eine freie Einzelrechnung anlegen; darunter die offenen
     * Einzel-Entwürfe (ohne Lauf), damit angefangene Rechnungen wiederzufinden sind.
     */
    public function newSingle(Request $request, Customers $customers): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        $q = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
        $found = [];
        if ($q !== '') {
            foreach ($customers->list($cid) as $c) {
                $name = trim(($c['lastname'] ?? '') . ($c['firstname'] ? ', ' . $c['firstname'] : ''));
                if (Ledger::matches($name . ' ' . $c['customerNumber'] . ' ' . $c['company'] . ' ' . $c['city'], $q)) {
                    $found[] = ['id' => $c['id'], 'name' => $name, 'number' => $c['customerNumber'], 'company' => $c['company'], 'city' => $c['city']];
                }
            }
        }
        $drafts = $this->conn->fetchAllAssociative(
            "SELECT i.id, i.name1, i.gross_total, i.created_at, i.mode, (SELECT COUNT(*) FROM fres_invoice_line l WHERE l.invoice_id = i.id) AS positions
               FROM fres_invoice i WHERE i.clientid = ? AND i.status = ? AND i.source = ? AND i.run_id IS NULL AND i.doc_type <> 'L' ORDER BY i.created_at DESC",
            [$cid, Invoice::STATUS_DRAFT, Invoice::SOURCE_FLYRES]);

        return $this->render('modern/billing/invoice_new.html.twig', [
            'q' => $q, 'found' => array_slice($found, 0, 40), 'more' => max(0, count($found) - 40), 'drafts' => $drafts,
            'openTabs' => $this->openTabs(null),
        ]);
    }

    /** Storniert eine abgeschlossene Rechnung (Grund Pflicht, optional Korrektur-Entwurf) und zeigt das Ergebnis. */
    public function cancelInvoice(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $this->find($id);
        $r = $this->cancel->cancel($this->clientid(), $id, (string) $request->request->get('grund', ''), $request->request->getBoolean('neu'),
            $this->getUser()->getUserIdentifier());
        $this->addFlash($r['ok'] ? 'billing' : 'billing_error', $r['message']);

        return $this->redirectToRoute('modern_invoice_show', ['id' => $r['ok'] ? ($r['draft'] ?? $r['storno']) : $id]);
    }

    /** Legt die freie Einzelrechnung (oder Gutschrift) für das gewählte Konto an und öffnet den Entwurf. */
    public function createSingle(Request $request, InvoiceDrafts $drafts): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $credit = $request->request->get('art') === 'G';
        $id = $drafts->createSingle($this->clientid(), (int) $request->request->get('konto'), $this->getUser()->getUserIdentifier(), $credit ? 'G' : 'R');
        if (!$id) {
            $this->addFlash('billing_error', 'Diesen Kunden gibt es nicht.');

            return $this->redirectToRoute('modern_invoice_new');
        }
        $this->addFlash('billing', $credit
            ? 'Neue Gutschrift angelegt. Gib die Positionen positiv ein – die Summe wird dem Kunden gutgeschrieben.'
            : 'Neue Rechnung angelegt. Ergänze jetzt die Positionen – für eine reine Textzeile Menge, Preis und MwSt leer lassen.');

        return $this->redirectToRoute('modern_invoice_show', ['id' => $id]);
    }

    /** Zeigt einen Beleg mit Anschrift, Positionen, Summen und Dateien. */
    public function show(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $inv = $this->find($id);
        if ($inv['doc_type'] === \App\Billing\DeliveryNotes::TYPE && $inv['source'] === Invoice::SOURCE_FLYRES) {
            return $this->redirectToRoute('modern_invoice_delivery_show', ['id' => $id]);   // eigene Lieferschein-Seite
        }
        // Menüpunkt: alter Lieferschein → Lieferscheine; aus der Monatsabrechnung geöffnet (?von=monat, gilt weiter, bis
        // der Beleg aus der Rechnungsliste geöffnet wird) oder Entwurf eines Abrechnungslaufs → Monatsabrechnung
        $ctxKey = 'rechnung.kontext.' . $inv['id'];
        $von    = (string) $request->query->get('von');
        if ($von === 'monat' || $von === 'liste') {
            $request->getSession()->set($ctxKey, $von);
        }
        $inMonth = $inv['doc_type'] !== \App\Billing\DeliveryNotes::TYPE
            && ($request->getSession()->get($ctxKey) ?? (($inv['run_id'] && $inv['status'] === Invoice::STATUS_DRAFT) ? 'monat' : 'liste')) === 'monat';
        if ($inv['doc_type'] === \App\Billing\DeliveryNotes::TYPE) {
            $request->attributes->set('_nav', 'lieferscheine');
        } elseif ($inMonth) {
            $request->attributes->set('_nav', 'monat');
        }
        $lines = $this->conn->fetchAllAssociative(
            'SELECT l.*, f.id AS flight, s.valid_from AS sp_from, s.valid_to AS sp_to, s.price_per_min AS sp_min, s.vat_rate AS sp_vat
               FROM fres_invoice_line l LEFT JOIN fres_flight f ON f.id = l.flight_id LEFT JOIN fres_special_rate s ON s.id = l.special_rate_id
              WHERE l.invoice_id = ? ORDER BY l.position, l.id', [$inv['id']]);
        foreach ($lines as &$sl) {
            // Herkunft des Flugzeugpreises: Sonderpreis-Regel (nur in der Ansicht, nicht auf dem PDF)
            $d = static fn (?string $x) => $x ? date('d.m.Y', strtotime($x)) : null;
            $sl['special'] = $sl['special_rate_id'] === null ? null : 'Sonderpreis '
                . ($sl['sp_to'] ? 'vom ' . $d($sl['sp_from']) . ' bis ' . $d($sl['sp_to']) : 'ab ' . $d($sl['sp_from']))
                . ' (' . number_format(\App\Billing\SpecialRates::perHour((float) $sl['sp_min'], (float) $sl['sp_vat']), 2, ',', '.') . ' €/h)';
        }
        unset($sl);
        $account = $inv['account_id'] ? $this->conn->fetchAssociative(
            'SELECT id, firstname, lastname FROM FRes_accounts WHERE id = ? AND clientid = ?', [$inv['account_id'], $inv['clientid']]) : null;
        $numbers = array_filter([$inv['cancels_number']]);
        $cancelledBy = $this->conn->fetchAllAssociative(
            'SELECT id, number, doc_type, invoice_date FROM fres_invoice WHERE clientid = ? AND cancels_number = ?', [$inv['clientid'], $inv['number']]);
        $cancels = $numbers ? $this->conn->fetchAllAssociative(
            'SELECT id, number, doc_type, invoice_date FROM fres_invoice WHERE clientid = ? AND number IN (?)',
            [$inv['clientid'], $numbers], [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::STRING]) : [];
        $vat = [];
        foreach ($lines as $l) {
            if ($l['vat_rate'] !== null) {
                $k = rtrim(rtrim($l['vat_rate'], '0'), '.');
                $vat[$k] = ($vat[$k] ?? 0) + (float) $l['net'];
            }
        }

        // Entwurf aus FlyRes: Kontrolle und Korrektur (Hinweise, Haken, nächster offener Entwurf)
        $draft = $inv['status'] === Invoice::STATUS_DRAFT && $inv['source'] === Invoice::SOURCE_FLYRES
            ? $this->editor->draft((int) $inv['clientid'], (int) $inv['id']) : null;
        if ($draft) {
            $ids = array_values(array_unique(array_filter(array_map(static fn ($l) => $l['article_id'] !== null ? (int) $l['article_id'] : null, $lines))));
            $names = $ids ? $this->conn->fetchAllKeyValue('SELECT id, name FROM fres_article WHERE clientid = ? AND id IN (?)',
                [$inv['clientid'], $ids], [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER]) : [];
            foreach ($lines as &$l) {
                // freie Position (kein Flug): Artikel zuordnen/tauschen/entfernen möglich
                $l['free'] = $l['flight_id'] === null && in_array($l['kind'], [DraftEditor::KIND_ARTICLE, DraftEditor::KIND_FREE, DraftEditor::KIND_TEXT, 'ET', null], true);
                $l['article_name'] = $l['article_id'] !== null ? ($names[$l['article_id']] ?? 'Artikel ' . $l['article_id']) : null;
                $l['f'] = ['qty' => self::num($l['quantity'], 0), 'price' => self::num($l['unit_price'], 2), 'discount' => self::num($l['discount_pct'], 0),
                           'vat' => self::num($l['vat_rate'], 0), 'rule' => $l['rule_price'] !== null ? self::num($l['rule_price'], 2) : null];
                if ($l['kind'] === DraftEditor::KIND_TEXT) {
                    $l['f'] = ['qty' => '', 'price' => '', 'discount' => '', 'vat' => '', 'rule' => null];   // Textzeile: Zahlen leer lassen
                }
            }
            unset($l);
        }
        $control = $draft ? [
            'defaultVat' => self::num((string) ($this->conn->fetchOne('SELECT default_vat_rate FROM fres_client_billing WHERE clientid = ?', [$inv['clientid']]) ?: '19'), 0),
            'hints' => $this->editor->hints($draft),
            'articles' => $this->editor->articleChoices((int) $inv['clientid'], $draft),
            'canCheck' => $this->isGranted(BillingVoter::BILLING_CHECK),
            'next' => $this->editor->nextUnchecked((int) $inv['clientid'], (int) $inv['id']),
        ] : null;

        $name = trim((string) ($account ? ($account['lastname'] ?: $account['firstname']) : $inv['name1']));
        $tabLabel = ($inv['status'] === Invoice::STATUS_DRAFT ? 'Entwurf' : $inv['number']) . ($name !== '' ? ' · ' . mb_strimwidth($name, 0, 20, '…') : '');
        if ($inMonth) {   // Reiter neben den Schritten der Monatsabrechnung
            $this->tabs->touch('monat', 'R' . $inv['id'], $tabLabel, $this->generateUrl('modern_invoice_show', ['id' => $inv['id'], 'von' => 'monat']));
        } else {
            $this->tabs->touch('rechnungen', (string) $inv['id'], $tabLabel, $this->generateUrl('modern_invoice_show', ['id' => $inv['id']]));
        }

        $cancelBlocker = $inv['status'] === Invoice::STATUS_CLOSED && in_array($inv['doc_type'], ['R', 'B'], true)
            ? ($this->cancel->blocker($inv, $this->em->find(ClientBilling::class, (int) $inv['clientid'])) ?? '') : null;

        // Zahlungsstand (offene Posten des Kundenkontos, älteste zuerst ausgeglichen)
        $payment = null;
        if ($inv['status'] === Invoice::STATUS_CLOSED && ($inv['account_id'] || $inv['legacy_customer_number'])) {
            $key = $inv['account_id'] ? (string) $inv['account_id'] : 'k' . $inv['legacy_customer_number'];
            foreach ($this->openItems->forAccount((int) $inv['clientid'], $key) as $i) {
                if ($i['invoice'] === (int) $inv['id']) {
                    $payment = $i + ['key' => $key];
                }
            }
        }

        return $this->render('modern/billing/invoice.html.twig', [
            'payment' => $payment, 'paymentStatus' => \App\Billing\OpenItems::STATUS,
            'openTabs' => $inMonth ? [] : $this->openTabs((string) $inv['id']), 'inMonth' => $inMonth,
            'cancelBlocker' => $cancelBlocker,
            'dispatch' => $inv['source'] === Invoice::SOURCE_FLYRES && $inv['status'] === Invoice::STATUS_CLOSED && in_array($inv['doc_type'], InvoiceSender::TYPES, true)
                ? $this->sender->recipient($inv) : null,
            'control' => $control,
            'inv' => $inv, 'lines' => $lines, 'account' => $account, 'types' => Invoice::TYPES, 'kinds' => \App\Entity\Billing\InvoiceLine::KINDS,
            'cancelledBy' => $cancelledBy, 'cancels' => $cancels, 'vat' => $vat,
            'listQuery' => self::listQuery($request->query->all()),
        ]);
    }

    /** Liefert PDF (im Browser) bzw. XML (als Download) aus dem Rechnungsarchiv; jeder Abruf steht im Audit-Log. */
    public function download(int $id, string $kind): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $inv  = $this->find($id);
        $path = $inv[$kind . '_path'] ?? null;
        if ($path === null) {
            throw $this->createNotFoundException('Zu diesem Beleg gibt es keine ' . strtoupper($kind) . '-Datei.');
        }
        try {
            $stream = $this->archive->readStream($path);
        } catch (\Throwable) {
            throw $this->createNotFoundException('Die Datei fehlt im Rechnungsarchiv – bitte melde das dem Administrator.');
        }
        $this->audit->log('invoice.download', ['invoice' => $inv['number'], 'kind' => $kind]);
        $name = Invoice::TYPES[$inv['doc_type']] . '-' . $inv['number'] . '.' . $kind;
        $resp = new StreamedResponse(static function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        });
        $resp->headers->set('Content-Type', $kind === 'pdf' ? 'application/pdf' : 'application/xml');
        $resp->headers->set('Content-Disposition', HeaderUtils::makeDisposition($kind === 'pdf' ? 'inline' : 'attachment', $name));
        $resp->headers->set('X-Content-Type-Options', 'nosniff');
        if ($inv[$kind . '_bytes'] !== null) {
            $resp->headers->set('Content-Length', (string) $inv[$kind . '_bytes']);
        }

        return $resp;
    }

    /**
     * Liefert nur die erlaubten Listen-Parameter (Filter, Seite, Sortierung) als einfache Werte – sie werden an die
     * Beleg-Links gehängt, damit „Zur Liste" Filter und Sortierung wiederherstellt.
     * @return array<string, string>
     */
    private static function listQuery(array $query): array
    {
        $out = [];
        foreach (self::LIST_KEYS as $k) {
            if (isset($query[$k]) && is_scalar($query[$k]) && (string) $query[$k] !== '') {
                $out[$k] = mb_substr((string) $query[$k], 0, 100);
            }
        }

        return $out;
    }

    /** Zahl fürs Eingabefeld: deutsch, ohne überflüssige Nullen, mindestens $min Nachkommastellen (leer = 0). */
    private static function num(?string $v, int $min): string
    {
        $v = $v ?? '0';
        [$int, $frac] = array_pad(explode('.', $v, 2), 2, '');
        $frac = rtrim($frac, '0');
        $frac = str_pad($frac, $min, '0');

        return $int . ($frac !== '' ? ',' . $frac : '');
    }

    /** Lädt einen Beleg des eigenen Mandanten oder meldet „nicht gefunden". */
    /**
     * Geöffnete Beleg-Reiter für die Kopfzeile; gelöschte Belege (z. B. Entwürfe) fallen weg.
     * @return list<array>
     */
    private function openTabs(?string $active): array
    {
        if ($keys = $this->tabs->keys('rechnungen')) {
            $this->tabs->keepOnly('rechnungen', $this->conn->fetchFirstColumn('SELECT id FROM fres_invoice WHERE clientid = ? AND id IN (?)',
                [$this->clientid(), array_map('intval', $keys)], [\Doctrine\DBAL\ParameterType::INTEGER, ArrayParameterType::INTEGER]));
        }

        return array_map(static fn (array $t) => $t + ['icon' => 'file', 'close' => ['area' => 'rechnungen', 'key' => $t['key']]],
            $this->tabs->items('rechnungen', $active));
    }

    private function find(int $id): array
    {
        $inv = $this->conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ? AND clientid = ?', [$id, $this->clientid()]);
        if (!$inv) {
            throw $this->createNotFoundException('Beleg nicht gefunden.');
        }

        return $inv;
    }

    /** Liefert die Mandanten-ID des angemeldeten Nutzers. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }
}
