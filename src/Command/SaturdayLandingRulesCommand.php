<?php

namespace App\Command;

use App\Billing\LandingFeeCalculator;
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
 * Legt Landegebühr-Regeln "Samstag bis HH Uhr wie werktags" an (laut Entgeltordnung der Plätze, z. B.
 * Worms: Schultarif Mo–Sa 13:00; Speyer: Wochenende ab Sa 13:00; Mannheim: ab Sa 14:00).
 * Je Platz × Flugzeug × Schule/Charter wird der Werktags- und der Samstagspreis berechnet; ist werktags
 * günstiger, kommt eine flugzeugbezogene Regel "nur Samstag, bis HH Uhr" mit dem Werktagspreis dazu.
 * Ohne --uebernehmen nur Anzeige. Wiederholbar: vorhandene gleiche Regeln werden übersprungen.
 */
#[AsCommand(name: 'app:abrechnung:samstagsregeln', description: 'Landegebuehr-Regeln "Samstag bis HH Uhr wie werktags" anlegen')]
final class SaturdayLandingRulesCommand extends Command
{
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
            ->addOption('platz', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'ICAO:Stunde[:school|charter], z. B. EDFV:13:school oder EDRY:13')
            ->addOption('stichtag', null, InputOption::VALUE_REQUIRED, 'Woche, deren Mittwoch/Samstag verglichen werden (JJJJ-MM-TT)', 'today')
            ->addOption('uebernehmen', null, InputOption::VALUE_NONE, 'Regeln wirklich anlegen')
            ->addOption('benutzer', null, InputOption::VALUE_REQUIRED, 'Name für created_by/Protokoll', 'samstagsregeln');
    }

    /** Berechnet je Platz die fehlenden Samstagsregeln, zeigt sie und legt sie auf Wunsch an. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $cid  = (int) $input->getArgument('mandant');
        $base = new \DateTimeImmutable($input->getOption('stichtag'));
        $wed  = $base->modify('monday this week')->modify('+2 days');
        $sat  = $base->modify('monday this week')->modify('+5 days');
        $user = (string) $input->getOption('benutzer');
        $save = (bool) $input->getOption('uebernehmen');

        $rows = [];
        $new  = [];
        foreach ((array) $input->getOption('platz') as $spec) {
            if (!preg_match('/^([A-Z]{4}):(\d{1,2})(?::(school|charter))?$/i', $spec, $m)) {
                $io->error("Ungültige Angabe „{$spec}“ – erwartet ICAO:Stunde[:school|charter].");

                return Command::INVALID;
            }
            [$icao, $hour, $only] = [strtoupper($m[1]), (int) $m[2], $m[3] ?? null];
            $rules = $this->data->landingFeeRules($cid, $icao);
            $until = (new \DateTimeImmutable('1970-01-01'))->setTime($hour, 0);
            foreach ($this->data->aircraft($cid) as $plane) {
                foreach ($only ? [$only] : BillingConst::RATE_KINDS as $kind) {
                    $calc = fn (\DateTimeImmutable $at) => LandingFeeCalculator::calculate($rules, $at, $kind, $plane->getId(), $plane->getMtowKg(), $plane->getNoiseClass());
                    $wd = $calc($wed->setTime(10, 0));
                    $sa = $calc($sat->setTime(10, 0));
                    if ($wd['rule'] === null || $sa['rule'] === null || $wd['net'] === $sa['net']) {
                        continue;
                    }
                    if ((float) $wd['net'] > (float) $sa['net']) {
                        // werktags teurer als am Wochenende: Datenfehler, keine Regel – nur melden
                        $rows[] = [$icao, $plane->getKennung(), $kind === 'school' ? 'Schule' : 'Charter', $wd['net'], $sa['net'], 'übersprungen (werktags teurer)'];
                        continue;
                    }
                    $src = $wd['rule'];
                    $exists = array_filter($rules, static fn (LandingFeeRule $r) => $r->getAircraftId() === $plane->getId()
                        && $r->getRateKind() === $kind && $r->getWeekdays() === '6' && $r->getTimeTo()?->format('H:i') === $until->format('H:i'));
                    $rows[] = [$icao, $plane->getKennung(), $kind === 'school' ? 'Schule' : 'Charter', $wd['net'], $sa['net'], $exists ? 'vorhanden' : 'neu'];
                    if ($exists) {
                        continue;
                    }
                    $r = new LandingFeeRule($cid, $icao, $src->getValidFrom(), $src->getPrice());
                    $r->setAircraftId($plane->getId())->setRateKind($kind)->setWeekdays('6')->setTimeRange(null, $until)
                      ->setPriceBasis($src->getPriceBasis())->setVatRate($src->getVatRate())->setValidTo($src->getValidTo())
                      ->setRemark(sprintf('Samstag bis %d Uhr wie werktags (Entgeltordnung)', $hour))->touchBy($user);
                    $new[] = $r;
                }
            }
        }

        $io->table(['Platz', 'Flugzeug', 'Art', 'werktags netto', 'Sa 10 Uhr bisher', 'Regel'], $rows);
        $io->writeln(count($new) . ' neue Regel(n).');
        if (!$save || !$new) {
            return Command::SUCCESS;
        }
        foreach ($new as $r) {
            $this->em->persist($r);
        }
        $this->em->flush();
        $this->audit->log('billing.landing_fee.saturday_rules', ['clientid' => $cid, 'neu' => count($new), 'plaetze' => $input->getOption('platz')], $user);
        $io->success(count($new) . ' Samstagsregel(n) angelegt.');

        return Command::SUCCESS;
    }
}
