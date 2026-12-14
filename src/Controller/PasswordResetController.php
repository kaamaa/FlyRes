<?php

namespace App\Controller;

use App\Entities\Clients;
use App\Entities\Users;
use App\Entity\FresAccounts;
use App\Entity\FresApiToken;
use App\Entity\FresClient;
use App\Entity\FresPasswordReset;
use App\Security\PasswordPolicy;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * "Passwort vergessen" ohne Anmeldung.
 *
 * 1. /web/passwort-vergessen: Verein + Nutzername. Antwort IMMER gleich ("Wenn es das Konto gibt ..."),
 *    damit niemand ausprobieren kann, welche Konten es gibt. Bremse je Konto und je Anschluss.
 * 2. Mail mit einmaligem Link (1 Stunde gueltig). In der DB nur der SHA-256-Hash.
 *    Die Linkadresse kommt aus app.public_url (nicht aus dem Host-Header der Anfrage).
 * 3. /web/passwort-neu/{token}: Link pruefen, Token in die Sitzung legen und auf /web/passwort-neu
 *    weiterleiten (Token steht danach nicht mehr in der Adresszeile/Browser-Historie).
 * 4. Neues Passwort nach PasswordPolicy setzen. Danach: Link verbraucht, alle anderen Links des
 *    Kontos ungueltig, App-Tokens abgemeldet, Info-Mail "Dein Passwort wurde geaendert".
 *
 * Kein Link fuer geloeschte/gesperrte Konten, deaktivierte Vereine oder Konten ohne gueltige Mail.
 */
