<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Invoice;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Versand abgeschlossener Belege – eigener Schritt nach dem Abschließen. Per Mail (PDF mit eingebetteter E-Rechnung plus
 * XRechnung-XML) an Kunden mit „Rechnung per Mail" und gültiger Adresse, sonst per Post (Liste zum Drucken, von Hand als
 * versendet abhaken). Im Probebetrieb gehen alle Mails nur an die Test-Adresse.
 */
final class InvoiceSender
{
    /** Belegarten, die verschickt werden. */
    public const TYPES = ['R', 'T', 'G', 'B'];

    /** Höchstens so viele Mails je Klick (Laufzeit der Anfrage). */
    public const BATCH = 20;

    /** Standard-Betreff der Rechnungs-Mail. */
    public const DEFAULT_SUBJECT = '{art} {nummer} – {absender}';

    /** Standard-Text der Rechnungs-Mail. */
    public const DEFAULT_TEXT = "Guten Tag {name},\n\nanbei erhalten Sie Ihre {art} {nummer} vom {datum} über {betrag} €.\n\n"
        . "Die Rechnung liegt als PDF bei. Die zusätzliche XML-Datei ist die elektronische Rechnung (XRechnung) für die Buchhaltung – "
        . "Sie brauchen sie nur, wenn Sie Rechnungen elektronisch verarbeiten.\n\n"
        . "Bei Fragen antworten Sie einfach auf diese Mail.\n\nViele Grüße\n{absender}";

    /** Erklärung der Platzhalter (Einstellungen). */
    public const PLACEHOLDERS = '{name}, {art}, {nummer}, {datum}, {betrag}, {faellig}, {absender}';

    /** Bekommt Datenbank, Archiv, Mailer, Absender-Adresse, Protokoll und Logger. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceArchive $archive,
        private readonly MailerInterface $mailer,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
    ) {
    }

    /**
     * Versandweg eines Belegs: per Mail (Adresse) oder per Post (mit Grund).
     * @param array<string, mixed> $inv Zeile aus fres_invoice
     * @return array{channel: string, to: ?string, reason: ?string}
     */
    public function recipient(array $inv): array
    {
        if ($inv['account_id'] === null) {
            return ['channel' => 'post', 'to' => null, 'reason' => 'kein Kundenkonto in FlyRes'];
        }
        $r = $this->em->getConnection()->fetchAssociative('SELECT a.email, b.invoice_by_mail, m.main_unverified, m.main_invoices, m.email2, m.email2_verified_at, m.email2_invoices
            FROM FRes_accounts a LEFT JOIN fres_account_billing b ON b.account_id = a.id LEFT JOIN fres_account_mail m ON m.account_id = a.id
            WHERE a.id = ?', [$inv['account_id']]);
        $mail = trim((string) ($r['email'] ?? ''));
        if (!$r || !(bool) $r['invoice_by_mail']) {
            return ['channel' => 'post', 'to' => $mail ?: null, 'reason' => 'Kunde bekommt die Rechnung auf Papier'];
        }
        // Empfänger: Hauptadresse (wenn angehakt und bestätigt) und bestätigte zweite Adresse (wenn angehakt)
        $to = [];
        $why = 'keine Mail-Adresse hinterlegt';
        if ($r['main_invoices'] === null || (bool) $r['main_invoices']) {
            if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                $why = 'Mail-Adresse ungültig: ' . $mail;
            } elseif ($mail !== '' && (bool) $r['main_unverified']) {
                $why = 'Mail-Adresse noch nicht bestätigt';
            } elseif ($mail !== '') {
                $to[] = $mail;
            }
        }
        if ((bool) $r['email2_invoices'] && $r['email2'] && $r['email2_verified_at']) {
            $to[] = trim((string) $r['email2']);
        } elseif ((bool) $r['email2_invoices'] && $r['email2'] && !$to) {
            $why = 'zweite Mail-Adresse noch nicht bestätigt';
        }
        if (!$to) {
            return ['channel' => 'post', 'to' => null, 'reason' => $why];
        }

        return ['channel' => 'mail', 'to' => implode(', ', array_unique($to)), 'reason' => null];
    }

