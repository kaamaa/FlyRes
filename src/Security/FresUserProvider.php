<?php
namespace App\Security;

use App\Entities\Users;
use App\Entity\FresAccounts;
use App\Repository\UserRepository;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * User-Provider fuer FresAccounts (ersetzt den generischen Doctrine-Entity-Provider).
 *
 * Grund: Der Entity-Provider laedt den Nutzer einer laufenden Sitzung bei jedem
 * Request per ID neu und prueft dabei weder "geloescht" noch "gesperrt". Bisher
 * endete eine Sitzung nach dem Loeschen nur zufaellig, weil der Login umbenannt
 * wurde. Hier wird der Status bei JEDEM Request geprueft -> geloeschte und
 * gesperrte Nutzer werden sofort abgemeldet (Sitzung und Remember-Me).
 */
class FresUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        // UserRepository prueft bereits auf geloescht/gesperrt und Mandant
        $user = $this->users->loadUserByIdentifier($identifier);
        if ($user === null) {
            $e = new UserNotFoundException();
            $e->setUserIdentifier($identifier);
            throw $e;
        }
        return $user;
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof FresAccounts) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', get_debug_type($user)));
        }

        $refreshed = $this->users->find($user->getId());
        if ($refreshed === null || Users::isDeleted($refreshed) || Users::isLocked($refreshed)
            || !$this->users->isClientActive($refreshed->getClientid())) {
            // UserNotFoundException -> Symfony verwirft das Token, der Nutzer ist abgemeldet
            $e = new UserNotFoundException('Nutzer geloescht, gesperrt, Mandant deaktiviert oder nicht vorhanden.');
            $e->setUserIdentifier($user->getUserIdentifier());
            throw $e;
        }
        return $refreshed;
    }

    public function supportsClass(string $class): bool
    {
        return $class === FresAccounts::class || is_subclass_of($class, FresAccounts::class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        $this->users->upgradePassword($user, $newHashedPassword);
    }
}
