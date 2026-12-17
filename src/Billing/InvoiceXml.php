<?php

namespace App\Billing;

use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\Invoice;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use horstoeko\zugferd\ZugferdSettings;

/**
 * E-Rechnung als XRechnung 3.0 (CII-Syntax, EN 16931) – wie das Altsystem sie getrennt ablegt; dieselbe XML wird
 * zusätzlich ins PDF eingebettet (ZUGFeRD). Eingabe sind Belegkopf und Positionen als Datenbank-Zeilen.
 */
final class InvoiceXml
{
    /** Einheiten der Positionen → UN/ECE-Code (Rec. 20). */
    private const UNITS = ['min.' => 'MIN', 'min' => 'MIN', 'std.' => 'HUR', 'std' => 'HUR', 'h' => 'HUR', 'ldg.' => 'C62', 'stk.' => 'H87', 'stk' => 'H87'];

    /** Belegart → Rechnungstyp (380 Rechnung, 381 Gutschrift/Storno, 384 Korrektur). */
    private const TYPE_CODES = ['R' => '380', 'L' => '380', 'A' => '380', 'G' => '381', 'T' => '381', 'C' => '381', 'B' => '380'];

    /**
     * Baut die XML.
     * @param array<string, mixed>       $inv   Zeile aus fres_invoice (abgeschlossen, mit Nummer)
     * @param list<array<string, mixed>> $lines Zeilen aus fres_invoice_line
     * @param ?string                    $buyerMail Mail-Adresse des Kunden (elektronische Adresse, Pflicht in XRechnung 3)
     */
    public function build(array $inv, array $lines, ClientBilling $s, ?string $buyerMail): string
    {
        $date = new \DateTimeImmutable($inv['invoice_date']);
        $due  = $inv['due_date'] ? new \DateTimeImmutable($inv['due_date']) : $date;
        ZugferdSettings::setUnitAmountDecimals(5);   // Einzelpreise mit allen Stellen (2,12883 €/Min.), sonst passt Menge × Preis nicht
        $b    = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);

        $b->setDocumentInformation((string) $inv['number'], self::TYPE_CODES[$inv['doc_type']] ?? '380', $date, 'EUR')
          ->setDocumentBuyerReference((string) ($inv['legacy_customer_number'] ?: $inv['account_id'] ?: '-'));
        if ($inv['mode'] === ClientBilling::MODE_PROBE) {
            $b->addDocumentNote('PROBE – keine Rechnung. Dieser Beleg wurde im Probebetrieb erstellt und ist ungültig.', null, 'AAI');
        }

        $b->setDocumentSeller((string) $s->getSenderName())
          ->setDocumentSellerAddress($s->getSenderStreet(), null, null, $s->getSenderZip(), $s->getSenderCity(), $s->getSenderCountry() ?: 'DE')
          ->setDocumentSellerContact($s->getContactName(), null, $s->getSenderPhone(), null, $s->getSenderEmail())
          ->setDocumentSellerCommunication('EM', (string) $s->getSenderEmail());
        if ($s->getVatId()) {
            $b->addDocumentSellerTaxRegistration('VA', str_replace(' ', '', $s->getVatId()));
        }
        if ($s->getTaxNumber()) {
            $b->addDocumentSellerTaxRegistration('FC', $s->getTaxNumber());
        }

        $b->setDocumentBuyer(trim((string) $inv['name1']) ?: '-', $inv['legacy_customer_number'] ?: null)
          ->setDocumentBuyerAddress($inv['street'] ?: null, $inv['name2'] ?: null, $inv['attention'] ?: null, $inv['zip'] ?: null,
              $inv['city'] ?: null, self::country($inv['country']));
        if ($buyerMail) {
            $b->setDocumentBuyerCommunication('EM', $buyerMail);
        }

