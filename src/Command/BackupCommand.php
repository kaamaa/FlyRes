<?php

namespace App\Command;

use App\Backup\BackupRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Datenbank-Backup nach Zeitplan. Plesk ("Geplante Aufgaben") ruft STUENDLICH auf:
 *   php bin/console app:backup --env=prod
 * Ob ein Backup dran ist, entscheidet FlyRes selbst nach den Einstellungen im System-Bereich
 * (Reiter "Backup": an/aus, Uhrzeit). Ist nichts zu tun, endet der Befehl still mit 0 –
 * Plesk ("Benachrichtigen: Nur Fehler") meldet sich also nur bei echten Fehlern.
 * Die eigentliche Arbeit macht App\Backup\BackupRunner. Details: docs/backup.md
 */
#[AsCommand(name: 'app:backup', description: 'Datenbank-Backup nach Zeitplan (stuendlich aufrufen), Kontrollmail schicken')]
final class BackupCommand extends Command
{
    public function __construct(private readonly BackupRunner $runner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('sofort', null, InputOption::VALUE_NONE, 'Jetzt sichern, egal ob es laut Zeitplan dran ist (zaehlt wie ein Lauf nach Zeitplan)')
            ->addOption('no-mail', null, InputOption::VALUE_NONE, 'Keine Mail (zum Ausprobieren von Hand)')
            ->addOption('bericht', null, InputOption::VALUE_NONE, 'Bericht jetzt schicken, egal ob er faellig ist');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('sofort')) {
            $s = $this->runner->scheduleSettings();
            if (!BackupRunner::isDue($this->runner->state()['runs'], $s['enabled'], $s['hour'], new \DateTimeImmutable())) {
                if ($output->isVerbose()) {
                    $output->writeln('Nichts zu tun: ' . ($s['enabled'] ? sprintf('Backup ab %02d:00 Uhr, heute schon erledigt oder noch nicht dran.', $s['hour']) : 'Backup ist ausgeschaltet.'));
                }

                return Command::SUCCESS;
            }
        }

        $result = $this->runner->run(BackupRunner::TRIGGER_PLAN, !$input->getOption('no-mail'), (bool) $input->getOption('bericht'));
        if ($result['ok'] && ($result['archive'] ?? null) === null) {
            $output->writeln($result['lines']);

            return Command::SUCCESS;
        }
        if ($result['ok']) {
            // Backup gut, Rechnungsarchiv nicht: ebenfalls Fehlercode, damit auch Plesk meldet
            $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $err->writeln('<error>Rechnungsarchiv FEHLER: ' . $result['archive'] . '</error>');
            $output->writeln($result['lines']);

            return Command::FAILURE;
        }
        // auf den Fehlerkanal, damit Plesk ("Benachrichtigen: Nur Fehler") ebenfalls meldet
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $err->writeln('<error>Backup FEHLGESCHLAGEN: ' . $result['error'] . '</error>');
        $output->writeln($result['lines']);

        return Command::FAILURE;
    }
}
