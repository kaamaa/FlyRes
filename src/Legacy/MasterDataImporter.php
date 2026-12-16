<?php

namespace App\Legacy;

use App\Billing\MasterData;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\Article;
use App\Entity\Billing\ArticlePrice;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Entity\FresAircraft;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Übernimmt einen bestätigten Altsystem-Vorschlag (siehe MasterDataProposal) in die Abrechnungs-Stammdaten
 * eines Mandanten. Wiederholbar: Vorhandenes wird nie überschrieben, sondern übersprungen
 * (Flugart/Artikel nach Kürzel, Preise und Regeln nach Gültig-ab und Bedingungen).
 * Alles läuft in einer Transaktion – bei einem Fehler bleibt die Datenbank unverändert.
 */
final class MasterDataImporter
{
    /** Bemerkung an übernommenen Einträgen. */
    public const REMARK = 'aus dem Altsystem übernommen';

    /** Stellt den Importer mit Datenbankzugriff und Protokoll bereit. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MasterData $data,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Übernimmt den Vorschlag und liefert je Bereich [neu, übersprungen].
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public function import(int $clientid, array $p, string $username): array
    {
        $this->assertAircraftBelongTo($clientid, $p);
        $stats = [];
        $this->em->wrapInTransaction(function () use ($clientid, $p, $username, &$stats): void {
            $stats['Flugarten']      = $this->flightTypes($clientid, $p['flightTypes'] ?? [], $username);
            $stats['Rollzeit']       = $this->taxiRules($clientid, $p['taxiRules'] ?? [], $username);
            $stats['Flugzeugpreise'] = $this->aircraftRates($clientid, $p['aircraftRates'] ?? [], $username);
            $stats['MTOW']           = $this->aircraftMtow($clientid, $p['aircraft'] ?? []);
            $stats['Lehrerpreise']   = $this->instructorRates($clientid, $p['instructorRates'] ?? [], $username);
            [$stats['Artikel'], $stats['Artikelpreise']] = $this->articles($clientid, $p['articles'] ?? [], $username);
            $stats['Landegebühren']  = $this->landingFees($clientid, $p['landingFees'] ?? [], $username);
        });
        $this->audit->log('billing.legacy_import', ['clientid' => $clientid, 'stats' => $stats], $username);

        return $stats;
    }

    /** Prüft, dass alle Flugzeug-IDs des Vorschlags zum Mandanten gehören (Schutz vor falschem Mandanten). */
    private function assertAircraftBelongTo(int $clientid, array $p): void
    {
        $ids = array_filter(array_merge(
            array_column($p['aircraftRates'] ?? [], 'aircraftId'),
            array_column($p['aircraft'] ?? [], 'aircraftId'),
            array_column($p['landingFees'] ?? [], 'aircraftId'),
        ));
        foreach (array_unique($ids) as $id) {
            if (!$this->data->findAircraft($clientid, (int) $id)) {
                throw new \RuntimeException("Flugzeug-ID {$id} gehört nicht zu Mandant {$clientid} – Vorschlag passt nicht zu diesem Mandanten.");
            }
        }
    }

    /** Legt fehlende Flugarten an (nach Kürzel). */
    private function flightTypes(int $cid, array $rows, string $user): array
    {
        $new = $skip = 0;
        foreach ($rows as $r) {
            if ($this->data->flightTypeCodeTaken($cid, strtoupper($r['code']), null)) {
                $skip++;
                continue;
            }
            $f = (new FlightType($cid, $r['code'], $r['name']))->setRateKind($r['rateKind'])
                ->setWithInstructor((bool) $r['withInstructor'])->setNoLandingFee((bool) $r['noLandingFee'])
                ->setSort((int) $r['sort'])->touchBy($user);
            $this->em->persist($f);
            $new++;
        }
        $this->em->flush();

        return [$new, $skip];
    }

    /** Legt fehlende allgemeine Rollzeit-Regeln an (nach Gültig-ab). */
    private function taxiRules(int $cid, array $rows, string $user): array
    {
        $new = $skip = 0;
        foreach ($rows as $r) {
            $from = new \DateTimeImmutable($r['validFrom']);
            if ($this->data->taxiRuleExists($cid, $from, null, null)) {
                $skip++;
                continue;
            }
            $this->em->persist((new TaxiRule($cid, $from, (int) $r['before'], (int) $r['after']))->setRemark(self::REMARK)->touchBy($user));
            $new++;
        }
        $this->em->flush();

        return [$new, $skip];
    }

