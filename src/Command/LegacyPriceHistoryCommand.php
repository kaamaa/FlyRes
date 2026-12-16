<?php

namespace App\Command;

use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\InstructorRate;
use App\Legacy\PriceHistory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Preisgeschichte aus den Altsystem-Rechnungen (Charter je Flugzeug, Lehrer, abweichende Schulpreise):
 *   Vorschlag:  php bin/console app:altsystem:preise 1 --quelle=/pfad/zum/altsystem   → var/altsystem-import/preise-1.md
 *   Speichern:  … --uebernehmen  (fragt nach; legt nur ältere, noch fehlende Stufen an – vorhandene Preise bleiben)
 */
#[AsCommand(name: 'app:altsystem:preise', description: 'Preisgeschichte der Flüge aus den Altsystem-Rechnungen ableiten (und ältere Stufen speichern)')]
final class LegacyPriceHistoryCommand extends Command
{
    /** Stellt den Befehl mit Datenbank und Projektpfad bereit. */
    public function __construct(
        private readonly EntityManagerInterface $em,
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
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'Fehlende ältere Stufen speichern (sonst nur Bericht)')
            ->addOption('ja', null, InputOption::VALUE_NONE, 'Ohne Rückfrage speichern')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Wird als „angelegt von" eingetragen', 'altsystem-import');
    }

    /** Leitet die Stufen ab, schreibt den Bericht und speichert auf Wunsch. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io  = new SymfonyStyle($input, $output);
        $cid = (int) $input->getArgument('mandant');
        $src = rtrim((string) $input->getOption('quelle'), '/');
        if ($src === '' || !is_file($src . '/daten/rechposi.DBF')) {
            $io->error('Bitte mit --quelle das Altsystem-Verzeichnis angeben (mit daten/rechposi.DBF).');

            return Command::FAILURE;
        }
        $kinds = [];
        foreach ($this->db->fetchAllAssociative('SELECT code, rate_kind FROM fres_flight_type WHERE clientid = ?', [$cid]) as $t) {
            $kinds[strtoupper($t['code'])] = $t['rate_kind'];
        }
        $aircraft = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, kennung FROM FRes_aircraft WHERE clientid = ? AND is_deleted = 0', [$cid]) as $a) {
            $aircraft[strtoupper((string) preg_replace('/^D-/i', '', trim((string) $a['kennung'])))] = (int) $a['id'];
        }
        $p    = (new PriceHistory($src, $kinds, $aircraft))->build();
        $plan = $this->plan($cid, $p);

        $file = $this->projectDir . "/var/altsystem-import/preise-{$cid}.md";
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, self::report($p, $plan));
        $count = ['charter' => 0, 'school' => 0, 'instructor' => 0];
        foreach ($plan as $row) {
            $count[$row['kind']]++;
        }
        $io->success(['Bericht: ' . $file, sprintf('Neu anzulegen: %d Charter-, %d Schul- und %d Lehrerstufen.', $count['charter'], $count['school'], $count['instructor'])]);

        if (!$input->getOption('uebernehmen') || !$plan) {
            return Command::SUCCESS;
        }
        $params = $this->db->getParams();
        $io->writeln(sprintf('Ziel-Datenbank: <info>%s</info> auf <info>%s</info>, Mandant %d', $params['dbname'] ?? '?', $params['host'] ?? '?', $cid));
        if (!$input->getOption('ja') && !$io->confirm('Jetzt speichern? (vorhandene Preise bleiben unverändert)', false)) {
            $io->warning('Abgebrochen – nichts geändert.');

            return Command::FAILURE;
        }
        $user = (string) $input->getOption('benutzer');
        $this->em->wrapInTransaction(function () use ($cid, $plan, $user): void {
            foreach ($plan as $s) {
                $day    = new \DateTimeImmutable($s['validFrom']);
                $remark = sprintf('aus den Altsystem-Rechnungen abgeleitet (%d Positionen)', $s['count']);
                $this->em->persist($s['kind'] === 'instructor'
                    ? (new InstructorRate($cid, null, $day, $s['price']))->setRemark($remark . sprintf(', %d € brutto/Std.', $s['grossPerHour']))->touchBy($user)
                    : (new AircraftRate($cid, $s['aircraftId'], null, $s['kind'], $day, $s['price']))->setBillingBasis('block')->setRemark($remark)->touchBy($user));
            }
        });
        $io->success(count($plan) . ' Preisstufen gespeichert.');

        return Command::SUCCESS;
    }

    /**
     * Welche abgeleiteten Stufen fehlen: je Flugzeug+Art (Standardpreis, keine Preisgruppe) bzw. Lehrer (für alle) nur
     * Stufen vor der ältesten vorhandenen; ohne vorhandene alle.
     *
     * @return list<array{kind: string, aircraftId: ?int, kennung: ?string, validFrom: string, price: string, count: int, grossPerHour?: int}>
     */
    private function plan(int $cid, array $p): array
    {
        $first = [];
        foreach ($this->db->fetchAllAssociative('SELECT aircraft_id, rate_kind, MIN(valid_from) AS f FROM fres_aircraft_rate WHERE clientid = ? AND price_group_id IS NULL GROUP BY aircraft_id, rate_kind', [$cid]) as $r) {
            $first["{$r['aircraft_id']}|{$r['rate_kind']}"] = $r['f'];
        }
        $firstInstr = $this->db->fetchOne('SELECT MIN(valid_from) FROM fres_instructor_rate WHERE clientid = ? AND instructor_account_id IS NULL', [$cid]) ?: null;

        $plan = [];
        foreach (['charter', 'school'] as $kind) {
            foreach ($p[$kind] as $s) {
                $f = $first["{$s['aircraftId']}|{$kind}"] ?? null;
                if ($s['aircraftId'] && ($f === null || $s['validFrom'] < $f)) {
                    $plan[] = ['kind' => $kind] + $s;
                }
            }
        }
        foreach ($p['instructor'] as $s) {
            if ($firstInstr === null || $s['validFrom'] < $firstInstr) {
                $plan[] = ['kind' => 'instructor', 'aircraftId' => null, 'kennung' => null] + $s;
            }
        }

        return $plan;
    }

    /** Baut den Bericht (Markdown) mit allen abgeleiteten Stufen; neu anzulegende sind markiert. */
    private static function report(array $p, array $plan): string
    {
        $new = [];
        foreach ($plan as $s) {
            $new[$s['kind'] . '|' . ($s['kennung'] ?? '') . '|' . $s['validFrom']] = true;
        }
        $eur = static fn (string $v) => number_format((float) $v, 5, ',', '.');
        $md  = "# Preisgeschichte aus den Altsystem-Rechnungen\n\nStand: " . date('d.m.Y H:i') . " · {$p['info']['positionen']} Flugzeug-Positionen · "
            . "Flugzeuge mit abweichendem Schulpreis: " . ($p['info']['abweichendeSchulpreise'] ?: 'keine') . "\n\n"
            . "Neu = fehlt in FlyRes und wird mit `--uebernehmen` angelegt. Vorhandene Preise bleiben unverändert.\n";
        $md .= "\n## Lehrer (für alle, netto je Minute)\n\n| gültig ab | Preis | € brutto/Std. | Positionen | Abweichungen | neu |\n|---|---|---|---|---|---|\n";
        foreach ($p['instructor'] as $s) {
            $md .= "| {$s['validFrom']} | {$eur($s['price'])} | {$s['grossPerHour']} | {$s['count']} | {$s['deviations']} | " . (isset($new["instructor||{$s['validFrom']}"]) ? 'neu' : '') . " |\n";
        }
        foreach (['charter' => 'Charter je Flugzeug', 'school' => 'Schulpreis ohne Lehrer (nur Flugzeuge mit abweichendem Aufschlag)'] as $kind => $title) {
            $md .= "\n## {$title} (netto je Minute)\n\n| Flugzeug | gültig ab | Preis | Positionen | Abweichungen | neu |\n|---|---|---|---|---|---|\n";
            foreach ($p[$kind] as $s) {
                $md .= "| D-{$s['kennung']} | {$s['validFrom']} | {$eur($s['price'])} | {$s['count']} | {$s['deviations']} | " . (isset($new["{$kind}|{$s['kennung']}|{$s['validFrom']}"]) ? 'neu' : '') . " |\n";
            }
        }

        return $md;
    }
}
