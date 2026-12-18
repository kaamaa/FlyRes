<?php

namespace App\Billing;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
use App\Entity\Billing\Flight;
use App\Entity\Billing\Invoice;
use App\Entity\Billing\InvoiceLine;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rechnungskontrolle und Korrektur im Entwurf (Phase A, docs/abrechnung-phasen-konzept.md):
 *  - save()/add()/delete(): Positionen ändern, ergänzen, löschen; Summen neu; jede Änderung im Audit-Log und
 *    der Haken „kontrolliert" fällt weg;
 *  - setChecked(): Haken „kontrolliert" (Recht prüft der Controller);
 *  - hints(): Hinweise je Entwurf (Landegebühr ohne Regel / abweichend, 0 €, Anschrift, von Hand geändert);
 *  - deviations(): korrigierte Landegebühren je Platz (Regel prüfen);
 *  - applyFeeCorrections(): beim Abschließen im Echtbetrieb die korrigierte Landegebühr an den Flug schreiben.
 * Nur FlyRes-Entwürfe des eigenen Mandanten; abgeschlossene Belege bleiben unveränderbar.
 */
final class DraftEditor
{
    /** Positionsart für frei ergänzte Positionen (wie die freien Positionen im Altsystem). */
    public const KIND_FREE = 'MA';
    /** Reine Textzeile (ohne Menge und Preis). */
    public const KIND_TEXT = 'TE';
    /** Position aus der Artikelliste. */
    public const KIND_ARTICLE = 'AT';

    /** Bekommt Datenbank und Audit-Log. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    /** Lädt einen FlyRes-Entwurf des Mandanten oder null. */
    public function draft(int $cid, int $id): ?Invoice
    {
        $inv = $this->em->getRepository(Invoice::class)->findOneBy(['id' => $id, 'clientid' => $cid, 'status' => Invoice::STATUS_DRAFT, 'source' => Invoice::SOURCE_FLYRES]);

        return $inv && $inv->getDocType() !== DeliveryNotes::TYPE ? $inv : null;   // Lieferscheine haben eine eigene Seite
    }

    /**
     * Übernimmt die geänderten Positionen (Formular: pos[<id>][text1|text2|qty|unit|price|discount|vat]).
     * Nur tatsächlich geänderte Positionen werden neu gerechnet. Bei einem Fehler wird nichts gespeichert.
     * @return array{ok: bool, changed: int, errors: list<string>}
     */
    public function save(int $cid, int $id, array $rows, string $user): array
    {
        $inv = $this->draft($cid, $id);
        if (!$inv) {
            return ['ok' => false, 'changed' => 0, 'errors' => ['Diesen Entwurf gibt es nicht (mehr).']];
        }
        $lines = $this->lines($inv);
        $errors = [];
        $changes = [];
        $choices = null;
        foreach ($lines as $l) {
            $r = $rows[$l->getId()] ?? null;
            if (!is_array($r)) {
                continue;
            }
            $label = 'Position ' . $l->getPosition();
            $v = $this->read($r, $label, $errors);
            if ($v === null) {
                continue;
            }
            $old = self::values($l);
            // Freie Positionen (ohne Flug): Artikel zuordnen, tauschen oder entfernen; Art folgt daraus (Artikel/frei/Text)
            [$article, $kind] = [$l->getArticleId(), $l->getKind()];
            if (self::isFree($l)) {
                if (array_key_exists('article', $r)) {
                    $article = trim((string) $r['article']) === '' ? null : (int) $r['article'];
                }
                if ($article !== null && $article !== $l->getArticleId()) {
                    $choices ??= $this->articleChoices($cid, $inv);
                    if (!isset($choices[$article])) {
                        $errors[] = "Diesen Artikel gibt es nicht oder er hat heute keinen gültigen Preis ({$label}).";
                        continue;
                    }
                }
                $kind = $article !== null ? self::KIND_ARTICLE : ($v['text'] ? self::KIND_TEXT : self::KIND_FREE);
            }
            unset($v['text']);
            if ($old !== $v || $article !== $l->getArticleId() || $kind !== $l->getKind()) {
                $changes[] = [$l, $old + ['article' => $l->getArticleId()], $v, $article, $kind];
            }
        }
        if ($errors) {
            return ['ok' => false, 'changed' => 0, 'errors' => $errors];
        }
        foreach ($changes as [$l, $old, $v, $article, $kind]) {
            $l->edit($v['text1'], $v['text2'], $v['qty'], $v['unit'], $v['price'], $v['discount'], $v['vat'], $user);
            $l->setArticleId($article)->setKind($kind);
            $this->audit->log('invoice.draft.line.edit', ['invoice' => $id, 'line' => $l->getId(), 'position' => $l->getPosition(), 'before' => $old,
                'after' => $v + ['article' => $article]]);
        }
        if ($changes) {
            $this->afterChange($inv, $user);
        }

        return ['ok' => true, 'changed' => count($changes), 'errors' => []];
    }

