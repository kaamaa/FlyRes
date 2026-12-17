<?php

namespace App\Controller;

use App\Entity\FresAccounts;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gemeinsame Rechte-Prüfungen der Nutzer-/Kundenverwaltung (Kundenseite, Löschen, Wiederherstellen):
 * Rollen und Konten ab der eigenen Stufe darf der Angemeldete nicht ändern.
 */
trait UserRightsTrait
{
    /**
     * Rechte-Grenze (Priorität in FRes_function: Gast 1 … System-Admin 5, Global-Admin 6). Rollen und Konten ab dieser
     * Priorität darf der Angemeldete nicht ändern.
     */
    private function roleLimit(): int
    {
        return $this->isGranted('ROLE_GLOBAL_ADMIN') ? 7 : 6;
    }

    /**
     * Konten mit höheren Rechten als den eigenen dürfen weder bearbeitet noch gelöscht oder wiederhergestellt werden –
     * sonst könnte man ihr Passwort setzen und das Konto übernehmen.
     */
    private function denyUnlessCanManageUser(FresAccounts $target): void
    {
        $max = 0;
        foreach ($target->getFunction() as $f) {
            $max = max($max, (int) $f->getPriority());
        }
        if ($max >= $this->roleLimit()) {
            throw $this->createAccessDeniedException('Dieses Konto hat höhere Rechte als deins und kann von dir nicht geändert werden.');
        }
    }

    /** Name des Mandanten (für die Passwortregel: Vereinsname nicht im Passwort). */
    private function clientName(EntityManagerInterface $em, int $clientid): string
    {
        $client = $em->find(\App\Entity\FresClient::class, $clientid);

        return $client ? (string) $client->getName() : '';
    }
}
