<?php

namespace App\EventSubscriber;

use App\Twig\MonthTabsExtension;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Verwirft den gemerkten Stand der Monatsschritte (Haken an den Reitern), sobald etwas gespeichert wird: Jedes POST im
 * modernen Web kann Flüge, Belege oder Prüfungen ändern, danach rechnet die nächste Seite die Schritte neu.
 */
final class MonthStepsInvalidator implements EventSubscriberInterface
{
    /** Hört auf jede eingehende Anfrage. */
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => 'onRequest'];
    }

    /** Merkt bei einem POST den Zeitpunkt – gemerkte Schritte davor gelten nicht mehr. */
    public function onRequest(RequestEvent $event): void
    {
        $req = $event->getRequest();
        if (!$event->isMainRequest() || !$req->isMethod('POST') || !$req->hasSession() || !str_starts_with($req->getPathInfo(), '/web/')
            || $req->getPathInfo() === '/web/reiter/schliessen') {   // Reiter schließen ändert keine Daten
            return;
        }
        $req->getSession()->set(MonthTabsExtension::INVALIDATED, microtime(true));
    }
}