    /**
     * Abgeschlossene, noch nicht versendete Belege der aktuellen Betriebsart, mit Versandweg.
     * @return list<array<string, mixed>>
     */
    public function pending(int $cid): array
    {
        $s = $this->em->find(ClientBilling::class, $cid);
        if (!$s) {
            return [];
        }
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT id, number, doc_type, invoice_date, account_id, name1, name2, gross_total, mode, send_error FROM fres_invoice
              WHERE clientid = ? AND source = 'flyres' AND status = 'abgeschlossen' AND mode = ? AND sent_at IS NULL AND doc_type IN (?)
              ORDER BY invoice_date, number",
            [$cid, $s->getInvoiceMode(), self::TYPES], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::STRING]);

        return array_map(fn (array $r) => $r + ['send' => $this->recipient($r)], $rows);
    }

    /**
     * Schickt die offenen Mail-Belege (ohne früheren Fehler), höchstens BATCH Stück.
     * @return array{sent: int, failed: int, left: int}
     */
    public function sendPending(int $cid, string $user): array
    {
        $todo = array_values(array_filter($this->pending($cid), static fn ($r) => $r['send']['channel'] === 'mail' && $r['send_error'] === null));
        $res = ['sent' => 0, 'failed' => 0, 'left' => max(0, count($todo) - self::BATCH)];
        foreach (array_slice($todo, 0, self::BATCH) as $r) {
            $this->send($cid, (int) $r['id'], $user)['ok'] ? $res['sent']++ : $res['failed']++;
        }

        return $res;
    }

    /**
     * Schickt einen Beleg per Mail – an die Kundenadresse oder eine angegebene (auch erneut).
     * @return array{ok: bool, message: string}
     */
    public function send(int $cid, int $id, string $user, ?string $to = null): array
    {
        $s   = $this->em->find(ClientBilling::class, $cid);
        $inv = $this->em->getRepository(Invoice::class)->findOneBy(['id' => $id, 'clientid' => $cid, 'source' => Invoice::SOURCE_FLYRES]);
        if (!$s || !$inv || $inv->getStatus() !== Invoice::STATUS_CLOSED || !in_array($inv->getDocType(), self::TYPES, true)) {
            return ['ok' => false, 'message' => 'Diesen Beleg gibt es nicht oder er ist noch nicht abgeschlossen.'];
        }
        if ($inv->getMode() !== $s->getInvoiceMode()) {
            return ['ok' => false, 'message' => $inv->isProbe() ? 'Probe-Belege werden im Echtbetrieb nicht mehr verschickt.' : 'Gültige Belege werden im Probebetrieb nicht verschickt.'];
        }
        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
        $rcp = $this->recipient($row);
        $to  = trim((string) ($to ?? $rcp['to'] ?? ''));
        $toList = array_values(array_filter(array_map('trim', explode(',', $to))));
        foreach ($toList ?: [''] as $one) {
            if (!filter_var($one, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'message' => $one === '' ? 'Für diesen Kunden ist keine (bestätigte) Mail-Adresse hinterlegt.' : 'Die Mail-Adresse ist ungültig: ' . $one];
            }
        }
        $to = implode(', ', $toList);
        if ($inv->isProbe() && !$s->getTestMail()) {
            return ['ok' => false, 'message' => 'Im Probebetrieb gehen Mails nur an die Test-Adresse – bitte in den Einstellungen eintragen.'];
        }

        $base    = $row['doc_type'] . $row['number'];
        $subject = $this->fill($s->getMailSubject() ?: self::DEFAULT_SUBJECT, $row, $s);
        $text    = $this->fill($s->getMailText() ?: self::DEFAULT_TEXT, $row, $s);
        $mail = (new Email())->from(new Address($this->mailFrom, (string) ($s->getSenderName() ?: 'FlyRes')));
        if ($inv->isProbe()) {
            $note = "PROBE – dieser Beleg gilt nicht. Im Echtbetrieb ginge diese Mail an: {$to}";
            $mail->to($s->getTestMail())->subject('[PROBE] ' . $subject)
                 ->text($note . "\n\n----------\n\n" . $text . "\n")->html(self::html($text, $note));
        } else {
            $mail->to(...$toList)->subject($subject)->text($text . "\n")->html(self::html($text));
            if ($s->getMailBcc()) {
                $mail->bcc($s->getMailBcc());
            }
        }
        if ($s->getSenderEmail()) {
            $mail->replyTo($s->getSenderEmail());
        }
        try {
            foreach (['pdf' => [$row['pdf_path'], 'application/pdf'], 'xml' => [$row['xml_path'], 'application/xml']] as $ext => [$path, $type]) {
                if (!$path) {
                    throw new \RuntimeException('Datei fehlt im Archiv (' . $ext . ').');
                }
                $mail->attach(stream_get_contents($this->archive->readStream($path)), $base . '.' . $ext, $type);
            }
            $this->mailer->send($mail);
        } catch (\Throwable $e) {
            $this->logger->error('Rechnungs-Mail fehlgeschlagen', ['invoice' => $id, 'error' => $e->getMessage()]);
            $inv->markSendError($e->getMessage());
            $this->em->flush();

            return ['ok' => false, 'message' => "Beleg {$row['number']}: Mail nicht gesendet – " . $e->getMessage()];
        }
        $inv->markSent('mail', $to, $user);
        $this->em->flush();
        $this->audit->log('invoice.send', ['invoice' => $row['number'], 'to' => $inv->isProbe() ? 'test:' . $s->getTestMail() : $to, 'mode' => $inv->getMode()]);

        return ['ok' => true, 'message' => "Beleg {$row['number']} per Mail an " . ($inv->isProbe() ? $s->getTestMail() . ' (Test-Adresse)' : $to) . ' gesendet.'];
    }

    /**
     * Hakt Belege als per Post versendet ab (nur abgeschlossene, noch nicht versendete).
     * @param list<int> $ids
     */
    public function markPosted(int $cid, array $ids, string $user): int
    {
        $n = 0;
        foreach ($ids as $id) {
            $inv = $this->em->getRepository(Invoice::class)->findOneBy(['id' => (int) $id, 'clientid' => $cid, 'source' => Invoice::SOURCE_FLYRES,
                'status' => Invoice::STATUS_CLOSED]);
            if ($inv && $inv->getSentAt() === null) {
                $inv->markSent('post', null, $user);
                $n++;
            }
        }
        $this->em->flush();
        if ($n) {
            $this->audit->log('invoice.send.post', ['count' => $n]);
        }

        return $n;
    }

    /**
     * HTML-Fassung des Mailtexts: Leerzeilen trennen Absätze, einfache Zeilenumbrüche bleiben erhalten. Saubere Absätze sorgen
     * dafür, dass Mailprogramme (z. B. Apple Mail) die Anhänge unter dem Text statt neben der letzten Zeile zeigen.
     */
    private static function html(string $text, ?string $note = null): string
    {
        $esc = static fn (string $t) => nl2br(htmlspecialchars(trim($t), ENT_QUOTES | ENT_HTML5, 'UTF-8'), false);
        $paras = array_filter(preg_split('/\R\s*\R/u', trim($text)), static fn ($p) => trim($p) !== '');
        $body = implode("\n", array_map(static fn ($p) => '<p style="margin:0 0 1em;">' . $esc($p) . '</p>', $paras));
        $box = $note === null ? '' : '<p style="margin:0 0 1.5em;padding:8px 12px;background:#fff6e0;border:1px solid #f0dca8;color:#7a5d00;">' . $esc($note) . "</p>\n";

        return '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body style="font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.45;color:#222;">'
            . "\n" . $box . $body . "\n</body></html>\n";
    }

    /** Setzt die Platzhalter in Betreff bzw. Text ein. */
    private function fill(string $tpl, array $row, ClientBilling $s): string
    {
        $date = static fn (?string $d) => $d ? (new \DateTimeImmutable($d))->format('d.m.Y') : '';

        return strtr($tpl, [
            '{name}'     => trim(($row['name1'] ?? '') . ' ' . ($row['name2'] ?? '')),
            '{art}'      => Invoice::TYPES[$row['doc_type']] ?? 'Rechnung',
            '{nummer}'   => (string) $row['number'],
            '{datum}'    => $date($row['invoice_date']),
            '{betrag}'   => number_format(abs((float) $row['gross_total']), 2, ',', '.'),
            '{faellig}'  => $date($row['due_date']),
            '{absender}' => (string) ($s->getSenderName() ?: ''),
        ]);
    }
}
