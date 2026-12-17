<?php

namespace App\Billing;

use App\Entity\Billing\SpecialRate;
use App\Entity\Billing\SpecialRateAccount;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Sonderpreise für Charterflugzeuge: Regeln anlegen (Flugzeug, gültig ab, Preis €/h brutto, Kunden), auflisten mit dem
 * normalen Preis zum Vergleich und löschen (Kennzeichen). Gerechnet wird in FlightCost.
 */
class SpecialRates
{
    /** Bekommt Datenbank, Stammdaten und Kundenliste. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MasterData $data,
        private readonly Customers $customers,
    ) {
    }

    /**
     * Nicht gelöschte Regeln (ohne beendete, außer $withEnded), je Flugzeug neueste zuerst, mit Kunden, Preis und normalem
     * Preis (je €/h brutto) sowie Verwendung: closed = Zeilen auf abgeschlossenen Belegen, drafts = Zeilen in Entwürfen.
     * @return list<array>
     */
    public function list(int $cid, bool $withEnded = false): array
    {
        $conn  = $this->em->getConnection();
        $today = new \DateTimeImmutable('today');
        $rules = $conn->fetchAllAssociative(
            "SELECT s.id, s.aircraft_id, s.valid_from, s.valid_to, s.price_per_min, s.vat_rate, s.created_by, p.kennung,
                    (SELECT COUNT(*) FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id WHERE l.special_rate_id = s.id AND i.status <> 'entwurf') AS closed,
                    (SELECT COUNT(*) FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id WHERE l.special_rate_id = s.id AND i.status = 'entwurf') AS drafts
               FROM fres_special_rate s JOIN FRes_aircraft p ON p.id = s.aircraft_id
              WHERE s.clientid = ? AND s.is_deleted = 0" . ($withEnded ? '' : ' AND (s.valid_to IS NULL OR s.valid_to >= ?)') . '
              ORDER BY p.kennung, s.valid_from DESC, s.id DESC', $withEnded ? [$cid] : [$cid, $today->format('Y-m-d')]);
        if (!$rules) {
            return [];
        }
        $names = [];
        foreach ($conn->fetchAllAssociative(
            'SELECT x.special_rate_id, a.id, a.firstname, a.lastname FROM fres_special_rate_account x JOIN FRes_accounts a ON a.id = x.account_id
              WHERE x.special_rate_id IN (?) ORDER BY a.lastname, a.firstname',
            [array_column($rules, 'id')], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $r) {
            $names[$r['special_rate_id']][] = ['id' => (int) $r['id'], 'name' => trim($r['firstname'] . ' ' . $r['lastname'])];
        }
        foreach ($rules as &$r) {
            $r['ended']     = $r['valid_to'] !== null && $r['valid_to'] < $today->format('Y-m-d');
            $r['customers'] = $names[$r['id']] ?? [];
            $r['perHour']   = self::perHour((float) $r['price_per_min'], (float) $r['vat_rate']);
            $from           = new \DateTimeImmutable($r['valid_from']);
            $r['normal']    = $this->normalPerHour($cid, (int) $r['aircraft_id'], max($from, $today));
            $r['future']    = $from > $today;
        }

        return $rules;
    }

    /** Normaler Charterpreis eines Flugzeugs an einem Tag in €/h brutto (null, wenn keiner hinterlegt). */
    public function normalPerHour(int $cid, int $aircraftId, \DateTimeImmutable $day): ?float
    {
        $r = $this->em->getConnection()->fetchAssociative(
            "SELECT price_per_min, vat_rate FROM fres_aircraft_rate WHERE clientid = ? AND aircraft_id = ? AND rate_kind = 'charter'
                AND price_group_id IS NULL AND valid_from <= ? ORDER BY valid_from DESC LIMIT 1", [$cid, $aircraftId, $day->format('Y-m-d')]);

        return $r ? self::perHour((float) $r['price_per_min'], (float) $r['vat_rate']) : null;
    }

    /** Flugzeuge mit heute gültigem normalem Charterpreis (für die Auswahl): Liste aus id, kennung, normal. */
    public function aircraftChoices(int $cid): array
    {
        $out   = [];
        $today = new \DateTimeImmutable('today');
        foreach ($this->data->aircraft($cid) as $a) {
            $n = $this->normalPerHour($cid, (int) $a->getId(), $today);
            if ($n !== null) {
                $out[] = ['id' => (int) $a->getId(), 'kennung' => $a->getKennung(), 'normal' => $n];
            }
        }

        return $out;
    }

    /** Kunden des Mandanten für die Auswahl: id und Anzeigename „Nachname, Vorname (Kundennr.)". */
    public function customerChoices(int $cid): array
    {
        return array_map(static fn (array $c) => ['id' => (int) $c['id'], 'label' => trim($c['lastname'] . ', ' . $c['firstname'], ', ')
            . ($c['customerNumber'] ? ' (' . $c['customerNumber'] . ')' : '')], $this->customers->list($cid));
    }

    /**
     * Legt eine Regel an. Preis als €/h brutto, gespeichert €/Min netto. Liefert Fehlermeldungen (leer = angelegt).
     * @param list<int> $accountIds
     */
    public function create(int $cid, int $aircraftId, ?\DateTimeImmutable $from, ?string $grossPerHour, array $accountIds, string $vat, ?string $user): array
    {
        $errors = [];
        $accountIds = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
        if (!$accountIds) {
            $errors[] = 'Bitte wähle mindestens einen Kunden.';
        }
        foreach ($accountIds as $id) {
            if (!$this->customers->find($cid, $id)) {
                $errors[] = 'Ein gewählter Kunde wurde nicht gefunden.';
                break;
            }
        }
        if (!$this->data->findAircraft($cid, $aircraftId)) {
            $errors[] = 'Bitte wähle ein Flugzeug.';
        }
        if (!$from) {
            $errors[] = 'Bitte gib an, ab wann der Sonderpreis gilt.';
        }
        if ($grossPerHour === null) {
            $errors[] = 'Bitte gib den Sonderpreis in €/h ein.';
        }
        if (!$errors) {
            $dup = $this->em->getConnection()->fetchFirstColumn(
                'SELECT DISTINCT x.account_id FROM fres_special_rate s JOIN fres_special_rate_account x ON x.special_rate_id = s.id
                  WHERE s.clientid = ? AND s.is_deleted = 0 AND s.aircraft_id = ? AND s.valid_from = ? AND x.account_id IN (?)',
                [$cid, $aircraftId, $from->format('Y-m-d'), $accountIds],
                [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::INTEGER]);
            if ($dup) {
                $errors[] = 'Für diesen Kunden und dieses Flugzeug gibt es ab ' . $from->format('d.m.Y') . ' schon einen Sonderpreis. Lösche ihn zuerst, wenn er falsch ist.';
            }
        }
        if ($errors) {
            return $errors;
        }

        $perMin = number_format((float) $grossPerHour / 60 / (1 + (float) $vat / 100), 5, '.', '');
        $rule = (new SpecialRate($cid, $aircraftId, $from, $perMin, $vat))->touchBy($user);
        $this->em->persist($rule);
        $this->em->flush();
        foreach ($accountIds as $id) {
            $this->em->persist(new SpecialRateAccount((int) $rule->getId(), $id));
        }
        $this->em->flush();

        return [];
    }

    /** Liefert eine nicht gelöschte Regel des Mandanten oder null. */
    public function find(int $cid, int $id): ?SpecialRate
    {
        return $this->em->getRepository(SpecialRate::class)->findOneBy(['id' => $id, 'clientid' => $cid, 'isDeleted' => false]);
    }

    /** Beendet eine Regel: gilt bis einschließlich $to. Liefert Fehlermeldungen (leer = beendet). */
    public function end(SpecialRate $rule, ?\DateTimeImmutable $to, ?string $user): array
    {
        if (!$to) {
            return ['Bitte gib an, bis wann der Sonderpreis gilt.'];
        }
        if ($to < $rule->getValidFrom()) {
            return ['Das Ende darf nicht vor dem Beginn (' . $rule->getValidFrom()->format('d.m.Y') . ') liegen.'];
        }
        $used = $this->em->getConnection()->fetchOne(
            "SELECT MAX(l.service_date) FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id WHERE l.special_rate_id = ? AND i.status <> 'entwurf'",
            [$rule->getId()]);
        if ($used && $to->format('Y-m-d') < $used) {
            return ['Ein Flug vom ' . (new \DateTimeImmutable($used))->format('d.m.Y') . ' ist schon mit diesem Sonderpreis abgerechnet – das Ende muss danach liegen.'];
        }
        $rule->end($to)->touchBy($user);
        $this->em->flush();

        return [];
    }

    /**
     * Löscht eine Regel (Kennzeichen) – nur, solange sie auf keinem Beleg steht (Fehleingabe). Liefert Fehlermeldungen.
     */
    public function delete(SpecialRate $rule, ?string $user): array
    {
        $conn = $this->em->getConnection();
        if ((int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id WHERE l.special_rate_id = ? AND i.status <> 'entwurf'", [$rule->getId()])) {
            return ['Dieser Sonderpreis steht schon auf abgeschlossenen Rechnungen und kann nicht gelöscht werden – beende ihn stattdessen.'];
        }
        if ((int) $conn->fetchOne("SELECT COUNT(*) FROM fres_invoice_line l JOIN fres_invoice i ON i.id = l.invoice_id WHERE l.special_rate_id = ? AND i.status = 'entwurf'", [$rule->getId()])) {
            return ['Dieser Sonderpreis steht auf einem Rechnungsentwurf. Lösche zuerst den Entwurf (bzw. mach den Lauf rückgängig) oder beende den Sonderpreis.'];
        }
        $rule->delete((string) $user)->touchBy($user);
        $this->em->flush();

        return [];
    }

    /** Rechnet €/Min netto in €/h brutto (auf Cent). */
    public static function perHour(float $perMin, float $vat): float
    {
        return round($perMin * 60 * (1 + $vat / 100), 2);
    }
}
