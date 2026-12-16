<?php

namespace App\Legacy;

/**
 * Liest die Flüge des Altsystems (daten/flugbuch.DBF) und die zugehörigen Rechnungspositionen (daten/rechposi.DBF)
 * in eine einheitliche Form – ohne Zuordnung zu FlyRes. Werteobjekt je Lauf (Pfad zum Altsystem).
 *
 * Befunde (Auswertung 2026-12-16): Zeiten sind UTC („HH:MM"); STARTNACH = Startplatz, LANDUNGAUS = Landeplatz
 * (Bordbuch-Kette passt bei 99,5 %); FLUGDAUER = abgerechnete Blockzeit = ONBLOCK − OFFBLOCK; RECHARTS
 * gedruckt/offen/vorläufig/blockiert; RECHNUNGNR „R260811", „260811" oder mit „@" (vorläufig). Positionen hängen über
 * FLUGNR am Flug: PA F1 = Flugzeug (Minuten × EP, GP netto nach Rabatt), FT = Lehrer, LD = Landungen.
 */
final class FlightSource
{
    /** Merkt sich das Altsystem-Verzeichnis (mit Unterordner daten/). */
    public function __construct(private readonly string $dir)
    {
    }

    /**
     * Liefert die Flüge (nicht gelöschte Sätze) mit Rohwerten in einheitlicher Form.
     *
     * @return \Generator<array{no: int, date: string, aircraft: string, customer: string, instructor: string, type: string,
     *                    takeoff: string, landing: string, offblock: string, onblock: string, block: ?int, dep: string, arr: string,
     *                    landings: int, invoice: string, state: string, remark: string}>
     */
    public function flights(): \Generator
    {
        $fields = ['FLUGNR', 'DATUM', 'KENNUNG', 'KUNDENNR', 'LEHRER', 'FLUGART', 'STARTZEIT', 'LANDEZEIT', 'OFFBLOCK', 'ONBLOCK',
                   'FLUGDAUER', 'STARTNACH', 'LANDUNGAUS', 'LANDUNGEN', 'RECHNUNGNR', 'RECHARTS', 'BEMERKUNG'];
        foreach ((new DbfReader($this->dir . '/daten/flugbuch.DBF'))->rows($fields) as $r) {
            yield [
                'no'         => (int) $r['FLUGNR'],
                'date'       => self::date((string) $r['DATUM']),
                'aircraft'   => strtoupper(trim((string) $r['KENNUNG'])),
                'customer'   => trim((string) $r['KUNDENNR']),
                'instructor' => strtoupper(trim((string) $r['LEHRER'])),
                'type'       => strtoupper(trim((string) $r['FLUGART'])),
                'takeoff'    => trim((string) $r['STARTZEIT']),
                'landing'    => trim((string) $r['LANDEZEIT']),
                'offblock'   => trim((string) $r['OFFBLOCK']),
                'onblock'    => trim((string) $r['ONBLOCK']),
                'block'      => self::minutes((string) $r['FLUGDAUER']),
                'dep'        => strtoupper(trim((string) $r['STARTNACH'])),
                'arr'        => strtoupper(trim((string) $r['LANDUNGAUS'])),
                'landings'   => max(0, (int) $r['LANDUNGEN']),
                'invoice'    => trim((string) $r['RECHNUNGNR']),
                'state'      => trim((string) $r['RECHARTS']),
                'remark'     => trim((string) $r['BEMERKUNG']),
            ];
        }
    }

    /**
     * Rechnungspositionen mit Flugbezug, summiert je Flugnummer und Art (netto): F1 Flugzeug (mit Minuten und Rabatt),
     * FT Lehrer, LD Landungen. Nur Positionen mit Leistungsdatum ab $from.
     *
     * @return array<int, array{F1?: float, FT?: float, LD?: float, minutes?: float, discount?: float, ep?: float}>
     */
    public function positions(string $from = '0000-00-00'): array
    {
        $out = [];
        foreach ((new DbfReader($this->dir . '/daten/rechposi.DBF'))->rows(['FLUGNR', 'PA', 'MENGE', 'EP', 'GP', 'RABATT', 'LEISTUNGSDATUM', 'DATUM']) as $p) {
            $no = (int) $p['FLUGNR'];
            $pa = trim((string) $p['PA']);
            if (!$no || !in_array($pa, ['F1', 'FT', 'LD'], true) || self::date((string) ($p['LEISTUNGSDATUM'] ?: $p['DATUM'])) < $from) {
                continue;
            }
            $out[$no][$pa] = ($out[$no][$pa] ?? 0) + (float) $p['GP'];
            if ($pa === 'LD') {
                $out[$no]['LDqty'] = ($out[$no]['LDqty'] ?? 0) + (float) $p['MENGE'];
            }
            if ($pa === 'F1') {
                $out[$no]['minutes']  = ($out[$no]['minutes'] ?? 0) + (float) $p['MENGE'];
                $out[$no]['discount'] = max($out[$no]['discount'] ?? 0, (float) $p['RABATT']);
                $out[$no]['ep']       = max($out[$no]['ep'] ?? 0, (float) $p['EP']);
            }
        }

        return $out;
    }