    /** Liefert, ob eine Position frei ist (kein Flug, Art Artikel/frei/Text) – nur dort lässt sich ein Artikel zuordnen. */
    public static function isFree(InvoiceLine $l): bool
    {
        return $l->getFlightId() === null && in_array($l->getKind(), [self::KIND_ARTICLE, self::KIND_FREE, self::KIND_TEXT, 'ET', null], true);
    }

    /** Füllt leere Felder einer Eingabe aus dem Artikel (Text, Einheit, Preis, MwSt; Menge ohne Angabe = 1). */
    public static function fillFromArticle(array $r, array $article): array
    {
        $fill = ['text1' => $article['name'], 'unit' => $article['unit'], 'price' => $article['priceInput'], 'vat' => $article['vatInput'], 'qty' => '1'];
        foreach ($fill as $k => $val) {
            if (trim((string) ($r[$k] ?? '')) === '') {
                $r[$k] = $val;
            }
        }

        return $r;
    }

    /**
     * Liest eine Position aus der Eingabe (Text, Menge, Einheit, Preis, Rabatt, MwSt) wie im Entwurf; Fehler landen in $errors.
     * @return ?array{text1: ?string, text2: ?string, qty: string, unit: ?string, price: string, discount: string, vat: string, text: bool}
     */
    public function readLine(array $r, string $label, array &$errors): ?array
    {
        return $this->read($r, $label, $errors);
    }

