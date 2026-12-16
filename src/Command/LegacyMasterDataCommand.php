<?php

namespace App\Command;

use App\Billing\MasterData;
use App\Legacy\MasterDataImporter;
use App\Legacy\MasterDataProposal;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Übernahme der Abrechnungs-Stammdaten aus dem Altsystem in zwei Schritten:
 *   1. Vorschlag:   php bin/console app:altsystem:stammdaten 1 --quelle=/pfad/zum/altsystem
 *      → var/altsystem-import/stammdaten-1.json (Daten) und .md (Bericht zum Prüfen)
 *   2. Übernahme:   php bin/console app:altsystem:stammdaten 1 --uebernehmen
 *      → liest die JSON-Datei, zeigt Ziel-Datenbank, fragt nach und übernimmt (wiederholbar).
 */
#[AsCommand(name: 'app:altsystem:stammdaten', description: 'Altsystem-Stammdaten (Preise, Flugarten, Artikel, Landegebuehren) als Vorschlag ausgeben oder uebernehmen')]
final class LegacyMasterDataCommand extends Command
{
    /** Stellt den Befehl mit Datenzugriff, Importer und Projektpfad bereit. */
    public function __construct(
        private readonly MasterData $data,
        private readonly MasterDataImporter $importer,
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    /** Beschreibt Argumente und Optionen. */
    protected function configure(): void
    {
        $this
            ->addArgument('mandant', InputArgument::REQUIRED, 'Mandanten-ID (clientid), z. B. 1')
            ->addOption('quelle', null, InputOption::VALUE_REQUIRED, 'Altsystem-Verzeichnis (mit flugart.DBF und daten/) – fuer den Vorschlag')
            ->addOption('datei', null, InputOption::VALUE_REQUIRED, 'Vorschlagsdatei (Standard: var/altsystem-import/stammdaten-<mandant>.json)')
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'Vorschlag aus der Datei in die Datenbank uebernehmen')
            ->addOption('ja', null, InputOption::VALUE_NONE, 'Ohne Rueckfrage uebernehmen')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Wird als "angelegt von" eingetragen', 'altsystem-import');
    }

    /** Erstellt den Vorschlag oder übernimmt ihn. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io  = new SymfonyStyle($input, $output);
        $cid = (int) $input->getArgument('mandant');
        $file = $input->getOption('datei') ?: $this->projectDir . "/var/altsystem-import/stammdaten-{$cid}.json";
        $aircraft = $this->data->aircraft($cid);
        if (!$aircraft) {
            $io->error("Mandant {$cid} hat keine Flugzeuge – falsche Mandanten-ID?");

            return Command::FAILURE;
        }

        if ($input->getOption('uebernehmen')) {
            return $this->apply($io, $cid, $file, (bool) $input->getOption('ja'), (string) $input->getOption('benutzer'));
        }

        $src = rtrim((string) $input->getOption('quelle'), '/');
        if ($src === '' || !is_file($src . '/flugart.DBF') || !is_dir($src . '/daten')) {
            $io->error('Bitte mit --quelle das Altsystem-Verzeichnis angeben (mit flugart.DBF und Unterordner daten/).');

            return Command::FAILURE;
        }
        $ids = $mtow = [];
        foreach ($aircraft as $a) {
            $k = strtoupper(preg_replace('/^D-/i', '', (string) $a->getKennung()));
            $ids[$k]  = $a->getId();
            $mtow[$k] = $a->getMtowKg();
        }
        $inactive = array_map(static fn ($k) => strtoupper(preg_replace('/^D-/i', '', (string) $k)), $this->data->inactiveAircraftKennungen($cid));
        $p = (new MasterDataProposal($src, $ids, $mtow, $inactive))->build();
        $p['meta']['mandant'] = $cid;

        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $md = preg_replace('/\.json$/', '', $file) . '.md';
        file_put_contents($md, self::report($p));

        $io->success([
            'Vorschlag erstellt.',
            'Bericht zum Prüfen: ' . $md,
            'Daten:              ' . $file,
            'Übernehmen mit:     php bin/console app:altsystem:stammdaten ' . $cid . ' --uebernehmen',
        ]);
        $io->listing(self::counts($p));

        return Command::SUCCESS;
    }

    /** Übernimmt die Vorschlagsdatei nach Rückfrage (zeigt Datenbank-Host und -Name). */
    private function apply(SymfonyStyle $io, int $cid, string $file, bool $yes, string $user): int
    {
        if (!is_file($file)) {
            $io->error("Keine Vorschlagsdatei {$file} – zuerst ohne --uebernehmen ausführen.");

            return Command::FAILURE;
        }
        $p = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if ((int) ($p['meta']['mandant'] ?? 0) !== $cid) {
            $io->error('Die Vorschlagsdatei gehört zu Mandant ' . ($p['meta']['mandant'] ?? '?') . ', nicht zu ' . $cid . '.');

            return Command::FAILURE;
        }
        $params = $this->db->getParams();
        $io->writeln(sprintf('Ziel-Datenbank: <info>%s</info> auf <info>%s</info>, Mandant %d', $params['dbname'] ?? '?', $params['host'] ?? '?', $cid));
        $io->listing(self::counts($p));
        if (!$yes && !$io->confirm('Jetzt übernehmen? (Vorhandenes bleibt unverändert)', false)) {
            $io->warning('Abgebrochen – nichts geändert.');

            return Command::FAILURE;
        }

        $stats = $this->importer->import($cid, $p, $user);
        $rows = [];
        foreach ($stats as $area => [$new, $skip]) {
            $rows[] = [$area, $new, $skip];
        }
        $io->table(['Bereich', 'neu', 'schon vorhanden'], $rows);
        $io->success('Übernommen.');

        return Command::SUCCESS;
    }

