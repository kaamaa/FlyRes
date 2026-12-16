<?php

namespace App\Legacy;

use App\Billing\Customers;
use App\Entity\Billing\AccountBilling;
use App\Entity\Billing\BillingConst;
use App\Entity\FresAccounts;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Übernimmt eine bestätigte Kundenzuordnung (siehe CustomerProposal) in fres_account_billing.
 *  - zugeordnete Kunden (Mail, Name, Entscheidung): Kundendaten an das vorhandene Konto, Zugangsart "pilot"
 *  - neue Kunden: gesperrtes Konto ohne Passwort, ohne Rolle und ohne Mails, Zugangsart "keiner"
 *  - Altkunden fürs Archiv (Historie): an ihr gelöschtes Konto bzw. neues, gleich gelöschtes Konto ohne Login
 * Wiederholbar: Kunden, deren Alt-Kundennummer schon übernommen ist, und Konten mit vorhandenen
 * Kundendaten werden übersprungen – nichts wird überschrieben. Eine Transaktion für alles.
 */
final class CustomerImporter
{
    /** Stellt den Importer mit Datenbankzugriff und Protokoll bereit. */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditLogger $audit,
        private readonly Customers $customers,
    ) {
    }

    /**
     * Übernimmt die Kunden und liefert Zähler: verknuepft, neu, archiv (an gelöschtes Konto), archiv_neu, vorhanden, nummer_belegt.
     *
     * @return array<string, int>
     */
    public function import(int $clientid, array $proposal, string $username): array
    {
        $stats = ['verknuepft' => 0, 'neu' => 0, 'archiv' => 0, 'archiv_neu' => 0, 'vorhanden' => 0, 'nummer_belegt' => 0];
        $this->em->wrapInTransaction(function () use ($clientid, $proposal, $username, &$stats): void {
            $repo = $this->em->getRepository(AccountBilling::class);
            $done = $numbers = [];
            foreach ($repo->findBy(['clientid' => $clientid]) as $b) {
                $b->getLegacyCustomerNumber() !== null && $done[$b->getLegacyCustomerNumber()] = true;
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

                if ($c['status'] === CustomerProposal::ARCHIVE) {
                    // Historie: gelöschtes Konto derselben Person oder neues, gleich gelöschtes Archivkonto
                    $account = $c['accountId'] ? $this->em->getRepository(FresAccounts::class)->findOneBy(['id' => (int) $c['accountId'], 'clientid' => $clientid]) : null;
                    if ($account && $repo->find($account->getId())) {
                        $stats['vorhanden']++;
                        continue;
                    }
                    if (!$account) {
                        $d = $c['data'];
                        $account = $this->customers->createAccountWithoutLogin($clientid, $knr, $d['firstname'], $d['lastname'] ?? $d['company'] ?? ('Kunde ' . $knr), $d['email']);
                        $account->markDeleted(null);
                        $account->setStatus('geloescht');
                        $stats['archiv_neu']++;
                    } else {
                        $stats['archiv']++;
                    }
                    $access = BillingConst::ACCESS_NONE;
                } elseif ($c['status'] === CustomerProposal::NEW) {
                    $d = $c['data'];
                    $account = $this->customers->createAccountWithoutLogin($clientid, $knr, $d['firstname'], $d['lastname'] ?? $d['company'] ?? ('Kunde ' . $knr), $d['email']);
                    $access = BillingConst::ACCESS_NONE;
                    $stats['neu']++;
                } else {
                    $account = $this->em->getRepository(FresAccounts::class)->findOneBy(['id' => (int) $c['accountId'], 'clientid' => $clientid, 'isDeleted' => false]);
                    if (!$account) {
                        throw new \RuntimeException("Konto #{$c['accountId']} (Altsystem-Kunde {$knr}) gehört nicht zu Mandant {$clientid} oder ist gelöscht.");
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
        $this->audit->log('billing.legacy_customer_import', ['clientid' => $clientid, 'stats' => $stats], $username);

        return $stats;
    }

    /** Baut den Kundendatensatz aus den aufbereiteten Altsystem-Feldern. */
    private function billing(int $accountId, int $clientid, string $knr, string $access, array $d): AccountBilling
    {
        return (new AccountBilling($accountId, $clientid))
            ->setCustomerNumber($knr)->setLegacyCustomerNumber($knr)->setAccessType($access)
            ->setSalutation($d['salutation'])->setTitle($d['title'])->setCompany($d['company'])
            ->setStreet($d['street'])->setZip($d['zip'])->setCity($d['city'])->setCountry($d['country'])
            ->setBirthDate($d['birthDate'] ? new \DateTimeImmutable($d['birthDate']) : null)->setBirthPlace($d['birthPlace'])
            ->setVatId($d['vatId'])->setDiscountPct($d['discountPct'])
            ->setInvoiceByMail((bool) $d['invoiceByMail'])->setCollectiveInvoice((bool) $d['collectiveInvoice'])
            ->setRemark($d['remark']);
    }
}
