<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Brute-Force-Bremse fuer die JSON-Logins (/api/login, /api/verify, /api/tokens).
 *
 * Diese Wege pruefen das Passwort direkt mit dem Hasher, darum greift das login_throttling der
 * Firewall dort nicht. Das Muster entspricht Symfonys Web-Login:
 *  - je Nutzername + IP: 5 Fehlversuche in 15 Minuten. Ein Angreifer kann so ein fremdes Konto
 *    nicht von seiner eigenen IP aus fuer alle sperren.
 *  - je IP insgesamt: 100 Fehlversuche in 15 Minuten, gegen das Durchprobieren vieler Nutzernamen.
 *    Der Wert ist grosszuegig, weil Joomla /api/verify fuer alle Mitglieder von EINER Server-IP aus
 *    aufruft.
 * Gezaehlt werden nur Fehlversuche. Eine erfolgreiche Anmeldung setzt den Zaehler des Nutzers
 * zurueck.
 */
final class ApiLoginThrottle
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $apiLoginUserLimiter,
        private readonly RateLimiterFactoryInterface $apiLoginIpLimiter,
    ) {}

    /** 429-Antwort, wenn gebremst wird, sonst null. Verbraucht nichts. */
    public function deny(Request $request, string $username, ?int $clientid): ?JsonResponse
    {
        $user = $this->apiLoginUserLimiter->create($this->userKey($request, $username, $clientid))->consume(0);
        $ip   = $this->apiLoginIpLimiter->create($this->ipKey($request))->consume(0);
        if ($user->getRemainingTokens() > 0 && $ip->getRemainingTokens() > 0) {
            return null;
        }
        $retry = max($user->getRetryAfter()->getTimestamp(), $ip->getRetryAfter()->getTimestamp()) - time();

        return new JsonResponse(
            ['success' => false, 'error' => 'too_many_attempts', 'retryAfter' => max(1, $retry)],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) max(1, $retry)]
        );
    }

    public function failed(Request $request, string $username, ?int $clientid): void
    {
        $this->apiLoginUserLimiter->create($this->userKey($request, $username, $clientid))->consume(1);
        $this->apiLoginIpLimiter->create($this->ipKey($request))->consume(1);
    }

    public function succeeded(Request $request, string $username, ?int $clientid): void
    {
        $this->apiLoginUserLimiter->create($this->userKey($request, $username, $clientid))->reset();
    }

    private function userKey(Request $request, string $username, ?int $clientid): string
    {
        return ($clientid ?? 0) . '|' . mb_strtolower(trim($username)) . '|' . $this->ipKey($request);
    }

    private function ipKey(Request $request): string
    {
        return $request->getClientIp() ?? 'unknown';
    }
}