    /** Legt fehlende Flugzeugpreise (Standard, ohne Preisgruppe) an. */
    private function aircraftRates(int $cid, array $rows, string $user): array
    {
        $new = $skip = 0;
        foreach ($rows as $r) {
            $from = new \DateTimeImmutable($r['validFrom']);
            if ($this->data->aircraftRateExists($cid, (int) $r['aircraftId'], $r['rateKind'], null, $from)) {
                $skip++;
                continue;
            }
            $remark = self::REMARK . ($r['positionen'] ? " ({$r['positionen']} Rechnungspositionen)" : ' (Altsystem-Stammpreis)');
            $this->em->persist((new AircraftRate($cid, (int) $r['aircraftId'], null, $r['rateKind'], $from, $r['pricePerMin']))
                ->setRemark($remark)->touchBy($user));
            $new++;
            $this->em->flush();   // Existenzpruefung der naechsten Zeile sieht diese
        }

        return [$new, $skip];
    }

    /** Trägt die MTOW ein, wo sie in FlyRes noch leer ist. */
    private function aircraftMtow(int $cid, array $rows): array
    {
        $new = $skip = 0;
        foreach ($rows as $r) {
            $a = $this->data->findAircraft($cid, (int) $r['aircraftId']);
            if (!$a instanceof FresAircraft || $a->getMtowKg() !== null) {
                $skip++;
                continue;
            }
            $a->setMtowKg((int) $r['mtowKg']);
            $new++;
        }
        $this->em->flush();

        return [$new, $skip];
    }

    /** Legt fehlende Lehrerpreise (für alle Lehrer) an. */
    private function instructorRates(int $cid, array $rows, string $user): array
    {
        $new = $skip = 0;
        foreach ($rows as $r) {
            $from = new \DateTimeImmutable($r['validFrom']);
            if ($this->data->instructorRateExists($cid, null, $from)) {
                $skip++;
                continue;
            }
            $this->em->persist((new InstructorRate($cid, null, $from, $r['pricePerMin']))
                ->setRemark(self::REMARK . ' (Differenz Schul- zu Charterpreis)')->touchBy($user));
            $new++;
        }
        $this->em->flush();

        return [$new, $skip];
    }

    /**
     * Legt fehlende Artikel an (vorhandene bleiben unverändert) und ergänzt fehlende Preise.
     *
     * @return array{0: array{0: int, 1: int}, 1: array{0: int, 1: int}}
     */
    private function articles(int $cid, array $rows, string $user): array
    {
        $aNew = $aSkip = $pNew = $pSkip = 0;
        $repo = $this->em->getRepository(Article::class);
        foreach ($rows as $r) {
            $a = $repo->findOneBy(['clientid' => $cid, 'code' => $r['code']]);
            if ($a) {
                $aSkip++;
            } else {
                $a = (new Article($cid, $r['code'], $r['name']))->setUnit($r['unit'])->setGroupName($r['group'])
                    ->setActive((bool) $r['active'])->touchBy($user);
                $this->em->persist($a);
                $this->em->flush();
                $aNew++;
            }
            foreach ($r['prices'] as $pr) {
                $from = new \DateTimeImmutable($pr['validFrom']);
                if ($this->data->articlePriceExists($a, null, $from)) {
                    $pSkip++;
                    continue;
                }
                $this->em->persist((new ArticlePrice($a, null, $from, $pr['priceNet'], $pr['vat']))->touchBy($user));
                $this->em->flush();
                $pNew++;
            }
        }

        return [[$aNew, $aSkip], [$pNew, $pSkip]];
    }

    /** Legt fehlende Landegebühr-Regeln an (gleich = Platz, Flugzeug, Art, Wochentage, Gültig-ab). */
    private function landingFees(int $cid, array $rows, string $user): array
    {
        $existing = [];
        foreach ($this->data->landingFeeRules($cid) as $e) {
            $existing[self::feeKey($e->getAirportIcao(), $e->getAircraftId(), $e->getRateKind(), $e->getWeekdays(), $e->getValidFrom()->format('Y-m-d'))] = true;
        }
        $new = $skip = 0;
        foreach ($rows as $r) {
            $key = self::feeKey($r['icao'], $r['aircraftId'], $r['rateKind'], $r['weekdays'], $r['validFrom']);
            if (isset($existing[$key])) {
                $skip++;
                continue;
            }
            $existing[$key] = true;
            $rule = (new LandingFeeRule($cid, $r['icao'], new \DateTimeImmutable($r['validFrom']), $r['price']))
                ->setAircraftId($r['aircraftId'])->setRateKind($r['rateKind'])->setWeekdays($r['weekdays'])
                ->setRemark(self::REMARK)->touchBy($user);
            $this->em->persist($rule);
            $new++;
        }
        $this->em->flush();

        return [$new, $skip];
    }

    /** Liefert den Vergleichsschlüssel einer Landegebühr-Regel. */
    private static function feeKey(string $icao, ?int $aircraftId, ?string $kind, string $days, string $from): string
    {
        return implode('|', [strtoupper(trim($icao)), $aircraftId ?? 0, $kind ?? '', $days, $from]);
    }
}
