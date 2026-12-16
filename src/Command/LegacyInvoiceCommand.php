<?php

namespace App\Command;

use App\Legacy\FlightImporter;
use App\Legacy\FlightSource;
use App\Legacy\InvoiceImporter;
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
 * Übernahme der Altsystem-Belege mit PDF/XML ins Rechnungsarchiv:
 *   Probelauf:  php bin/console app:altsystem:rechnungen 1 --quelle=/pfad/zum/altsystem
 *               → zählt und schreibt var/altsystem-import/rechnungen-1.md – ändert nichts
 *   Übernahme:  … --uebernehmen  (zeigt die Ziel-Datenbank und fragt nach; wiederholbar)
 * Die Dateien landen im lokalen Rechnungsarchiv (var/invoices) dieses Rechners – für Produktion danach
 * var/invoices/<mandant>/ hochladen (oder erst hochladen, dann gegen Produktion laufen lassen).
 */
#[AsCommand(name: 'app:altsystem:rechnungen', description: 'Altsystem-Belege mit PDF/XML übernehmen (oder Probelauf)')]
final class LegacyInvoiceCommand extends Command
{
    /** Stellt den Befehl mit Importern, Datenbank und Projektpfad bereit. */
    public function __construct(
        private readonly InvoiceImporter $importer,
        private readonly FlightImporter $flights,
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
            ->addOption('quelle', null, InputOption::VALUE_REQUIRED, 'Altsystem-Verzeichnis (mit daten/, RECHNUNGSARCHIV/, MAIL2SEND/, OUTBOUND/)')
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'In Datenbank und Rechnungsarchiv schreiben (sonst nur Probelauf)')
            ->addOption('ja', null, InputOption::VALUE_NONE, 'Ohne Rückfrage übernehmen')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Wird als „angelegt/geändert von" eingetragen', 'altsystem-import');
    }

    /** Führt Probelauf oder Übernahme aus und schreibt den Bericht. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $cid   = (int) $input->getArgument('mandant');
        $src   = rtrim((string) $input->getOption('quelle'), '/');
        $write = (bool) $input->getOption('uebernehmen');
        if ($src === '' || !is_file($src . '/daten/rechkopf.DBF')) {
            $io->error('Bitte mit --quelle das Altsystem-Verzeichnis angeben (mit daten/rechkopf.DBF).');

            return Command::FAILURE;
        }
        if ($write) {
            $p = $this->db->getParams();
            $io->writeln(sprintf('Ziel-Datenbank: <info>%s</info> auf <info>%s</info>, Mandant %d; Dateien nach <info>%s</info>',
                $p['dbname'] ?? '?', $p['host'] ?? '?', $cid, $this->projectDir . '/var/invoices'));
            if (!$input->getOption('ja') && !$io->confirm('Jetzt übernehmen? (wiederholbar)', false)) {
                $io->warning('Abgebrochen – nichts geändert.');

                return Command::FAILURE;
            }
        }
        [$customers] = $this->flights->customerMap($cid, new FlightSource($src),
            FlightImporter::customerHints($this->projectDir . "/var/altsystem-import/kunden-{$cid}.json"));
        $res = $this->importer->run($cid, $src, $write, (string) $input->getOption('benutzer'), $customers,
            static function (int $n) use ($output): void {
                if ($output->isVerbose()) {
                    $output->writeln("… {$n} Belege");
                }
            });

        $file = $this->projectDir . "/var/altsystem-import/rechnungen-{$cid}.md";
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, self::report($res));
        $io->success([($write ? 'Übernahme' : 'Probelauf (nichts geändert)') . ' fertig.', 'Bericht: ' . $file]);
        $io->listing(array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($res['stats']), $res['stats']));
        $io->text(sprintf('Dateien im Archiv: %.1f MB', $res['bytes'] / 1048576));

        return $res['conflicts'] ? Command::FAILURE : Command::SUCCESS;
    }

    /** Baut den Bericht (Markdown) – Kundennummern und Belegnummern, keine Namen. */
    private static function report(array $r): string
    {
        $md = '# Altsystem-Belege – ' . ($r['write'] ? 'Übernahme' : 'Probelauf') . "\n\nStand: " . date('d.m.Y H:i') . "\n\n## Zahlen\n\n| | Anzahl |\n|---|---|\n";
        foreach ($r['stats'] as $k => $v) {
            $md .= "| {$k} | {$v} |\n";
        }
        $md .= sprintf("| Dateien zusammen | %.1f MB |\n", $r['bytes'] / 1048576);
        $types = array_keys(\App\Entity\Billing\Invoice::TYPES);
        $md .= "\n## Je Jahr\n\n| Jahr | " . implode(' | ', $types) . " | Summe brutto |\n|---|" . str_repeat('---|', count($types) + 1) . "\n";
        foreach ($r['years'] as $y => $v) {
            $md .= "| {$y} | " . implode(' | ', array_map(static fn ($t) => $v[$t] ?? 0, $types)) . ' | '
                . number_format($v['brutto'], 2, ',', '.') . " € |\n";
        }
        $md .= "\n## Belege ohne Kundenkonto (nach Altsystem-Kundennummer)\n\n";
        uasort($r['noAccount'], static fn ($a, $b) => count($b) <=> count($a));
        foreach ($r['noAccount'] as $k => $list) {
            $md .= "- {$k}: " . count($list) . ' (' . implode(', ', array_slice($list, 0, 8)) . (count($list) > 8 ? ', …' : '') . ")\n";
        }
        if ($r['unexplained']) {
            $md .= "\n## Summe Positionen ≠ Kopf, ungeklärt\n\n" . implode(', ', $r['unexplained']) . "\n";
        }
        if ($r['conflicts']) {
            $md .= "\n## Datei-Konflikte\n\n- " . implode("\n- ", $r['conflicts']) . "\n";
        }
        $md .= "\n## Dateien ohne Beleg (nicht übernommen)\n\n";
        foreach ($r['orphanFiles'] as $k => $list) {
            $md .= "- {$k}: " . count($list) . ' (' . implode(', ', array_slice($list, 0, 10)) . ")\n";
        }

        return $md;
    }
}
