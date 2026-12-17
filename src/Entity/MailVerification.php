<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Bestätigungslink für eine neue oder geänderte Mailadresse (Tabelle fres_mail_verification). Gespeichert wird nur der
 * SHA-256-Hash des Links. slot 1 = Hauptadresse (wird erst nach dem Klick übernommen), 2 = zweite Adresse.
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_mail_verification')]
#[ORM\Index(name: 'idx_mail_verification_account', columns: ['account_id', 'slot'])]
#[ORM\Index(name: 'idx_mail_verification_client', columns: ['clientid'])]
#[ORM\UniqueConstraint(name: 'uk_mail_verification_token', columns: ['token_hash'])]
class MailVerification
{
    public const MAIN   = 1;
    public const SECOND = 2;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'integer')]
    private int $clientid;

    #[ORM\Column(name: 'account_id', type: 'integer')]
    private int $accountId;

    #[ORM\Column(type: 'smallint')]
    private int $slot;

    #[ORM\Column(type: 'string', length: 254)]
    private string $email;

    #[ORM\Column(name: 'token_hash', type: 'string', length: 64, options: ['fixed' => true])]
    private string $tokenHash;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'created_by', type: 'string', length: 100, nullable: true)]
    private ?string $createdBy;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'confirmed_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    #[ORM\Column(name: 'cancelled_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    /** Legt einen Link an (7 Tage gültig). */
    public function __construct(int $clientid, int $accountId, int $slot, string $email, string $tokenHash, ?string $createdBy)
    {
        $this->clientid  = $clientid;
        $this->accountId = $accountId;
        $this->slot      = $slot;
        $this->email     = $email;
        $this->tokenHash = $tokenHash;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = $this->createdAt->modify('+7 days');
    }

    /** Liefert, ob der Link noch benutzt werden kann. */
    public function isOpen(): bool
    {
        return $this->confirmedAt === null && $this->cancelledAt === null && $this->expiresAt > new \DateTimeImmutable();
    }

    /** Markiert den Link als bestätigt. */
    public function confirm(): void { $this->confirmedAt = new \DateTimeImmutable(); }
    /** Entwertet den Link (neuer Link oder Adresse verworfen). */
    public function cancel(): void { $this->cancelledAt ??= new \DateTimeImmutable(); }
    /** Liefert die ID. */
    public function getId(): ?int { return $this->id; }
    /** Liefert den Mandanten. */
    public function getClientid(): int { return $this->clientid; }
    /** Liefert das Konto. */
    public function getAccountId(): int { return $this->accountId; }
    /** Liefert den Platz (1 = Haupt-, 2 = zweite Adresse). */
    public function getSlot(): int { return $this->slot; }
    /** Liefert die zu bestätigende Adresse. */
    public function getEmail(): string { return $this->email; }
    /** Liefert, wann der Link angelegt wurde. */
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    /** Liefert, bis wann der Link gilt. */
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
}
