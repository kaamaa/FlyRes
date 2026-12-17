<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Schreibt die Abrechnungs-Stammdaten eines Mandanten aus der lokalen Datenbank als SQL-Skript, das auf
 * Produktion eingespielt wird (statt die Altsystem-Importe dort laufen zu lassen).
 *
 * Das Skript läuft in einer Transaktion und bricht mit "Duplicate entry 'STOP: …'" ab, bevor etwas
 * geschrieben ist, wenn das Ziel nicht passt: Abrechnungstabellen nicht leer, Flugzeug oder bestehendes
 * Konto mit anderer ID/Kennung, oder Benutzername eines neuen Kontos schon vergeben. Bestehende Konten
 * und Flugzeuge behalten ihre IDs (lokale DB ist eine Prod-Kopie), neue Konten ohne Login bekommen auf
 * Produktion neue IDs und werden über den Benutzernamen verknüpft.
 *
 * Die Datei enthält Personendaten und gehört nie ins Repo (Vorgabe: var/altsystem-import/).
 */
#[AsCommand(name: 'app:abrechnung:sql-export', description: 'Abrechnungs-Stammdaten eines Mandanten als SQL-Skript fuer Produktion exportieren')]
final class BillingSqlExportCommand extends Command
{
    /** Tabellen in Einfüge-Reihenfolge (Verweise zuerst); Schlüssel = Primärschlüssel. */
    private const TABLES = [
        'fres_client_billing'   => 'clientid',
        'fres_price_group'      => 'id',
        'fres_flight_type'      => 'id',
        'fres_aircraft_rate'    => 'id',
        'fres_instructor_rate'  => 'id',
        'fres_taxi_rule'        => 'id',
        'fres_landing_fee_rule' => 'id',
        'fres_article'          => 'id',
        'fres_article_price'    => 'id',
        'fres_account_billing'  => 'account_id',
    ];

    /** Bekommt die Datenbankverbindung. */
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    /** Legt Mandant, Zieldatei und die Grenze für neue Konten fest. */
    protected function configure(): void
    {
        $this->addArgument('mandant', InputArgument::REQUIRED, 'Mandanten-ID')
            ->addOption('ziel', null, InputOption::VALUE_REQUIRED, 'Zieldatei (Vorgabe var/altsystem-import/abrechnung-stammdaten-<mandant>.sql)')
            ->addOption('neu-ab', null, InputOption::VALUE_REQUIRED, 'Konten ab dieser ID gelten als lokal neu angelegt (Vorgabe: erste ID eines Kontos "kunde-…" ohne Passwort)');
    }

