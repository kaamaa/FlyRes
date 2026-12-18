<?php

namespace App\Controller;

use App\Service\OpenTabs;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Schließt einen geöffneten Reiter (× am Reiter). POST, über den CsrfOriginSubscriber geschützt; betrifft nur die eigene
 * Sitzung. Danach zurück zur aufrufenden Seite – war das der geschlossene Reiter, zur Liste des Bereichs.
 */
final class OpenTabsController extends AbstractController
{
    /** Liste je Bereich, auf die nach dem Schließen des gerade angesehenen Reiters gesprungen wird. */
    private const LIST_ROUTES = ['konten' => 'modern_ledger', 'rechnungen' => 'modern_invoices', 'monat' => 'modern_month'];

    /** Schließt den Reiter und leitet zurück. */
    public function close(Request $request, OpenTabs $tabs): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_PILOT');
        $area = (string) $request->request->get('bereich', '');
        $key = (string) $request->request->get('key', '');
        if (!in_array($area, OpenTabs::AREAS, true)) {
            throw $this->createNotFoundException();
        }
        $tabs->close($area, $key);
        $back = (string) $request->request->get('zurueck', '');
        $wasActive = $request->request->getBoolean('aktiv');
        $list = (string) $request->request->get('liste', '');
        if ($wasActive && preg_match('#^/web/[^\s]*$#', $list) && !str_starts_with($list, '//')) {
            return $this->redirect($list);   // aktiver Reiter zu: zurück zur Liste, zu der die Seite gehört (Pfadzeile)
        }
        if ($wasActive || !preg_match('#^/web/[^\s]*$#', $back) || str_starts_with($back, '//')) {
            return $this->redirectToRoute(self::LIST_ROUTES[$area]);
        }

        return $this->redirect($back);
    }
}