    /**
     * Landegebühr-Positionen (PA LD) mit Preis je Landung > 0, je Flugnummer: Platz (LANDUNGAUS), Preis netto, Anzahl.
     *
     * @return array<int, list<array{airport: string, ep: float, qty: float}>>
     */
    public function landingPositions(): array
    {
        $out = [];
        foreach ((new DbfReader($this->dir . '/daten/rechposi.DBF'))->rows(['FLUGNR', 'PA', 'MENGE', 'EP', 'LANDUNGAUS']) as $p) {
            $no = (int) $p['FLUGNR'];
            if (!$no || trim((string) $p['PA']) !== 'LD' || (float) $p['EP'] <= 0) {
                continue;
            }
            $out[$no][] = ['airport' => strtoupper(trim((string) $p['LANDUNGAUS'])), 'ep' => (float) $p['EP'], 'qty' => (float) $p['MENGE']];
        }

        return $out;
    }

    /**
     * Fluglehrer des Altsystems (daten/lehrer.DBF): Kürzel => Name, Vorname, Kundennummer.
     *
     * @return array<string, array{lastname: string, firstname: string, customer: string, rank: int, deleted: bool}>
     */
    public function instructors(): array
    {
        $out = [];
        // Auch gelöschte Lehrer (frühere Fluglehrer); ein aktiver Satz und Sätze mit Kundennummer gehen vor.
        foreach ((new DbfReader($this->dir . '/daten/lehrer.DBF'))->rows(['LEHRER', 'NAME', 'VORNAME', 'KNR'], true) as $r) {
            $code = strtoupper(trim((string) $r['LEHRER']));
            if ($code === '') {
                continue;
            }
            [$last, $first] = [trim((string) $r['NAME']), trim((string) $r['VORNAME'])];
            if (str_contains($last, ',')) {                           // „Barthel, Thorsten" im Nachnamen
                [$last, $rest] = array_map('trim', explode(',', $last, 2));
                $first = $first !== '' ? $first : $rest;
            } elseif ($last === '' && str_contains($first, ' ')) {    // „Hans Biedert" im Vornamen
                [$first, $last] = array_map('trim', explode(' ', $first, 2));
            } elseif ($first !== '' && str_ends_with($first, ' ' . $last)) {  // „Thorsten Barthel" im Vornamen
                $first = trim(substr($first, 0, -strlen($last) - 1));
            }
            $rank = ($r['_deleted'] ? 0 : 2) + (trim((string) $r['KNR']) !== '' ? 1 : 0);
            if (!isset($out[$code]) || $rank > $out[$code]['rank']) {
                $out[$code] = ['lastname' => $last, 'firstname' => $first, 'customer' => trim((string) $r['KNR']), 'rank' => $rank, 'deleted' => (bool) $r['_deleted']];
            }
        }

        return $out;
    }

    /** Liefert je Kundennummer den Namens-Vergleichsschlüssel aus piloten.DBF (Vor- und Nachname, siehe CustomerProposal). */
    public function customerNames(): array
    {
        $out = [];
        foreach ((new DbfReader($this->dir . '/daten/piloten.DBF'))->rows(['KUNDENNR', 'NAME', 'VORNAME']) as $r) {
            $knr = trim((string) $r['KUNDENNR']);
            if ($knr !== '') {
                $out[$knr] = CustomerProposal::nameKey((string) $r['VORNAME'], (string) $r['NAME']);
            }
        }

        return $out;
    }

    /** Wandelt ein dBASE-Datum (JJJJMMTT) in JJJJ-MM-TT; ungültige Daten werden zu ''. */
    public static function date(string $d): string
    {
        $d = trim($d);
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m) || (int) $m[1] < 2000 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** Wandelt „H:MM" bzw. „HH:MM" in Minuten; sonst null. */
    public static function minutes(string $t): ?int
    {
        return preg_match('/^(\d{1,2}):(\d{2})$/', trim($t), $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
    }
}
