<?php

namespace App\Tests\Integration\Ui;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\AircraftRate;
use App\Entity\Billing\ClientBilling;
use App\Entity\Billing\FlightType;
use App\Entity\Billing\InstructorRate;
use App\Entity\Billing\LandingFeeRule;
use App\Entity\Billing\TaxiRule;
use App\Tests\DatabaseTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Aufgaben-Test „Monat abrechnen“ aus Sicht des Menschen: Petra erledigt den Monatsablauf (Flugbuch → Abrechnungslauf
 * → Kontrolle → Abschluss → Versand) nur über sichtbare Beschriftungen – Menüpunkte, Knöpfe, Feldbeschriftungen –,
 * nie über Adressen. Gemessen wird je Schritt: Klicks, Eingaben, ob es eine Rückmeldung gibt und ob der nächste
 * Schritt auf der Seite angeboten wird (Wegweiser). Bericht: var/reports/ui-aufgaben.md.
 * Der Test schlägt an, wenn die Aufgabe nicht mehr lösbar ist oder mehr Bedienschritte braucht als das Budget.
 */
final class MonthlyBillingTaskTest extends DatabaseTestCase
{
    /** Höchstens so viele Bedienschritte (Klicks + Eingaben) für den ganzen Monatsablauf mit einem Flug. */
    private const BUDGET = 16;

    private Crawler $page;
    private int $clicks = 0;
    private int $inputs = 0;
    /** @var list<array{step: string, clicks: int, inputs: int, feedback: ?string, next: ?string, note: string}> */
    private array $log = [];

