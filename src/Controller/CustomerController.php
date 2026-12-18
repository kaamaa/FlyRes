<?php

namespace App\Controller;

use App\Billing\Customers;
use App\Billing\FormInput;
use App\Entities\Users;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\BillingConst;
use App\Entity\FresAccounts;
use App\Entity\FresApiToken;
use App\Entity\MailVerification;
use App\Mail\MailAddresses;
use App\Security\PasswordLinkService;
use App\Security\PasswordPolicy;
use App\Security\Voter\BillingVoter;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Die eine Kundenseite für jede Person – mit oder ohne Login. Abschnitte: Person, Anschrift, Login, Abrechnung, Weitere.
 * Zwei Ansichten derselben Vorlage (modern/customer.html.twig): der Admin bearbeitet alles, der Kunde selbst
 * („Meine Daten“) ändert Person, Anschrift, Passwort und Benachrichtigungen, sieht die Abrechnung nur an.
 * Neue oder geänderte Mailadressen gelten erst nach dem Bestätigungslink (MailAddresses).
 */
final class CustomerController extends AbstractController
{
    use UserRightsTrait;

    /** Felder der Anschrift (Formularname => [Länge, Bezeichnung für Fehlermeldungen]), gleich für Admin und Kunde. */
    private const ADDRESS = ['salutation' => [30, 'Die Anrede'], 'title' => [40, 'Der Titel'], 'company' => [128, 'Die Firma'],
        'street' => [100, 'Die Straße'], 'zip' => [10, 'Die PLZ'], 'city' => [60, 'Der Ort'], 'country' => [10, 'Das Land'],
        'vat_id' => [20, 'Die USt-IdNr.'], 'birth_place' => [60, 'Der Geburtsort']];

    /** Bekommt Datenbank, Kunden, Mailadressen, Abrechnungsschalter, Protokoll und Passwort-Links. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Customers $customers,
        private readonly MailAddresses $mails,
        private readonly BillingVoter $billingVoter,
        private readonly AuditLogger $audit,
        private readonly PasswordLinkService $links,
    ) {
    }

    /** Neuer Kunde; ?login=0 legt ihn ohne Login an (reiner Rechnungskunde, nur mit Abrechnung). */
    public function new(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_SYSTEM_ADMIN');
        $login = !$this->isGranted(BillingVoter::BILLING) || $request->query->get('login', '1') !== '0';

        return $this->page(null, null, ['has_login' => $login] + $this->values(null, null), [], [], (string) $request->query->get('von', ''));
    }

    /** Kundenseite eines Kontos (Admin). */
    public function edit(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_SYSTEM_ADMIN');
        [$u, $bil] = $this->load($id);

        $notice = [];
        $restored = (string) $request->query->get('wiederhergestellt', '');
        if ($restored !== '') {
            $notice[] = Users::isLocked($u)
                ? 'Das Konto ist wiederhergestellt, aber weiterhin gesperrt. Entferne die Sperre unten, wenn sich der Nutzer wieder anmelden soll.'
                : 'Das Konto ist wiederhergestellt – die Anmeldung ist wieder möglich.';
            if ($restored === 'alt') {
                $notice[] = 'Achtung: Dieses Konto wurde noch nach dem alten Verfahren gelöscht. Seine Lizenzen wurden damals mitgelöscht – bitte prüfe sie und lege sie bei Bedarf neu an. Frühere Buchungen bleiben als historisch gelöscht stehen.';
            }
        }

        return $this->page($u, $bil, $this->values($u, $bil), [], $notice, (string) $request->query->get('von', ''));
    }