    /** Prüft, ob in der Zeile „neue Position" etwas eingetragen ist (Text, Artikel oder Preis) – die Vorbelegungen allein zählen nicht. */
    public static function hasNewLine(array $r): bool
    {
        foreach (['article', 'text1', 'text2', 'price'] as $k) {
            if (trim((string) ($r[$k] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Ergänzt eine freie Position am Ende (Text, Menge, Einheit, Einzelpreis, Rabatt, MwSt; Datum optional).
     * @return array{ok: bool, errors: list<string>}
     */
    public function add(int $cid, int $id, array $r, string $user): array
    {
        $inv = $this->draft($cid, $id);
        if (!$inv) {
            return ['ok' => false, 'errors' => ['Diesen Entwurf gibt es nicht (mehr).']];
        }
        $errors = [];
        // Artikel gewählt: leere Felder aus dem Artikel füllen (Text, Einheit, Preis, MwSt); Menge ohne Angabe = 1
        $article = null;
        if (trim((string) ($r['article'] ?? '')) !== '') {
            $article = $this->articleChoices($cid, $inv)[(int) $r['article']] ?? null;
            if (!$article) {
                return ['ok' => false, 'errors' => ['Diesen Artikel gibt es nicht oder er hat keinen gültigen Preis.']];
            }
            $r = self::fillFromArticle($r, $article);
        }
        $v = $this->read($r, 'Neue Position', $errors);
        $in = new FormInput($r);
        $date = $in->date('date', 'das Datum', false);
        $errors = array_merge($errors, $in->errors);
        if ($v === null || $errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        if ($v['text1'] === null) {
            return ['ok' => false, 'errors' => ['Bitte gib einen Text für die neue Position an.']];
        }
        $pos = count($this->lines($inv)) + 1;
        $line = (new InvoiceLine((int) $inv->getId(), $pos, '0.00'))
            ->fill($article ? self::KIND_ARTICLE : ($v['text'] ? self::KIND_TEXT : self::KIND_FREE), null, null, null, null, null, null, null, null, $date, null, null, null);
        if ($article) {
            $line->setArticleId($article['id']);
        }
        $line->edit($v['text1'], $v['text2'], $v['qty'], $v['unit'], $v['price'], $v['discount'], $v['vat'], $user);
        unset($v['text']);
        $this->em->persist($line);
        $this->em->flush();
        $this->audit->log('invoice.draft.line.add', ['invoice' => $id, 'line' => $line->getId(), 'position' => $pos, 'after' => $v]);
        $this->afterChange($inv, $user);

        return ['ok' => true, 'errors' => []];
    }

    /**
     * Aktive Artikel mit heute gültigem Preis für den Kunden des Entwurfs: Preis seiner Preisgruppe, sonst Standardpreis.
     * Artikel ohne gültigen Preis fehlen. Schlüssel = Artikel-ID.
     * @return array<int, array{id: int, code: string, name: string, unit: string, group: ?string, net: string, vat: string, priceInput: string, vatInput: string}>
     */
    public function articleChoices(int $cid, Invoice $inv): array
    {
        return $this->articleChoicesFor($cid, $inv->getAccountId());
    }

    /**
     * Wie articleChoices, aber für ein Kundenkonto (Shop-Verkauf): Preis seiner Preisgruppe, sonst Standardpreis.
     * @return array<int, array{id: int, code: string, name: string, unit: string, group: ?string, net: string, vat: string, priceInput: string, vatInput: string}>
     */
    public function articleChoicesFor(int $cid, ?int $accountId): array
    {
        $group = $accountId ? $this->em->find(AccountBilling::class, $accountId)?->getPriceGroup()?->getId() : null;
        $prices = [];
        foreach ($this->em->getRepository(ArticlePrice::class)->findBy(['clientid' => $cid]) as $p) {
            $g = $p->getPriceGroup()?->getId();
            if ($g === null || $g === $group) {
                $prices[$p->getArticle()->getId()][$g === null ? 'std' : 'grp'][] = $p;
            }
        }
        $today = new \DateTimeImmutable('today');
        $out = [];
        foreach ($this->em->getRepository(Article::class)->findBy(['clientid' => $cid, 'active' => true], ['groupName' => 'ASC', 'name' => 'ASC']) as $a) {
            $p = PriceTimeline::validOn($prices[$a->getId()]['grp'] ?? [], $today) ?? PriceTimeline::validOn($prices[$a->getId()]['std'] ?? [], $today);
            if (!$p) {
                continue;
            }
            $out[(int) $a->getId()] = ['id' => (int) $a->getId(), 'code' => $a->getCode(), 'name' => $a->getName(), 'unit' => $a->getUnit(),
                'group' => $a->getGroupName(), 'net' => $p->getPriceNet(), 'vat' => $p->getVatRate(),
                'priceInput' => str_replace('.', ',', rtrim(rtrim($p->getPriceNet(), '0'), '.')), 'vatInput' => str_replace('.', ',', rtrim(rtrim($p->getVatRate(), '0'), '.'))];
        }

        return $out;
    }

    /** Löscht eine Position des Entwurfs und zählt die übrigen neu durch. */
    public function delete(int $cid, int $id, int $lineId, string $user): bool
    {
        $inv = $this->draft($cid, $id);
        $line = $inv ? $this->em->getRepository(InvoiceLine::class)->findOneBy(['id' => $lineId, 'invoiceId' => $id]) : null;
        if (!$line) {
            return false;
        }
        $this->audit->log('invoice.draft.line.delete', ['invoice' => $id, 'line' => $lineId, 'position' => $line->getPosition(), 'before' => self::values($line),
            'kind' => $line->getKind(), 'flight' => $line->getFlightId()]);
        if ($line->getAccountItemId()) {
            // Shop-Verkauf wieder offen (kommt mit der nächsten Abrechnung)
            $this->em->getConnection()->executeStatement('UPDATE fres_account_item SET invoice_id = NULL WHERE id = ? AND invoice_id = ?',
                [$line->getAccountItemId(), $id]);
        }
        $this->em->remove($line);
        $this->em->flush();
        foreach ($this->lines($inv) as $i => $l) {
            $l->setPosition($i + 1);
        }
        $this->afterChange($inv, $user);

        return true;
    }

    /** Setzt bzw. entfernt den Haken „kontrolliert". */
    public function setChecked(int $cid, int $id, bool $checked, string $user): bool
    {
        $inv = $this->draft($cid, $id);
        if (!$inv) {
            return false;
        }
        $inv->markChecked($checked ? $user : null);
        $this->em->flush();
        $this->audit->log($checked ? 'invoice.draft.checked' : 'invoice.draft.unchecked', ['invoice' => $id]);

        return true;
    }

    /** Nächster noch nicht kontrollierter Entwurf (Reihenfolge wie im Abrechnungslauf: Name, ID), sonst null. */
    public function nextUnchecked(int $cid, int $afterId): ?int
    {
        $ids = array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            "SELECT id FROM fres_invoice WHERE clientid = ? AND status = 'entwurf' AND source = 'flyres' AND doc_type <> 'L' AND (checked_at IS NULL OR id = ?) ORDER BY name1, id",
            [$cid, $afterId]));
        $pos = array_search($afterId, $ids, true);
        $rest = $pos === false ? $ids : array_merge(array_slice($ids, $pos + 1), array_slice($ids, 0, $pos));

        return $rest[0] ?? null;
    }

    /**
     * Hinweise für die Kontrolle eines Entwurfs.
     * @return list<array{text: string, platz: ?string}> platz = Flugplatz für den Sprung zu den Landegebühr-Regeln
     */
    public function hints(Invoice $inv): array
    {
        $out = [];
        if (!$inv->getName1() || !$inv->getZip() || !$inv->getCity()) {
            $out[] = ['text' => 'Anschrift unvollständig (Name, PLZ und Ort nötig) – bitte in den Kundenstammdaten ergänzen.', 'platz' => null];
        }
        if ((float) $inv->getGrossTotal() * ($inv->isCredit() ? -1 : 1) <= 0) {
            $out[] = ['text' => $inv->isCredit() ? 'Die Gutschrift ist 0 € oder kehrt sich um (Positionen bitte positiv eingeben).' : 'Die Summe ist 0 € oder negativ.', 'platz' => null];
        }
        // Rabatt gibt es nur bei Vorauszahlung (ganze Positionen, solange das Guthaben reicht) – zeigen, was davon fehlt
        if ($inv->getAccountId()) {
            $custPct = (float) $this->em->getConnection()->fetchOne(
                'SELECT discount_pct FROM fres_account_billing WHERE account_id = ? AND clientid = ?', [$inv->getAccountId(), $inv->getClientid()]);
            $bal = (float) $this->em->getConnection()->fetchOne(
                "SELECT COALESCE(SUM(amount), 0) FROM fres_ledger_entry WHERE clientid = ? AND account_id = ? AND mode = 'echt' AND cancelled_at IS NULL",
                [$inv->getClientid(), $inv->getAccountId()]);
            $with = $without = 0;
            foreach ($this->lines($inv) as $l) {
                if (in_array($l->getKind(), ['F1', 'FT'], true) && $l->getFlightId() !== null && (float) $l->getNet() != 0.0) {
                    (float) $l->getDiscountPct() > 0 ? $with++ : $without++;
                }
            }
            if ($custPct > 0 && $without > 0) {
                $out[] = ['text' => sprintf('Rabatt %s %%: %d von %d Flugpositionen ohne Rabatt – das Guthaben (Kontostand %s €) reicht nur für ganze Positionen bis zu diesem Betrag.',
                    rtrim(rtrim(number_format($custPct, 2, ',', ''), '0'), ','), $without, $with + $without, number_format($bal, 2, ',', '.')), 'platz' => null];
            } elseif ($with > 0 && $bal < 0.005) {
                $out[] = ['text' => sprintf('Rabatt auf %d Positionen, aber kein Guthaben (Kontostand %s €) – Rabatt gibt es nur bei Vorauszahlung. Bitte prüfen.',
                    $with, number_format($bal, 2, ',', '.')), 'platz' => null];
            }
        }
        $airports = $this->airports($this->lines($inv));
        foreach ($this->lines($inv) as $l) {
            $p = 'Pos. ' . $l->getPosition();
            if ($l->getKind() === 'LD') {
                $icao = $airports[$l->getFlightId() ?? 0] ?? null;
                if ($l->getRulePrice() === null) {
                    $out[] = ['text' => "{$p}: Landegebühr ohne passende Regel – Betrag bitte mit der Rechnung des Platzes abgleichen.", 'platz' => $icao];
                } elseif (abs((float) $l->getUnitPrice() - (float) $l->getRulePrice()) > 0.000005) {
                    $out[] = ['text' => sprintf('%s: Landegebühr von Hand geändert (Regel %s €, jetzt %s € je Landung) – stimmt die Regel noch?', $p,
                        self::eur($l->getRulePrice()), self::eur($l->getUnitPrice())), 'platz' => $icao];
                }
            }
            // 0 € aus einer Preisregel (Sonderpreis bzw. Lehrerpreis 0 €) ist gewollt – kein Hinweis, solange niemand die Position geändert hat
            $byRule = $l->getFlightId() !== null && in_array($l->getKind(), ['F1', 'FT'], true) && !$l->getEditedAt();
            if ((float) $l->getNet() == 0.0 && $l->getKind() !== 'TE' && !$byRule) {
                $out[] = ['text' => "{$p}: Betrag 0 €.", 'platz' => null];
            }
            // In freien Einzelrechnungen (ohne Lauf, ohne Flug) ist jede Position von Hand – dort kein Hinweis
            $free = $inv->getRunId() === null && $l->getFlightId() === null;
            if ($l->getEditedAt() && !$free && !($l->getKind() === 'LD' && $l->getRulePrice() !== null)) {
                $out[] = ['text' => sprintf('%s: %s von %s am %s.', $p, in_array($l->getKind(), [self::KIND_FREE, self::KIND_ARTICLE, self::KIND_TEXT], true) && $l->getFlightId() === null ? 'von Hand ergänzt' : 'von Hand geändert',
                    preg_replace('/^\d+:/', '', (string) $l->getEditedBy()), $l->getEditedAt()->format('d.m.Y H:i')), 'platz' => null];
            }
        }

        return $out;
    }

    /**
     * Korrigierte Landegebühren je Platz aus FlyRes-Belegen der letzten 12 Monate (Entwürfe und abgeschlossene) – Grundlage für „Regel prüfen".
     * @return list<array{icao: string, n: int, rule: ?string, price: string, last: string}>
     */
    public function deviations(int $cid): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            "SELECT f.arr_icao AS icao, l.rule_price AS rule, l.unit_price AS price, COUNT(*) AS n, MAX(l.service_date) AS last
               FROM fres_invoice_line l
               JOIN fres_invoice i ON i.id = l.invoice_id
               JOIN fres_flight f ON f.id = l.flight_id
              WHERE i.clientid = ? AND i.source = 'flyres' AND l.kind = 'LD' AND l.edited_at IS NOT NULL
                AND (l.rule_price IS NULL OR ABS(l.unit_price - l.rule_price) > 0.000005)
                AND l.service_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
              GROUP BY f.arr_icao, l.rule_price, l.unit_price
              ORDER BY f.arr_icao, n DESC", [$cid]);
    }

    /**
     * Schreibt korrigierte Landegebühren an die Flüge (nur beim Abschließen im Echtbetrieb – im Probebetrieb bleiben
     * die Flüge unverändert, damit „Zurücksetzen" alles zurücknimmt). Regel-Verweis bleibt, Status „manuell".
     */
    public function applyFeeCorrections(Invoice $inv): int
    {
        if ($inv->isProbe()) {
            return 0;
        }
        $n = 0;
        foreach ($this->lines($inv) as $l) {
            if ($l->getKind() !== 'LD' || !$l->getEditedAt() || !$l->getFlightId()) {
                continue;
            }
            $f = $this->em->find(Flight::class, $l->getFlightId());
            if (!$f) {
                continue;
            }
            $total = number_format((float) $l->getUnitPrice() * (float) $l->getQuantity(), 5, '.', '');
            if ($f->getLandingFee() === null || abs((float) $f->getLandingFee() - (float) $total) > 0.000005) {
                $f->setLandingFee($total, Flight::FEE_MANUAL, $f->getLandingFeeRuleId());
                $n++;
            }
        }

        return $n;
    }

    /** @return list<InvoiceLine> Positionen des Belegs in Reihenfolge */
    public function lines(Invoice $inv): array
    {
        return $this->em->getRepository(InvoiceLine::class)->findBy(['invoiceId' => $inv->getId()], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /** Liest eine Formularzeile; Fehler landen in $errors, dann null. */
    private function read(array $r, string $label, array &$errors): ?array
    {
        // Textzeile: Menge, Preis und MwSt leer → nur Text, Betrag 0 (im PDF ohne Zahlen, in der E-Rechnung als Hinweis)
        $blank = static fn (string $k) => trim((string) ($r[$k] ?? '')) === '';
        if ($blank('qty') && $blank('price') && $blank('vat')) {
            $in = new FormInput($r);
            $v = ['text1' => $in->text('text1', "den Text ({$label})", 120), 'text2' => $in->text('text2', "die zweite Zeile ({$label})", 120),
                'qty' => '0.000', 'unit' => null, 'price' => '0.00000', 'discount' => '0.00', 'vat' => '0.00', 'text' => true];
            if ($in->errors) {
                array_push($errors, ...$in->errors);

                return null;
            }

            return $v;
        }
        $in = new FormInput($r);
        $v = [
            'text1'    => $in->text('text1', "den Text ({$label})", 120),
            'text2'    => $in->text('text2', "die zweite Zeile ({$label})", 120),
            'qty'      => $in->decimal('qty', "Menge ({$label})", 3, '-99999', '99999'),
            'unit'     => $in->text('unit', "die Einheit ({$label})", 10),
            'price'    => $in->decimal('price', "Einzelpreis ({$label})", 5, '-9999999', '9999999'),
            'discount' => $in->decimal('discount', "Rabatt ({$label})", 2, '0', '100', false) ?? '0.00',
            'vat'      => $in->decimal('vat', "MwSt ({$label})", 2, '0', '100'),
            'text'     => false,
        ];
        if ($in->errors) {
            array_push($errors, ...$in->errors);

            return null;
        }

        return $v;
    }

    /** Liefert die änderbaren Werte einer Position in derselben Form wie read() (zum Vergleich und fürs Protokoll). */
    private static function values(InvoiceLine $l): array
    {
        return [
            'text1' => $l->getText1(), 'text2' => $l->getText2(),
            'qty' => FormInput::pad($l->getQuantity() ?? '0', 3), 'unit' => $l->getUnit(),
            'price' => FormInput::pad($l->getUnitPrice() ?? '0', 5), 'discount' => FormInput::pad($l->getDiscountPct() ?? '0', 2),
            'vat' => FormInput::pad($l->getVatRate() ?? '0', 2),
        ];
    }

    /** Nach jeder Änderung: Summen neu (MwSt je Satz auf die Netto-Summe), Haken „kontrolliert" weg. */
    private function afterChange(Invoice $inv, string $user): void
    {
        $byVat = [];
        foreach ($this->lines($inv) as $l) {
            $rate = (string) (float) ($l->getVatRate() ?? 0);
            $byVat[$rate] = ($byVat[$rate] ?? 0) + (float) $l->getNet();
        }
        [$net, $gross] = InvoiceDrafts::totals($byVat);
        $sign = $inv->isCredit() ? -1 : 1;   // Gutschrift/Storno: Positionen positiv, Summe negativ
        $inv->setTotals(number_format($sign * $net, 2, '.', ''), number_format($sign * $gross, 2, '.', ''));
        $inv->markChecked(null);
        $inv->touchBy($user);
        $this->em->flush();
    }

    /** @return array<int, string> Flug-ID => Landeplatz (ICAO) der Positionen */
    private function airports(array $lines): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (InvoiceLine $l) => $l->getFlightId(), $lines))));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, arr_icao FROM fres_flight WHERE id IN (?)', [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $r) {
            $out[(int) $r['id']] = $r['arr_icao'];
        }

        return $out;
    }

    /** Formatiert einen Betrag deutsch mit 2 Stellen (mehr, wenn nötig). */
    private static function eur(string $v): string
    {
        $dec = strlen(rtrim(substr(strrchr(number_format((float) $v, 5, '.', ''), '.'), 1), '0'));

        return number_format((float) $v, max(2, $dec), ',', '.');
    }
}
