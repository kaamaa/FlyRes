<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Invoice;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Schließt Entwürfe ab (Stufe 3a): Anschrift neu übernehmen, Nummer ziehen (lückenlos, im Probebetrieb „P-…"),
 * Flüge auf „abgerechnet", E-Rechnung (XRechnung) und PDF mit eingebetteter XML erzeugen und ins Rechnungsarchiv
 * legen – alles in einer Transaktion. Danach im Probebetrieb Mail nur an die Test-Adresse. Probe-Dateien liegen
 * unter probe/ und werden beim Zurücksetzen gelöscht; echte Archivdateien nie.
 * Die Rechnung wird aufs Kundenkonto gebucht. Abgeschlossen wird nur, was als „kontrolliert" markiert ist; korrigierte Landegebühren gehen im Echtbetrieb an den Flug.
 * Außerdem: Vorschau eines Entwurfs als PDF (nichts wird gespeichert).
 */
final class InvoiceCloser
{
    /** Bekommt Datenbank, Nummern, PDF, XML, Archiv, Entwürfe (Anschrift), Mailer und Protokolle. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceNumbers $numbers,
        private readonly InvoicePdf $pdf,
        private readonly InvoiceXml $xml,
        private readonly InvoiceArchive $archive,
        private readonly InvoiceDrafts $drafts,
        private readonly DraftEditor $editor,
        private readonly Ledger $ledger,
        private readonly MailerInterface $mailer,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
    ) {
    }

    /**
     * Was vor dem Abschließen in den Einstellungen fehlt (Pflichtangaben der E-Rechnung).
     * @return list<string>
     */
    public static function missingSettings(ClientBilling $s): array
    {
        $need = ['Name' => $s->getSenderName(), 'Straße' => $s->getSenderStreet(), 'PLZ' => $s->getSenderZip(), 'Ort' => $s->getSenderCity(),
                 'Telefon' => $s->getSenderPhone(), 'Mail-Adresse' => $s->getSenderEmail(), 'Ansprechpartner' => $s->getContactName(),
                 'IBAN' => $s->getIban(), 'USt-IdNr. oder Steuernummer' => $s->getVatId() ?: $s->getTaxNumber()];

        return array_keys(array_filter($need, static fn ($v) => trim((string) $v) === ''));
    }

    /**
     * Schließt einen Entwurf ab.
     * @return array{ok: bool, number: ?string, message: string, mail: ?string}
     */
    public function close(int $cid, int $id, string $user): array
    {
        $s = $this->em->find(ClientBilling::class, $cid);
        if (!$s || !$s->isEnabled()) {
            return self::fail('Die Abrechnung ist nicht eingeschaltet.');
        }
        if ($miss = self::missingSettings($s)) {
            return self::fail('In den Einstellungen fehlt noch: ' . implode(', ', $miss) . ' (Pflicht für die E-Rechnung).');
        }
        $conn  = $this->em->getConnection();
        $mode  = $s->getInvoiceMode();
        $files = [];
        $conn->beginTransaction();
        try {
            $locked = $conn->fetchOne("SELECT id FROM fres_invoice WHERE id = ? AND clientid = ? AND status = 'entwurf' AND source = 'flyres' FOR UPDATE", [$id, $cid]);
            $inv = $locked ? $this->em->find(Invoice::class, $id) : null;
            if (!$inv) {
                $conn->rollBack();

                return self::fail('Diesen Entwurf gibt es nicht (mehr) – vielleicht wurde er schon abgeschlossen.');
            }
            if ($inv->getMode() !== $mode) {
                $conn->rollBack();

                return self::fail('Der Entwurf stammt aus dem ' . ($inv->isProbe() ? 'Probebetrieb' : 'Echtbetrieb') . ' – bitte löschen und neu erstellen.');
            }
            if (!$inv->isChecked()) {
                $conn->rollBack();

                return self::fail('Der Entwurf ist noch nicht kontrolliert – bitte ansehen und „Kontrolliert“ setzen.');
            }
            if ((int) $conn->fetchOne('SELECT COUNT(*) FROM fres_invoice_line WHERE invoice_id = ?', [$id]) === 0) {
                $conn->rollBack();

                return self::fail('Der Entwurf hat keine Positionen.');
            }
            if ($inv->getAccountId()) {
                $this->drafts->applyAddress($inv, $inv->getAccountId());
            }
            if (!trim((string) $inv->getName1()) || !trim((string) $inv->getZip()) || !trim((string) $inv->getCity())) {
                $conn->rollBack();

                return self::fail('Beim Kunden fehlt die Anschrift (Name, PLZ, Ort) – bitte in den Kunden-Stammdaten ergänzen.');
            }
            $today  = new \DateTimeImmutable('today');
            $number = $this->numbers->next($cid, $mode, $today, $s->getNumberFormat() ?: '{yy}{nnnn}');
            // Kontostand alt/neu wie im Altsystem (Probe: Stand der echten Buchungen, die Probe-Rechnung zählt nicht mit)
            $before = $this->ledger->balanceOf($cid, $inv->getAccountId(), $inv->getAccountId() ? null : $inv->getLegacyCustomerNumber());
            $inv->setBalances(number_format($before, 2, '.', ''), number_format($before - (float) $inv->getGrossTotal(), 2, '.', ''));
            $inv->close($number, $today, $today->modify('+' . max(0, $s->getPaymentTermsDays()) . ' days'), $user);
            $inv->touchBy($user);
            $this->ledger->bookInvoice($inv, $user); // Kundenkonto: −Brutto (Probe zählt nicht)
            $this->em->flush();
            $conn->executeStatement("UPDATE fres_flight SET status = 'abgerechnet' WHERE invoice_id = ? AND status = 'geprueft'", [$id]);
            // korrigierte Landegebühren an die Flüge (nur Echtbetrieb)
            if ($this->editor->applyFeeCorrections($inv) > 0) {
                $this->em->flush();
            }

            $row   = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
            $lines = $conn->fetchAllAssociative('SELECT * FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position, id', [$id]);
            $mail  = $inv->getAccountId() ? ($conn->fetchOne('SELECT email FROM FRes_accounts WHERE id = ?', [$inv->getAccountId()]) ?: null) : null;
            $xml   = $this->xml->build($row, $lines, $s, $mail);
            $pdf   = $this->pdf->embedXml($this->pdf->render($row, $lines, $s, Invoice::TYPES[$row['doc_type']] ?? 'Rechnung',
                $inv->isProbe() ? 'PROBE – keine Rechnung' : null), $xml);

            $base = $row['doc_type'] . $number;
            foreach (['pdf' => $pdf, 'xml' => $xml] as $ext => $content) {
                $path = ($inv->isProbe() ? InvoiceArchive::PROBE_DIR : '') . InvoiceArchive::pathFor($cid, $today, $base . '.' . $ext);
                $tmp  = tempnam(sys_get_temp_dir(), 'inv');
                file_put_contents($tmp, $content);
                try {
                    $f = $this->archive->store($path, $tmp);
                } finally {
                    @unlink($tmp);
                }
                $files[] = $path;
                $ext === 'pdf' ? $inv->attachPdf($f['path'], $f['sha256'], $f['bytes']) : $inv->attachXml($f['path'], $f['sha256'], $f['bytes']);
            }
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            // Probe-Dateien ohne Beleg wieder weg; echte bleiben (das Archiv löscht nie) und meldet die Archivprüfung
            foreach ($files as $p) {
                if (str_starts_with($p, InvoiceArchive::PROBE_DIR)) {
                    $this->archive->discardProbe($p);
                }
            }
            $this->em->clear();
            $this->logger->error('Rechnung abschließen fehlgeschlagen', ['invoice' => $id, 'error' => $e->getMessage()]);

            return self::fail('Abschließen fehlgeschlagen: ' . $e->getMessage());
        }
        $this->audit->log('invoice.close', ['invoice' => $id, 'number' => $number, 'mode' => $mode]);

        return ['ok' => true, 'number' => $number, 'message' => "Beleg {$number} abgeschlossen.", 'mail' => $this->sendProbeMail($s, $row, $pdf, $xml, $mail)];
    }

    /**
     * Schließt alle kontrollierten Entwürfe eines Laufs ab (jeden in eigener Transaktion); nicht kontrollierte bleiben
     * liegen und werden gezählt.
     * @return array{closed: int, errors: list<string>, mails: int, unchecked: int}
     */
    public function closeRun(int $cid, int $runId, string $user): array
    {
        $res = ['closed' => 0, 'errors' => [], 'mails' => 0, 'unchecked' => 0];
        $ids = $this->em->getConnection()->fetchAllAssociative(
            "SELECT id, name1, checked_at FROM fres_invoice WHERE clientid = ? AND run_id = ? AND status = 'entwurf' AND source = 'flyres' ORDER BY name1, id", [$cid, $runId]);
        foreach ($ids as $r) {
            if ($r['checked_at'] === null) {
                $res['unchecked']++;
                continue;
            }
            $x = $this->close($cid, (int) $r['id'], $user);
            if ($x['ok']) {
                $res['closed']++;
                $res['mails'] += $x['mail'] === 'gesendet' ? 1 : 0;
            } else {
                $res['errors'][] = $r['name1'] . ': ' . $x['message'];
            }
        }

        return $res;
    }

    /** PDF-Vorschau eines Entwurfs oder Belegs ohne gespeicherte Datei (Wasserzeichen ENTWURF bzw. PROBE). */
    public function preview(int $cid, int $id): ?string
    {
        $conn = $this->em->getConnection();
        $row  = $conn->fetchAssociative("SELECT * FROM fres_invoice WHERE id = ? AND clientid = ? AND source = 'flyres'", [$id, $cid]);
        $s    = $this->em->find(ClientBilling::class, $cid);
        if (!$row || !$s) {
            return null;
        }
        if ($row['status'] === Invoice::STATUS_DRAFT) {
            $row['invoice_date'] = (new \DateTimeImmutable('today'))->format('Y-m-d');
            // Kontostand alt/neu, wie er beim Abschließen heute gedruckt würde
            $before = $this->ledger->balanceOf($cid, $row['account_id'] !== null ? (int) $row['account_id'] : null,
                $row['account_id'] !== null ? null : $row['legacy_customer_number']);
            $row['balance_before'] = number_format($before, 2, '.', '');
            $row['balance_after']  = number_format($before - (float) $row['gross_total'], 2, '.', '');
        }
        $lines = $conn->fetchAllAssociative('SELECT * FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position, id', [$id]);

        return $this->pdf->render($row, $lines, $s, Invoice::TYPES[$row['doc_type']] ?? 'Rechnung',
            $row['status'] === Invoice::STATUS_DRAFT ? 'ENTWURF' : ($row['mode'] === ClientBilling::MODE_PROBE ? 'PROBE – keine Rechnung' : null));
    }

    /** Probebetrieb: Mail mit PDF und XML nur an die Test-Adresse. Liefert gesendet / keine Test-Adresse / Fehler / null (Echtbetrieb). */
    private function sendProbeMail(ClientBilling $s, array $row, string $pdf, string $xml, ?string $customerMail): ?string
    {
        if (!$s->isProbe()) {
            return null;   // Versand an Kunden kommt mit dem Echtbetrieb
        }
        if (!$s->getTestMail()) {
            return 'keine Test-Adresse';
        }
        $nr   = (string) $row['number'];
        $text = "PROBE – diese Rechnung gilt nicht.\n\n"
            . "Im Echtbetrieb ginge sie an: " . trim($row['name1'] . ' ' . $row['name2']) . ($customerMail ? " <{$customerMail}>" : ' (keine Mail-Adresse hinterlegt)') . "\n"
            . 'Betrag: ' . number_format((float) $row['gross_total'], 2, ',', '.') . " € brutto\n\n"
            . "Anhang: PDF (mit eingebetteter E-Rechnung) und XRechnung-XML.\n\nFlyRes";
        try {
            $this->mailer->send((new Email())->from($this->mailFrom)->to($s->getTestMail())
                ->subject("[PROBE] Rechnung {$nr}")->text($text)
                ->attach($pdf, $row['doc_type'] . $nr . '.pdf', 'application/pdf')
                ->attach($xml, $row['doc_type'] . $nr . '.xml', 'application/xml'));

            return 'gesendet';
        } catch (\Throwable $e) {
            $this->logger->error('Probe-Mail fehlgeschlagen', ['invoice' => $row['id'], 'error' => $e->getMessage()]);

            return 'Fehler: ' . $e->getMessage();
        }
    }

    /** Ergebnis „nicht abgeschlossen" mit Meldung. */
    private static function fail(string $msg): array
    {
        return ['ok' => false, 'number' => null, 'message' => $msg, 'mail' => null];
    }
}
