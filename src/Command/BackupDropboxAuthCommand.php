<?php

namespace App\Command;

use App\Backup\DropboxStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Verbindet die Dropbox-App einmalig mit FlyRes (lokal ausfuehren, Schritt-fuer-Schritt):
 *   php bin/console app:backup:dropbox-auth ~/flyres-dropbox-env.txt
 * Ergebnis sind drei Zeilen fuer die .env auf dem Server – sie landen nur in der Datei (enthalten
 * Zugangsdaten), nicht auf dem Bildschirm. Anleitung: docs/backup.md
 */
#[AsCommand(name: 'app:backup:dropbox-auth', description: 'Dropbox-App fuer das Backup verbinden (einmalig, lokal)')]
final class BackupDropboxAuthCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('datei', InputArgument::REQUIRED, 'Datei fuer die drei .env-Zeilen (darf noch nicht existieren)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $file   = (string) $input->getArgument('datei');
        if (file_exists($file)) {
            $io->error('Die Datei gibt es schon – bitte einen neuen Dateinamen angeben.');

            return Command::FAILURE;
        }
        $helper = $this->getHelper('question');

        $key    = trim((string) $helper->ask($input, $output, new Question('App key: ')));
        $secret = trim((string) $helper->ask($input, $output, (new Question('App secret (Eingabe unsichtbar): '))->setHidden(true)->setHiddenFallback(false)));
        if ($key === '' || $secret === '') {
            $io->error('App key und App secret stehen in der Dropbox-App unter "Settings".');

            return Command::FAILURE;
        }

        $io->writeln('Oeffne diese Adresse im Browser, erlaube den Zugriff und kopiere den angezeigten Code:');
        $io->writeln('');
        $io->writeln('https://www.dropbox.com/oauth2/authorize?' . http_build_query([
            'client_id' => $key, 'response_type' => 'code', 'token_access_type' => 'offline',
        ]));
        $io->writeln('');
        $code = trim((string) $helper->ask($input, $output, new Question('Code: ')));

        try {
            $refresh = DropboxStorage::exchangeCode($key, $secret, $code);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $old = umask(0077);
        file_put_contents($file, "# FlyRes-Backup: Dropbox-Zugang (enthaelt Zugangsdaten!)\n"
            . "# Diese drei Zeilen in die .env auf dem Server kopieren, dann diese Datei loeschen.\n"
            . 'BACKUP_DROPBOX_APP_KEY=' . $key . "\n"
            . 'BACKUP_DROPBOX_APP_SECRET=' . $secret . "\n"
            . 'BACKUP_DROPBOX_REFRESH_TOKEN=' . $refresh . "\n");
        umask($old);
        chmod($file, 0600);
        $io->success('Verbunden. Die drei Zeilen fuer die .env auf dem Server stehen in: ' . $file);

        return Command::SUCCESS;
    }
}
