<?php

namespace App\Controller;

use App\Entities\Clients;
use App\Entities\Users;
use App\Entity\FresApiToken;
use App\Security\PasswordLinkService;
use App\Security\PasswordPolicy;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Passwort festlegen ueber einen einmaligen Mail-Link, ohne Anmeldung.
 *
 * 1. /web/passwort-vergessen: Verein + Nutzername. Antwort IMMER gleich ("Wenn es das Konto gibt ..."),
 *    damit niemand ausprobieren kann, welche Konten es gibt. Bremse je Konto und je Anschluss.
 *    -> Link "reset" (1 Stunde). Einladungslinks ("invite", 7 Tage) verschickt die Nutzerverwaltung.
 * 2. /web/passwort-neu/{token}: Link pruefen, Token in die Sitzung legen und auf /web/passwort-neu
 *    weiterleiten (Token steht danach nicht mehr in der Adresszeile/Browser-Historie).
 * 3. Neues Passwort nach PasswordPolicy setzen. Danach: alle Links des Kontos entwertet, App-Tokens
 *    abgemeldet; bei "reset" Info-Mail "Dein Passwort wurde geaendert".
 *
 * Erzeugen, Pruefen und Versand der Links: App\Security\PasswordLinkService.
 */
final class PasswordResetController extends AbstractController
{
    private const SESSION_KEY = 'password_reset_token';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
        private readonly PasswordLinkService $links,
        private readonly \App\Mail\MailAddresses $mails,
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
                $clientid  = (int) Clients::GetClientIdByName($this->em, $client);
                $ipLimit   = $this->passwordResetIpLimiter->create((string) $request->getClientIp())->consume(1);
                $userLimit = $this->passwordResetUserLimiter->create($clientid . '|' . mb_strtolower($username))->consume(1);

                if (!$ipLimit->isAccepted() || !$userLimit->isAccepted()) {
                    $this->audit->log('password.reset_throttled', ['clientid' => $clientid], $username);
                    $errors[] = 'Du hast schon mehrere Links angefordert. Bitte schau in dein Postfach (auch im Spam-Ordner) oder versuch es in einer Stunde noch einmal.';
                } else {
                    $user   = $clientid ? Users::GetUserObjectByName($this->em, $username, $clientid) : null;
                    $reason = $user === null ? 'unknown' : $this->links->blockReason($user);
                    if ($reason === null) {
                        $sent = $this->links->createAndSend($user, PasswordLinkService::RESET, $request->getClientIp());
                        $this->audit->log('password.reset_requested', ['clientid' => $clientid, 'sent' => $sent, 'targetUserId' => $user->getId()], $username);
                    } else {
                        // Gleiche Antwort wie im Erfolgsfall, nur das Audit-Log kennt den Grund
                        $this->audit->log('password.reset_requested', ['clientid' => $clientid, 'sent' => false, 'reason' => $reason], $username);
                    }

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

    /** Link aus der Mail. Token in die Sitzung, dann auf die Seite ohne Token. */
    public function link(string $token, Request $request): Response
    {
        $request->getSession()->set(self::SESSION_KEY, $token);

        return $this->redirectToRoute('password_reset');
    }

    /** Neues Passwort setzen. */
    public function reset(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $session = $request->getSession();
        $token   = (string) $session->get(self::SESSION_KEY, '');
        $link    = $token !== '' ? $this->links->findUsable($token) : null;
        if ($link === null) {
            $session->remove(self::SESSION_KEY);

            return $this->page('login/password_invalid.html.twig', [], Response::HTTP_GONE);
        }
        $user     = $link->getUser();
        $personal = [$user->getUsername(), $user->getFirstname(), $user->getLastname(), $user->getEmail(), $this->links->clientName($user)];
        $errors   = [];

        if ($request->isMethod('POST')) {
            $pass  = trim((string) $request->request->get('password', ''));
            $pass2 = trim((string) $request->request->get('password_check', ''));
            if ($pass === '') {
                $errors[] = 'Bitte gib ein Passwort ein.';
            } elseif ($pass !== $pass2) {
                $errors[] = 'Die Passwörter sind nicht identisch.';
            } else {
                $errors = PasswordPolicy::validate($pass, $personal);
            }

            if (!$errors) {
                $firstPassword = $user->getPassword() === '' || $user->getPassword() === null;
                $user->setPassword(Users::CreateNewPassword($user, $hasher, $pass));
                $link->markUsed();
                $this->em->flush();
                $this->links->invalidateAll($user);
                $this->mails->markMainVerified((int) $user->getId());   // der Link ging an diese Adresse – damit ist sie bestätigt
                $this->em->getRepository(FresApiToken::class)->deleteAllForUser((int) $user->getId());
                $session->remove(self::SESSION_KEY);

                $this->audit->log($link->isInvite() ? 'user.invite_accepted' : 'password.reset_done',
                    ['clientid' => $user->getClientid(), 'targetUserId' => $user->getId()], $user->getUserIdentifier());
                if (!$firstPassword) {
                    $this->links->send($user, 'Dein Passwort wurde geändert', 'emails/password_changed.html.twig', [
                        'user' => $user, 'loginUrl' => $this->publicUrl . '/login',
                    ]);
                }

                return $this->page('login/password_done.html.twig', [
                    'welcome' => $firstPassword, 'username' => $user->getUsername(), 'clientName' => $this->links->clientName($user),
                ]);
            }
        }

        return $this->page('login/password_reset.html.twig', [
            'name'      => trim($user->getFirstname() . ' ' . $user->getLastname()),
            'username'  => $user->getUsername(),
            'personal'  => $personal,
            'errors'    => $errors,
            'expiresAt' => $link->getExpiresAt(),
            'welcome'   => $user->getPassword() === '' || $user->getPassword() === null,
        ]);
    }

    private function page(string $template, array $data, int $status = 200): Response
    {
        $response = $this->render($template, $data, new Response('', $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