    /** Monatsablauf für November mit einer Reservierung: vom Dashboard bis zur versendeten Rechnung. */
    public function testPetraBillsTheMonth(): void
    {
        [$plane] = $this->seed();

        $this->open('/web');
        try {
            $this->runSteps($plane);
        } catch (\Throwable $e) {
            $this->log[] = ['step' => '✗ abgebrochen: ' . $e->getMessage(), 'clicks' => 0, 'inputs' => 0, 'feedback' => null, 'next' => null, 'note' => ''];
            $this->writeReport(false);
            throw $e;
        }

        $sent = (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM fres_invoice WHERE source = 'flyres' AND sent_at IS NOT NULL");
        $this->writeReport($sent === 1);
        self::assertSame(1, $sent, 'Am Ende ist die Rechnung versendet');
        self::assertLessThanOrEqual(self::BUDGET, $this->clicks + $this->inputs, 'Monatsablauf braucht zu viele Bedienschritte – Bericht: var/reports/ui-aufgaben.md');
        foreach ($this->log as $l) {
            if ($l['note'] === 'POST') {
                self::assertNotNull($l['feedback'], 'Keine Rückmeldung nach „' . $l['step'] . '“');
            }
        }
    }

    /** Die Schritte des Monatsablaufs, wie Petra sie anklickt. */
    private function runSteps(int $plane): void
    {

        // 1. Flugbuch: Flugzeug und Monat wählen, Zeiten der Reservierung eintragen, speichern
        $this->step('Flugbuch öffnen', function () {
            $this->clickMenu('Flugbuch');
        }, null);
        $this->step('Flugzeug und Monat wählen', function () use ($plane) {
            $form = $this->page->filter('form.fr-phead')->form();
            $form['flugzeug']->select((string) $plane);
            $form['monat']->setValue('2026-11');
            $this->inputs += 2;
            $this->page = $this->client->submit($form);
        }, null);
        $this->step('Zeiten eintragen und speichern', function () {
            $form  = $this->page->selectButton('Alles speichern')->form();
            $times = $this->page->filter('input.fl-times')->first()->attr('name');
            $base  = substr($times, 0, -strlen('[times]'));
            $form[$times]->setValue('09:05 09:50');
            $form[$base . '[landings]']->setValue('3');
            $this->inputs += 2;
            $this->submit($form);
        }, 'Monat prüfen');
        $this->step('Monat prüfen', function () {
            $this->submit($this->page->selectButton('Monat prüfen')->form());
        }, 'Abrechnungslauf');

        // 2. Abrechnungslauf: Entwürfe erstellen
        $this->step('Abrechnungslauf öffnen', function () {
            $this->nextOrMenu('Abrechnungslauf');
        }, 'Entwürfe erstellen');
        $this->step('Entwürfe erstellen', function () {
            $this->submit($this->page->selectButton('Entwürfe erstellen')->form());
        }, 'Kontrollieren');

        // 3. Kontrolle und Abschluss
        $this->step('Entwurf zur Kontrolle öffnen', function () {
            $this->clickLink('Kontrollieren');
        }, 'Kontrolliert');
        $this->step('Als kontrolliert markieren', function () {
            $this->submit($this->page->selectButton('Kontrolliert')->form());
        }, 'Abschließen');
        $this->step('Abschließen', function () {
            $this->submit($this->page->selectButton('Abschließen')->form());
        }, 'Versand');

        // 4. Versand
        $this->step('Versand öffnen', function () {
            $this->nextOrMenu('Versand');
        }, 'versenden');
        $this->step('Per Mail versenden', function () {
            $this->submit($this->page->filter('button:contains("Per Mail versenden")')->form());
        }, null);
    }

    /**
     * Führt einen Schritt aus und protokolliert Klicks, Eingaben, Rückmeldung und Wegweiser.
     * $next: Beschriftung, die danach im Hauptbereich (nicht im Menü) als nächster Schritt erkennbar sein sollte.
     */
    private function step(string $name, callable $do, ?string $next): void
    {
        [$c, $i] = [$this->clicks, $this->inputs];
        $this->posted = false;
        $do();
        $main     = $this->page->filter('.fr-main');
        // nur sichtbare Meldungen (ohne hidden), dazu Fehler an einzelnen Zeilen
        $msgs     = $main->filter('.fr-msg:not([hidden]), tr.fl-errmsg td');
        $feedback = $msgs->count() ? trim(preg_replace('/\s+/u', ' ', implode(' / ', $msgs->each(static fn (Crawler $n) => $n->text())))) : null;
        $found    = null;
        if ($next !== null) {
            $hit   = $main->filter('a, button')->reduce(static fn (Crawler $n) => mb_stripos($n->text(''), $next) !== false);
            $found = $hit->count() ? trim($hit->first()->text()) : null;
        }
        if (getenv('UI_SNAP')) { // Seiten für die Sichtprüfung ablegen (var/reports/ui-snap/NN.html)
            $dir = static::getContainer()->getParameter('kernel.project_dir') . '/var/reports/ui-snap';
            @mkdir($dir, 0775, true);
            file_put_contents(sprintf('%s/%02d.html', $dir, count($this->log) + 1), $this->client->getResponse()->getContent());
        }
        $this->log[] = ['step' => $name, 'clicks' => $this->clicks - $c, 'inputs' => $this->inputs - $i, 'feedback' => $feedback,
            'next' => $next === null ? null : ($found ?? '✗ „' . $next . '“ nicht angeboten'), 'note' => $this->posted ? 'POST' : ''];
    }

    private bool $posted = false;

    /** Öffnet eine Adresse (nur für den Einstieg). */
    private function open(string $url): void
    {
        $this->page = $this->client->request('GET', $url);
    }

    /** Klickt einen Menüpunkt in der Seitenleiste (1 Klick). */
    private function clickMenu(string $label): void
    {
        $this->clicks++;
        $this->page = $this->client->click($this->page->filter('.fr-side a.fr-nav')->reduce(static fn (Crawler $n) => trim($n->text()) === $label)->link());
    }

    /** Klickt einen Link im Hauptbereich anhand seiner Beschriftung (1 Klick). */
    private function clickLink(string $label): void
    {
        $this->clicks++;
        $this->page = $this->client->click($this->page->filter('.fr-main a')->reduce(static fn (Crawler $n) => str_contains($n->text(''), $label))->first()->link());
    }

    /** Nimmt den Wegweiser im Hauptbereich, wenn es ihn gibt – sonst den Menüpunkt (beides 1 Klick). */
    private function nextOrMenu(string $label): void
    {
        $hit = $this->page->filter('.fr-main a')->reduce(static fn (Crawler $n) => str_contains($n->text(''), $label));
        if ($hit->count()) {
            $this->clickLink($label);
        } else {
            $this->clickMenu($label);
        }
    }

    /** Schickt ein Formular ab (1 Klick) und folgt der Weiterleitung. */
    private function submit(\Symfony\Component\DomCrawler\Form $form): void
    {
        $this->clicks++;
        $this->posted = true;
        $this->client->submit($form);
        $this->page = $this->client->getResponse()->isRedirect() ? $this->client->followRedirect() : $this->client->getCrawler();
        self::assertLessThan(400, $this->client->getResponse()->getStatusCode(), 'Fehler nach dem Abschicken');
    }

    /** Schreibt das Schrittprotokoll nach var/reports/ui-aufgaben.md. */
    private function writeReport(bool $done): void
    {
        $md = "# Aufgabe „Monat abrechnen“ (automatisch, " . date('d.m.Y H:i') . ")\n\n"
            . ($done ? 'Erledigt' : '**Nicht erledigt**') . ' mit ' . $this->clicks . ' Klicks und ' . $this->inputs . ' Eingaben (Budget '
            . self::BUDGET . ").\n\n| Schritt | Klicks | Eingaben | Rückmeldung | Nächster Schritt angeboten |\n|---|---|---|---|---|\n";
        foreach ($this->log as $l) {
            $md .= '| ' . $l['step'] . ' | ' . $l['clicks'] . ' | ' . $l['inputs'] . ' | ' . ($l['feedback'] ?? ($l['note'] ? '✗ keine' : '–'))
                . ' | ' . ($l['next'] ?? '–') . " |\n";
        }
        $dir = static::getContainer()->getParameter('kernel.project_dir') . '/var/reports';
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/ui-aufgaben.md', $md);
    }

    /** Mandant mit Abrechnung (Probebetrieb), Preisen, Kunde mit Guthaben und Mail sowie einer Reservierung am 10.11.2026. */
    private function seed(): array
    {
        $t     = $this->createTenant();
        $cid   = $t->getId();
        $admin = $this->createUser($t, 'petra', ['ROLE_PILOT', 'ROLE_ADMIN', 'ROLE_SYSTEM_ADMIN']);
        $pilot = $this->createUser($t, 'pilot');
        $fi    = $this->createUser($t, 'lehrer', ['ROLE_FI']);
        $plane = $this->createAircraft($t, 'D-EFLB');

        $school = (new FlightType($cid, 'A', 'Ausbildung'))->setWithInstructor(true)->setRateKind('school')->touchBy('test');
        foreach ([(new ClientBilling($cid))->setEnabled(true)->setTestMail('test@example.com')->setSenderName('Testverein e. V.')
                     ->setSenderStreet('Am Flugplatz 1')->setSenderZip('67547')->setSenderCity('Worms')->setSenderEmail('info@example.com')
                     ->setSenderPhone('06241 1234')->setContactName('Petra Test')->setIban('DE02120300000000202051')->setTaxNumber('44/123/45678')->touchBy('test'),
                  $school, (new FlightType($cid, 'C', 'Charter'))->setRateKind('charter')->touchBy('test'),
                  (new LandingFeeRule($cid, 'EDFV', new \DateTimeImmutable('2026-01-01'), '10.00000'))->setPriceBasis('netto')->touchBy('test'),
                  new TaxiRule($cid, new \DateTimeImmutable('2021-02-01'), 3, 2),
                  (new AircraftRate($cid, $plane->getId(), null, 'charter', new \DateTimeImmutable('2026-01-01'), '2.00000'))->touchBy('test'),
                  (new InstructorRate($cid, null, new \DateTimeImmutable('2026-01-01'), '0.50000'))->touchBy('test'),
                  (new AccountBilling($pilot->getId(), $cid))->setCustomerNumber('1001')->setInvoiceByMail(true)->setStreet('Hauptstr. 1')->setZip('67547')->setCity('Worms')] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();

        $conn = $this->em->getConnection();
        $conn->insert('FRes_airfield', ['airfield' => 'Worms', 'kennung' => 'EDFV']);
        $field = (int) $conn->lastInsertId();
        $conn->insert('FRes_booking', ['airfieldID' => $field, 'clientid' => $cid, 'aircraftID' => $plane->getId(), 'itemstart' => '2026-11-10 10:00:00',
            'itemstop' => '2026-11-10 12:00:00', 'status' => '0', 'createdDate' => '2026-11-01 08:00:00', 'flightpurposeID' => 2,
            'owner_user_id' => $pilot->getId(), 'createdByUserID' => $pilot->getId(), 'flightinstructor' => $fi->getId()]);
        $this->loginAs($admin);

        return [$plane->getId()];
    }
}
