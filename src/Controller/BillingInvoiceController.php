<?php

namespace App\Controller;

use App\Billing\InvoiceArchive;
use App\Entity\Billing\Invoice;
use App\Security\Voter\BillingVoter;
use App\Service\AuditLogger;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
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

    /** Bekommt Datenbank, Rechnungsarchiv und Audit-Log. */
    public function __construct(
        private readonly Connection $conn,
        private readonly InvoiceArchive $archive,
        private readonly AuditLogger $audit,
    ) {
    }

    /** Zeigt die Belegliste mit Filtern (Jahr, Art, Suche) und Seiten. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid    = $this->clientid();
        $years  = array_map('intval', $this->conn->fetchFirstColumn(
            'SELECT DISTINCT YEAR(invoice_date) FROM fres_invoice WHERE clientid = ? ORDER BY 1 DESC', [$cid]));
        $year   = (string) $request->query->get('jahr', '');
        $type   = (string) $request->query->get('art', '');
        $search = trim((string) $request->query->get('q', ''));
        $page   = max(1, (int) $request->query->get('seite', 1));

        $where  = ['i.clientid = ?'];
        $params = [$cid];
        if (ctype_digit($year)) {
            $where[]  = 'i.invoice_date BETWEEN ? AND ?';
            array_push($params, $year . '-01-01', $year . '-12-31');
        }
        if (isset(Invoice::TYPES[$type])) {
            $where[]  = 'i.doc_type = ?';
            $params[] = $type;
        }
        if ($search !== '') {
            $like     = '%' . addcslashes($search, '%_\\') . '%';
            $where[]  = '(i.number LIKE ? OR i.name1 LIKE ? OR i.name2 LIKE ? OR i.city LIKE ? OR i.legacy_customer_number = ?'
                . ' OR a.lastname LIKE ? OR a.firstname LIKE ? OR CONCAT(a.firstname, \' \', a.lastname) LIKE ?)';
            array_push($params, $like, $like, $like, $like, $search, $like, $like, $like);
        }
        $from  = ' FROM fres_invoice i LEFT JOIN FRes_accounts a ON a.id = i.account_id WHERE ' . implode(' AND ', $where);
        $total = $this->conn->fetchAssociative('SELECT COUNT(*) AS n, COALESCE(SUM(i.gross_total), 0) AS gross' . $from, $params);
        $pages = max(1, (int) ceil($total['n'] / self::PER_PAGE));
        $page  = min($page, $pages);
        $rows  = $this->conn->fetchAllAssociative(
            'SELECT i.id, i.number, i.doc_type, i.invoice_date, i.name1, i.name2, i.city, i.net_total, i.gross_total, i.account_id,
                    i.legacy_customer_number, i.pdf_path IS NOT NULL AS has_pdf, i.xml_path IS NOT NULL AS has_xml,
                    a.firstname, a.lastname' . $from
            . ' ORDER BY i.invoice_date DESC, i.number DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);

        return $this->render('modern/billing/invoices.html.twig', [
            'rows' => $rows, 'years' => $years, 'year' => $year, 'type' => $type, 'search' => $search, 'types' => Invoice::TYPES,
            'page' => $page, 'pages' => $pages, 'total' => (int) $total['n'], 'totalGross' => (float) $total['gross'],
        ]);
    }

    /** Zeigt einen Beleg mit Anschrift, Positionen, Summen und Dateien. */
    public function show(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $inv = $this->find($id);
        $lines = $this->conn->fetchAllAssociative(
            'SELECT l.*, f.id AS flight FROM fres_invoice_line l LEFT JOIN fres_flight f ON f.id = l.flight_id
              WHERE l.invoice_id = ? ORDER BY l.position, l.id', [$inv['id']]);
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

        return $this->render('modern/billing/invoice.html.twig', [
            'inv' => $inv, 'lines' => $lines, 'account' => $account, 'types' => Invoice::TYPES, 'kinds' => \App\Entity\Billing\InvoiceLine::KINDS,
            'cancelledBy' => $cancelledBy, 'cancels' => $cancels, 'vat' => $vat,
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

    /** Lädt einen Beleg des eigenen Mandanten oder meldet „nicht gefunden". */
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
