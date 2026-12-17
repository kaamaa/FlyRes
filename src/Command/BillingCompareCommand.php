<?php

namespace App\Command;

use App\Billing\LegacyComparison;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Probelauf vor der Umstellung auf der Konsole: vergleicht die Altsystem-Rechnungen eines Zeitraums mit der Berechnung
 * nach den heutigen FlyRes-Preisen (nur Summen und Ursachen, keine Namen). Ändert nichts. Gleiche Daten wie die Seite
 * Abrechnung → Vergleich Altsystem.
 */
#[AsCommand(name: 'app:abrechnung:vergleich', description: 'Altsystem-Rechnungen eines Zeitraums mit der FlyRes-Berechnung vergleichen (nur lesend)')]
final class BillingCompareCommand extends Command
{
    /** Bekommt den Vergleich. */
    public function __construct(private readonly LegacyComparison $comparison)
    {
        parent::__construct();
    }

    /** Argumente: Mandant, Zeitraum. */
    protected function configure(): void
    {
        $this->addArgument('mandant', InputArgument::REQUIRED, 'Mandanten-ID')
            ->addOption('von', null, InputOption::VALUE_REQUIRED, 'Erster Flugtag (JJJJ-MM-TT)')
            ->addOption('bis', null, InputOption::VALUE_REQUIRED, 'Letzter Flugtag (JJJJ-MM-TT)')
            ->addOption('fluege', null, InputOption::VALUE_NONE, 'Abweichende Flüge einzeln zeigen (ohne Namen)');
    }

    /** Gibt Zusammenfassung und Ursachen aus. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $r = $this->comparison->compare((int) $input->getArgument('mandant'), new \DateTimeImmutable($input->getOption('von')), new \DateTimeImmutable($input->getOption('bis')));
        $io->writeln(sprintf('Flüge verglichen: %d, gleich: %d (davon nur anders aufgeteilt: %d), abweichend: %d, nicht auf Altsystem-Rechnung: %d',
            $r['n'], $r['equal'], $r['split'], count($r['flights']), $r['notCompared']));
        $io->writeln(sprintf('Netto Altsystem %.2f €, FlyRes %.2f €, Differenz %+.2f €', $r['legacy'], $r['flyres'], $r['flyres'] - $r['legacy']));
        $io->table(['Ursache', 'Anzahl', 'Differenz netto'], array_map(static fn ($k, $v) => [$k, $v['n'], sprintf('%+.2f', $v['diff'])], array_keys($r['causes']), $r['causes']));
        $io->writeln(sprintf('Kunden mit Abweichung: %d', count($r['customers'])));
        if ($input->getOption('fluege')) {
            foreach ($r['flights'] as $f) {
                $io->writeln(sprintf('%s %s %+.2f | FlyRes: %s | Altsystem: %s', $f['date']->format('d.m.'), $f['aircraft'], $f['diff'], $f['detail'], $f['legacyDetail']));
            }
        }

        return Command::SUCCESS;
    }
}
