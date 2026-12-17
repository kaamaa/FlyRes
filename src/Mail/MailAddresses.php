<?php

namespace App\Mail;

use App\Entity\AccountMail;
use App\Entity\FresAccounts;
use App\Entity\FresClient;
use App\Entity\MailVerification;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Mailadressen der Konten: prüfen (Format, Domain nimmt Mails an, Hauptadresse im Verein eindeutig), neue oder
 * geänderte Adressen per Bestätigungslink übernehmen (Hauptadresse erst nach dem Klick, bis dahin gilt die alte),
 * zweite Adresse mit Häkchen „Rechnungen“/„Buchungsmails“ und Empfänger für Rechnungen und Buchungsmails ermitteln.
 */
class MailAddresses
{
    /** Bekommt Datenbank, Mailversand, Links, Vorlagen und Protokoll. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly AuditLogger $audit,
        #[Autowire('%app.public_url%')] private readonly string $publicUrl,
        #[Autowire('%mail_from%')] private readonly string $mailFrom,
        #[Autowire('%env(default:mail_domain_check_default:MAIL_DOMAIN_CHECK)%')] private readonly string $domainCheck = '1',
    ) {
    }

    /**
     * Prüft eine Adresse: Format, Domain (MX bzw. A-Eintrag) und – für Hauptadressen – Eindeutigkeit im Verein.
     * Liefert eine Fehlermeldung oder null.
     */
    public function check(int $cid, string $email, ?int $exceptAccountId, bool $unique = true): ?string
    {
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'Die Mailadresse „' . $email . '“ ist nicht gültig.';
        }
        $domain = substr(strrchr($email, '@'), 1);
        if ($this->domainCheck !== '0' && !checkdnsrr($domain, 'MX') && !checkdnsrr($domain, 'A')) {
            return 'Die Domain „' . $domain . '“ nimmt keine Mails an – bitte die Schreibweise prüfen.';
        }
        if ($unique && ($other = $this->usedBy($cid, $email, $exceptAccountId))) {
            return 'Die Mailadresse ' . $email . ' gehört schon zu ' . $other . '. Jede Hauptadresse darf es im Verein nur einmal geben – '
                . 'trag sie bei Bedarf als zweite Mailadresse ein.';
        }

