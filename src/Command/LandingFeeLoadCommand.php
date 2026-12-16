<?php

namespace App\Command;

use App\Billing\MasterData;
use App\Entity\Billing\BillingConst;
use App\Entity\Billing\LandingFeeRule;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lädt Landegebühr-Regeln je Platz aus einer JSON-Datei (Entgeltordnung, z. B. data/landegebuehren/2026.json).
 * Bisherige Regeln des Platzes, die aus dem Altsystem oder dem Samstagsregel-Befehl stammen, enden am Vortag des neuen
 * „gültig ab"; solche, die erst ab diesem Tag beginnen würden, werden als ersetzt markiert (sonst hätten sie als
 * flugzeugbezogene Regeln Vorrang). Regeln einer früheren Fassung derselben Ordnung (gleicher Platz und „gültig ab"),
 * die nicht mehr in der Datei stehen, werden ebenfalls als ersetzt markiert. Gelöscht wird nichts. Von Hand angelegte Regeln bleiben unberührt und werden gemeldet.
 * Ohne --uebernehmen nur Anzeige. Wiederholbar: gleiche Regeln werden übersprungen.
 */
#[AsCommand(name: 'app:abrechnung:landegebuehren-laden', description: 'Landegebuehr-Regeln nach Entgeltordnung aus JSON laden')]
final class LandingFeeLoadCommand extends Command
{
    /** Bemerkungs-Anfänge der Regeln, die beim Laden ersetzt werden dürfen. */
    private const REPLACEABLE = ['aus dem Altsystem übernommen', 'Samstag bis '];

    /** Übernimmt die benötigten Dienste. */
    public function __construct(
        private readonly MasterData $data,
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
        parent::__construct();
    }

    /** Beschreibt Argumente und Optionen. */
    protected function configure(): void
    {
        $this->addArgument('mandant', InputArgument::REQUIRED, 'Mandanten-ID')
            ->addArgument('datei', InputArgument::REQUIRED, 'JSON-Datei mit den Regeln')
            ->addOption('platz', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'nur diese Plätze (ICAO)')
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'Regeln wirklich anlegen')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Name für created_by/Protokoll', 'entgeltordnung');
    }

    /** Prüft die Datei, zeigt die Änderungen je Platz und führt sie auf Wunsch in einer Transaktion aus. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $cid  = (int) $input->getArgument('mandant');
        $file = (string) $input->getArgument('datei');
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($json) || !isset($json['plaetze'])) {
            $io->error("Datei „{$file}“ fehlt oder ist kein gültiges JSON mit „plaetze“.");

            return Command::INVALID;
        }
        $only  = array_map('strtoupper', (array) $input->getOption('platz'));
        $user  = (string) $input->getOption('benutzer');
        $save  = (bool) $input->getOption('uebernehmen');
        $byKenn = [];
        foreach ($this->data->aircraft($cid) as $a) {
            $byKenn[strtoupper((string) $a->getKennung())] = $a->getId();
        }
        $classes = $this->data->settings($cid)->noiseClassList();

        $new = $end = $drop = $keep = $skip = [];
        $errors = [];
        foreach ($json['plaetze'] as $p) {
            $icao = strtoupper($p['icao']);
            if ($only && !in_array($icao, $only, true)) {
                continue;
            }
            $from   = new \DateTimeImmutable($p['gueltig_ab']);
            $basis  = $p['basis'] ?? BillingConst::PRICE_NET;
            $remark = mb_substr('Entgeltordnung: ' . $p['quelle'], 0, 255);
            // bereits ersetzte Regeln zählen nicht mehr mit (sie bleiben nur als Nachweis stehen)
            $existing = array_filter($this->data->landingFeeRules($cid, $icao), static fn (LandingFeeRule $x) => !$x->isSuperseded());
            $note     = sprintf('Entgeltordnung %s ab %s', $icao, $from->format('d.m.Y'));
            $matched  = [];

            foreach ($p['regeln'] as $i => $r) {
                $acId  = null;
                if (!empty($r['flugzeug'])) {
                    $acId = $byKenn[strtoupper($r['flugzeug'])] ?? null;
                    if ($acId === null) {
                        $errors[] = "{$icao} Regel " . ($i + 1) . ": Flugzeug {$r['flugzeug']} gibt es nicht (oder inaktiv).";
                        continue;
                    }
                }
                $class = $r['klasse'] ?? null;
                if ($class !== null && $classes && !in_array($class, $classes, true)) {
                    $errors[] = "{$icao} Regel " . ($i + 1) . ": Lärmklasse „{$class}“ steht nicht in der Liste der Einstellungen.";
                    continue;
                }
                $to   = !empty($r['bis']) ? new \DateTimeImmutable('1970-01-01 ' . $r['bis']) : null;
                $mFrom = isset($r['mtow_von']) ? (int) $r['mtow_von'] : null;
                $mTo   = isset($r['mtow_bis']) ? (int) $r['mtow_bis'] : null;
                // nur Regeln aus einer Ordnung zählen als "schon da" – alte Altsystem-Regeln werden ja ersetzt
                $same = array_filter($existing, static fn (LandingFeeRule $x) => str_starts_with((string) $x->getRemark(), 'Entgeltordnung: ')
                    && $x->getValidFrom() == $from
                    && $x->getAircraftId() === $acId && $x->getNoiseClass() === $class && $x->getRateKind() === ($r['art'] ?? null)
                    && $x->getWeekdays() === BillingConst::normalizeWeekdays($r['tage']) && $x->getTimeTo()?->format('H:i') === $to?->format('H:i')
                    && $x->getMtowFrom() === $mFrom && $x->getMtowTo() === $mTo);
                if ($same) {
                    $skip[] = $icao;
                    foreach ($same as $x) {
                        $matched[$x->getId()] = true;
                    }
                    continue;
                }
                $rule = new LandingFeeRule($cid, $icao, $from, number_format((float) $r['preis'], 2, '.', ''));
                $rule->setAircraftId($acId)->setNoiseClass($class)->setRateKind($r['art'] ?? null)->setWeekdays($r['tage'])
                     ->setTimeRange(null, $to)->setMtowRange($mFrom, $mTo)->setPriceBasis($basis)->setVatRate($p['mwst'] ?? '19.00')
                     ->setRemark($remark)->touchBy($user);
                $new[] = $rule;
            }

            foreach ($existing as $x) {
                if (str_starts_with((string) $x->getRemark(), 'Entgeltordnung: ')) {
                    // Regel aus einer früheren Fassung derselben Ordnung, die nicht mehr in der Datei steht
                    if ($x->getValidFrom() == $from && !isset($matched[$x->getId()])) {
                        $drop[] = [$x, $note . ' (neue Fassung)'];
                    }
                    continue;
                }
                $replaceable = (bool) array_filter(self::REPLACEABLE, static fn ($s) => str_starts_with((string) $x->getRemark(), $s));
                if (!$replaceable) {
                    $keep[] = $x;
                } elseif ($x->getValidFrom() >= $from) {
                    $drop[] = [$x, $note];
                } elseif ($x->getValidTo() === null || $x->getValidTo() >= $from) {
                    $end[] = [$x, $from->modify('-1 day')];
                }
            }
        }

        if ($errors) {
            $io->error($errors);

            return Command::FAILURE;
        }
        $count = static function (array $list, callable $icao): array {
            $c = [];
            foreach ($list as $x) {
                $c[$icao($x)] = ($c[$icao($x)] ?? 0) + 1;
            }

            return $c;
        };
        $nN = $count($new, static fn ($r) => $r->getAirportIcao());
        $nE = $count($end, static fn ($e) => $e[0]->getAirportIcao());
        $nD = $count($drop, static fn ($d) => $d[0]->getAirportIcao());
        $nK = $count($keep, static fn ($r) => $r->getAirportIcao());
        $nS = $count($skip, static fn ($s) => $s);
        $rows = [];
        foreach (array_unique(array_merge(array_keys($nN), array_keys($nE), array_keys($nD), array_keys($nK), array_keys($nS))) as $icao) {
            $rows[] = [$icao, $nN[$icao] ?? 0, $nS[$icao] ?? 0, $nE[$icao] ?? 0, $nD[$icao] ?? 0, $nK[$icao] ?? 0];
        }
        $io->table(['Platz', 'neu', 'schon da', 'alte beendet', 'alte ersetzt', 'von Hand (bleiben)'], $rows);
        if (!$save) {
            $io->note('Nur Anzeige – mit --uebernehmen ausführen.');

            return Command::SUCCESS;
        }

        $this->em->wrapInTransaction(function () use ($new, $end, $drop, $user): void {
            foreach ($end as [$x, $until]) {
                $x->setValidTo($until)->touchBy($user);
            }
            foreach ($drop as [$x, $why]) {
                $x->supersede($why)->touchBy($user);
            }
            foreach ($new as $r) {
                $this->em->persist($r);
            }
        });
        $this->audit->log('billing.landing_fee.load', ['clientid' => $cid, 'datei' => basename($file), 'neu' => count($new),
            'beendet' => count($end), 'ersetzt' => count($drop)], $user);
        $io->success(count($new) . ' Regeln angelegt, ' . count($end) . ' alte beendet, ' . count($drop) . ' alte ersetzt.');

        return Command::SUCCESS;
    }
}
