<?php

namespace App\Billing;

use App\Entity\Billing\AccountItem;
use App\Service\AuditLogger;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Shop: Verkäufe als offene Positionen am Kundenkonto erfassen, ändern und löschen (nur solange offen). Der
 * Abrechnungslauf holt sich die offenen Verkäufe bis zum Stichtag (billable) und hängt sie an die Monatsrechnung;
 * wird der Entwurf gelöscht, die Position entfernt, der Lauf rückgängig gemacht oder storniert, werden sie wieder frei.
 */
final class ShopItems
{
    /** Bekommt Datenbank, Entwurfslogik (Artikel, Eingabe) und Protokoll. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DraftEditor $editor,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Erfasst einen Verkauf (Artikel oder Freitext) bzw. ändert einen offenen Verkauf ($itemId).
     * @return array{ok: bool, errors: list<string>, id: ?int}
     */
    public function save(int $cid, int $accountId, array $r, string $user, ?int $itemId = null): array
    {
        $acc = $this->em->getConnection()->fetchOne(
            'SELECT id FROM FRes_accounts WHERE id = ? AND clientid = ? AND (is_deleted = 0 OR is_deleted IS NULL)', [$accountId, $cid]);
        if (!$acc) {
            return ['ok' => false, 'errors' => ['Diesen Kunden gibt es nicht.'], 'id' => null];
        }
        $item = null;
        if ($itemId !== null) {
            $item = $this->find($cid, $itemId);
            if (!$item || $item->getAccountId() !== $accountId || $item->getInvoiceId() !== null || $item->isDeleted()) {
                return ['ok' => false, 'errors' => ['Dieser Verkauf ist nicht mehr offen (schon auf einer Rechnung oder gelöscht).'], 'id' => null];
            }
        }
        $article = null;
        $artId = trim((string) ($r['article'] ?? ''));
        if ($artId !== '' && (int) $artId !== $item?->getArticleId()) {
            $article = $this->editor->articleChoicesFor($cid, $accountId)[(int) $artId] ?? null;
            if (!$article) {
                return ['ok' => false, 'errors' => ['Diesen Artikel gibt es nicht oder er hat heute keinen gültigen Preis.'], 'id' => null];
            }
            $r = DraftEditor::fillFromArticle($r, $article);
        }
        $errors = [];
        $v = $this->editor->readLine($r, 'Verkauf', $errors);
        $in = new FormInput($r);
        $date = $in->date('date', 'das Datum', false) ?? new \DateTimeImmutable('today');
        $errors = array_merge($errors, $in->errors);
        if ($v !== null && ($v['text1'] === null || $v['text'])) {
            $errors[] = $v['text1'] === null ? 'Bitte wähle einen Artikel oder gib einen Text ein.' : 'Bitte gib Menge, Einzelpreis und MwSt an.';
        }
        if ($v === null || $errors) {
            return ['ok' => false, 'errors' => $errors, 'id' => null];
        }
        $isNew = $item === null;
        $item ??= new AccountItem($cid, $accountId, $date);
        $articleId = $artId === '' ? null : ($article['id'] ?? $item->getArticleId());
        $item->fill($date, $articleId, $v['text1'], $v['text2'], $v['qty'], $v['unit'], $v['price'], $v['discount'], $v['vat'])->touchBy($user);
        $this->em->persist($item);
        $this->em->flush();
        unset($v['text']);
        $this->audit->log($isNew ? 'shop.item.add' : 'shop.item.edit', ['item' => $item->getId(), 'account' => $accountId, 'article' => $articleId, 'after' => $v]);

        return ['ok' => true, 'errors' => [], 'id' => $item->getId()];
    }

