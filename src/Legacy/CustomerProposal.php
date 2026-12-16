<?php

namespace App\Legacy;

/**
 * Ordnet die Altsystem-Kunden (piloten.DBF) den FlyRes-Konten eines Mandanten zu und bereitet ihre
 * Kundendaten (Kundennummer, Anschrift, Rabatt, Rechnung per Mail …) für fres_account_billing auf.
 *
 * Zuordnung, in dieser Reihenfolge:
 *  1. Entscheidung des Nutzers (zuordnen / neu / auslassen) – aus der Entscheidungsdatei
 *  2. Mailadresse (EADRESSE, EADRESSE2) passt zu genau einem aktiven Konto (nicht bei Firmen/Vereinen –
 *     die teilen oft die Mail einer Person, sind aber eigene Rechnungsempfänger)
 *  3. Vor- und Nachname (normalisiert, Umlaute) passen zu genau einem aktiven Konto
 *  4. sonst: mehrdeutig / neu (aktiv seit Stichtag; neues Konto ohne Login, auch wenn nur ein gelöschtes
 *     Konto passt) / alt (nicht übernommen)
 * Passen zwei Altsystem-Kunden auf dasselbe Konto, bekommt es der zuletzt aktive; der andere wird "Konflikt",
 * wenn er seit dem Stichtag aktiv war, sonst "alt" (zweite, nicht mehr genutzte Kundennummer).
 */
final class CustomerProposal
{
    /** Status einer Zuordnung. */
    public const MAIL = 'mail', NAME = 'name', DECIDED = 'entschieden', NEW = 'neu', AMBIGUOUS = 'mehrdeutig',
        CONFLICT = 'konflikt', OLD = 'alt', SKIP = 'ausgelassen', ARCHIVE = 'archiv';

    /** Status, bei denen die Übernahme etwas anlegt. */
    public const IMPORTED = [self::MAIL, self::NAME, self::DECIDED, self::NEW, self::ARCHIVE];

    /** Altsystem-Länderkürzel → ISO 3166 (zweistellig). */
    private const COUNTRY = ['D' => 'DE', 'A' => 'AT', 'CH' => 'CH', 'F' => 'FR', 'L' => 'LU', 'NL' => 'NL', 'B' => 'BE',
        'I' => 'IT', 'CZ' => 'CZ', 'PL' => 'PL', 'DK' => 'DK', 'E' => 'ES', 'GB' => 'GB', 'USA' => 'US', 'AUS' => 'AU', 'TR' => 'TR'];

    /**
     * @param string $sourceDir   Altsystem-Hauptverzeichnis (mit Unterordner daten/)
     * @param list<array{id: int, firstname: ?string, lastname: ?string, email: ?string, deleted: bool}> $accounts Konten des Mandanten
     * @param string $since    Stichtag JJJJ-MM-TT: ohne Konto werden nur Kunden übernommen, die seitdem aktiv waren
     * @param array{zuordnen?: array<string, int>, neu?: list<string>, auslassen?: list<string>} $decisions Entscheidungen je Kundennr.
     * @param bool   $archive  Altkunden mit Flügen für die Historie übernehmen: an ihr gelöschtes FlyRes-Konto hängen oder
     *                         ein gelöschtes Archivkonto anlegen (Status „archiv")
     */
    public function __construct(
        private readonly string $sourceDir,
        private readonly array $accounts,
        private readonly string $since = '2024-01-01',
        private readonly array $decisions = [],
        private readonly bool $archive = false,
    ) {
    }

