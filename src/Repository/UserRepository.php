<?php

namespace App\Repository;

use App\Entity\FresAccounts;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use App\Entities\Users;

class UserRepository extends ServiceEntityRepository implements UserLoaderInterface, PasswordUpgraderInterface
{
    // Das UserRepository wird verwendet um beim Login den Nutzer bei dem richtigen Client zu laden
    private $entityManager;
    private $client;
            
    public function __construct(ManagerRegistry $registry, EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager; 
        parent::__construct($registry, FresAccounts::class);
    }
    
  
    public function setClient($client) 
    {
      // Wir vom Loginformular gesetzt
      $this->client = $client;
    }


    public function loadUserByIdentifier(string $identifier): ?FresAccounts
    {
        // Mandantenfaehiger Identifier "clientid:username" (siehe FresAccounts::getUserIdentifier).
        // Damit laedt auch Remember-Me / der Provider exakt den richtigen Mandanten.
        // Fallback: per setClient() gesetzter Mandant (Login-Formular), falls kein ":" enthalten.
        $clientid = $this->client;
        $username = $identifier;
        if (str_contains($identifier, ':')) {
            [$clientid, $username] = explode(':', $identifier, 2);
        }

        // Ohne Mandant keine eindeutige Identitaet -> nicht laden
        if ($clientid === null || $clientid === '') {
            return null;
        }

        $user = $this->entityManager->createQuery(
                'SELECT u
                FROM App\Entity\FresAccounts u
                WHERE u.username = :query and
                u.clientid = :client'
            )
            ->setParameter('query', $username)
            ->setParameter('client', $clientid)
            ->getOneOrNullResult();
        if($user)
        {
          if (!Users::isDeleted($user) && !Users::isLocked($user) && $this->isClientActive($user->getClientid()))
          {
            return $user;
          }
        }
        return null;
    }

    /**
     * Ist der Mandant aktiv? Nutzer deaktivierter Mandanten duerfen sich nicht anmelden, und
     * laufende Sitzungen enden (FresUserProvider::refreshUser). Unbekannter Mandant = nicht aktiv.
     */
    public function isClientActive($clientid): bool
    {
        if ($clientid === null || $clientid === '') {
            return false;
        }
        $client = $this->entityManager->find(\App\Entity\FresClient::class, (int) $clientid);

        return $client !== null && $client->isActive();
    }

    
    public function find($id, $lockMode = null, $lockVersion = null): ?object
    {
        // holt den User basierend auf einer ID (clientID wird dazu nicht benötigt weil die ID eindeutig ist)
        $user = $this->entityManager->createQuery(
                'SELECT u
                FROM App\Entity\FresAccounts u
                WHERE u.id = :query'
            )
            ->setParameter('query', $id)
            ->getOneOrNullResult();
        return $user;
    }

    /**
     * Persistiert den vom Security-System neu berechneten Hash beim Login
     * (Rehash-on-Login). Greift, wenn der Hasher needsRehash()=true meldet –
     * also fuer noch nicht migrierte Legacy-MD5-Konten.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof FresAccounts) {
            return;
        }
        $user->setPassword($newHashedPassword);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }
}

