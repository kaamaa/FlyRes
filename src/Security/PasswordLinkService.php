<?php

namespace App\Security;

use App\Entities\Users;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Entity\FresPasswordReset;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Einmalige Links zum Festlegen eines Passworts (Tabelle fres_password_reset).
 *  - "reset":  "Passwort vergessen", 1 Stunde gueltig
 *  - "invite": vom Admin geschickt (neuer Nutzer oder "Link schicken"), 7 Tage gueltig
 * Ein neuer Link entwertet alle offenen Links desselben Kontos. Gespeichert wird nur der Hash.
 * Linkadresse aus app.public_url (nie aus dem Host-Header der Anfrage).
 */
final class PasswordLinkService
{
    public const RESET  = 'reset';
    public const INVITE = 'invite';

    private const LIFETIME = [self::RESET => '+1 hour', self::INVITE => '+7 days'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        #[Autowire('%app.public_url%')] private readonly string $publicUrl,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
    ) {
    }

    /** Gueltige, einzelne Mailadresse des Kontos oder null. */
    public static function mailOf(FresAccounts $user): ?string
    {
        $mail = trim((string) $user->getEmail());

        return filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : null;
    }

    /** Kann das Konto ueberhaupt einen Link bekommen/benutzen? Sonst Grund als Text. */
    public function blockReason(FresAccounts $user): ?string
    {
        return match (true) {
            Users::isDeleted($user)                        => 'deleted',
            Users::isLocked($user)                         => 'locked',
            !$this->clientActive((int) $user->getClientid()) => 'client_inactive',
            self::mailOf($user) === null                   => 'no_mail',
            default                                        => null,
        };
    }

    /**
     * Legt einen Link an und verschickt ihn. Gibt false zurueck, wenn die Mail nicht rausging
     * (der Link ist dann trotzdem angelegt; ein neuer Versuch entwertet ihn).
     *
     * @param array<string,mixed> $mailData zusaetzliche Werte fuer die Mailvorlage (z. B. invitedBy)
     */
    public function createAndSend(FresAccounts $user, string $purpose, ?string $ip, array $mailData = []): bool
    {
        $now = new \DateTimeImmutable();
        // Aufraeumen (Audit-Log behaelt die Geschichte) und alte offene Links des Kontos entwerten
        $this->em->createQuery('DELETE FROM App\Entity\FresPasswordReset r WHERE r.expiresAt < :cut')
            ->setParameter('cut', $now->modify('-1 day'))->execute();
        $this->invalidateAll($user);

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $link  = new FresPasswordReset($user, hash('sha256', $token), $now->modify(self::LIFETIME[$purpose]), $ip, $purpose);
        $this->em->persist($link);
        $this->em->flush();

        $url = $this->publicUrl . $this->urls->generate('password_reset_link', ['token' => $token]);
        [$subject, $template] = $purpose === self::INVITE
            ? ['Willkommen – leg dein Passwort fest', 'emails/user_invite.html.twig']
            : ['Passwort zurücksetzen', 'emails/password_reset.html.twig'];

        return $this->send($user, $subject, $template, $mailData + [
            'user' => $user, 'link' => $url, 'expiresAt' => $link->getExpiresAt(),
            'firstPassword' => $user->getPassword() === '' || $user->getPassword() === null,
            'clientName' => $this->clientName($user),
        ]);
    }

    /** Gueltiger Link zum Klartext-Token oder null (abgelaufen, benutzt, Konto/Verein gesperrt). */
    public function findUsable(string $token): ?FresPasswordReset
    {
        $link = $this->em->getRepository(FresPasswordReset::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if ($link === null || !$link->isUsable()) {
            return null;
        }
        $reason = $this->blockReason($link->getUser());

        // Ohne Mailadresse darf ein bereits verschickter Link trotzdem benutzt werden
        return ($reason === null || $reason === 'no_mail') ? $link : null;
    }

    /** Alle offenen Links des Kontos entwerten (nach neuem Passwort oder neuem Link). */
    public function invalidateAll(FresAccounts $user): void
    {
        $this->em->createQuery('UPDATE App\Entity\FresPasswordReset r SET r.usedAt = :now WHERE r.user = :u AND r.usedAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable())->setParameter('u', $user)->execute();
    }

    /** Konto-IDs mit offener Einladung (fuer die Nutzerliste). @param list<int> $userIds @return array<int,true> */
    public function openInvites(array $userIds): array
    {
        if (!$userIds) {
            return [];
        }
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(r.user) AS uid FROM App\Entity\FresPasswordReset r
             WHERE r.user IN (:ids) AND r.purpose = :p AND r.usedAt IS NULL AND r.expiresAt > :now'
        )->setParameter('ids', $userIds)->setParameter('p', self::INVITE)->setParameter('now', new \DateTimeImmutable())->getScalarResult();

        return array_fill_keys(array_map(fn ($r) => (int) $r['uid'], $rows), true);
    }

    public function send(FresAccounts $user, string $subject, string $template, array $data): bool
    {
        $mail = self::mailOf($user);
        if ($mail === null) {
            return false;
        }
        try {
            $this->mailer->send((new Email())
                ->subject('FlyRes · ' . $subject)
                ->from($this->mailFrom)
                ->to($mail)
                ->html($this->twig->render($template, $data)));

            return true;
        } catch (\Throwable $e) {
            error_log('FlyRes: Passwort-Mail an Nutzer ' . $user->getId() . ' fehlgeschlagen: ' . $e->getMessage());

            return false;
        }
    }

    public function clientName(FresAccounts $user): string
    {
        $client = $this->em->find(FresClient::class, (int) $user->getClientid());

        return $client ? (string) $client->getName() : '';
    }

    private function clientActive(int $clientid): bool
    {
        $client = $this->em->find(FresClient::class, $clientid);

        return $client !== null && $client->isActive();
    }
}
