<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sicherheits-Header fuer alle Antworten.
 *
 * - frame-ancestors: Nur FlyRes selbst und die Joomla-Seite (app.cors_allowed_origins) duerfen
 *   FlyRes in einem iframe anzeigen. Schuetzt vor Clickjacking: Eine fremde Seite legt FlyRes
 *   unsichtbar ueber eigene Knoepfe, und der angemeldete Admin loest so z. B. "Loeschen" aus.
 *   Das ist bewusst KEINE volle Content-Security-Policy, weil die Seiten Inline-Skripte nutzen.
 *   X-Frame-Options kann nicht mehrere Origins erlauben und entfaellt darum.
 * - nosniff: Der Browser raet keinen Dateityp (z. B. Text als Skript).
 * - Referrer-Policy: Fremde Seiten sehen nur die Domain, keine FlyRes-Pfade mit IDs.
 * Vorhandene Header einer Antwort werden nicht ueberschrieben.
 */
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    private string $frameAncestors;

    public function __construct(string $allowedOrigins)
    {
        $origins = array_values(array_filter(array_map('trim', explode(',', $allowedOrigins))));
        $this->frameAncestors = trim("'self' " . implode(' ', $origins));
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        if (!$headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', 'frame-ancestors ' . $this->frameAncestors);
        }
        if (!$headers->has('X-Content-Type-Options')) {
            $headers->set('X-Content-Type-Options', 'nosniff');
        }
        if (!$headers->has('Referrer-Policy')) {
            $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
    }
}
