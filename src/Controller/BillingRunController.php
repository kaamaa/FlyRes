<?php

namespace App\Controller;

use App\Billing\MasterData;
use App\Billing\InvoiceCloser;
use App\Billing\InvoiceDrafts;
use App\Billing\DraftEditor;
use App\Billing\Letterhead;
use App\Entity\Billing\ClientBilling;
use App\Security\Voter\BillingVoter;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abrechnung → Abrechnungslauf (Stufe 3a): Stichtag wählen, abrechenbare Flüge je Kunde sehen, Entwürfe erzeugen,
 * abschließen (PDF + E-Rechnung, Probe-Mail), Vorschau, Läufe und Entwürfe wieder entfernen, im Probebetrieb alles
 * zurücksetzen. Dazu das Briefpapier (Einstellungen). Recht BILLING; POSTs sind über den
 * CsrfOriginSubscriber geschützt. Der Modus (probe/echt) kommt immer aus den Einstellungen, nie aus dem Formular.
 */
final class BillingRunController extends AbstractController
{
    /** Bekommt Entwurfs-Dienst, Stammdaten und Datenbank. */
    public function __construct(
        private readonly InvoiceDrafts $drafts,
        private readonly InvoiceCloser $closer,
        private readonly DraftEditor $editor,
        private readonly Letterhead $letterhead,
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
                    SUM(i.status = 'entwurf') AS drafts, SUM(i.status = 'entwurf' AND i.checked_at IS NOT NULL) AS checked, SUM(i.status = 'abgeschlossen') AS closed,
                    COALESCE(SUM(i.gross_total), 0) AS gross, COUNT(i.id) AS n
               FROM fres_billing_run r LEFT JOIN fres_invoice i ON i.run_id = r.id
              WHERE r.clientid = ? GROUP BY r.id ORDER BY r.id DESC LIMIT 50", [$cid]);
        $drafts = $this->conn->fetchAllAssociative(
            "SELECT i.id, i.run_id, i.name1, i.name2, i.net_total, i.gross_total, i.mode, i.checked_at, i.checked_by, COUNT(DISTINCT f.id) AS flights
               FROM fres_invoice i LEFT JOIN fres_flight f ON f.invoice_id = i.id
              WHERE i.clientid = ? AND i.status = 'entwurf' GROUP BY i.id ORDER BY i.name1, i.id", [$cid]);
        $probeCount = (int) $this->conn->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE clientid = ? AND source = 'flyres' AND mode = 'probe'", [$cid]);

        return $this->render('modern/billing/run.html.twig', [
            'settings' => $this->settings($cid), 'cutoff' => $cutoff, 'candidates' => $cand, 'runs' => $runs,
            'drafts' => $drafts, 'probeCount' => $probeCount, 'missing' => InvoiceCloser::missingSettings($this->settings($cid)),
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

    /** Schließt einen Entwurf ab. */
    public function closeDraft(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $r = $this->closer->close($this->clientid(), $id, $this->getUser()->getUserIdentifier());
        $this->addFlash($r['ok'] ? 'billing' : 'billing_error', $r['message'] . self::mailNote($r['mail']));

        return $r['ok'] ? $this->redirectToRoute('modern_invoice_show', ['id' => $id]) : $this->redirectToRoute('modern_billing_run');
    }

    /** Speichert geänderte Positionen eines Entwurfs (Kontrolle/Korrektur). */
    public function saveLines(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $all  = $request->request->all();
        $user = $this->getUser()->getUserIdentifier();
        $r = $this->editor->save($this->clientid(), $id, (array) ($all['pos'] ?? []), $user);
        // ausgefüllte Zeile „neue Position" gleich mit übernehmen
        $added = false;
        $neu = (array) ($all['neu'] ?? []);
        if ($r['ok'] && DraftEditor::hasNewLine($neu)) {
            $a = $this->editor->add($this->clientid(), $id, $neu, $user);
            $r['ok'] = $a['ok'];
            $r['errors'] = array_merge($r['errors'], $a['errors']);
            $added = $a['ok'];
        }
        // automatisches Speichern (vor Vorschau, Kontrolle, Abschluss): nur Ergebnis, keine Meldungen
        if ($request->headers->get('X-FR-Autosave')) {
            return $this->json(['ok' => $r['ok'], 'errors' => $r['errors']], $r['ok'] ? 200 : 422);
        }
        foreach ($r['errors'] as $e) {
            $this->addFlash('billing_error', $e);
        }
        if ($r['ok']) {
            $msg = $r['changed'] ? sprintf('%d %s gespeichert.', $r['changed'], $r['changed'] === 1 ? 'Position' : 'Positionen') : '';
            $msg .= $added ? ($msg ? ' ' : '') . 'Neue Position ergänzt.' : '';
            $this->addFlash('billing', $msg ? $msg . ' Bitte danach erneut kontrollieren.' : 'Es gab nichts zu ändern.');
        }

        return $this->redirectToRoute('modern_invoice_show', ['id' => $id]);
    }

    /** Ergänzt eine freie Position im Entwurf. */
    public function addLine(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $r = $this->editor->add($this->clientid(), $id, (array) ($request->request->all()['neu'] ?? []), $this->getUser()->getUserIdentifier());
        foreach ($r['errors'] as $e) {
            $this->addFlash('billing_error', $e);
        }
        if ($r['ok']) {
            $this->addFlash('billing', 'Position ergänzt.');
        }

        return $this->redirectToRoute('modern_invoice_show', ['id' => $id]);
    }

    /** Löscht eine Position im Entwurf. */
    public function deleteLine(int $id, int $line): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $ok = $this->editor->delete($this->clientid(), $id, $line, $this->getUser()->getUserIdentifier());
        $this->addFlash($ok ? 'billing' : 'billing_error', $ok ? 'Position gelöscht.' : 'Diese Position gibt es nicht (mehr).');

        return $this->redirectToRoute('modern_invoice_show', ['id' => $id]);
    }

    /** Setzt oder entfernt den Haken „kontrolliert" (Recht BILLING_CHECK); „weiter" springt zum nächsten offenen Entwurf. */
    public function check(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING_CHECK);
        $on = $request->request->get('kontrolliert') === '1';
        $ok = $this->editor->setChecked($this->clientid(), $id, $on, $this->getUser()->getUserIdentifier());
        if (!$ok) {
            $this->addFlash('billing_error', 'Diesen Entwurf gibt es nicht (mehr).');

            return $this->redirectToRoute('modern_billing_run');
        }
        $this->addFlash('billing', $on ? 'Als kontrolliert markiert.' : 'Kontrolle aufgehoben.');
        $next = $on && $request->request->get('weiter') === '1' ? $this->editor->nextUnchecked($this->clientid(), $id) : null;

        return $next ? $this->redirectToRoute('modern_invoice_show', ['id' => $next]) : $this->redirectToRoute('modern_invoice_show', ['id' => $id]);
    }

    /** Schließt alle Entwürfe eines Laufs ab. */
    public function closeRun(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $r = $this->closer->closeRun($this->clientid(), $id, $this->getUser()->getUserIdentifier());
        if ($r['closed']) {
            $this->addFlash('billing', sprintf('%d Belege abgeschlossen%s.', $r['closed'],
                $this->settings($this->clientid())->isProbe() ? sprintf(', %d Probe-Mails an die Test-Adresse', $r['mails']) : ''));
        }
        if ($r['unchecked']) {
            $this->addFlash('billing_error', sprintf('%d %s noch nicht kontrolliert und bleiben als Entwurf liegen.', $r['unchecked'],
                $r['unchecked'] === 1 ? 'Entwurf ist' : 'Entwürfe sind'));
        }
        foreach ($r['errors'] as $e) {
            $this->addFlash('billing_error', $e);
        }

        return $this->redirectToRoute('modern_billing_run');
    }

    /** PDF-Vorschau eines Entwurfs (wird nicht gespeichert). */
    public function preview(int $id): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        $pdf = $this->closer->preview($this->clientid(), $id);
        if ($pdf === null) {
            throw $this->createNotFoundException('Beleg nicht gefunden.');
        }

        return new Response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="Vorschau.pdf"',
            'Cache-Control' => 'private, no-store']);
    }

    /** Lädt das Briefpapier hoch oder entfernt es (Einstellungen). */
    public function letterheadSave(Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING_SETUP);
        $cid = $this->clientid();
        if ($request->request->get('entfernen')) {
            $this->letterhead->delete($cid);
            $this->addFlash('billing', 'Briefpapier entfernt – Rechnungen zeigen Absender und Fußzeile aus den Einstellungen.');
        } else {
            $file = $request->files->get('briefpapier');
            $err  = $file ? $this->letterhead->store($cid, $file->getPathname()) : 'Bitte wähle ein Bild aus.';
            $this->addFlash($err ? 'billing_error' : 'billing', $err ?? 'Briefpapier gespeichert. Sieh dir eine Vorschau an, um die Lage zu prüfen.');
        }

        return $this->redirectToRoute('modern_billing', ['tab' => 'einstellungen']);
    }

    /** Zeigt das Briefpapier (Bild) des Mandanten. */
    public function letterheadImage(): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING_SETUP);
        $p = $this->letterhead->path($this->clientid());
        if (!$p) {
            throw $this->createNotFoundException('Kein Briefpapier hinterlegt.');
        }
        $r = new BinaryFileResponse($p);
        $r->headers->set('Cache-Control', 'private, no-store');

        return $r;
    }

    /** Ergänzt die Meldung um den Stand der Probe-Mail. */
    private static function mailNote(?string $mail): string
    {
        return match (true) {
            $mail === null => '',
            $mail === 'gesendet' => ' Die Probe-Mail ist an die Test-Adresse unterwegs.',
            $mail === 'keine Test-Adresse' => ' Keine Probe-Mail: Es ist keine Test-Adresse eingetragen.',
            default => ' Probe-Mail nicht gesendet (' . $mail . ').',
        };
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