    /** Liest die Daten, prüft sie und schreibt das Skript. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io  = new SymfonyStyle($input, $output);
        $cid = (int) $input->getArgument('mandant');
        $file = (string) ($input->getOption('ziel') ?: sprintf('%s/var/altsystem-import/abrechnung-stammdaten-%d.sql', dirname(__DIR__, 2), $cid));

        $rows = [];
        foreach (array_keys(self::TABLES) as $t) {
            $rows[$t] = $this->db->fetchAllAssociative("SELECT * FROM {$t} WHERE clientid = ? ORDER BY " . self::TABLES[$t], [$cid]);
        }
        foreach ($rows['fres_flight_type'] as $r) {
            if ($r['flight_purpose_id'] !== null) {
                $io->error('Flugarten mit Flugzweck-Verweis werden noch nicht unterstützt.');

                return Command::FAILURE;
            }
        }

        // Konten: bestehende (auf Prod vorhanden) und lokal neu angelegte
        $newFrom = $input->getOption('neu-ab') !== null ? (int) $input->getOption('neu-ab') : (int) $this->db->fetchOne(
            "SELECT MIN(id) FROM fres_accounts WHERE clientid = ? AND username LIKE 'kunde-%' AND password IS NULL", [$cid]);
        $accIds = array_merge(
            array_column($rows['fres_account_billing'], 'account_id'),
            array_filter(array_column($rows['fres_instructor_rate'], 'instructor_account_id')),
            array_filter(array_column($rows['fres_instructor_rate'], 'pilot_account_id')),
        );
        $accounts = [];
        if ($accIds) {
            foreach ($this->db->fetchAllAssociative('SELECT * FROM fres_accounts WHERE clientid = ? AND id IN ('
                . implode(',', array_map('intval', $accIds)) . ') ORDER BY id', [$cid]) as $a) {
                $accounts[(int) $a['id']] = $a;
            }
        }
        $existing = $new = [];
        foreach ($accounts as $id => $a) {
            if ($newFrom > 0 && $id >= $newFrom) {
                $new[$id] = $a;
            } else {
                $existing[$id] = $a;
            }
        }
        $aircraft = $this->db->fetchAllAssociative('SELECT id, kennung, mtow_kg, noise_class FROM fres_aircraft WHERE clientid = ? ORDER BY id', [$cid]);

        $sql = $this->script($cid, $rows, $existing, $new, $aircraft);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0770, true);
        }
        file_put_contents($file, $sql);

        $io->table(['Tabelle', 'Zeilen'], array_merge(
            array_map(fn ($t) => [$t, count($rows[$t])], array_keys(self::TABLES)),
            [['fres_accounts (neu, ohne Login)', count($new)], ['fres_accounts (bestehend, geprüft)', count($existing)], ['fres_aircraft (Gewicht/Lärmklasse)', count($aircraft)]],
        ));
        $io->success("Skript geschrieben: {$file} (enthält Personendaten – nicht ins Repo).");

        return Command::SUCCESS;
    }

    /** Baut das komplette Skript: Kopf, Prüfungen, Einfügen, Kontrollausgabe. */
    private function script(int $cid, array $rows, array $existing, array $new, array $aircraft): string
    {
        $out = [];
        $out[] = sprintf("-- Abrechnungs-Stammdaten Mandant %d – erzeugt %s aus der lokalen Datenbank (app:abrechnung:sql-export).", $cid, date('Y-m-d H:i'));
        $out[] = '-- Voraussetzung: sql/2026-12-abrechnung-stammdaten.sql ist gelaufen. Vorher Backup!';
        $out[] = "-- Bricht mit \"Duplicate entry 'STOP: …'\" ab, bevor etwas geschrieben ist, wenn das Ziel nicht passt.";
        $out[] = '-- ENTHÄLT PERSONENDATEN – nicht weitergeben, nach dem Einspielen löschen.';
        $out[] = '';
        $out[] = 'SET NAMES utf8mb4;';
        $out[] = 'START TRANSACTION;';
        $out[] = 'DROP TEMPORARY TABLE IF EXISTS _stop;';
        $out[] = 'CREATE TEMPORARY TABLE _stop (k VARCHAR(190) PRIMARY KEY);';
        $out[] = '';
        $out[] = '-- Prüfung 1: Abrechnungstabellen sind leer (IDs werden übernommen)';
        foreach (array_keys(self::TABLES) as $t) {
            $out[] = $this->stop("{$t} ist nicht leer", "EXISTS (SELECT 1 FROM {$t})");
        }
        $out[] = '';
        $out[] = '-- Prüfung 2: Flugzeuge haben dieselbe ID und Kennung';
        foreach ($aircraft as $a) {
            $out[] = $this->stop("Flugzeug {$a['kennung']} (#{$a['id']}) fehlt", sprintf(
                'NOT EXISTS (SELECT 1 FROM fres_aircraft WHERE id = %d AND clientid = %d AND kennung = %s)', $a['id'], $cid, $this->db->quote($a['kennung'])));
        }
        $out[] = '';
        $out[] = sprintf('-- Prüfung 3: %d bestehende Konten mit derselben ID und demselben Benutzernamen', count($existing));
        if ($existing) {
            $pairs = implode(',', array_map(fn ($a) => sprintf('(%d,%s)', $a['id'], $this->db->quote($a['username'])), $existing));
            $out[] = $this->stop('bestehende Konten passen nicht', sprintf(
                '(SELECT COUNT(*) FROM fres_accounts WHERE clientid = %d AND (id, username) IN (%s)) <> %d', $cid, $pairs, count($existing)));
        }
        $out[] = sprintf('-- Prüfung 4: Benutzernamen der %d neuen Konten sind frei', count($new));
        if ($new) {
            $names = implode(',', array_map(fn ($a) => $this->db->quote($a['username']), $new));
            $out[] = $this->stop('Benutzername eines neuen Kontos ist schon vergeben', sprintf(
                'EXISTS (SELECT 1 FROM fres_accounts WHERE clientid = %d AND username IN (%s))', $cid, $names));
        }
        $out[] = '';

        if ($new) {
            $out[] = '-- Neue Konten ohne Login (gesperrt, ohne Passwort)';
            foreach ($new as $a) {
                unset($a['id']);
                $out[] = $this->insert('fres_accounts', $a);
            }
            $out[] = '';
        }

        $out[] = '-- Flugzeuge: Gewicht und Lärmklasse';
        foreach ($aircraft as $a) {
            $out[] = sprintf('UPDATE fres_aircraft SET mtow_kg = %s, noise_class = %s WHERE id = %d AND clientid = %d;',
                $this->val($a['mtow_kg']), $this->val($a['noise_class']), $a['id'], $cid);
        }
        $out[] = '';

        foreach (array_keys(self::TABLES) as $t) {
            $out[] = sprintf('-- %s (%d)', $t, count($rows[$t]));
            foreach ($rows[$t] as $r) {
                $raw = [];
                if ($t === 'fres_account_billing' && isset($new[(int) $r['account_id']])) {
                    $raw['account_id'] = $this->accountRef($cid, $new[(int) $r['account_id']]['username']);
                }
                if ($t === 'fres_instructor_rate' && $r['instructor_account_id'] !== null && isset($new[(int) $r['instructor_account_id']])) {
                    $raw['instructor_account_id'] = $this->accountRef($cid, $new[(int) $r['instructor_account_id']]['username']);
                }
                if ($t === 'fres_instructor_rate' && ($r['pilot_account_id'] ?? null) !== null && isset($new[(int) $r['pilot_account_id']])) {
                    $raw['pilot_account_id'] = $this->accountRef($cid, $new[(int) $r['pilot_account_id']]['username']);
                }
                $out[] = $this->insert($t, $r, $raw);
            }
            $out[] = '';
        }

        $out[] = 'DROP TEMPORARY TABLE _stop;';
        $out[] = 'COMMIT;';
        $out[] = '';
        $out[] = '-- Kontrolle: muss den Zahlen des Exports entsprechen';
        $checks = [];
        foreach (array_keys(self::TABLES) as $t) {
            $checks[] = sprintf("SELECT '%s' AS tabelle, COUNT(*) AS zeilen, %d AS erwartet FROM %s WHERE clientid = %d", $t, count($rows[$t]), $t, $cid);
        }
        $out[] = implode("\nUNION ALL ", $checks) . ';';

        return implode("\n", $out) . "\n";
    }