        // Leistungszeitraum aus den Flug-/Leistungstagen, sonst Lieferdatum = Rechnungsdatum
        $days = array_filter(array_map(static fn ($l) => $l['service_date'], $lines));
        if ($days) {
            $b->setDocumentBillingPeriod(new \DateTimeImmutable(min($days)), new \DateTimeImmutable(max($days)), null);
        } else {
            $b->setDocumentSupplyChainEvent($date);
        }

        $credit = in_array($inv['doc_type'], Invoice::CREDIT_TYPES, true);
        $b->addDocumentPaymentMeanToCreditTransfer(str_replace(' ', '', (string) $s->getIban()), $s->getSenderName(), null, $s->getBic() ?: null, (string) $inv['number'])
          ->addDocumentPaymentTerm($credit ? 'Der Betrag wird dem Kundenkonto gutgeschrieben.' : 'Zahlbar bis ' . $due->format('d.m.Y') . ' ohne Abzug.', $credit ? null : $due);
        if (!empty($inv['cancels_number'])) {
            $b->addDocumentInvoiceReferencedDocument((string) $inv['cancels_number']);   // Storno: Bezug auf die Rechnung (BT-25)
        }
        if (!empty($inv['subject'])) {
            $b->addDocumentNote((string) $inv['subject']);
        }

        $byVat = [];
        $pos   = 0;
        foreach ($lines as $l) {
            // Reine Textzeilen (ohne Menge und Betrag) sind keine Rechnungsposition – sie gehen als Hinweis in den Beleg
            if ((float) $l['quantity'] == 0.0 && (float) $l['net'] == 0.0) {
                $text = trim($l['text1'] . ' ' . $l['text2']);
                if ($text !== '') {
                    $b->addDocumentNote($text);
                }
                continue;
            }
            $qty   = (float) $l['quantity'];
            $price = (float) $l['unit_price'];
            $net   = (float) $l['net'];
            $vat   = (float) $l['vat_rate'];
            $b->addNewPosition((string) ++$pos)
              ->setDocumentPositionProductDetails(trim($l['text1'] . ' ' . $l['text2']) ?: '-')
              ->setDocumentPositionNetPrice($price)
              ->setDocumentPositionQuantity($qty ?: 1.0, self::UNITS[mb_strtolower(trim((string) $l['unit']))] ?? 'C62')
              ->addDocumentPositionTax($vat > 0 ? 'S' : 'Z', 'VAT', $vat);
            $base = round($qty * $price, 2);
            if ((float) $l['discount_pct'] > 0 && round($base - $net, 2) > 0) {
                $b->addDocumentPositionAllowanceCharge(round($base - $net, 2), false, (float) $l['discount_pct'], $base, '95', 'Rabatt');
            }
            $b->setDocumentPositionLineSummation($net);
            $byVat[number_format($vat, 2, '.', '')] = ($byVat[number_format($vat, 2, '.', '')] ?? 0) + $net;
        }

        $netTotal = 0.0;
        $taxTotal = 0.0;
        foreach ($byVat as $rate => $n) {
            $n   = round($n, 2);
            $tax = round($n * (float) $rate / 100, 2);
            $b->addDocumentTax((float) $rate > 0 ? 'S' : 'Z', 'VAT', $n, $tax, (float) $rate);
            $netTotal += $n;
            $taxTotal += $tax;
        }
        $netTotal = round($netTotal, 2);
        $grand    = round($netTotal + $taxTotal, 2);
        $b->setDocumentSummation($grand, $grand, $netTotal, 0.0, 0.0, $netTotal, round($taxTotal, 2), null, 0.0);

        return $b->getContent();
    }

    /** Ländercode (ISO 3166-1 alpha-2); leer oder „D" → DE. */
    private static function country(?string $c): string
    {
        $c = strtoupper(trim((string) $c));

        return match (true) {
            $c === '' || $c === 'D' || $c === 'DEUTSCHLAND' => 'DE',
            strlen($c) === 2 => $c,
            default => 'DE',
        };
    }
}