    /** Löscht einen offenen Verkauf (nur als Kennzeichen). */
    public function delete(int $cid, int $itemId, string $user): bool
    {
        $item = $this->find($cid, $itemId);
        if (!$item || $item->getInvoiceId() !== null || $item->isDeleted()) {
            return false;
        }
        $item->delete($user)->touchBy($user);
        $this->em->flush();
        $this->audit->log('shop.item.delete', ['item' => $itemId, 'account' => $item->getAccountId(), 'text' => $item->getText1(), 'net' => $item->getNet()]);

        return true;
    }

    /** Liefert einen Verkauf des Mandanten. */
    public function find(int $cid, int $itemId): ?AccountItem
    {
        return $this->em->getRepository(AccountItem::class)->findOneBy(['id' => $itemId, 'clientid' => $cid]);
    }

    /**
     * Offene Verkäufe (optional eines Kunden), mit Kundenname und Brutto.
     * @return list<array<string, mixed>>
     */
    public function open(int $cid, ?int $accountId = null): array
    {
        $sql = "SELECT i.*, a.firstname, a.lastname, b.customer_number,
                       ROUND(i.net * (1 + i.vat_rate / 100), 2) AS gross
                  FROM fres_account_item i JOIN FRes_accounts a ON a.id = i.account_id
                  LEFT JOIN fres_account_billing b ON b.account_id = i.account_id
                 WHERE i.clientid = ? AND i.invoice_id IS NULL AND i.is_deleted = 0" . ($accountId ? ' AND i.account_id = ?' : '') . '
                 ORDER BY a.lastname, a.firstname, i.item_date, i.id';

        return $this->em->getConnection()->fetchAllAssociative($sql, $accountId ? [$cid, $accountId] : [$cid]);
    }

    /**
     * Abgerechnete Verkäufe eines Kunden (zuletzt zuerst), mit Beleg.
     * @return list<array<string, mixed>>
     */
    public function billed(int $cid, int $accountId, int $limit = 30): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT i.*, v.number, v.status, v.mode, ROUND(i.net * (1 + i.vat_rate / 100), 2) AS gross FROM fres_account_item i
               JOIN fres_invoice v ON v.id = i.invoice_id
              WHERE i.clientid = ? AND i.account_id = ? AND i.is_deleted = 0 ORDER BY i.item_date DESC, i.id DESC LIMIT ' . max(1, $limit),
            [$cid, $accountId]);
    }

    /**
     * Offene Verkäufe bis zum Stichtag je Kundenkonto (für den Abrechnungslauf).
     * @return array<int, list<AccountItem>>
     */
    public function billable(int $cid, \DateTimeImmutable $cutoff): array
    {
        $items = $this->em->createQueryBuilder()->select('i')->from(AccountItem::class, 'i')
            ->where('i.clientid = :c AND i.invoiceId IS NULL AND i.isDeleted = false AND i.itemDate <= :d')
            ->setParameter('c', $cid)->setParameter('d', $cutoff->format('Y-m-d'))
            ->orderBy('i.itemDate')->addOrderBy('i.id')->getQuery()->getResult();
        $out = [];
        foreach ($items as $i) {
            $out[$i->getAccountId()][] = $i;
        }

        return $out;
    }

    /**
     * Gibt die Verkäufe der genannten Belege wieder frei (Entwurf gelöscht, Lauf rückgängig, Storno ohne Korrektur).
     * @param list<int> $invoiceIds
     */
    public function release(array $invoiceIds): void
    {
        if ($invoiceIds) {
            $this->em->getConnection()->executeStatement('UPDATE fres_account_item SET invoice_id = NULL WHERE invoice_id IN (?)',
                [array_map('intval', $invoiceIds)], [ArrayParameterType::INTEGER]);
        }
    }

    /** Hängt die Verkäufe eines Belegs an einen anderen (Storno mit Korrektur-Entwurf). */
    public function move(int $fromInvoice, int $toInvoice): void
    {
        $this->em->getConnection()->executeStatement('UPDATE fres_account_item SET invoice_id = ? WHERE invoice_id = ?',
            [$toInvoice, $fromInvoice], [ParameterType::INTEGER, ParameterType::INTEGER]);
    }
}
