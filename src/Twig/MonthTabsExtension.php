<?php

namespace App\Twig;

use App\Billing\MonthOverview;
use App\Service\OpenTabs;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Reiterzeile der Monatsabrechnung für alle ihre Seiten: die vier Schritte (erledigte mit Haken) und dahinter die
 * geöffneten Bordbücher, Plätze und Fluglisten (mit × zum Schließen). Der zuletzt gewählte Monat steht in der Sitzung, damit
 * Bordbuch, Flugliste und Versand denselben Monat zeigen.
 */
final class MonthTabsExtension extends AbstractExtension
{
    /** Kurze Namen der Schritte für die Reiter. */
    public const STEPS = [1 => 'Flugzeuge & Shop', 2 => 'Flugplätze', 3 => 'Rechnungen', 4 => 'Versand'];

    /** Bekommt Monatsstand, offene Reiter, Anfrage, Anmeldung und URL-Erzeuger. */
    public function __construct(
        private readonly MonthOverview $overview,
        private readonly OpenTabs $tabs,
        private readonly RequestStack $requests,
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** Meldet fr_month_tabs an. */
    public function getFunctions(): array
    {
        return [new TwigFunction('fr_month_tabs', [$this, 'items'])];
    }

    /**
     * Reiter für ph.tabs(): Schritte 1–4 und offene Reiter.
     * @param int|null    $step    aktiver Schritt (null = keiner)
     * @param string|null $openKey aktiver offener Reiter (Bordbuch/Platz)
     */
    public function items(?int $step = null, ?string $openKey = null, ?\DateTimeInterface $month = null): array
    {
        $cid   = $this->clientid();
        $month = $month !== null ? \DateTimeImmutable::createFromInterface($month)->modify('first day of this month')->setTime(0, 0) : $this->month();
        $done  = $cid ? $this->done($cid, $month) : [];
        $out   = [];
        foreach (self::STEPS as $n => $label) {
            $out[] = ['label' => $n . ' ' . $label, 'icon' => in_array($n, $done, true) ? 'check' : null, 'active' => $n === $step,
                'href' => $n === 4 ? $this->urls->generate('modern_dispatch') : $this->urls->generate('modern_month', ['monat' => $month->format('Y-m'), 'schritt' => $n])];
        }
        foreach ($this->tabs->items('monat', $openKey) as $t) {
            $out[] = $t + ['icon' => ['P' => 'pin', 'L' => 'chart', 'R' => 'file'][$t['key'][0]] ?? 'plane', 'close' => ['area' => 'monat', 'key' => $t['key']]];
        }

        return $out;
    }

    /** Sekunden, die ein gemerkter Stand der Schritte gilt (Änderungen anderer Nutzer kommen spätestens dann an). */
    public const STEPS_TTL = 120;

    /**
     * Erledigte Schritte des Monats – aus der Sitzung, solange der Stand frisch ist und seitdem nichts gespeichert wurde
     * (jedes POST verwirft ihn, siehe MonthStepsInvalidator); sonst neu berechnet. Spart die doppelte Berechnung je Seite.
     * @return list<int>
     */
    private function done(int $cid, \DateTimeImmutable $month): array
    {
        $session = $this->requests->getMainRequest()?->hasSession() ? $this->requests->getSession() : null;
        $key     = 'monat.schritte.' . $cid . '.' . $month->format('Y-m');
        $hit     = $session?->get($key);
        if (is_array($hit) && $hit['at'] > microtime(true) - self::STEPS_TTL && $hit['at'] > (float) $session->get(self::INVALIDATED, 0)) {
            return $hit['done'];
        }
        $done = $this->overview->stepsFor($cid, $month)['done'];
        $this->rememberSteps($month, $done);

        return $done;
    }

    /** Merkt den gerade berechneten Stand der Schritte (z. B. von der Monatsseite, die ihn ohnehin berechnet). */
    public function rememberSteps(\DateTimeImmutable $month, array $done): void
    {
        $req = $this->requests->getMainRequest();
        if ($req?->hasSession()) {
            $req->getSession()->set('monat.schritte.' . $this->clientid() . '.' . $month->format('Y-m'), ['at' => microtime(true), 'done' => array_values($done)]);
        }
    }

    /** Sitzungsschlüssel: Zeitpunkt der letzten Änderung (POST) – ältere gemerkte Schritte gelten nicht mehr. */
    public const INVALIDATED = 'monat.schritte.verworfen';

    /** Merkt den gewählten Monat in der Sitzung. */
    public function remember(\DateTimeImmutable $month): void
    {
        $this->requests->getSession()->set($this->sessionKey(), $month->format('Y-m'));
    }

    /** Zuletzt gewählter Monat, sonst der vorgeschlagene (Vormonat). */
    public function month(): \DateTimeImmutable
    {
        $req = $this->requests->getMainRequest();

        return MonthOverview::parseMonth($req?->hasSession() ? (string) $req->getSession()->get($this->sessionKey(), '') : '');
    }

    /** Sitzungsschlüssel je Mandant. */
    private function sessionKey(): string
    {
        return 'monat.gewaehlt.' . $this->clientid();
    }

    /** Mandant des angemeldeten Nutzers (0 = keiner). */
    private function clientid(): int
    {
        $u = $this->security->getUser();

        return $u !== null && method_exists($u, 'getClientid') ? (int) $u->getClientid() : 0;
    }
}
