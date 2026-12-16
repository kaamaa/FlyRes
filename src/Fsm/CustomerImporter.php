<?php

namespace App\Fsm;

use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\BillingConst;
use App\Entity\FresAccounts;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Übernimmt eine bestätigte Kundenzuordnung (siehe CustomerProposal) in fres_account_billing.
 *  - zugeordnete Kunden (Mail, Name, Entscheidung): Kundendaten an das vorhandene Konto, Zugangsart "pilot"
 *  - neue Kunden: gesperrtes Konto ohne Passwort, ohne Rolle und ohne Mails, Zugangsart "keiner"
 * Wiederholbar: Kunden, deren FSM-Kundennummer schon übernommen ist, und Konten mit vorhandenen
 * Kundendaten werden übersprungen – nichts wird überschrieben. Eine Transaktion für alles.
 */
final class CustomerImporter
{
    /** Stellt den Importer mit Datenbankzugriff und Protokoll bereit. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Übernimmt die Kunden und liefert Zähler: verknuepft, neu, vorhanden, nummer_belegt.
     *
     * @return array<string, int>
     */
    public function import(int $clientid, array $proposal, string $username): array
    {
        $stats = ['verknuepft' => 0, 'neu' => 0, 'vorhanden' => 0, 'nummer_belegt' => 0];
        $this->em->wrapInTransaction(function () use ($clientid, $proposal, $username, &$stats): void {
            $repo = $this->em->getRepository(AccountBilling::class);
            $done = $numbers = [];
            foreach ($repo->findBy(['clientid' => $clientid]) as $b) {
                $b->getFsmCustomerNumber() !== null && $done[$b->getFsmCustomerNumber()] = true;
                $b->getCustomerNumber() !== null && $numbers[$b->getCustomerNumber()] = true;
            }

            foreach ($proposal['customers'] as $c) {
                if (!in_array($c['status'], CustomerProposal::IMPORTED, true)) {
                    continue;
                }
                $knr = (string) $c['knr'];
                if (isset($done[$knr])) {
                    $stats['vorhanden']++;
                    continue;
                }
                if (isset($numbers[$knr])) {
                    $stats['nummer_belegt']++;
                    continue;
                }

                if ($c['status'] === CustomerProposal::NEW) {
                    $account = $this->createAccount($clientid, $knr, $c['data']);
                    $access = BillingConst::ACCESS_NONE;
                    $stats['neu']++;
                } else {
                    $account = $this->em->getRepository(FresAccounts::class)->findOneBy(['id' => (int) $c['accountId'], 'clientid' => $clientid, 'isDeleted' => false]);
                    if (!$account) {
                        throw new \RuntimeException("Konto #{$c['accountId']} (FSM-Kunde {$knr}) gehört nicht zu Mandant {$clientid} oder ist gelöscht.");
                    }
                    if ($repo->find($account->getId())) {
                        $stats['vorhanden']++;
                        continue;
                    }
                    $access = BillingConst::ACCESS_PILOT;
                    $stats['verknuepft']++;
                }

                $this->em->persist($this->billing($account->getId(), $clientid, $knr, $access, $c['data'])->touchBy($username));
                $done[$knr] = $numbers[$knr] = true;
            }
            $this->em->flush();
        });
        $this->audit->log('billing.fsm_customer_import', ['clientid' => $clientid, 'stats' => $stats], $username);

        return $stats;
    }

    /** Legt ein Konto ohne Login an (gesperrt, kein Passwort, keine Rolle, keine Mails). */
    private function createAccount(int $clientid, string $knr, array $d): FresAccounts
    {
        $login = 'kunde-' . $knr;
        if ($this->em->getRepository(FresAccounts::class)->findOneBy(['clientid' => $clientid, 'username' => $login])) {
            $login .= '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        }
        $a = new FresAccounts();
        $a->setClientid($clientid);
        $a->setFirstname($d['firstname']);
        $a->setLastname($d['lastname'] ?? $d['company'] ?? ('Kunde ' . $knr));
        $a->setUsername($login);
        $a->setEmail($d['email']);
        $a->setPassword(null);
        $a->setStatus(0);
        $a->setIslocked(true);
        $a->setGetbookingmails(0);
        $a->setGetlicencemails(0);
        $a->setGeticsattachment(0);
        $a->setFiparallelbookings(false);
        $a->setFiallwaysavailable(0);
        $a->setFibookableifonrequest(false);
        $this->em->persist($a);
        $this->em->flush();   // ID fuer die Kundendaten

        return $a;
    }

    /** Baut den Kundendatensatz aus den aufbereiteten FSM-Feldern. */
    private function billing(int $accountId, int $clientid, string $knr, string $access, array $d): AccountBilling
    {
        return (new AccountBilling($accountId, $clientid))
            ->setCustomerNumber($knr)->setFsmCustomerNumber($knr)->setAccessType($access)
            ->setSalutation($d['salutation'])->setTitle($d['title'])->setCompany($d['company'])
            ->setStreet($d['street'])->setZip($d['zip'])->setCity($d['city'])->setCountry($d['country'])
            ->setBirthDate($d['birthDate'] ? new \DateTimeImmutable($d['birthDate']) : null)->setBirthPlace($d['birthPlace'])
            ->setVatId($d['vatId'])->setDiscountPct($d['discountPct'])
            ->setInvoiceByMail((bool) $d['invoiceByMail'])->setCollectiveInvoice((bool) $d['collectiveInvoice'])
            ->setRemark($d['remark']);
    }
}
