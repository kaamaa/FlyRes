<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Einmalige Links zum Festlegen eines Passworts (src/Security/PasswordLinkService.php):
 *  - purpose "reset":  "Passwort vergessen", 1 Stunde gueltig
 *  - purpose "invite": Einladung eines neuen Nutzers durch einen Admin, 7 Tage gueltig
 * Gespeichert wird nur der SHA-256-Hash des Links, nie der Link selbst.
 * Tabelle: sql/2026-12-passwort-vergessen.sql, Spalte purpose: sql/2026-12-einladungslink.sql
 */
#[ORM\Entity]
#[ORM\Table(name: 'fres_password_reset')]
#[ORM\Index(name: 'idx_password_reset_user', columns: ['user_id', 'created_at'])]
#[ORM\Index(name: 'idx_password_reset_expires', columns: ['expires_at'])]
#[ORM\UniqueConstraint(name: 'uk_password_reset_token', columns: ['token_hash'])]
class FresPasswordReset
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true])]
    private ?string $id = null;

    #[ORM\ManyToOne(targetEntity: FresAccounts::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false)]
    private FresAccounts $user;

    #[ORM\Column(name: 'purpose', type: 'string', length: 10, options: ['default' => 'reset'])]
    private string $purpose = 'reset';

    #[ORM\Column(name: 'token_hash', type: 'string', length: 64, options: ['fixed' => true])]
    private string $tokenHash;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'used_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    #[ORM\Column(name: 'requested_ip', type: 'string', length: 45, nullable: true)]
    private ?string $requestedIp = null;

    public function __construct(FresAccounts $user, string $tokenHash, \DateTimeImmutable $expiresAt, ?string $ip, string $purpose = 'reset')
    {
        $this->user        = $user;
        $this->purpose     = $purpose;
        $this->tokenHash   = $tokenHash;
        $this->createdAt   = new \DateTimeImmutable();
        $this->expiresAt   = $expiresAt;
        $this->requestedIp = $ip;
    }

    public function getId(): ?int { return $this->id === null ? null : (int) $this->id; }
    public function getUser(): FresAccounts { return $this->user; }
    public function getPurpose(): string { return $this->purpose; }
    public function isInvite(): bool { return $this->purpose === 'invite'; }
    public function getTokenHash(): string { return $this->tokenHash; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function getUsedAt(): ?\DateTimeImmutable { return $this->usedAt; }
    public function getRequestedIp(): ?string { return $this->requestedIp; }

    public function markUsed(): void { $this->usedAt = new \DateTimeImmutable(); }

    public function isUsable(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return $this->usedAt === null && $now < $this->expiresAt;
    }
}
