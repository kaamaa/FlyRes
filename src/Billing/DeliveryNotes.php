<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Invoice;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Lieferscheine (Stufe 1): reine Versandpapiere, z. B. für Teile, Motoren oder Rettungssysteme an Hersteller und Werkstätten.
 * Gespeichert als Beleg der Art „L" in fres_invoice – mit freier Anschrift (Kundenkonto nicht nötig), Betreff und Positionen
 * (Menge, Einheit, Text), aber ohne Preise, ohne Buchung aufs Kundenkonto, ohne E-Rechnung und ohne Probebetrieb.
 * Beim Abschließen gibt es eine eigene Nummer (L + Jahr + laufende Nummer, anschließend an das Altsystem) und ein PDF im Archiv.
 */
final class DeliveryNotes
{
    public const TYPE = 'L';
    /** Positionsart der Lieferschein-Zeilen (Material, wie im Altsystem). */
    public const KIND = 'MA';
    /** Höchstzahl Positionen je Lieferschein. */
    public const MAX_LINES = 60;

    /** Bekommt Datenbank, Nummern, PDF, Archiv und Protokolle. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceNumbers $numbers,
        private readonly InvoicePdf $pdf,
        private readonly InvoiceArchive $archive,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Legt einen leeren Lieferschein-Entwurf an und liefert seine ID. */
    public function create(int $cid, string $user): int
    {
        $inv = Invoice::draft($cid, self::TYPE, ClientBilling::MODE_REAL, new \DateTimeImmutable('today'));
        $inv->touchBy($user);
        $this->em->persist($inv);
        $this->em->flush();
        $this->audit->log('delivery.create', ['invoice' => $inv->getId()]);

        return (int) $inv->getId();
    }

    /** Legt einen neuen Entwurf als Kopie eines Lieferscheins an (Anschrift, Betreff, Positionen – auch von Altbelegen). */
    public function copy(int $cid, int $id, string $user): ?int
    {
        $conn = $this->em->getConnection();
        $src = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ? AND clientid = ? AND doc_type = ?', [$id, $cid, self::TYPE]);
        if (!$src) {
            return null;
        }
        $new = $this->create($cid, $user);
        $inv = $this->draft($cid, $new);
        $inv->setAddress($src['salutation'], $src['name1'], $src['name2'], $src['attention'], $src['street'], $src['zip'], $src['city'], $src['country']);
        $inv->setTitleSubject(null, $src['subject']);
        $inv->setAccountId($src['account_id'] !== null ? (int) $src['account_id'] : null)->setLegacyCustomerNumber($src['legacy_customer_number']);
        $this->em->flush();
        $this->writeLines($new, array_map(static fn (array $l) => [
            'qty' => $l['quantity'] !== null ? (float) $l['quantity'] : null, 'unit' => $l['unit'], 'text1' => $l['text1'], 'text2' => $l['text2'],
        ], $this->lines($id)), $user);
        $this->audit->log('delivery.copy', ['from' => $id, 'invoice' => $new]);

        return $new;
    }

    /** Liefert den Lieferschein-Entwurf (null, wenn es ihn nicht gibt oder er schon abgeschlossen ist). */
    public function draft(int $cid, int $id): ?Invoice
    {
        return $this->em->getRepository(Invoice::class)->findOneBy(['id' => $id, 'clientid' => $cid, 'docType' => self::TYPE,
            'status' => Invoice::STATUS_DRAFT, 'source' => Invoice::SOURCE_FLYRES]);
    }