    /** Speichert die Kundenseite (Admin): Person, Login, Anschrift und Abrechnung in einem Zug. */
    public function save(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $this->denyAccessUnlessGranted('ROLE_SYSTEM_ADMIN');
        $cid  = (int) $this->getUser()->getClientid();
        $post = $request->request->all();
        $id   = (int) ($post['id'] ?? 0);
        $von  = (string) ($post['von'] ?? '');
        [$u, $bil] = $id ? $this->load($id) : [null, null];
        $canBilling = $this->isGranted(BillingVoter::BILLING);
        $hadLogin   = $u ? self::hasLogin($bil) : null;
        $hasLogin   = $canBilling ? !empty($post['has_login']) : ($hadLogin ?? true);

        $v = $this->posted($post, $hasLogin);
        $errors = $this->checkPerson($cid, $u, $v, $hasLogin);

        // Login
        $pwMode = 'keep';
        $selRoles = array_map('intval', (array) ($post['functions'] ?? []));
        if ($hasLogin) {
            if ($v['username'] === '') {
                $errors[] = 'Bitte einen Benutzernamen eingeben.';
            } elseif (strlen($v['username']) > 80) {
                $errors[] = 'Der Benutzername darf höchstens 80 Zeichen lang sein.';
            } elseif (($other = Users::GetUserObjectByName($this->em, $v['username'], $cid)) !== null && (int) $other->getId() !== $id) {
                $errors[] = Users::isDeleted($other)
                    ? sprintf('Dieser Benutzername gehört zu einem archivierten Konto (%s). Du kannst das Konto wiederherstellen oder einen anderen Namen wählen.',
                        trim($other->getFirstname() . ' ' . $other->getLastname()))
                    : 'Diesen Benutzernamen gibt es bereits.';
            }
            $hasPassword = $u && (string) $u->getPassword() !== '';
            // ohne Angabe wie früher: Passwort eingegeben = direkt setzen
            $pwMode = (string) ($post['pw_mode'] ?? (trim((string) ($post['password'] ?? '')) !== '' ? 'set' : ($hasPassword ? 'keep' : 'invite')));
            if (!in_array($pwMode, ['keep', 'invite', 'set'], true) || ($pwMode === 'keep' && !$hasPassword)) {
                $pwMode = $hasPassword ? 'keep' : 'invite';
            }
            $pass = trim((string) ($post['password'] ?? ''));
            if ($pwMode === 'set') {
                if ($pass === '') {
                    $errors[] = 'Bitte ein Passwort eingeben – oder den Link per Mail wählen, dann legt der Kunde es selbst fest.';
                } elseif ($pass !== trim((string) ($post['password_check'] ?? ''))) {
                    $errors[] = 'Die Passwörter sind nicht identisch.';
                } else {
                    array_push($errors, ...PasswordPolicy::validate($pass, [$v['username'], $v['firstname'], $v['lastname'], $v['email'], $this->clientName($this->em, $cid)]));
                }
            }
            if ($pwMode === 'invite') {
                $inviteTo = ($u && trim((string) $u->getEmail()) !== '') ? trim((string) $u->getEmail()) : $v['email'];
                if (!filter_var($inviteTo, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = 'Für den Link per Mail braucht der Kunde eine gültige Mailadresse.';
                }
                if ($v['islocked']) {
                    $errors[] = 'Ein gesperrtes Konto kann keinen Link bekommen. Entferne die Sperre oder lege das Passwort direkt fest.';
                }
            }
        }
        $v['pw_mode'] = $pwMode;
        $v['roles']   = $selRoles;

        // Anschrift und Abrechnung
        $in = null;
        if ($canBilling) {
            $in = $this->checkAddress($post);
            $v['discount'] = $in->decimal('discount_pct', 'den Rabatt in Prozent', 2, '0', '100', false) ?? '0.00';
            $v['remark']   = $in->text('remark', 'Die Bemerkung', 2000);
            if ($v['invoice_by_mail'] && !$v['main_invoices'] && !($v['email2'] !== '' && $v['email2_invoices'])) {
                $in->errors[] = 'Bei „Rechnung per Mail“ muss mindestens eine Adresse Rechnungen bekommen.';
            }
            array_push($errors, ...$in->errors);
        }

        if ($errors) {
            if ($u) {
                $v['isAdmin'] = Users::isAdmin($this->em, $u);
            }

            return $this->page($u, $bil, $v, $errors, [], $von);
        }

        $isNew = $u === null;
        $wasLocked = !$isNew && Users::isLocked($u);
        $oldRoles = $isNew ? [] : self::roleIds($u);
        $number = $bil?->getCustomerNumber();
        $this->em->wrapInTransaction(function () use (&$u, &$bil, &$number, $cid, $isNew, $hadLogin, $hasLogin, $canBilling, $v, $post, $pwMode, $selRoles, $hasher): void {
            if ($canBilling && $number === null) {
                $number = $this->customers->nextCustomerNumber($cid);
            }
            if ($isNew && !$hasLogin) {
                $u = $this->customers->createAccountWithoutLogin($cid, (string) $number, $v['firstname'] ?: null, $v['lastname'], null);
            } elseif ($isNew) {
                $u = new FresAccounts();
                $u->setClientid($cid);
                $u->setStatus(0);
            }
            $u->setFirstname($v['firstname']);
            $u->setLastname($v['lastname']);
            $u->setPhoneNumberHome($v['phone_home']);
            $u->setPhoneNumberOffice($v['phone_office']);
            $u->setPhoneNumberMobile($v['phone_mobile']);
            if ($v['email'] === '' && !$hasLogin) {
                $u->setEmail(null);
            }
            if ($hasLogin) {
                $u->setUsername($v['username']);
                $u->setGetbookingmails($v['getbookingmails']);
                $u->setGetlicencemails($v['getlicencemails']);
                $u->setGeticsattachment($v['geticsattachment']);
                $u->setIslocked($v['islocked']);
                if ($pwMode === 'set') {
                    $u->setPassword(Users::CreateNewPassword($this->getUser(), $hasher, trim((string) $post['password'])));
                } elseif ($pwMode === 'invite' && (string) $u->getPassword() === '') {
                    $u->setPassword('');
                }
                $this->applyRoles($u, $selRoles);
                if (!empty($post['fi_section'])) {
                    $u->setFiallwaysavailable((int) ($post['fiallwaysavailable'] ?? 0));
                    $u->setFiparallelbookings(!empty($post['fiparallelbookings']));
                    $u->setFibookableifonrequest(!empty($post['fibookableifonrequest']));
                }
            } elseif ($hadLogin !== false) {
                Customers::applyNoLogin($u);
            }
            $this->em->persist($u);
            $this->em->flush();

            if ($canBilling) {
                if ($bil === null) {
                    $bil = new AccountBilling((int) $u->getId(), $cid);
                    $bil->setCustomerNumber($number);
                    $this->em->persist($bil);
                } elseif ((float) $bil->getDiscountPct() !== (float) $v['discount']) {
                    $this->customers->keepOldDiscount($cid, $bil, (string) $this->getUser()->getUsername());
                }
                $access = $hasLogin ? ($bil->getAccessType() === BillingConst::ACCESS_PORTAL ? BillingConst::ACCESS_PORTAL : BillingConst::ACCESS_PILOT) : BillingConst::ACCESS_NONE;
                $this->applyAddress($bil, $v);
                $bil->setAccessType($access)->setDiscountPct($v['discount'])->setInvoiceByMail($v['invoice_by_mail'])
                    ->setCollectiveInvoice($v['collective_invoice'])->setRemark($v['remark'])->touchBy((string) $this->getUser()->getUsername());
                $this->em->flush();
            }
        });

        // Mailadressen (gelten erst nach Bestätigung; bei Einladung bestätigt der Einladungslink die Adresse)
        $by = (string) $this->getUser()->getUsername();
        $msgs = [];
        if ($v['email'] !== '') {
            $msgs[] = $this->mails->changeMain($u, $v['email'], $by, !($pwMode === 'invite' && trim((string) $u->getEmail()) === ''));
        }
        $s = $this->mails->settings((int) $u->getId());
        $msgs[] = $this->mails->setSecond($u, $v['email2'], $canBilling ? $v['main_invoices'] : ($s?->isMainInvoices() ?? true),
            $canBilling ? $v['email2_invoices'] : ($s?->isEmail2Invoices() ?? false), $v['email2_bookings'], $by);

        if (Users::isNewlyLocked($wasLocked, Users::isLocked($u))) {
            $this->em->getRepository(FresApiToken::class)->deleteAllForUser((int) $u->getId());
        }
        $this->audit->log($isNew ? 'user.create' : 'user.update', [
            'targetUserId' => $u->getId(), 'targetName' => trim($v['firstname'] . ' ' . $v['lastname']), 'targetLogin' => (string) $u->getUsername(),
            'rolesChanged' => $isNew || $oldRoles !== self::roleIds($u), 'roles' => self::roleIds($u), 'password' => $pwMode,
            'login' => $hasLogin, 'loginChanged' => $hadLogin !== null && $hadLogin !== $hasLogin,
        ]);
        if ($canBilling) {
            $this->audit->log('billing.customer.save', ['account' => $u->getId(), 'customer_number' => $number, 'access' => $bil->getAccessType(), 'new' => $isNew]);
        }

        $name = trim($v['firstname'] . ' ' . $v['lastname']);
        if ($hasLogin && $pwMode === 'invite') {
            $sent = $this->links->createAndSend($u, PasswordLinkService::INVITE, $request->getClientIp(), [
                'invitedBy' => trim($this->getUser()->getFirstname() . ' ' . $this->getUser()->getLastname()),
            ]);
            $this->audit->log('user.invite_sent', ['targetUserId' => $u->getId(), 'targetLogin' => (string) $u->getUsername(), 'sent' => $sent]);
            $this->addFlash($sent ? 'ok' : 'err', $sent
                ? sprintf('%s ist gespeichert. Der Link zum Passwort-Festlegen ist an %s unterwegs (7 Tage gültig) – damit ist die Adresse auch bestätigt.', $name, $u->getEmail())
                : sprintf('%s ist gespeichert, aber die Mail an %s konnte nicht verschickt werden. Versuch es später noch einmal über „Link per Mail schicken".', $name, $u->getEmail()));
        } else {
            if ($hasLogin && $pwMode === 'set') {
                $this->links->invalidateAll($u);
            }
            $this->addFlash('ok', $isNew && $canBilling ? sprintf('%s ist angelegt (Kundennummer %s).', $name, $number) : sprintf('%s ist gespeichert.', $name));
        }
        foreach (array_filter($msgs) as $m) {
            $this->addFlash('ok', $m);
        }

        return $this->redirectToRoute('modern_user_edit', ['id' => $u->getId()] + ($von !== '' ? ['von' => $von] : []));
    }

    /** „Meine Daten“: dieselbe Seite für den Kunden selbst. */
    public function mine(): Response
    {
        $this->denyAccessUnlessGranted('ROLE_PILOT');
        [$u, $bil] = $this->own();

        return $this->page($u, $bil, $this->values($u, $bil), [], [], '', true);
    }

    /** Speichert „Meine Daten“: Person, Anschrift, Passwort, Benachrichtigungen (Abrechnung legt der Verein fest). */
    public function mineSave(Request $request, UserPasswordHasherInterface $hasher): Response
    {
        $this->denyAccessUnlessGranted('ROLE_PILOT');
        [$u, $bil] = $this->own();
        $cid  = (int) $u->getClientid();
        $post = $request->request->all();
        $v = $this->posted($post, true);
        $v['username'] = (string) $u->getUsername();
        $errors = $this->checkPerson($cid, $u, $v, true);
        $pass = trim((string) ($post['password'] ?? ''));
        if ($pass !== '') {
            if ($pass !== trim((string) ($post['password_check'] ?? ''))) {
                $errors[] = 'Die Passwörter sind nicht identisch.';
            } else {
                array_push($errors, ...PasswordPolicy::validate($pass, [$u->getUsername(), $v['firstname'], $v['lastname'], $v['email'], $this->clientName($this->em, $cid)]));
            }
        }
        if ($bil) {
            array_push($errors, ...$this->checkAddress($post)->errors);
        }
        if ($errors) {
            return $this->page($u, $bil, $v + ['isAdmin' => Users::isAdmin($this->em, $u)], $errors, [], '', true);
        }

        $u->setFirstname($v['firstname']);
        $u->setLastname($v['lastname']);
        $u->setPhoneNumberHome($v['phone_home']);
        $u->setPhoneNumberOffice($v['phone_office']);
        $u->setPhoneNumberMobile($v['phone_mobile']);
        $u->setGetbookingmails($v['getbookingmails']);
        $u->setGetlicencemails($v['getlicencemails']);
        $u->setGeticsattachment($v['geticsattachment']);
        if ($pass !== '') {
            $u->setPassword(Users::CreateNewPassword($u, $hasher, $pass));
        }
        if ($bil) {
            $old = $this->addressOf($bil);
            $this->applyAddress($bil, $v);
            if ($old !== $this->addressOf($bil)) {
                $bil->touchBy('kunde:' . $u->getUsername());
                $this->audit->log('billing.customer.self_update', ['account' => (int) $u->getId()]);
            }
        }
        $this->em->flush();

        $by = 'kunde:' . $u->getUsername();
        $s = $this->mails->settings((int) $u->getId());
        $msgs = [$this->mails->changeMain($u, $v['email'], $by),
            $this->mails->setSecond($u, $v['email2'], $s?->isMainInvoices() ?? true, $s?->isEmail2Invoices() ?? false, $v['email2_bookings'], $by)];
        $this->addFlash('ok', 'Deine Daten wurden gespeichert.');
        foreach (array_filter($msgs) as $m) {
            $this->addFlash('ok', $m);
        }

        return $this->redirectToRoute('modern_mydata');
    }

    /**
     * Früheren Rabatt nacherfassen (Rabatt-Geschichte): gilt für Flüge in diesem Zeitraum, die FlyRes neu berechnet –
     * z. B. im Vergleich mit dem Altsystem. Abgeschlossene Rechnungen bleiben unverändert. Zeiträume dürfen sich nicht überschneiden.
     */
    public function discountAdd(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        [$u] = $this->load($id);
        $cid = (int) $u->getClientid();
        $in  = new FormInput($request->request->all());
        $from = $in->date('d_from', 'den ersten Tag');
        $to   = $in->date('d_to', 'den letzten Tag');
        $pct  = $in->decimal('d_pct', 'den Rabatt in Prozent', 2, '0.01', '100');
        if ($from && $to && $to < $from) {
            $in->errors[] = 'Der letzte Tag liegt vor dem ersten.';
        }
        if ($to && $to > new \DateTimeImmutable('today')) {
            $in->errors[] = 'Nacherfassen geht nur für die Vergangenheit – den heutigen Rabatt trägst du oben unter „Rabatt“ ein.';
        }
        if ($from && $to && !$in->hasErrors()) {
            foreach ($this->customers->discountHistory($cid, $id) as $h) {
                if (($h->getValidFrom() === null || $h->getValidFrom() <= $to) && $h->getValidTo() >= $from) {
                    $in->errors[] = sprintf('Der Zeitraum überschneidet sich mit dem Eintrag %s–%s.', $h->getValidFrom()?->format('d.m.Y') ?? 'Anfang', $h->getValidTo()->format('d.m.Y'));
                    break;
                }
            }
        }
        if ($in->hasErrors()) {
            foreach ($in->errors as $e) {
                $this->addFlash('err', $e);
            }
        } else {
            $by = (string) $this->getUser()->getUsername();
            $this->em->persist((new \App\Entity\Billing\AccountDiscount($cid, $id, $from, $to, $pct))->setRemark('nacherfasst von ' . $by)->touchBy($by));
            $this->em->flush();
            $this->audit->log('billing.discount_history.add', ['account' => $id, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'pct' => $pct]);
            $this->addFlash('ok', sprintf('Früherer Rabatt %s %% vom %s bis %s ist eingetragen.', str_replace('.', ',', $pct), $from->format('d.m.Y'), $to->format('d.m.Y')));
        }

        return $this->redirectToRoute('modern_user_edit', ['id' => $id, 'von' => 'kunden']);
    }

    /** Löscht einen Eintrag der Rabatt-Geschichte (Fehleingabe). */
    public function discountDelete(int $id, int $rid): Response
    {
        $this->denyAccessUnlessGranted(BillingVoter::BILLING);
        [$u] = $this->load($id);
        $h = $this->em->getRepository(\App\Entity\Billing\AccountDiscount::class)->findOneBy(['id' => $rid, 'accountId' => $id, 'clientid' => (int) $u->getClientid()]);
        if (!$h) {
            throw $this->createNotFoundException('Eintrag nicht gefunden.');
        }
        $this->audit->log('billing.discount_history.delete', ['account' => $id, 'from' => $h->getValidFrom()?->format('Y-m-d'), 'to' => $h->getValidTo()->format('Y-m-d'), 'pct' => $h->getDiscountPct()]);
        $this->em->remove($h);
        $this->em->flush();
        $this->addFlash('ok', 'Der Eintrag der Rabatt-Geschichte ist gelöscht.');

        return $this->redirectToRoute('modern_user_edit', ['id' => $id, 'von' => 'kunden']);
    }

    // ------------------------------------------------------------------ intern

    /** Lädt ein nicht gelöschtes Konto des Mandanten samt Kundendaten und prüft die Rechte-Grenze. */
    private function load(int $id): array
    {
        $u = Users::GetUserObject($this->em, (int) $this->getUser()->getClientid(), $id);
        if (!$u || Users::isDeleted($u)) {
            throw $this->createNotFoundException('Kunde nicht gefunden.');
        }
        $this->denyUnlessCanManageUser($u);
        $bil = $this->em->find(AccountBilling::class, $id);

        return [$u, $bil && $bil->getClientid() === (int) $u->getClientid() ? $bil : null];
    }

    /** Eigenes Konto mit Kundendaten (nur bei eingeschalteter Abrechnung). */
    private function own(): array
    {
        $me  = $this->getUser();
        $u   = Users::GetUserObject($this->em, (int) $me->getClientid(), (int) $me->getId());
        $bil = $this->billingVoter->isEnabled((int) $me->getClientid()) ? $this->em->find(AccountBilling::class, (int) $me->getId()) : null;

        return [$u, $bil && $bil->getClientid() === (int) $me->getClientid() ? $bil : null];
    }

    /** Hat das Konto einen Login? Ohne Kundendaten ja (normale Nutzer), sonst laut Zugangsart. */
    private static function hasLogin(?AccountBilling $bil): bool
    {
        return $bil === null || $bil->getAccessType() !== BillingConst::ACCESS_NONE;
    }

    /** Formularwerte aus Konto und Kundendaten (bzw. Vorgaben für einen neuen Kunden). */
    private function values(?FresAccounts $u, ?AccountBilling $b): array
    {
        $s = $u ? $this->mails->settings((int) $u->getId()) : null;
        $login = self::hasLogin($b);

        return [
            'id' => $u ? (int) $u->getId() : 0,
            'firstname' => (string) $u?->getFirstname(), 'lastname' => (string) $u?->getLastname(), 'email' => trim((string) $u?->getEmail()),
            'email2' => (string) $s?->getEmail2(), 'email2_bookings' => (bool) $s?->isEmail2Bookings(),
            'email2_invoices' => (bool) $s?->isEmail2Invoices(), 'main_invoices' => $s?->isMainInvoices() ?? true,
            'phone_home' => (string) $u?->getPhoneNumberHome(), 'phone_office' => (string) $u?->getPhoneNumberOffice(), 'phone_mobile' => (string) $u?->getPhoneNumberMobile(),
            'has_login' => $u === null || $login,
            'username' => $u && $login ? (string) $u->getUsername() : '',
            'getbookingmails' => $u && $login ? (int) $u->getGetbookingmails() : 1, 'getlicencemails' => $u && $login ? (int) $u->getGetlicencemails() : 1,
            'geticsattachment' => (int) $u?->getGeticsattachment(), 'islocked' => $u && $login && (bool) $u->getIslocked(),
            'roles' => $u ? self::roleIds($u) : [],
            'isAdmin' => $u && Users::isAdmin($this->em, $u), 'isFi' => $u && Users::isFlightinstructor($this->em, $u->getId()),
            'fiallwaysavailable' => (int) $u?->getFiallwaysavailable(), 'fiparallelbookings' => (bool) $u?->getFiparallelbookings(),
            'fibookableifonrequest' => (bool) $u?->getFibookableifonrequest(),
            'salutation' => (string) $b?->getSalutation(), 'title' => (string) $b?->getTitle(), 'company' => (string) $b?->getCompany(),
            'street' => (string) $b?->getStreet(), 'zip' => (string) $b?->getZip(), 'city' => (string) $b?->getCity(),
            'country' => (string) ($b?->getCountry() ?? 'DE'), 'vat_id' => (string) $b?->getVatId(),
            'birth_date' => $b?->getBirthDate()?->format('Y-m-d') ?? '', 'birth_place' => (string) $b?->getBirthPlace(),
            'discount_pct' => $b ? number_format((float) $b->getDiscountPct(), 2, ',', '') : '0,00',
            'invoice_by_mail' => $b ? $b->isInvoiceByMail() : true, 'collective_invoice' => $b ? $b->isCollectiveInvoice() : true,
            'remark' => (string) $b?->getRemark(),
        ];
    }

    /** Formularwerte aus dem POST (für Prüfung, Speichern und erneutes Anzeigen). */
    private function posted(array $p, bool $hasLogin): array
    {
        $t = static fn (string $k): string => trim((string) ($p[$k] ?? ''));
        $f = static fn (string $k): bool => !empty($p[$k]);

        return [
            'id' => (int) ($p['id'] ?? 0), 'firstname' => $t('firstname'), 'lastname' => $t('lastname'), 'email' => $t('email'),
            'email2' => $t('email2'), 'email2_bookings' => $f('email2_bookings'), 'email2_invoices' => $f('email2_invoices'), 'main_invoices' => $f('main_invoices'),
            'phone_home' => $t('phone_home'), 'phone_office' => $t('phone_office'), 'phone_mobile' => $t('phone_mobile'),
            'has_login' => $hasLogin, 'username' => $t('username'), 'pw_mode' => $t('pw_mode'),
            'getbookingmails' => (int) ($p['getbookingmails'] ?? 0), 'getlicencemails' => (int) ($p['getlicencemails'] ?? 0),
            'geticsattachment' => (int) ($p['geticsattachment'] ?? 0), 'islocked' => $f('islocked'), 'roles' => [],
            'isAdmin' => false, 'isFi' => $f('fi_section'),
            'fiallwaysavailable' => (int) ($p['fiallwaysavailable'] ?? 0), 'fiparallelbookings' => $f('fiparallelbookings'), 'fibookableifonrequest' => $f('fibookableifonrequest'),
            'salutation' => $t('salutation'), 'title' => $t('title'), 'company' => $t('company'), 'street' => $t('street'), 'zip' => $t('zip'),
            'city' => $t('city'), 'country' => strtoupper($t('country')), 'vat_id' => $t('vat_id'), 'birth_date' => $t('birth_date'), 'birth_place' => $t('birth_place'),
            'discount_pct' => $t('discount_pct'), 'invoice_by_mail' => $f('invoice_by_mail'), 'collective_invoice' => $f('collective_invoice'), 'remark' => $t('remark'),
        ];
    }

    /** Prüft Name und Mailadressen (Format, Domain, Hauptadresse eindeutig – nur bei Änderung). */
    private function checkPerson(int $cid, ?FresAccounts $u, array $v, bool $hasLogin): array
    {
        $errors = [];
        if ($hasLogin && $v['firstname'] === '') {
            $errors[] = 'Bitte einen Vornamen eingeben.';
        }
        if ($v['lastname'] === '') {
            $errors[] = $hasLogin ? 'Bitte einen Nachnamen eingeben.' : 'Bitte einen Nachnamen bzw. Firmennamen eingeben.';
        }
        if (mb_strlen($v['firstname']) > 100 || mb_strlen($v['lastname']) > 100) {
            $errors[] = 'Vor- und Nachname dürfen höchstens 100 Zeichen lang sein.';
        }
        $old = trim((string) $u?->getEmail());
        if ($v['email'] === '') {
            if ($hasLogin) {
                $errors[] = 'Für ein Konto mit Login braucht es eine Mailadresse.';
            }
        } elseif (mb_strtolower($v['email']) !== mb_strtolower($old) && ($e = $this->mails->check($cid, $v['email'], $u ? (int) $u->getId() : null))) {
            $errors[] = $e;
        }
        if ($v['email2'] !== '') {
            $old2 = $u ? (string) $this->mails->settings((int) $u->getId())?->getEmail2() : '';
            if (mb_strtolower($v['email2']) === mb_strtolower($v['email'])) {
                $errors[] = 'Die zweite Mailadresse ist dieselbe wie die Hauptadresse.';
            } elseif (mb_strtolower($v['email2']) !== mb_strtolower($old2) && ($e = $this->mails->check($cid, $v['email2'], null, false))) {
                $errors[] = 'Zweite Adresse: ' . $e;
            }
        }

        return $errors;
    }

    /** Prüft die Anschrift (Längen, Land, Geburtsdatum). */
    private function checkAddress(array $post): FormInput
    {
        $in = new FormInput($post);
        foreach (self::ADDRESS as $k => [$len, $label]) {
            $in->text($k, $label, $len);
        }
        $in->date('birth_date', 'das Geburtsdatum', false);
        $country = trim((string) ($post['country'] ?? ''));
        if ($country !== '' && !preg_match('/^[A-Za-z]{2}$/', $country)) {
            $in->errors[] = 'Bitte gib das Land als Kürzel mit zwei Buchstaben an (z. B. DE).';
        }

        return $in;
    }

    /** Übernimmt die Anschrift in die Kundendaten. */
    private function applyAddress(AccountBilling $b, array $v): void
    {
        $n = static fn (string $k): ?string => $v[$k] !== '' ? $v[$k] : null;
        $b->setSalutation($n('salutation'))->setTitle($n('title'))->setCompany($n('company'))->setStreet($n('street'))->setZip($n('zip'))
            ->setCity($n('city'))->setCountry($n('country') ?? 'DE')->setVatId($n('vat_id'))->setBirthPlace($n('birth_place'))
            ->setBirthDate($v['birth_date'] !== '' ? new \DateTimeImmutable($v['birth_date']) : null);
    }

    /** Anschrift als Liste (zum Erkennen einer Änderung). */
    private function addressOf(AccountBilling $b): array
    {
        return [$b->getSalutation(), $b->getTitle(), $b->getCompany(), $b->getStreet(), $b->getZip(), $b->getCity(), $b->getCountry(),
            $b->getVatId(), $b->getBirthPlace(), $b->getBirthDate()?->format('Y-m-d')];
    }

    /** Rollen setzen: nur Funktionen unterhalb der eigenen Grenze sind änderbar, höhere bleiben erhalten. */
    private function applyRoles(FresAccounts $u, array $selRoles): void
    {
        $limit = $this->roleLimit();
        $keep = [];
        foreach ($u->getFunction() as $f) {
            if ((int) $f->getPriority() >= $limit) {
                $keep[] = $f;
            }
        }
        $u->getFunction()->clear();
        foreach ($keep as $f) {
            $u->getFunction()->add($f);
        }
        if ($selRoles) {
            foreach ($this->em->createQuery('SELECT b FROM App\Entity\FresFunction b WHERE b.id IN (:ids) AND b.priority < :lim')
                         ->setParameter('ids', $selRoles)->setParameter('lim', $limit)->getResult() as $f) {
                if (!$u->getFunction()->contains($f)) {
                    $u->getFunction()->add($f);
                }
            }
        }
    }

    /** Sortierte Rollen-IDs eines Kontos. */
    private static function roleIds(FresAccounts $u): array
    {
        $ids = [];
        foreach ($u->getFunction() as $f) {
            $ids[] = (int) $f->getId();
        }
        sort($ids);

        return $ids;
    }

    /** Zeigt die Kundenseite (Admin- oder Kundenansicht). */
    private function page(?FresAccounts $u, ?AccountBilling $bil, array $v, array $errors, array $notice, string $von, bool $self = false): Response
    {
        $cid = (int) $this->getUser()->getClientid();
        $functions = [];
        if (!$self) {
            foreach ($this->em->createQuery('SELECT b FROM App\Entity\FresFunction b WHERE b.priority < :lim ORDER BY b.priority ASC')
                         ->setParameter('lim', $this->roleLimit())->getResult() as $f) {
                $functions[] = ['id' => (int) $f->getId(), 'name' => $f->getFunction()];
            }
        }
        $id = $u ? (int) $u->getId() : 0;
        $s  = $id ? $this->mails->settings($id) : null;
        // Menüpunkt/Pfadzeile: aus den Kunden der Abrechnung (oder Kunde ohne Anmeldung) → Abrechnung › Stammdaten
        if (!$self && ($von === 'kunden' || ($u !== null && !($v['has_login'] ?? true)))) {
            $this->container->get('request_stack')->getCurrentRequest()?->attributes->set('_nav', 'stammdaten');
        }
        $response = $this->render('modern/customer.html.twig', [
            'v' => $v, 'errors' => $errors, 'notice' => $notice, 'self' => $self, 'isNew' => $u === null, 'von' => $von,
            'canBilling' => $self ? $bil !== null : $this->isGranted(BillingVoter::BILLING),
            'bil' => $bil, 'number' => $bil?->getCustomerNumber(),
            'discountHistory' => $bil && !$self ? $this->customers->discountHistory($cid, $id) : [],
            'hasPassword' => $u && (string) $u->getPassword() !== '',
            'inviteOpen' => $id && isset($this->links->openInvites([$id])[$id]),
            'mail' => [
                'unverified' => (bool) $s?->isMainUnverified(),
                'pending'    => $id ? $this->mails->pending($id, MailVerification::MAIN) : null,
                'email2'     => $s?->getEmail2(),
                'verified2'  => $s?->verifiedEmail2() !== null,
                'pending2'   => $id ? $this->mails->pending($id, MailVerification::SECOND) : null,
            ],
            'functions' => $functions,
            'fiAvail' => $self ? [] : Users::GetFlightinstructorAvailabilities($this->em, 0),
        ]);
        $response->setExpires(new \DateTime());

        return $response;
    }
}
