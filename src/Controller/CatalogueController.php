<?php

namespace App\Controller;

use App\Catalog\Catalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CatalogueController extends AbstractController
{
    #[Route('/catalogue/{famille}', name: 'app_catalogue', methods: ['GET'])]
    public function family(string $famille, Catalog $catalog, \App\Perimeter\Eligibility $eligibility): Response
    {
        $family = $catalog->family($famille) ?? throw $this->createNotFoundException('Rubrique inconnue.');

        return $this->render('catalogue/family.html.twig', [
            'key' => $famille,
            'family' => $family,
            // Services hors du périmètre de l'agent ou réservés à d'autres fonctions : non affichés
            'services' => array_values(array_filter($catalog->servicesOfFamily($famille), fn ($s) => !($user = $this->getUser()) instanceof \App\Security\PortalUser || $eligibility->allows($user, $s->title))),
            'families' => $catalog->families(),
        ]);
    }
}