    /** Liefert eine Prüfzeile, die bei erfüllter Bedingung mit "Duplicate entry 'STOP: …'" abbricht. */
    private function stop(string $msg, string $cond): string
    {
        $k = $this->db->quote('STOP: ' . $msg);

        return "INSERT INTO _stop SELECT {$k} FROM DUAL WHERE {$cond} UNION ALL SELECT {$k} FROM DUAL WHERE {$cond};";
    }

    /** Liefert eine INSERT-Zeile; $raw ersetzt einzelne Werte durch SQL-Ausdrücke. */
    private function insert(string $table, array $row, array $raw = []): string
    {
        $vals = [];
        foreach ($row as $col => $v) {
            $vals[] = $raw[$col] ?? $this->val($v);
        }

        $cols = array_map(static fn ($c) => '`' . $c . '`', array_keys($row));

        return sprintf('INSERT INTO %s (%s) VALUES (%s);', $table, implode(', ', $cols), implode(', ', $vals));
    }

    /** Liefert die Konto-ID eines neuen Kontos auf Produktion als Unterabfrage über den Benutzernamen. */
    private function accountRef(int $cid, string $username): string
    {
        return sprintf('(SELECT id FROM fres_accounts WHERE clientid = %d AND username = %s)', $cid, $this->db->quote($username));
    }

    /** Liefert einen Wert als SQL-Literal (NULL, Zahl oder Zeichenkette). */
    private function val(mixed $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }

        return $this->db->quote((string) $v);
    }
}
