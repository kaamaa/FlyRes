<?php

namespace App\Command;

use App\Backup\BackupCrypto;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Entschluesselt ein Backup auf dem eigenen Rechner:
 *   php bin/console app:backup:decrypt ~/Dropbox/Apps/FlyRes-Backup/db/flyres-db-2026-12-15_0300.sql.gz.enc
 * Der geheime Schluessel wird verdeckt abgefragt (oder --schluessel-datei). Ergebnis: …sql.gz daneben
 * bzw. mit --entpacken gleich die .sql-Datei.
 */
#[AsCommand(name: 'app:backup:decrypt', description: 'Ein FlyRes-Backup mit dem geheimen Schluessel entschluesseln')]
final class BackupDecryptCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('datei', InputArgument::REQUIRED, 'Verschluesselte Backup-Datei (.enc)')
            ->addOption('schluessel-datei', 'k', InputOption::VALUE_REQUIRED, 'Datei mit dem geheimen Schluessel (letzte Zeile)')
            ->addOption('entpacken', 'x', InputOption::VALUE_NONE, 'Gleich entpacken (.sql bzw. .log statt .gz)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io  = new SymfonyStyle($input, $output);
        $in  = (string) $input->getArgument('datei');
        if (!is_file($in) || !str_ends_with($in, '.enc')) {
            $io->error('Bitte eine .enc-Datei angeben.');

            return Command::FAILURE;
        }
        $keyFile = $input->getOption('schluessel-datei');
        if ($keyFile) {
            $lines = array_values(array_filter(array_map('trim', file((string) $keyFile) ?: [])));
            $key   = (string) end($lines);
        } else {
            $q = (new Question('Geheimer Schluessel (Eingabe unsichtbar): '))->setHidden(true)->setHiddenFallback(false);
            $key = (string) $this->getHelper('question')->ask($input, $output, $q);
        }

        $gz = substr($in, 0, -4);
        try {
            BackupCrypto::decryptFile($in, $gz, $key);
        } catch (\Throwable $e) {
            @unlink($gz);
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $result = $gz;
        if ($input->getOption('entpacken') && str_ends_with($gz, '.gz')) {
            $result = substr($gz, 0, -3);
            $src = gzopen($gz, 'rb');
            $dst = fopen($result, 'wb');
            while (!gzeof($src)) {
                fwrite($dst, (string) gzread($src, 1048576));
            }
            gzclose($src);
            fclose($dst);
            unlink($gz);
        }
        $io->success('Entschluesselt: ' . $result . ' (' . number_format(filesize($result) / 1048576, 1, ',', '.') . ' MB)');

        return Command::SUCCESS;
    }
}
