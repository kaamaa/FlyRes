<?php

namespace App\Command;

use App\Legacy\FlightImporter;
use App\Legacy\FlightSource;
use App\Legacy\LedgerImporter;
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
 * Übernahme des Altsystem-Hauptbuchs als Kundenkonto (Rechnungen, Zahlungen, Vortrag):
 *   Probelauf:  php bin/console app:altsystem:konto 1 --quelle=/pfad/zum/altsystem
 *               → zählt und schreibt var/altsystem-import/konto-1.md – ändert nichts
 *   Übernahme:  … --uebernehmen  (zeigt die Ziel-Datenbank und fragt nach; wiederholbar bis zur Umstellung)
 * Vorher müssen die Belege übernommen sein (app:altsystem:rechnungen), damit Rechnungsbuchungen verknüpft werden.
 */
#[AsCommand(name: 'app:altsystem:konto', description: 'Altsystem-Hauptbuch als Kundenkonto übernehmen (oder Probelauf)')]
final class LegacyLedgerCommand extends Command
{
    /** Stellt den Befehl mit Importer, Kundenzuordnung, Datenbank und Projektpfad bereit. */
    public function __construct(
        private readonly LedgerImporter $importer,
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
            ->addOption('quelle', null, InputOption::VALUE_REQUIRED, 'Altsystem-Verzeichnis (mit daten/hptbuch.DBF)')
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'In die Datenbank schreiben (sonst nur Probelauf)')
            ->addOption('ja', null, InputOption::VALUE_NONE, 'Ohne Rückfrage übernehmen')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Wird als „angelegt von" eingetragen', 'altsystem-import');
    }

    /** Führt Probelauf oder Übernahme aus und schreibt den Bericht. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $cid   = (int) $input->getArgument('mandant');
        $src   = rtrim((string) $input->getOption('quelle'), '/');
        $write = (bool) $input->getOption('uebernehmen');
        if ($src === '' || !is_file($src . '/daten/hptbuch.DBF')) {
            $io->error('Bitte mit --quelle das Altsystem-Verzeichnis angeben (mit daten/hptbuch.DBF).');

            return Command::FAILURE;
        }
        if ($write) {
            $p = $this->db->getParams();
            $io->writeln(sprintf('Ziel-Datenbank: <info>%s</info> auf <info>%s</info>, Mandant %d', $p['dbname'] ?? '?', $p['host'] ?? '?', $cid));
            if (!$input->getOption('ja') && !$io->confirm('Jetzt übernehmen? (wiederholbar)', false)) {
                $io->warning('Abgebrochen – nichts geändert.');

                return Command::FAILURE;
            }
        }
        [$customers] = $this->flights->customerMap($cid, new FlightSource($src),
            FlightImporter::customerHints($this->projectDir . "/var/altsystem-import/kunden-{$cid}.json"));
        $res = $this->importer->run($cid, $src, $write, (string) $input->getOption('benutzer'), $customers);

        $file = $this->projectDir . "/var/altsystem-import/konto-{$cid}.md";
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, self::report($res));
        $io->success([($write ? 'Übernahme' : 'Probelauf (nichts geändert)') . ' fertig.', 'Bericht: ' . $file]);
        $io->listing(array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($res['stats']), $res['stats']));
        $io->text(sprintf('Guthaben: %d Konten, %s €; offen: %d Konten, %s €', $res['credit'][0], self::eur($res['credit'][1]), $res['open'][0], self::eur($res['open'][1])));

        return Command::SUCCESS;
    }

    /** Baut den Bericht (Markdown) – nur Zahlen und Kundennummern, keine Namen. */
    private static function report(array $r): string
    {
        $md = '# Altsystem-Hauptbuch – ' . ($r['write'] ? 'Übernahme' : 'Probelauf') . "\n\nStand: " . date('d.m.Y H:i') . "\n\n| | Anzahl |\n|---|---|\n";
        foreach ($r['stats'] as $k => $v) {
            $md .= "| {$k} | {$v} |\n";
        }
        $md .= "\n| Summe | Betrag |\n|---|---|\n";
        foreach ($r['sums'] as $k => $v) {
            $md .= "| {$k} | " . self::eur($v) . " € |\n";
        }
        $md .= sprintf("\nGuthaben: %d Konten, %s €; offen: %d Konten, %s €\n", $r['credit'][0], self::eur($r['credit'][1]), $r['open'][0], self::eur($r['open'][1]));
        $md .= "\n## Altkunden ohne FlyRes-Konto mit Kontostand ≠ 0 (Kundennummer)\n\n";
        foreach ($r['noAccount'] as $k => $b) {
            $md .= '- ' . substr($k, 1) . ': ' . self::eur($b) . " €\n";
        }

        return $md;
    }

    /** Betrag deutsch formatiert. */
    private static function eur(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }
}