        return null;
    }

    /** Name des anderen Kontos, das die Adresse schon als Hauptadresse nutzt oder bestätigen soll, sonst null. */
    public function usedBy(int $cid, string $email, ?int $exceptAccountId): ?string
    {
        $conn = $this->em->getConnection();
        $name = $conn->fetchOne(
            "SELECT TRIM(CONCAT(COALESCE(firstname, ''), ' ', COALESCE(lastname, ''))) FROM FRes_accounts
              WHERE clientid = ? AND LOWER(TRIM(email)) = LOWER(?) AND id <> ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1",
            [$cid, trim($email), $exceptAccountId ?? 0]);
        if ($name === false) {
            $name = $conn->fetchOne(
                "SELECT TRIM(CONCAT(COALESCE(a.firstname, ''), ' ', COALESCE(a.lastname, ''))) FROM fres_mail_verification v
                   JOIN FRes_accounts a ON a.id = v.account_id
                  WHERE v.clientid = ? AND v.slot = 1 AND LOWER(v.email) = LOWER(?) AND v.account_id <> ?
                    AND v.confirmed_at IS NULL AND v.cancelled_at IS NULL AND v.expires_at > NOW() LIMIT 1",
                [$cid, trim($email), $exceptAccountId ?? 0]);
        }

        return $name === false ? null : ($name !== '' ? $name : 'einem anderen Konto');
    }

    /** Mail-Einstellungen eines Kontos (null = Vorgaben). */
    public function settings(int $accountId): ?AccountMail
    {
        return $this->em->find(AccountMail::class, $accountId);
    }

    /** Mail-Einstellungen eines Kontos, bei Bedarf neu angelegt (noch nicht gespeichert). */
    private function settingsFor(FresAccounts $acc): AccountMail
    {
        $s = $this->settings((int) $acc->getId());
        if (!$s) {
            $s = new AccountMail((int) $acc->getId(), (int) $acc->getClientid());
            $this->em->persist($s);
        }

        return $s;
    }

    /** Offener Bestätigungslink eines Kontos für einen Platz (1 = Haupt-, 2 = zweite Adresse) oder null. */
    public function pending(int $accountId, int $slot = MailVerification::MAIN): ?MailVerification
    {
        foreach ($this->em->getRepository(MailVerification::class)->findBy(['accountId' => $accountId, 'slot' => $slot], ['id' => 'DESC'], 5) as $v) {
            if ($v->isOpen()) {
                return $v;
            }
        }

        return null;
    }

    /**
     * Neue Hauptadresse (vorher mit check() geprüft): Hat das Konto noch keine Adresse, wird sie gleich eingetragen und
     * gilt bis zum Klick als unbestätigt; sonst bleibt die alte, bis der Link bestätigt ist. $sendLink = false, wenn die
     * Adresse auf anderem Weg bestätigt wird (Einladungslink). Liefert einen Hinweis für den Nutzer oder null (unverändert).
     */
    public function changeMain(FresAccounts $acc, string $email, ?string $by, bool $sendLink = true): ?string
    {
        $email = trim($email);
        $old   = trim((string) $acc->getEmail());
        if (mb_strtolower($email) === mb_strtolower($old)) {
            // Änderung zurückgenommen: Links für eine andere Adresse verfallen, der Link für diese bleibt gültig
            $this->cancelOpen((int) $acc->getId(), MailVerification::MAIN, $email);

            return null;
        }
        if ($old === '' || !filter_var($old, FILTER_VALIDATE_EMAIL)) {
            $acc->setEmail($email);
            $this->settingsFor($acc)->setMainUnverified(true)->touchBy($by);
            $this->em->flush();
            if (!$sendLink) {
                return null;
            }
            $sent = $this->sendLink($acc, MailVerification::MAIN, $email, $by, null);

            return $sent ? "Die Mailadresse {$email} ist eingetragen, aber noch unbestätigt – der Bestätigungslink ist unterwegs."
                : "Die Mailadresse {$email} ist eingetragen, aber der Bestätigungslink konnte nicht verschickt werden.";
        }
        $sent = $this->sendLink($acc, MailVerification::MAIN, $email, $by, $old);

        return $sent ? "Ein Bestätigungslink ist an {$email} unterwegs. Bis zur Bestätigung gilt weiter {$old}."
            : "Der Bestätigungslink an {$email} konnte nicht verschickt werden – die Adresse bleibt vorerst {$old}.";
    }

    /**
     * Zweite Adresse und Häkchen setzen (Adresse vorher mit check(..., unique: false) geprüft). Eine neue zweite Adresse
     * bekommt einen Bestätigungslink. Liefert einen Hinweis oder null.
     */
    public function setSecond(FresAccounts $acc, ?string $email2, bool $mainInvoices, bool $invoices2, bool $bookings2, ?string $by): ?string
    {
        $email2 = $email2 !== null && trim($email2) !== '' ? trim($email2) : null;
        $s = $this->settings((int) $acc->getId());
        if (!$s && $email2 === null && $mainInvoices) {
            return null;
        }
        $s ??= $this->settingsFor($acc);
        $changed = mb_strtolower((string) $email2) !== mb_strtolower((string) $s->getEmail2());
        $s->setEmail2($email2)->setMainInvoices($mainInvoices)->setEmail2Use($email2 !== null && $invoices2, $email2 !== null && $bookings2)->touchBy($by);
        $this->em->flush();
        if (!$changed) {
            return null;
        }
        $this->cancelOpen((int) $acc->getId(), MailVerification::SECOND);
        if ($email2 === null) {
            return null;
        }

        return $this->sendLink($acc, MailVerification::SECOND, $email2, $by, null)
            ? "Die zweite Mailadresse {$email2} bekommt einen Bestätigungslink; bis zum Klick wird sie nicht benutzt."
            : "Der Bestätigungslink an {$email2} konnte nicht verschickt werden.";
    }

    /** Hauptadresse gilt als bestätigt (z. B. Passwort über den Einladungslink festgelegt, der an diese Adresse ging). */
    public function markMainVerified(int $accountId): void
    {
        $s = $this->settings($accountId);
        if ($s && $s->isMainUnverified()) {
            $s->setMainUnverified(false)->touchBy('einladungslink');
            $this->em->flush();
        }
    }

    /**
     * Bestätigt einen Link. Hauptadresse: wird jetzt übernommen (wenn sie noch frei ist); zweite Adresse: gilt ab jetzt.
     * @return array{ok: bool, message: string}
     */
    public function confirm(string $token): array
    {
        $v = $this->em->getRepository(MailVerification::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        if (!$v || !$v->isOpen()) {
            return ['ok' => false, 'message' => 'Dieser Link ist ungültig, abgelaufen oder wurde schon benutzt. Bitte lass dir die Adresse neu eintragen.'];
        }
        $acc = $this->em->getRepository(FresAccounts::class)->findOneBy(['id' => $v->getAccountId(), 'clientid' => $v->getClientid()]);
        if (!$acc) {
            return ['ok' => false, 'message' => 'Das Konto zu diesem Link gibt es nicht mehr.'];
        }
        if ($v->getSlot() === MailVerification::MAIN) {
            if (mb_strtolower(trim((string) $acc->getEmail())) !== mb_strtolower($v->getEmail())
                && ($other = $this->usedBy($v->getClientid(), $v->getEmail(), (int) $acc->getId()))) {
                $v->cancel();
                $this->em->flush();

                return ['ok' => false, 'message' => 'Die Adresse ' . $v->getEmail() . ' gehört inzwischen zu einem anderen Konto und kann nicht übernommen werden.'];
            }
            $acc->setEmail($v->getEmail());
            if ($s = $this->settings((int) $acc->getId())) {
                $s->setMainUnverified(false)->touchBy('bestaetigung');
            }
        } elseif (!$this->settingsFor($acc)->confirmEmail2($v->getEmail())) {
            $v->cancel();
            $this->em->flush();

            return ['ok' => false, 'message' => 'Diese zweite Adresse ist inzwischen nicht mehr eingetragen.'];
        }
        $v->confirm();
        $this->em->flush();
        $this->audit->log('mail.verified', ['account' => (int) $acc->getId(), 'slot' => $v->getSlot()]);

        return ['ok' => true, 'message' => 'Danke! Die Adresse ' . $v->getEmail() . ' ist bestätigt.'];
    }

    /**
     * Empfänger einer Rechnung: Hauptadresse (wenn angehakt) und bestätigte zweite Adresse (wenn angehakt).
     * @return list<string>
     */
    public function invoiceRecipients(int $accountId, string $mainEmail): array
    {
        $s   = $this->settings($accountId);
        $out = [];
        if ((!$s || $s->isMainInvoices()) && trim($mainEmail) !== '') {
            $out[] = trim($mainEmail);
        }
        if ($s && $s->isEmail2Invoices() && $s->verifiedEmail2()) {
            $out[] = $s->verifiedEmail2();
        }

        return array_values(array_unique($out));
    }

    /**
     * Bestätigte zweite Adressen mit Häkchen „Buchungsmails“ der genannten Konten (für die Buchungsmail).
     * @param list<int|null> $accountIds
     * @return list<string>
     */
    public static function bookingCopies($em, array $accountIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $accountIds)));
        if (!$ids) {
            return [];
        }

        return array_values(array_map('strval', $em->getConnection()->fetchFirstColumn(
            'SELECT email2 FROM fres_account_mail WHERE account_id IN (?) AND email2_bookings = 1 AND email2 IS NOT NULL AND email2_verified_at IS NOT NULL',
            [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER])));
    }

    /** Liefert, ob die Hauptadresse eines Kontos noch unbestätigt ist (für Mail-Empfänger außerhalb dieses Dienstes). */
    public static function isMainUnverified($em, int $accountId): bool
    {
        return (bool) $em->getConnection()->fetchOne('SELECT main_unverified FROM fres_account_mail WHERE account_id = ?', [$accountId]);
    }

    /**
     * Klärungsliste: Hauptadressen, die im Verein bei mehreren (nicht gelöschten) Konten stehen.
     * @return list<array{email: string, accounts: list<array{id: int, name: string, login: bool, number: ?string}>}>
     */
    public function duplicates(int $cid): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT LOWER(TRIM(a.email)) AS e, a.id, TRIM(CONCAT(COALESCE(a.firstname, ''), ' ', COALESCE(a.lastname, ''))) AS name,
                    b.access_type, b.customer_number
               FROM FRes_accounts a LEFT JOIN fres_account_billing b ON b.account_id = a.id
              WHERE a.clientid = ? AND (a.is_deleted = 0 OR a.is_deleted IS NULL) AND TRIM(COALESCE(a.email, '')) <> ''
                AND LOWER(TRIM(a.email)) IN (SELECT e FROM (SELECT LOWER(TRIM(email)) AS e FROM FRes_accounts
                     WHERE clientid = ? AND (is_deleted = 0 OR is_deleted IS NULL) AND TRIM(COALESCE(email, '')) <> '' GROUP BY e HAVING COUNT(*) > 1) d)
              ORDER BY e, a.lastname, a.firstname", [$cid, $cid]);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['e']]['email'] = $r['e'];
            $out[$r['e']]['accounts'][] = ['id' => (int) $r['id'], 'name' => $r['name'], 'login' => $r['access_type'] !== 'keiner', 'number' => $r['customer_number']];
        }

        return array_values($out);
    }

    /** Entwertet offene Links eines Kontos für einen Platz (außer denen für $keepEmail). */
    private function cancelOpen(int $accountId, int $slot, ?string $keepEmail = null): void
    {
        foreach ($this->em->getRepository(MailVerification::class)->findBy(['accountId' => $accountId, 'slot' => $slot]) as $v) {
            if ($v->isOpen() && ($keepEmail === null || mb_strtolower($v->getEmail()) !== mb_strtolower($keepEmail))) {
                $v->cancel();
            }
        }
        $this->em->flush();
    }

    /** Legt einen Bestätigungslink an (alte offene des Platzes entwertet) und schickt ihn an die neue Adresse. */
    private function sendLink(FresAccounts $acc, int $slot, string $email, ?string $by, ?string $oldMail): bool
    {
        $this->cancelOpen((int) $acc->getId(), $slot);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $v = new MailVerification((int) $acc->getClientid(), (int) $acc->getId(), $slot, $email, hash('sha256', $token), $by);
        $this->em->persist($v);
        $this->em->flush();
        $this->audit->log('mail.verification_sent', ['account' => (int) $acc->getId(), 'slot' => $slot]);
        $client = $this->em->find(FresClient::class, (int) $acc->getClientid());
        try {
            $this->mailer->send((new Email())->from($this->mailFrom)->to($email)->subject('FlyRes · Bitte bestätige deine Mailadresse')
                ->html($this->twig->render('emails/mail_verify.html.twig', [
                    'name' => trim($acc->getFirstname() . ' ' . $acc->getLastname()) ?: 'hallo',
                    'link' => $this->publicUrl . $this->urls->generate('mail_verify', ['token' => $token]),
                    'expiresAt' => $v->getExpiresAt(), 'second' => $slot === MailVerification::SECOND,
                    'oldMail' => $oldMail, 'clientName' => $client ? (string) $client->getName() : '',
                ])));

            return true;
        } catch (\Throwable $e) {
            error_log('FlyRes: Bestätigungsmail an Konto ' . $acc->getId() . ' fehlgeschlagen: ' . $e->getMessage());

            return false;
        }
    }
}