    /** @return list<string> Anzahl je Bereich als lesbare Zeilen */
    private static function counts(array $p): array
    {
        $prices = array_sum(array_map(static fn ($a) => count($a['prices']), $p['articles']));

        return [
            count($p['flightTypes']) . ' Flugarten',
            count($p['taxiRules']) . ' Rollzeit-Regeln',
            count($p['aircraftRates']) . ' Flugzeugpreise (Stufen mit „gültig ab")',
            count($p['aircraft']) . ' Flugzeuge mit MTOW',
            count($p['instructorRates']) . ' Lehrerpreis',
            count($p['articles']) . " Artikel mit {$prices} Preisen",
            count($p['landingFees']) . ' Landegebühr-Regeln',
            count($p['warnings']) . ' Hinweise',
        ];
    }

    /** Erstellt den lesbaren Bericht (Markdown) zum Vorschlag. */
    public static function report(array $p): string
    {
        $eur = static fn (string $v, int $d = 2) => number_format((float) $v, $d, ',', '.');
        $kind = static fn (?string $k) => ['school' => 'Schule', 'charter' => 'Charter', 'none' => 'Pauschale'][$k ?? ''] ?? 'beide';
        $days = static fn (string $d) => ['1234567' => 'täglich', '12345' => 'Mo–Fr', '67' => 'Sa, So'][$d] ?? $d;
        $date = static fn (string $d) => (new \DateTimeImmutable($d))->format('d.m.Y');

        $o = ["# Altsystem-Übernahme Stammdaten – Vorschlag", '', 'Erstellt ' . $p['meta']['erstellt'] . ', Mandant ' . ($p['meta']['mandant'] ?? '?') . '.', ''];
        $o[] = '## Hinweise';
        foreach ($p['warnings'] as $w) {
            $o[] = "- {$w}";
        }
        $o[] = '';
        $o[] = '## Flugarten';
        $o[] = '| Kürzel | Name | Preisart | mit Lehrer | ohne Landegebühr | Hinweis |';
        $o[] = '|---|---|---|---|---|---|';
        foreach ($p['flightTypes'] as $f) {
            $o[] = "| {$f['code']} | {$f['name']} | {$kind($f['rateKind'])} | " . ($f['withInstructor'] ? 'ja' : '') . ' | ' . ($f['noLandingFee'] ? 'ja' : '') . ' | ' . ($f['hinweis'] ?? '') . ' |';
        }
        $o[] = '';
        $o[] = '## Rollzeit (Minuten vor Start / nach Landung)';
        $o[] = '| gültig ab | vor Start | nach Landung | Flüge im ersten Monat |';
        $o[] = '|---|---|---|---|';
        foreach ($p['taxiRules'] as $t) {
            $o[] = "| {$date($t['validFrom'])} | {$t['before']} | {$t['after']} | {$t['fluege']} |";
        }
        $o[] = '';
        $o[] = '## Flugzeugpreise (netto je Minute, Blockzeit)';
        $o[] = '| Flugzeug | Art | gültig ab | €/Min | €/Std | Quelle | Positionen | Abweichungen |';
        $o[] = '|---|---|---|---|---|---|---|---|';
        foreach ($p['aircraftRates'] as $r) {
            $o[] = "| D-{$r['kennung']} | {$kind($r['rateKind'])} | {$date($r['validFrom'])} | {$eur($r['pricePerMin'], 5)} | {$eur((string) ((float) $r['pricePerMin'] * 60))} | {$r['quelle']} | {$r['positionen']} | {$r['abweichungen']} |";
        }
        $o[] = '';
        $o[] = '## MTOW (nur wo in FlyRes noch leer)';
        $o[] = implode(', ', array_map(static fn ($a) => "D-{$a['kennung']} {$a['mtowKg']} kg", $p['aircraft'])) ?: '–';
        $o[] = '';
        $o[] = '## Lehrer';
        foreach ($p['instructorRates'] as $r) {
            $o[] = "- alle Lehrer ab {$date($r['validFrom'])}: {$eur($r['pricePerMin'])} €/Min – {$r['hinweis']}";
        }
        $o[] = '';
        $o[] = '## Artikel (Preise netto)';
        $o[] = '| Kürzel | Name | Einheit | aktiv | Verkäufe | Preise (gültig ab: netto, MwSt) |';
        $o[] = '|---|---|---|---|---|---|';
        foreach ($p['articles'] as $a) {
            $pr = implode('<br>', array_map(static fn ($x) => $date($x['validFrom']) . ': ' . $eur($x['priceNet']) . ' € (' . $eur($x['vat'], 0) . ' %)' . ($x['quelle'] === 'Altsystem aktuell' ? ' *Stamm*' : ''), $a['prices']));
            $o[] = '| ' . str_replace('|', '/', $a['code']) . ' | ' . str_replace('|', '/', $a['name']) . " | {$a['unit']} | " . ($a['active'] ? 'ja' : 'nein') . " | {$a['verkaeufe']} | {$pr} |";
        }
        $o[] = '';
        $o[] = '## Landegebühren (netto je Landung, gültig ab 01.01.2026)';
        $o[] = '| Platz | Flugzeug | Art | Tage | € netto |';
        $o[] = '|---|---|---|---|---|';
        foreach ($p['landingFees'] as $r) {
            $o[] = "| {$r['icao']} | " . ($r['kennung'] ? "D-{$r['kennung']}" : "alle ({$r['flugzeuge']} im Altsystem)") . " | {$kind($r['rateKind'])} | {$days($r['weekdays'])} | {$eur($r['price'])} |";
        }

        return implode("\n", $o) . "\n";
    }
}
