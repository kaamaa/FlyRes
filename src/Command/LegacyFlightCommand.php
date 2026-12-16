<?php

namespace App\Command;

use App\Legacy\FlightImporter;
use App\Legacy\FlightSource;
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
 * Übernahme der Altsystem-Flüge (Stufe 2e) mit Abgleich gegen die alten Rechnungen:
 *   Probelauf:  php bin/console app:altsystem:fluege 1 --quelle=/pfad/zum/altsystem
 *               → zählt, vergleicht und schreibt var/altsystem-import/fluege-1.md – ändert nichts
 *   Übernahme:  … --uebernehmen  (zeigt die Ziel-Datenbank und fragt nach; wiederholbar)
 */
#[AsCommand(name: 'app:altsystem:fluege', description: 'Altsystem-Flüge übernehmen (oder Probelauf) und mit den alten Rechnungen abgleichen')]
final class LegacyFlightCommand extends Command
{
    /** Stellt den Befehl mit Importer, Datenbank und Projektpfad bereit. */
    public function __construct(
        private readonly FlightImporter $importer,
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
            ->addOption('quelle', null, InputOption::VALUE_REQUIRED, 'Altsystem-Verzeichnis (mit Unterordner daten/)')
            ->addOption('ab', null, InputOption::VALUE_REQUIRED, 'Nur Flüge ab diesem Tag (JJJJ-MM-TT)', '2013-01-01')
            ->addOption('vergleich-ab', null, InputOption::VALUE_REQUIRED, 'Abgleich mit den Rechnungen ab diesem Tag', '2026-01-01')
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'In die Datenbank schreiben (sonst nur Probelauf)')
            ->addOption('ja', null, InputOption::VALUE_NONE, 'Ohne Rückfrage übernehmen')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Wird als „geändert von" eingetragen', 'altsystem-import');
    }

    /** Führt Probelauf oder Übernahme aus und schreibt den Bericht. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $cid   = (int) $input->getArgument('mandant');
        $src   = rtrim((string) $input->getOption('quelle'), '/');
        $write = (bool) $input->getOption('uebernehmen');
        if ($src === '' || !is_file($src . '/daten/flugbuch.DBF')) {
            $io->error('Bitte mit --quelle das Altsystem-Verzeichnis angeben (mit daten/flugbuch.DBF).');

            return Command::FAILURE;
        }
        $from = (string) $input->getOption('ab');
        $cmp  = (string) $input->getOption('vergleich-ab');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $cmp)) {
            $io->error('--ab und --vergleich-ab bitte als JJJJ-MM-TT.');

            return Command::FAILURE;
        }
        if ($write) {
            $p = $this->db->getParams();
            $io->writeln(sprintf('Ziel-Datenbank: <info>%s</info> auf <info>%s</info>, Mandant %d, Flüge ab %s', $p['dbname'] ?? '?', $p['host'] ?? '?', $cid, $from));
            if (!$input->getOption('ja') && !$io->confirm('Jetzt übernehmen? (wiederholbar, bereits übernommene werden aktualisiert)', false)) {
                $io->warning('Abgebrochen – nichts geändert.');

                return Command::FAILURE;
            }
        }

        $res  = $this->importer->run($cid, new FlightSource($src), $from, $cmp, $write, (string) $input->getOption('benutzer'));
        $file = $this->projectDir . "/var/altsystem-import/fluege-{$cid}.md";
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, self::report($res));

        $io->success([($write ? 'Übernahme' : 'Probelauf (nichts geändert)') . ' fertig.', 'Bericht: ' . $file]);
        $io->listing(array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($res['stats']), $res['stats']));

        return Command::SUCCESS;
    }

    /** Baut den Bericht (Markdown). Enthält Flugnummern, Daten und Kennungen, aber keine Namen von Piloten. */
    private static function report(array $r): string
    {
        $eur = static fn (?float $v) => $v === null ? '–' : number_format($v, 2, ',', '.') . ' €';
        $md  = "# Altsystem-Flüge – " . ($r['write'] ? 'Übernahme' : 'Probelauf') . "\n\nStand: " . date('d.m.Y H:i') . " · Flüge ab {$r['from']} · Abgleich ab {$r['compareFrom']}\n\n";
        $md .= "## Zahlen\n\n| | Anzahl |\n|---|---|\n";
        foreach ($r['stats'] as $k => $v) {
            $md .= "| {$k} | {$v} |\n";
        }
        foreach ($r['skip'] as $k => $v) {
            $md .= "| nicht übernommen: {$k} | {$v} |\n";
        }
        $md .= "| nicht übernommen: Kunde ohne FlyRes-Konto | {$r['unknown']['Kunde']} |\n";
        foreach (['Flugzeug' => 'Flugzeug nicht in FlyRes', 'Flugart' => 'Flugart nicht in FlyRes', 'Lehrer' => 'Lehrer-Kürzel ohne Konto (Flug ohne Lehrer übernommen)'] as $k => $label) {
            if ($r['unknown'][$k]) {
                arsort($r['unknown'][$k]);
                $md .= "| {$label} | " . implode(', ', array_map(static fn ($c, $n) => "{$c} ({$n})", array_keys($r['unknown'][$k]), $r['unknown'][$k])) . " |\n";
            }
        }

        $md .= "\n## Lehrer-Zuordnung\n\n| Kürzel | Name | Zuordnung |\n|---|---|---|\n";
        foreach ($r['instructors'] as $i) {
            $md .= "| {$i['code']} | {$i['name']} | {$i['how']} |\n";
        }

        $c = $r['compare'];
        $md .= "\n## Abgleich mit den Rechnungen ({$c['n']} abgerechnete Flüge ab {$r['compareFrom']})\n";
        foreach (['price' => 'Flugzeug + Lehrer (netto): FlyRes-Preise gegen Rechnung', 'fee' => 'Landegebühr (netto): FlyRes-Regel gegen Rechnung',
                  'block' => 'Blockzeit: FlyRes-Rollzeitregel gegen Altsystem'] as $k => $title) {
            $b   = $c[$k];
            $md .= "\n### {$title}\n\nGleich (±2 Cent bzw. Minute): **" . ($b['ok'] ?? 0) . "**\n\n";
            if (!empty($b['diff'])) {
                uasort($b['diff'], static fn ($x, $y) => $y['n'] <=> $x['n']);
                $md .= "| Ursache | Flüge | Summe Abweichung | Beispiele (Flugnr., Datum, Kennung, Art: FlyRes / Altsystem) |\n|---|---|---|---|\n";
                foreach ($b['diff'] as $why => $d) {
                    $ex = array_map(static fn ($e) => sprintf('%d %s %s %s: %s / %s%s', $e['no'], $e['date'], $e['aircraft'], $e['type'],
                        $k === 'block' ? $e['flyres'] : $eur($e['flyres']), $k === 'block' ? $e['legacy'] : $eur($e['legacy']),
                        isset($e['arr']) ? " ({$e['arr']}, {$e['landings']} Ldg.)" : ''), $d['examples']);
                    $sum = $k === 'block' ? sprintf('%+d Min.', $d['sum']) : $eur($d['sum']);
                    $md .= "| {$why} | {$d['n']} | {$sum} | " . implode('<br>', $ex) . " |\n";
                }
            }
        }
        if ($c['both']) {
            $md .= "\n### In FlyRes erfasst und im Altsystem vorhanden (" . count($c['both']) . ") – nicht übernommen\n\n| Flugnr. | Datum | Kennung | Altsystem | FlyRes |\n|---|---|---|---|---|\n";
            foreach (array_slice($c['both'], 0, 200) as $e) {
                $md .= "| {$e['no']} | {$e['date']} | {$e['aircraft']} | {$e['legacy']} | {$e['flyres']} |\n";
            }
        }

        return $md;
    }
}
