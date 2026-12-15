<?php

namespace App\Command;

use App\Backup\BackupCrypto;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Erzeugt das Schluesselpaar fuer die Backups – EINMAL, auf dem eigenen Rechner (nicht auf dem Server):
 *   php bin/console app:backup:keygen ~/flyres-backup-schluessel.txt
 * Der geheime Schluessel landet nur in der Datei (nie auf dem Bildschirm), der oeffentliche wird angezeigt
 * und kommt als BACKUP_PUBLIC_KEY in die .env auf dem Server.
 */
#[AsCommand(name: 'app:backup:keygen', description: 'Schluesselpaar fuer die Backup-Verschluesselung erzeugen (einmalig, lokal)')]
final class BackupKeygenCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('datei', InputArgument::REQUIRED, 'Datei fuer den GEHEIMEN Schluessel (darf noch nicht existieren)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $file = (string) $input->getArgument('datei');
        if (file_exists($file)) {
            $io->error('Die Datei gibt es schon – ein vorhandener Schluessel wird nie ueberschrieben.');

            return Command::FAILURE;
        }
        $keys = BackupCrypto::keypair();
        $old  = umask(0077);
        file_put_contents($file, "FlyRes-Backup – GEHEIMER Schluessel (erzeugt " . date('d.m.Y H:i') . ")\n"
            . "Ohne diesen Schluessel lassen sich die Backups NICHT wiederherstellen.\n"
            . "In den Passwort-Manager kopieren, ausdrucken, dann diese Datei loeschen.\n\n"
            . $keys['secret'] . "\n");
        umask($old);
        chmod($file, 0600);

        $io->success('Geheimer Schluessel gespeichert in: ' . $file);
        $io->writeln('Diese Zeile kommt in die .env auf dem Server:');
        $io->writeln('');
        $io->writeln('BACKUP_PUBLIC_KEY=' . $keys['public']);
        $io->writeln('');

        return Command::SUCCESS;
    }
}
