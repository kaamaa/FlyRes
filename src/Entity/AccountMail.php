<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Mail-Einstellungen eines Kontos (Tabelle fres_account_mail): zweite Adresse mit Bestätigung, welche Adresse
 * Rechnungen bzw. Buchungsmails bekommt und ob die Hauptadresse eines neuen Kontos noch unbestätigt ist.
 * Ohne Zeile gilt: Hauptadresse bestätigt, Rechnungen an die Hauptadresse, keine zweite Adresse.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_account_mail')]
#[ORM\Index(name: 'idx_account_mail_client', columns: ['clientid'])]
class AccountMail
{
    #[ORM\Id]
    #[ORM\Column(name: 'account_id', type: 'integer')]
    private int $accountId;

    #[ORM\Column(type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'main_unverified', type: 'boolean', options: ['default' => 0])]
    private bool $mainUnverified = false;

    #[ORM\Column(name: 'main_invoices', type: 'boolean', options: ['default' => 1])]
    private bool $mainInvoices = true;

    #[ORM\Column(name: 'email2', type: 'string', length: 254, nullable: true)]
    private ?string $email2 = null;

    #[ORM\Column(name: 'email2_verified_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $email2VerifiedAt = null;

    #[ORM\Column(name: 'email2_invoices', type: 'boolean', options: ['default' => 0])]
    private bool $email2Invoices = false;

    #[ORM\Column(name: 'email2_bookings', type: 'boolean', options: ['default' => 0])]
    private bool $email2Bookings = false;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(name: 'updated_by', type: 'string', length: 100, nullable: true)]
    private ?string $updatedBy = null;

    /** Legt die Einstellungen für ein Konto an (Vorgaben wie ohne Zeile). */
    public function __construct(int $accountId, int $clientid)
    {
        $this->accountId = $accountId;
        $this->clientid  = $clientid;
    }

    /** Merkt, wer wann geändert hat. */
    public function touchBy(?string $by): static
    {
        [$this->updatedAt, $this->updatedBy] = [new \DateTimeImmutable(), $by];

        return $this;
    }

    /** Liefert das Konto. */
    public function getAccountId(): int { return $this->accountId; }
    /** Liefert den Mandanten. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert, ob die Hauptadresse noch nicht bestätigt ist. */
    public function isMainUnverified(): bool { return $this->mainUnverified; }
    /** Setzt „Hauptadresse unbestätigt“. */
    public function setMainUnverified(bool $v): static { $this->mainUnverified = $v; return $this; }
    /** Liefert, ob Rechnungen an die Hauptadresse gehen. */
    public function isMainInvoices(): bool { return $this->mainInvoices; }
    /** Setzt, ob Rechnungen an die Hauptadresse gehen. */
    public function setMainInvoices(bool $v): static { $this->mainInvoices = $v; return $this; }
    /** Liefert die zweite Adresse. */
    public function getEmail2(): ?string { return $this->email2; }
    /** Liefert, wann die zweite Adresse bestätigt wurde (null = unbestätigt). */
    public function getEmail2VerifiedAt(): ?\DateTimeImmutable { return $this->email2VerifiedAt; }
    /** Liefert, ob die zweite Adresse Rechnungen bekommt. */
    public function isEmail2Invoices(): bool { return $this->email2Invoices; }
    /** Liefert, ob die zweite Adresse Buchungsmails bekommt. */
    public function isEmail2Bookings(): bool { return $this->email2Bookings; }
    /** Setzt die Häkchen der zweiten Adresse. */
    public function setEmail2Use(bool $invoices, bool $bookings): static { [$this->email2Invoices, $this->email2Bookings] = [$invoices, $bookings]; return $this; }
    /** Liefert, wann zuletzt geändert. */
    public function getUpdatedAt(): ?\DateTimeImmutable { return $this->updatedAt; }

    /** Setzt die zweite Adresse; eine andere Adresse gilt bis zur Bestätigung als unbestätigt. */
    public function setEmail2(?string $email): static
    {
        if (mb_strtolower((string) $email) !== mb_strtolower((string) $this->email2)) {
            $this->email2VerifiedAt = null;
        }
        $this->email2 = $email;

        return $this;
    }

    /** Bestätigt die zweite Adresse (nur, wenn sie noch dieselbe ist). */
    public function confirmEmail2(string $email): bool
    {
        if (mb_strtolower($email) !== mb_strtolower((string) $this->email2)) {
            return false;
        }
        $this->email2VerifiedAt = new \DateTimeImmutable();

        return true;
    }

    /** Liefert die zweite Adresse, wenn sie bestätigt ist, sonst null. */
    public function verifiedEmail2(): ?string
    {
        return $this->email2 && $this->email2VerifiedAt ? $this->email2 : null;
    }
}
