<?php

namespace App\Twig;

use App\Entities\Users;
use App\Entity\FresClient;
use App\Security\PasswordPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Gibt die Passwortregeln an die Staerke-Anzeige im Browser (public/images/js/password-strength.js),
 * dazu den Vereinsnamen des Angemeldeten (der gehoert nicht ins Passwort).
 */
final class PasswordPolicyExtension extends AbstractExtension
{
    public function __construct(private readonly Security $security, private readonly EntityManagerInterface $em)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('password_policy_config', [$this, 'config'])];
    }

    public function config(): array
    {
        $clientName = '';
        $user = $this->security->getUser();
        if ($user !== null && method_exists($user, 'getClientid')) {
            $client = $this->em->find(FresClient::class, (int) $user->getClientid());
            $clientName = $client ? (string) $client->getName() : '';
        }

        return self::rules() + ['clientName' => $clientName];
    }

    /** Die reinen Regeln (auch fuer den Abgleich-Test mit dem JavaScript). */
    public static function rules(): array
    {
        return [
            'minLength'   => Users::PASSWORD_MIN_LENGTH,
            'scoreOk'     => PasswordPolicy::SCORE_OK,
            'scoreStrong' => PasswordPolicy::SCORE_STRONG,
            'commonWords' => PasswordPolicy::COMMON_WORDS,
            'sequences'   => PasswordPolicy::SEQUENCES,
        ];
    }
}