    /** Baut den Vorschlag: Kunden mit Status, Konto und Daten sowie aktive Konten ohne Altsystem-Kunde. */
    public function build(): array
    {
        [$activity, $flown] = $this->lastActivity();
        [$byMail, $byName, $deletedByMail, $deletedByName, $accountsById] = $this->indexAccounts();
        $decided = array_map('intval', $this->decisions['zuordnen'] ?? []);
        $forceNew = array_flip(array_map('strval', $this->decisions['neu'] ?? []));
        $skip = array_flip(array_map('strval', $this->decisions['auslassen'] ?? []));

        $customers = [];
        foreach ((new DbfReader($this->sourceDir . '/daten/piloten.DBF'))->rows() as $r) {
            $knr = trim($r['KUNDENNR']);
            if ($knr === '' || ($r['NAME'] === '' && $r['VORNAME'] === '')) {
                continue;
            }
            $mails = array_values(array_unique(array_filter([self::mail($r['EADRESSE']), self::mail($r['EADRESSE2'])])));
            $nameKey = self::nameKey($r['VORNAME'], $r['NAME']);
            $last = $activity[$knr] ?? null;
            $c = ['knr' => $knr, 'name' => trim($r['VORNAME'] . ' ' . $r['NAME']), 'email' => $mails[0] ?? null,
                'letzteAktivitaet' => $last, 'status' => null, 'accountId' => null, 'kandidaten' => [], 'geloeschteKonten' => [], 'data' => $this->billingData($r)];

            if (isset($skip[$knr])) {
                $c['status'] = self::SKIP;
            } elseif (isset($decided[$knr])) {
                $c['status'] = isset($accountsById[$decided[$knr]]) ? self::DECIDED : self::AMBIGUOUS;
                $c['accountId'] = isset($accountsById[$decided[$knr]]) ? $decided[$knr] : null;
                $c['kandidaten'] = isset($accountsById[$decided[$knr]]) ? [] : ["Konto #{$decided[$knr]} gibt es nicht"];
            } elseif (isset($forceNew[$knr])) {
                $c['status'] = self::NEW;
            } else {
                // Firmen/Vereine sind eigene Rechnungsempfaenger: nicht ueber die Mail an ein Personenkonto haengen
                $isOrg = $c['data']['firstname'] === null && $c['data']['company'] !== null;
                $mailHits = $isOrg ? [] : array_values(array_unique(array_merge(...array_map(static fn ($m) => $byMail[$m] ?? [], $mails ?: ['']))));
                $nameHits = $nameKey !== '' ? ($byName[$nameKey] ?? []) : [];
                if (count($mailHits) === 1) {
                    [$c['status'], $c['accountId']] = [self::MAIL, $mailHits[0]];
                } elseif (count($mailHits) > 1) {
                    // mehrere Konten mit derselben Mail: der Name entscheidet, wenn eindeutig
                    $both = array_values(array_intersect($mailHits, $nameHits));
                    [$c['status'], $c['accountId'], $c['kandidaten']] = count($both) === 1
                        ? [self::MAIL, $both[0], []] : [self::AMBIGUOUS, null, $mailHits];
                } elseif (count($nameHits) === 1) {
                    [$c['status'], $c['accountId']] = [self::NAME, $nameHits[0]];
                } elseif (count($nameHits) > 1) {
                    [$c['status'], $c['kandidaten']] = [self::AMBIGUOUS, $nameHits];
                } else {
                    $del = array_values(array_unique(array_merge(
                        ...array_map(static fn ($m) => $deletedByMail[$m] ?? [], $mails ?: ['']),
                        ...[$nameKey !== '' ? ($deletedByName[$nameKey] ?? []) : []],
                    )));
                    // Nur ein geloeschtes Konto passt: neues Konto ohne Login (Entscheidung Martin 2026-12-16),
                    // das geloeschte wird im Bericht genannt, falls es doch wiederhergestellt werden soll
                    $active = $last !== null && $last >= $this->since;
                    $c['status'] = $active ? self::NEW : self::OLD;
                    $c['geloeschteKonten'] = $del;
                }
            }
            $customers[] = $c;
        }

        // Zwei Altsystem-Kunden auf demselben Konto: der zuletzt aktive behält es
        $owner = [];
        foreach ($customers as $i => $c) {
            if ($c['accountId'] === null || !in_array($c['status'], [self::MAIL, self::NAME, self::DECIDED], true)) {
                continue;
            }
            $o = $owner[$c['accountId']] ?? null;
            if ($o === null) {
                $owner[$c['accountId']] = $i;
                continue;
            }
            $keep = $c['status'] === self::DECIDED || ($customers[$o]['status'] !== self::DECIDED
                && ($c['letzteAktivitaet'] ?? '') > ($customers[$o]['letzteAktivitaet'] ?? '')) ? $i : $o;
            $lose = $keep === $i ? $o : $i;
            $owner[$c['accountId']] = $keep;
            $customers[$lose]['kandidaten'] = [$customers[$lose]['accountId']];
            $customers[$lose]['accountId'] = null;
            // vor dem Stichtag zuletzt aktiv: alte zweite Kundennummer derselben Person, kein Konflikt
            $customers[$lose]['status'] = ($customers[$lose]['letzteAktivitaet'] ?? '') >= $this->since ? self::CONFLICT : self::OLD;
        }

        // Historie: Altkunden mit Flügen ins Archiv – an das gelöschte Konto derselben Person (bei mehreren das neueste)
        // oder ein neues, gelöschtes Konto. Zweite Kundennummern einer Person (alt mit Kandidat) bleiben „alt";
        // ihre Flüge ordnet die Flugübernahme über den Namen zu.
        if ($this->archive) {
            foreach ($customers as $i => $c) {
                if ($c['status'] === self::OLD && !$c['kandidaten'] && isset($flown[$c['knr']])) {
                    $customers[$i]['status']    = self::ARCHIVE;
                    $customers[$i]['accountId'] = $c['geloeschteKonten'] ? max($c['geloeschteKonten']) : null;
                }
            }
        }

        $linked = array_flip(array_keys($owner));
        $withoutCustomer = [];
        foreach ($this->accounts as $a) {
            if (!$a['deleted'] && !isset($linked[$a['id']])) {
                $withoutCustomer[] = ['id' => $a['id'], 'name' => trim($a['firstname'] . ' ' . $a['lastname'])];
            }
        }

        return ['meta' => ['erstellt' => date('Y-m-d H:i'), 'stichtag' => $this->since], 'customers' => $customers, 'kontenOhneKunde' => $withoutCustomer];
    }