final class PasswordResetController extends AbstractController
{
    public const LIFETIME = '+1 hour';
    private const SESSION_KEY = 'password_reset_token';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
        private readonly MailerInterface $mailer,
        private readonly RateLimiterFactoryInterface $passwordResetUserLimiter,
        private readonly RateLimiterFactoryInterface $passwordResetIpLimiter,
        private readonly string $publicUrl,
    ) {
    }

    /** Schritt 1: Formular und Anforderung. */
    public function request(Request $request): Response
    {
        $clients  = Clients::GetAllClientsForListbox($this->em);
        $client   = trim((string) $request->request->get('client', $request->query->get('client', 'ASW')));
        $username = trim((string) $request->request->get('username', ''));
        $errors   = [];

        if ($request->isMethod('POST')) {
            if ($username === '') {
                $errors[] = 'Bitte gib deinen Benutzernamen ein.';
            } else {
                $clientid = Clients::GetClientIdByName($this->em, $client);
                $ipLimit   = $this->passwordResetIpLimiter->create((string) $request->getClientIp())->consume(1);
                $userLimit = $this->passwordResetUserLimiter->create($clientid . '|' . mb_strtolower($username))->consume(1);

                if (!$ipLimit->isAccepted() || !$userLimit->isAccepted()) {
                    $this->audit->log('password.reset_throttled', ['clientid' => $clientid], $username);
                    $errors[] = 'Du hast schon mehrere Links angefordert. Bitte schau in dein Postfach (auch im Spam-Ordner) oder versuch es in einer Stunde noch einmal.';
                } else {
                    $this->sendLinkIfEligible($clientid, $username, $request);

                    return $this->page('login/password_sent.html.twig', ['client' => $client]);
                }
            }
        }

        return $this->page('login/password_forgot.html.twig', [
            'clients'  => $clients,
            'selected' => $client,
            'username' => $username,
            'errors'   => $errors,
        ]);
    }

    /** Schritt 3: Link aus der Mail. Token in die Sitzung, dann auf die Seite ohne Token. */
    public function link(string $token, Request $request): Response
    {
        $request->getSession()->set(self::SESSION_KEY, $token);

        return $this->redirectToRoute('password_reset');
    }

    /** Schritt 4: neues Passwort setzen. */
    public function reset(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $session = $request->getSession();
        $token   = (string) $session->get(self::SESSION_KEY, '');
        $reset   = $token !== '' ? $this->findUsable($token) : null;
        if ($reset === null) {
            $session->remove(self::SESSION_KEY);

            return $this->page('login/password_invalid.html.twig', [], Response::HTTP_GONE);
        }
        $user     = $reset->getUser();
        $personal = [$user->getUsername(), $user->getFirstname(), $user->getLastname(), $user->getEmail(), $this->clientName($user)];
        $errors   = [];

        if ($request->isMethod('POST')) {
            $pass  = trim((string) $request->request->get('password', ''));
            $pass2 = trim((string) $request->request->get('password_check', ''));
            if ($pass === '') {
                $errors[] = 'Bitte gib ein neues Passwort ein.';
            } elseif ($pass !== $pass2) {
                $errors[] = 'Die Passwörter sind nicht identisch.';
            } else {
                $errors = PasswordPolicy::validate($pass, $personal);
            }

            if (!$errors) {
                $user->setPassword(Users::CreateNewPassword($user, $hasher, $pass));
                $reset->markUsed();
                $this->em->flush();
                // Alle anderen offenen Links des Kontos entwerten, App-Anmeldungen beenden
                $this->em->createQuery('UPDATE App\Entity\FresPasswordReset r SET r.usedAt = :now WHERE r.user = :u AND r.usedAt IS NULL')
                    ->setParameter('now', new \DateTimeImmutable())->setParameter('u', $user)->execute();
                $this->em->getRepository(FresApiToken::class)->deleteAllForUser((int) $user->getId());
                $session->remove(self::SESSION_KEY);

                $this->audit->log('password.reset_done', ['clientid' => $user->getClientid(), 'targetUserId' => $user->getId()], $user->getUserIdentifier());
                $this->sendMail($user, 'Dein Passwort wurde geändert', 'emails/password_changed.html.twig', [
                    'user' => $user, 'loginUrl' => $this->publicUrl . '/login',
                ]);

                return $this->page('login/password_done.html.twig', []);
            }
        }

        return $this->page('login/password_reset.html.twig', [
            'name'      => trim($user->getFirstname() . ' ' . $user->getLastname()),
            'username'  => $user->getUsername(),
            'personal'  => $personal,
            'errors'    => $errors,
            'expiresAt' => $reset->getExpiresAt(),
        ]);
    }

    private function sendLinkIfEligible(?int $clientid, string $username, Request $request): void
    {
        $user = $clientid ? Users::GetUserObjectByName($this->em, $username, $clientid) : null;
        $reason = match (true) {
            $user === null                                   => 'unknown',
            Users::isDeleted($user) || Users::isLocked($user) => 'locked',
            !$this->clientActive((int) $user->getClientid())  => 'client_inactive',
            !filter_var(trim((string) $user->getEmail()), FILTER_VALIDATE_EMAIL) => 'no_mail',
            default                                          => null,
        };
        if ($reason !== null) {
            // Gleiche Antwort wie im Erfolgsfall, nur das Audit-Log kennt den Grund
            $this->audit->log('password.reset_requested', ['clientid' => $clientid, 'sent' => false, 'reason' => $reason], $username);

            return;
        }

        // Alte, abgelaufene Eintraege aufraeumen (Audit-Log behaelt die Geschichte)
        $this->em->createQuery('DELETE FROM App\Entity\FresPasswordReset r WHERE r.expiresAt < :cut')
            ->setParameter('cut', new \DateTimeImmutable('-1 day'))->execute();

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $reset = new FresPasswordReset($user, hash('sha256', $token), new \DateTimeImmutable(self::LIFETIME), $request->getClientIp());
        $this->em->persist($reset);
        $this->em->flush();

        $this->audit->log('password.reset_requested', ['clientid' => $clientid, 'sent' => true, 'targetUserId' => $user->getId()], $username);
        $this->sendMail($user, 'Passwort zurücksetzen', 'emails/password_reset.html.twig', [
            'user'      => $user,
            'link'      => $this->publicUrl . $this->generateUrl('password_reset_link', ['token' => $token]),
            'expiresAt' => $reset->getExpiresAt(),
        ]);
    }

    private function findUsable(string $token): ?FresPasswordReset
    {
        $reset = $this->em->getRepository(FresPasswordReset::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if ($reset === null || !$reset->isUsable()) {
            return null;
        }
        $user = $reset->getUser();
        // Inzwischen gesperrt/geloescht oder Verein deaktiviert: Link gilt nicht mehr
        if (Users::isDeleted($user) || Users::isLocked($user) || !$this->clientActive((int) $user->getClientid())) {
            return null;
        }

        return $reset;
    }

    private function sendMail(FresAccounts $user, string $subject, string $template, array $data): void
    {
        $message = (new Email())
            ->subject('FlyRes · ' . $subject)
            ->from($this->getParameter('mail_from'))
            ->to(trim((string) $user->getEmail()))
            ->html($this->renderView($template, $data));
        try {
            $this->mailer->send($message);
        } catch (\Throwable $e) {
            // Nicht verraten, ob es das Konto gibt; Fehler nur protokollieren
            error_log('FlyRes: Passwort-Mail an Nutzer ' . $user->getId() . ' fehlgeschlagen: ' . $e->getMessage());
            $this->audit->log('password.mail_failed', ['targetUserId' => $user->getId(), 'subject' => $subject]);
        }
    }

    private function clientActive(int $clientid): bool
    {
        $client = $this->em->find(FresClient::class, $clientid);

        return $client !== null && $client->isActive();
    }

    private function clientName(FresAccounts $user): string
    {
        $client = $this->em->find(FresClient::class, (int) $user->getClientid());

        return $client ? (string) $client->getName() : '';
    }

    private function page(string $template, array $data, int $status = 200): Response
    {
        $response = $this->render($template, $data, new Response('', $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
