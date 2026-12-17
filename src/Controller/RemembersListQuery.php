<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Listen merken sich Filter, Suche und Sortierung in der Sitzung: Wer ohne Parameter zurückkommt (Menü, „Zur Liste",
 * über den Kunden), sieht wieder dieselbe Auswahl. „?alle=1" setzt die Auswahl zurück.
 */
trait RemembersListQuery
{
    /**
     * Speichert die Auswahl der Liste bzw. leitet auf die gemerkte um. Liefert eine Umleitung oder null (weiter wie gehabt).
     * @param list<string> $keys erlaubte Listen-Parameter
     */
    private function rememberListQuery(Request $request, string $list, array $keys, string $route): ?RedirectResponse
    {
        if (!$request->hasSession()) {
            return null;
        }
        $session = $request->getSession();
        $name = 'listquery.' . $list;
        if ($request->query->has('alle')) {
            $session->remove($name);

            return $this->redirectToRoute($route);
        }
        $given = array_intersect_key($request->query->all(), array_flip($keys));
        if ($given) {
            $session->set($name, array_map(static fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 100) : '',
                array_filter($given, static fn ($v) => is_scalar($v) && (string) $v !== '')));

            return null;
        }
        $saved = $session->get($name);
        if (is_array($saved) && $saved) {
            return $this->redirectToRoute($route, $saved);
        }

        return null;
    }
}
