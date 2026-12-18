<?php

namespace App\Controller;

use App\EasyVista\Exception\EasyVistaException;
use App\Security\PortalUser;
use App\Service\Counters;
use App\Todo\ActionProcessor;
use App\Todo\ActionRepository;
use App\Todo\PendingAction;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « À traiter » : approbations (validation hiérarchique…), actions de l'agent et actions de ses groupes,
 * traitées depuis Calipso pour les agents qui n'ont pas accès à EasyVista.
 */
final class TodoController extends AbstractController
{
    private const TABS = ['approbations' => PendingAction::APPROVAL, 'mes-actions' => PendingAction::MINE, 'groupes' => PendingAction::GROUP];

    public function __construct(
        private readonly ActionRepository $actions,
        private readonly ActionProcessor $processor,
        private readonly Counters $counters,
    ) {
    }

    #[Route('/a-traiter', name: 'app_todo', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $user = $this->portalUser();
        $error = null;
        $all = [];
        try {
            $all = $this->actions->pendingFor($user->employee);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        $byKind = array_fill_keys(array_values(self::TABS), []);
        foreach ($all as $a) {
            $byKind[$a->kind][] = $a;
        }
        $tab = (string) $request->query->get('onglet', '');
        if (!isset(self::TABS[$tab])) {
            // Premier onglet non vide (les approbations d'abord)
            $tab = array_key_first(array_filter(self::TABS, static fn (string $kind) => [] !== $byKind[$kind])) ?? 'approbations';
        }

        return $this->render('todo/list.html.twig', [
            'available' => $this->actions->isAvailable(),
            'error' => $error,
            'tab' => $tab,
            'tabs' => array_map(static fn (string $kind) => \count($byKind[$kind]), self::TABS),
            'items' => $byKind[self::TABS[$tab]],
            'canRefuse' => $this->processor->canRefuse(),
            'open' => (string) $request->query->get('action', ''),
        ]);
    }

    #[Route('/a-traiter/{id}', name: 'app_todo_process', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function process(string $id, Request $request): Response
    {
        $user = $this->portalUser();
        $tab = (string) $request->request->get('onglet', '');
        $params = isset(self::TABS[$tab]) ? ['onglet' => $tab] : [];
        try {
            if (!$this->isCsrfTokenValid('todo_'.$id, (string) $request->request->get('_token'))) {
                throw new \InvalidArgumentException('Le formulaire a expiré : merci de recommencer.');
            }
            $message = $this->processor->process($user, $id, (string) $request->request->get('decision'), (string) $request->request->get('commentaire', ''));
            $this->counters->reset($user);
            $this->addFlash('success', $message);
        } catch (\InvalidArgumentException|EasyVistaException $e) {
            $this->addFlash('error', $e->getMessage());
            $params['action'] = $id;
        }

        return $this->redirectToRoute('app_todo', $params);
    }

    private function portalUser(): PortalUser
    {
        $user = $this->getUser();
        if (!$user instanceof PortalUser) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