    /** Liefert je Kundennummer das Datum des letzten Flugs oder der letzten Rechnung (JJJJ-MM-TT) und die Kunden mit Flügen. */
    private function lastActivity(): array
    {
        $last = $flown = [];
        foreach ([['flugbuch', 'KUNDENNR'], ['rechkopf', 'KUNDE']] as [$table, $field]) {
            foreach ((new DbfReader($this->sourceDir . "/daten/{$table}.DBF"))->rows([$field, 'DATUM']) as $r) {
                $d = MasterDataProposal::date($r['DATUM']);
                $k = trim($r[$field]);
                if ($table === 'flugbuch' && $k !== '') {
                    $flown[$k] = true;
                }
                if ($d !== null && $k !== '' && $d > ($last[$k] ?? '')) {
                    $last[$k] = $d;
                }
            }
        }

        return [$last, $flown];
    }

    /** Baut die Suchindizes über die Konten (aktiv/gelöscht × Mail/Name). */
    private function indexAccounts(): array
    {
        $byMail = $byName = $delMail = $delName = $byId = [];
        foreach ($this->accounts as $a) {
            $mail = self::mail((string) $a['email']);
            $name = self::nameKey((string) $a['firstname'], (string) $a['lastname']);
            if ($a['deleted']) {
                $mail && $delMail[$mail][] = $a['id'];
                $name !== '' && $delName[$name][] = $a['id'];
                continue;
            }
            $byId[$a['id']] = true;
            $mail && $byMail[$mail][] = $a['id'];
            $name !== '' && $byName[$name][] = $a['id'];
        }

        return [$byMail, $byName, $delMail, $delName, $byId];
    }

    /** Wandelt einen Altsystem-Kundensatz in die Felder für fres_account_billing (und Name/Mail für neue Konten). */
    private function billingData(array $r): array
    {
        $t = static fn (string $v, int $max) => ($v = trim($v)) === '' ? null : mb_substr($v, 0, $max);
        $salutation = ['Herrn' => 'Herr', 'Herr' => 'Herr', 'Frau' => 'Frau', 'Firma' => 'Firma', 'Verein' => 'Verein'][trim($r['ANREDE'])] ?? $t($r['ANREDE'], 30);
        $isOrg = in_array($salutation, ['Firma', 'Verein'], true) || in_array(trim($r['ANREDE']), ['Flugschule', 'Haltergem.', 'HG'], true);
        $remark = array_filter([trim($r['BEMERKUNG']), trim($r['HINWEIS'])]);
        if (trim($r['RECHNAME'] . $r['RECHSTR']) !== '') {
            $remark[] = 'Rechnungsanschrift laut Altsystem: ' . implode(', ', array_filter(array_map('trim', [
                $r['RECHNAME'], $r['RECHNAME2'], $r['RECHSTR'], trim($r['RECHPLZ'] . ' ' . $r['RECHORT']), $r['RECHLAND']])));
        }
        $birth = MasterDataProposal::date($r['GEBUTAG'], 1900);
        $land = strtoupper(trim($r['LAND']));
        $discount = (float) $r['RABATT'];

        return [
            'firstname' => $isOrg ? null : $t($r['VORNAME'], 60),
            'lastname' => $t($r['NAME'], 80),
            'email' => self::mail($r['EADRESSE']),
            'salutation' => $salutation,
            'title' => $t($r['TITEL'], 40),
            'company' => $isOrg ? $t(trim($r['NAME'] . ' ' . $r['VORNAME']), 128) : $t($r['BEZ2'], 128),
            'street' => $t($r['STRASSE'], 100),
            'zip' => $t($r['PLZ'], 10),
            'city' => $t($r['ORT'], 60),
            'country' => $land === '' ? null : (self::COUNTRY[$land] ?? (strlen($land) === 2 ? $land : null)),
            'birthDate' => $birth !== null && $birth < date('Y-m-d') ? $birth : null,
            'birthPlace' => $t($r['GEBUORT'], 60),
            'vatId' => $t(str_replace(' ', '', $r['USTID']), 20),
            'discountPct' => number_format(max(0, min(100, $discount)), 2, '.', ''),
            'invoiceByMail' => $r['RNGMAIL'] === 'T',
            'collectiveInvoice' => $r['SAMMEL'] !== 'F',
            'remark' => $remark ? implode("\n", $remark) : null,
        ];
    }

    /** Normalisiert eine Mailadresse (klein, getrimmt); ungültig → null. */
    private static function mail(string $v): ?string
    {
        $v = mb_strtolower(trim($v));

        return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : null;
    }

    /** Liefert den Vergleichsschlüssel für Vor- und Nachname (klein, Umlaute ausgeschrieben, nur Buchstaben). */
    public static function nameKey(string $first, string $last): string
    {
        $n = static fn (string $s) => preg_replace('/[^a-z]/', '', strtr(mb_strtolower(trim($s)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a']));
        $f = $n($first);
        $l = $n($last);

        return $f === '' || $l === '' ? '' : "{$f}|{$l}";
    }
}