    /** Liefert einen Lieferschein als Zeile (FlyRes oder Altsystem), null wenn unbekannt. */
    public function find(int $cid, int $id): ?array
    {
        return $this->em->getConnection()->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ? AND clientid = ? AND doc_type = ?',
            [$id, $cid, self::TYPE]) ?: null;
    }

    /** Liefert die Positionen eines Belegs in Reihenfolge. */
    public function lines(int $id): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT * FROM fres_invoice_line WHERE invoice_id = ? ORDER BY position, id', [$id]);
    }

    /**
     * Speichert Anschrift, Betreff und Positionen des Entwurfs (Positionen werden komplett ersetzt).
     * @return array{ok: bool, errors: list<string>}
     */
    public function save(int $cid, int $id, array $head, array $rows, string $user): array
    {
        $inv = $this->draft($cid, $id);
        if (!$inv) {
            return ['ok' => false, 'errors' => ['Diesen Entwurf gibt es nicht (mehr) – vielleicht wurde er schon abgeschlossen.']];
        }
        [$lines, $errors] = self::readRows($rows);
        $f = static fn (string $k, int $max) => ($v = trim(mb_substr((string) ($head[$k] ?? ''), 0, $max))) === '' ? null : $v;
        $inv->setAddress($f('salutation', 30), $f('name1', 120), $f('name2', 120), $f('attention', 60), $f('street', 120),
            $f('zip', 20), $f('city', 80), $f('country', 5));
        $inv->setTitleSubject(null, $f('subject', 255));
        $inv->touchBy($user);
        $this->em->flush();
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];   // Anschrift ist gespeichert, Positionen bleiben wie sie waren
        }
        $this->writeLines($id, $lines, $user);
        $this->audit->log('delivery.save', ['invoice' => $id, 'lines' => count($lines)]);

        return ['ok' => true, 'errors' => []];
    }

    /**
     * Liest die Positionszeilen aus dem Formular: leere Zeilen fallen weg; Menge optional (leer = reine Textzeile), Text Pflicht.
     * @return array{0: list<array{qty: ?float, unit: ?string, text1: string, text2: ?string}>, 1: list<string>}
     */
    public static function readRows(array $rows): array
    {
        $out = $errors = [];
        foreach (array_values(array_filter($rows, 'is_array')) as $r) {
            $t = static fn (string $k, int $max) => trim(mb_substr((string) ($r[$k] ?? ''), 0, $max));
            [$qty, $unit, $text1, $text2] = [$t('qty', 20), $t('unit', 10), $t('text1', 120), $t('text2', 120)];
            if ($qty === '' && $text1 === '' && $text2 === '') {
                continue;   // leere Zeile (Einheit allein zählt nicht)
            }
            $label = 'Position ' . (count($out) + 1);
            $q = null;
            if ($qty !== '') {
                $norm = str_replace(',', '.', str_replace('.', '', $qty));
                if (!preg_match('/^\d{1,9}(\.\d{1,3})?$/', $norm)) {
                    $errors[] = "{$label}: Die Menge „{$qty}“ ist keine Zahl.";
                    continue;
                }
                $q = (float) $norm;
            }
            if ($text1 === '') {
                if ($text2 === '') {
                    $errors[] = "{$label}: Bitte gib eine Bezeichnung an.";
                    continue;
                }
                [$text1, $text2] = [$text2, ''];
            }
            $out[] = ['qty' => $q, 'unit' => $unit !== '' ? $unit : null, 'text1' => $text1, 'text2' => $text2 !== '' ? $text2 : null];
        }
        if (count($out) > self::MAX_LINES) {
            $errors[] = 'Höchstens ' . self::MAX_LINES . ' Positionen je Lieferschein.';
        }

        return [$out, $errors];
    }

    /**
     * Schließt den Entwurf ab: prüft Empfänger und Positionen, zieht die Nummer, erzeugt das PDF und legt es ins Archiv.
     * @return array{ok: bool, number: ?string, message: string}
     */
    public function close(int $cid, int $id, string $user): array
    {
        $s = $this->em->find(ClientBilling::class, $cid);
        if (!$s || trim((string) $s->getSenderName()) === '') {
            return self::fail('In den Abrechnungs-Einstellungen fehlt noch der Absender (Name und Anschrift).');
        }
        $conn  = $this->em->getConnection();
        $file  = null;
        $conn->beginTransaction();
        try {
            $locked = $conn->fetchOne("SELECT id FROM fres_invoice WHERE id = ? AND clientid = ? AND doc_type = ? AND status = 'entwurf' AND source = 'flyres' FOR UPDATE",
                [$id, $cid, self::TYPE]);
            $inv = $locked ? $this->em->find(Invoice::class, $id) : null;
            $problem = match (true) {
                !$inv => 'Diesen Entwurf gibt es nicht (mehr) – vielleicht wurde er schon abgeschlossen.',
                !trim((string) $inv->getName1()) || !trim((string) $inv->getCity()) => 'Bitte gib den Empfänger an (mindestens Name und Ort).',
                !$this->lines($id) => 'Der Lieferschein hat noch keine Positionen.',
                default => null,
            };
            if ($problem) {
                $conn->rollBack();

                return self::fail($problem);
            }
            $today  = new \DateTimeImmutable('today');
            $number = $this->numbers->nextDeliveryNote($cid, $today);
            $inv->close($number, $today, null, $user);
            $inv->touchBy($user);
            $this->em->flush();

            $row  = $conn->fetchAssociative('SELECT * FROM fres_invoice WHERE id = ?', [$id]);
            $pdf  = $this->pdf->renderDelivery($row, $this->lines($id), $s);
            $tmp  = tempnam(sys_get_temp_dir(), 'lief');
            file_put_contents($tmp, $pdf);
            try {
                $f = $this->archive->store(InvoiceArchive::pathFor($cid, $today, $number . '.pdf'), $tmp);
            } finally {
                @unlink($tmp);
            }
            $file = $f['path'];
            $inv->attachPdf($f['path'], $f['sha256'], $f['bytes']);
            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $this->em->clear();
            $this->logger->error('Lieferschein abschließen fehlgeschlagen', ['invoice' => $id, 'file' => $file, 'error' => $e->getMessage()]);

            return self::fail('Abschließen fehlgeschlagen: ' . $e->getMessage());
        }
        $this->audit->log('delivery.close', ['invoice' => $id, 'number' => $number]);

        return ['ok' => true, 'number' => $number, 'message' => "Lieferschein {$number} abgeschlossen – das PDF kannst du jetzt öffnen und drucken."];
    }

    /** PDF-Vorschau eines Entwurfs (Wasserzeichen ENTWURF, nichts wird gespeichert). */
    public function preview(int $cid, int $id): ?string
    {
        $row = $this->find($cid, $id);
        $s   = $this->em->find(ClientBilling::class, $cid);
        if (!$row || !$s || $row['source'] !== Invoice::SOURCE_FLYRES) {
            return null;
        }
        $draft = $row['status'] === Invoice::STATUS_DRAFT;
        if ($draft) {
            $row['invoice_date'] = (new \DateTimeImmutable('today'))->format('Y-m-d');
        }

        return $this->pdf->renderDelivery($row, $this->lines($id), $s, $draft ? 'ENTWURF' : null);
    }

    /** Löscht einen Lieferschein-Entwurf samt Positionen (abgeschlossene bleiben immer erhalten). */
    public function delete(int $cid, int $id, string $user): bool
    {
        if (!$this->draft($cid, $id)) {
            return false;
        }
        $conn = $this->em->getConnection();
        $conn->executeStatement('DELETE FROM fres_invoice_line WHERE invoice_id = ?', [$id]);
        $conn->executeStatement("DELETE FROM fres_invoice WHERE id = ? AND status = 'entwurf' AND doc_type = ?", [$id, self::TYPE]);
        $this->em->clear();
        $this->audit->log('delivery.delete', ['invoice' => $id, 'by' => $user]);

        return true;
    }

    /**
     * Lieferscheine für die Liste (neueste zuerst; Entwürfe oben), optional nach Jahr und Suchtext gefiltert.
     * @return list<array<string, mixed>>
     */
    public function list(int $cid, ?int $year, string $q, int $limit = 300): array
    {
        $where = ['i.clientid = ?', 'i.doc_type = ?'];
        $params = [$cid, self::TYPE];
        if ($year) {
            $where[] = "(YEAR(i.invoice_date) = ? OR i.status = 'entwurf')";
            $params[] = $year;
        }
        if ($q !== '') {
            $where[] = '(i.number LIKE ? OR i.name1 LIKE ? OR i.name2 LIKE ? OR i.city LIKE ? OR i.subject LIKE ?
                         OR EXISTS (SELECT 1 FROM fres_invoice_line x WHERE x.invoice_id = i.id AND (x.text1 LIKE ? OR x.text2 LIKE ?)))';
            array_push($params, ...array_fill(0, 7, '%' . addcslashes($q, '%_\\') . '%'));
        }

        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT i.id, i.number, i.status, i.source, i.invoice_date, i.created_at, i.name1, i.name2, i.city, i.subject, i.pdf_path,
                    (SELECT COUNT(*) FROM fres_invoice_line l WHERE l.invoice_id = i.id) AS positions,
                    (SELECT l.text1 FROM fres_invoice_line l WHERE l.invoice_id = i.id AND l.text1 IS NOT NULL ORDER BY l.position, l.id LIMIT 1) AS first_text
               FROM fres_invoice i WHERE ' . implode(' AND ', $where) . "
              ORDER BY i.status = 'entwurf' DESC, i.invoice_date DESC, i.id DESC LIMIT " . max(1, $limit), $params);
    }

    /** Jahre, in denen es Lieferscheine gibt (neueste zuerst). */
    public function years(int $cid): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT YEAR(invoice_date) FROM fres_invoice WHERE clientid = ? AND doc_type = ? ORDER BY 1 DESC', [$cid, self::TYPE]));
    }

    /**
     * Frühere Empfänger (letzte Anschrift je Name) zum schnellen Ausfüllen, häufigste zuerst.
     * @return list<array<string, ?string>>
     */
    public function recipients(int $cid): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            "SELECT i.name1, i.name2, i.attention, i.street, i.zip, i.city, i.country
               FROM fres_invoice i
               JOIN (SELECT name1, MAX(id) AS id, COUNT(*) AS n FROM fres_invoice
                      WHERE clientid = ? AND doc_type = ? AND name1 IS NOT NULL AND name1 <> '' GROUP BY name1) last ON last.id = i.id
              ORDER BY last.n DESC, i.name1 LIMIT 200", [$cid, self::TYPE]);
    }

    /** Ersetzt die Positionen eines Belegs (Menge/Einheit/Text, ohne Preise). */
    private function writeLines(int $id, array $lines, string $user): void
    {
        $conn = $this->em->getConnection();
        $conn->executeStatement('DELETE FROM fres_invoice_line WHERE invoice_id = ?', [$id]);
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach (array_values($lines) as $i => $l) {
            $conn->insert('fres_invoice_line', [
                'invoice_id' => $id, 'position' => $i + 1, 'kind' => self::KIND, 'text1' => $l['text1'], 'text2' => $l['text2'],
                'quantity' => $l['qty'] !== null ? number_format($l['qty'], 3, '.', '') : null, 'unit' => $l['unit'],
                'net' => '0.00', 'edited_at' => $now, 'edited_by' => $user,
            ]);
        }
    }

    /** Ergebnis „nicht abgeschlossen" mit Meldung. */
    private static function fail(string $msg): array
    {
        return ['ok' => false, 'number' => null, 'message' => $msg];
    }
}
