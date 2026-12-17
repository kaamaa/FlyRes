<?php

namespace App\Controller;

use App\Billing\MasterData;
use App\Billing\InvoiceDrafts;
use App\Entity\Billing\ClientBilling;
use App\Security\Voter\BillingVoter;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Abrechnungslauf (Stufe 3a): Stichtag wählen, abrechenbare Flüge je Kunde sehen, Entwürfe erzeugen,
 * Läufe und Entwürfe wieder entfernen, im Probebetrieb alles zurücksetzen. Recht BILLING; POSTs sind über den
 * CsrfOriginSubscriber geschützt. Der Modus (probe/echt) kommt immer aus den Einstellungen, nie aus dem Formular.
 */
final class BillingRunController extends AbstractController
{
    /** Bekommt Entwurfs-Dienst, Stammdaten und Datenbank. */
    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly MasterData $data,
        private readonly Connection $conn,
    ) {
    }

    /** Zeigt Kandidaten zum Stichtag, offene Entwürfe und die Läufe. */
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid    = $this->clientid();
        $cutoff = $this->cutoff((string) $request->query->get('stichtag', ''));
        $cand   = $this->drafts->candidates($cid, $cutoff);
        $runs   = $this->conn->fetchAllAssociative(
            "SELECT r.id, r.mode, r.cutoff_date, r.created_at, r.created_by,
                    SUM(i.status = 'entwurf') AS drafts, SUM(i.status = 'abgeschlossen') AS closed,
                    COALESCE(SUM(i.gross_total), 0) AS gross, COUNT(i.id) AS n
               FROM fres_billing_run r LEFT JOIN fres_invoice i ON i.run_id = r.id
              WHERE r.clientid = ? GROUP BY r.id ORDER BY r.id DESC LIMIT 50", [$cid]);
        $drafts = $this->conn->fetchAllAssociative(
            "SELECT i.id, i.run_id, i.name1, i.name2, i.net_total, i.gross_total, i.mode, COUNT(DISTINCT f.id) AS flights
               FROM fres_invoice i LEFT JOIN fres_flight f ON f.invoice_id = i.id
              WHERE i.clientid = ? AND i.status = 'entwurf' GROUP BY i.id ORDER BY i.name1, i.id", [$cid]);
        $probeCount = (int) $this->conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE clientid = ? AND source = 'flyres' AND mode = 'probe'", [$cid]);

        return $this->render('modern/billing/run.html.twig', [
            'settings' => $this->settings($cid), 'cutoff' => $cutoff, 'candidates' => $cand, 'runs' => $runs,
            'drafts' => $drafts, 'probeCount' => $probeCount,
        ]);
    }

    /** Erzeugt Entwürfe für die angehakten Kunden. */
    public function create(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid      = $this->clientid();
        $cutoff   = $this->cutoff((string) $request->request->get('stichtag', ''));
        $accounts = array_map('intval', (array) ($request->request->all()['konten'] ?? []));
        $s        = $this->settings($cid);
        if (!$s->isEnabled()) {
            $this->addFlash('billing_error', 'Die Abrechnung ist noch nicht eingeschaltet (Stammdaten → Einstellungen).');
        } elseif (!$accounts) {
            $this->addFlash('billing_error', 'Bitte wähle mindestens einen Kunden aus.');
        } else {
            $r = $this->drafts->createRun($cid, $s->getInvoiceMode(), $cutoff, $accounts, $this->getUser()->getUserIdentifier());
            $this->addFlash($r['run'] ? 'billing' : 'billing_error', $r['run']
                ? sprintf('%d Entwürfe mit %d Flügen erstellt. Prüfe sie und schließe sie danach ab.', $r['invoices'], $r['flights'])
                : 'Es gab nichts abzurechnen – vielleicht haben alle gewählten Flüge noch Hinweise.');
        }

        return $this->redirectToRoute('modern_billing_run', ['stichtag' => $cutoff->format('Y-m-d')]);
    }

    /** Macht einen Lauf rückgängig. */
    public function undo(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $r = $this->drafts->undoRun($this->clientid(), $id);
        $this->addFlash($r['ok'] ? 'billing' : 'billing_error', $r['message']);

        return $this->redirectToRoute('modern_billing_run');
    }

    /** Löscht einen einzelnen Entwurf. */
    public function deleteDraft(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $ok = $this->drafts->deleteDraft($this->clientid(), $id);
        $this->addFlash($ok ? 'billing' : 'billing_error', $ok ? 'Entwurf gelöscht, seine Flüge sind wieder offen.' : 'Diesen Entwurf gibt es nicht (mehr).');

        return $this->redirectToRoute('modern_billing_run');
    }

    /** Setzt den Probebetrieb zurück (nur im Probebetrieb). */
    public function resetProbe(): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $cid = $this->clientid();
        if (!$this->settings($cid)->isProbe()) {
            $this->addFlash('billing_error', 'Zurücksetzen gibt es nur im Probebetrieb.');
        } else {
            $n = $this->drafts->resetProbe($cid);
            $this->addFlash('billing', sprintf('Probebetrieb zurückgesetzt: %d Probe-Belege entfernt, alle Flüge wieder offen.', $n));
        }

        return $this->redirectToRoute('modern_billing_run');
    }

    /** Stichtag aus der Eingabe, sonst gestern (Flüge von heute sind meist noch nicht geprüft). */
    private function cutoff(string $in): \DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $in);

        return $d ?: new \DateTimeImmutable('yesterday');
    }

    /** Liefert die Abrechnungs-Einstellungen des Mandanten (oder null). */
    private function settings(int $cid): ClientBilling
    {
        return $this->data->settings($cid);
    }

    /** Liefert die Mandanten-ID des angemeldeten Kontos. */
    private function clientid(): int
    {
        return (int) $this->getUser()->getClientid();
    }
}
