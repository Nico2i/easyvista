<?php

namespace App\Controller;

use App\Admin\SettingsForm;
use App\Admin\SettingsSchema;
use App\Security\AdminChecker;
use App\Security\PortalUser;
use App\Settings\Settings;
use App\Settings\SettingsStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Back-office : paramétrage du portail sans toucher au code.
 * Réservé aux membres du groupe EasyVista CALIPSO_ADMIN_GROUP (ou aux logins de CALIPSO_ADMINS).
 */
#[Route('/admin')]
final class AdminController extends AbstractController
{
    private const PAGES = 'orientation|catalogue|portail|easyvista';

    public function __construct(
        private readonly Settings $settings,
        private readonly SettingsStore $store,
        private readonly SettingsForm $form,
    ) {
    }

    #[Route('', name: 'admin_index', methods: ['GET'])]
    public function index(AdminChecker $admins): Response
    {
        $pages = [];
        foreach (SettingsSchema::pages() as $key => $page) {
            $changes = array_filter(array_map(fn (string $p) => $this->settings->override($p), SettingsSchema::paramsOf($key)));
            usort($changes, static fn ($a, $b) => strcmp($b['updated_at'], $a['updated_at']));
            $pages[$key] = $page + ['changed' => \count($changes), 'last' => $changes[0] ?? null];
        }

        return $this->render('admin/index.html.twig', [
            'pages' => $pages,
            'storeError' => $this->settings->storeError(),
            'adminGroup' => $admins->adminGroup(),
        ]);
    }

    #[Route('/{page}', name: 'admin_page', requirements: ['page' => self::PAGES], methods: ['GET', 'POST'])]
    public function page(string $page, Request $request): Response
    {
        $schema = SettingsSchema::pages()[$page];
        $values = $this->form->values($page);
        $errors = [];
        $warnings = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_'.$page, (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Le formulaire a expiré : merci de recommencer.');

                return $this->redirectToRoute('admin_page', ['page' => $page]);
            }
            $result = $this->form->handle($page, (array) $request->request->all('f'));
            $values = $result['values'];
            $errors = $result['errors'];
            $warnings = $result['warnings'];

            if (!$errors) {
                try {
                    foreach ($result['params'] as $name => $value) {
                        $this->settings->save($name, $value, $this->author());
                    }
                } catch (\Throwable $e) {
                    $this->addFlash('error', 'Enregistrement impossible : '.SettingsStore::explain($e));

                    return $this->redirectToRoute('admin_page', ['page' => $page]);
                }
                $this->addFlash('success', 'Modifications enregistrées. Elles s\'appliquent immédiatement à tout le portail.');
                foreach ($warnings as $w) {
                    $this->addFlash('info', $w);
                }

                return $this->redirectToRoute('admin_page', ['page' => $page]);
            }
        }

        $overrides = [];
        foreach (SettingsSchema::paramsOf($page) as $p) {
            $overrides[$p] = $this->settings->override($p);
        }

        return $this->render('admin/page.html.twig', [
            'page' => $page,
            'schema' => $schema,
            'pages' => SettingsSchema::pages(),
            'values' => $values,
            'errors' => $errors,
            'warnings' => $warnings,
            'overrides' => $overrides,
            'storeError' => $this->settings->storeError(),
            'targets' => 'orientation' === $page ? $this->form->targets() : [],
        ], new Response(status: $errors ? 422 : 200));
    }

    #[Route('/{page}/reinitialiser', name: 'admin_reset', requirements: ['page' => self::PAGES], methods: ['POST'])]
    public function reset(string $page, Request $request): Response
    {
        if ($this->isCsrfTokenValid('admin_reset_'.$page, (string) $request->request->get('_token'))) {
            foreach (SettingsSchema::paramsOf($page) as $name) {
                $this->settings->reset($name, $this->author());
            }
            $this->addFlash('success', 'Valeurs par défaut rétablies pour cette page.');
        }

        return $this->redirectToRoute('admin_page', ['page' => $page]);
    }

    #[Route('/{page}/historique', name: 'admin_history', requirements: ['page' => self::PAGES], methods: ['GET'])]
    public function history(string $page): Response
    {
        $entries = [];
        $error = null;
        try {
            $entries = $this->store->history(SettingsSchema::paramsOf($page));
        } catch (\Throwable $e) {
            $error = SettingsStore::explain($e);
        }

        return $this->render('admin/history.html.twig', [
            'page' => $page,
            'schema' => SettingsSchema::pages()[$page],
            'pages' => SettingsSchema::pages(),
            'entries' => $entries,
            'error' => $error,
        ]);
    }

    #[Route('/historique/{id}/restaurer', name: 'admin_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function restore(int $id, Request $request): Response
    {
        $entry = $this->store->historyEntry($id);
        if (null === $entry || !\in_array($entry['name'], $this->settings->names(), true)) {
            throw $this->createNotFoundException();
        }
        $page = SettingsSchema::pageOf($entry['name']) ?? 'orientation';
        if ($this->isCsrfTokenValid('admin_restore_'.$id, (string) $request->request->get('_token'))) {
            null === $entry['value']
                ? $this->settings->reset($entry['name'], $this->author())
                : $this->settings->save($entry['name'], $entry['value'], $this->author());
            $this->addFlash('success', sprintf('Version du %s restaurée.', $entry['changed_at']));
        }

        return $this->redirectToRoute('admin_page', ['page' => $page]);
    }

    /** Export des réglages modifiés (pour les reporter sur un autre serveur, ou les archiver). */
    #[Route('/export', name: 'admin_export', methods: ['GET'])]
    public function export(): Response
    {
        $data = ['calipso_settings' => 1, 'exported_at' => date('c'), 'settings' => []];
        foreach ($this->settings->names() as $name) {
            if (null !== $this->settings->override($name)) {
                $data['settings'][$name] = $this->settings->get($name);
            }
        }
        $response = new JsonResponse($data, 200, [], false);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('calipso-reglages-%s.json', date('Ymd-His'))));

        return $response;
    }

    #[Route('/import', name: 'admin_import', methods: ['POST'])]
    public function import(Request $request): Response
    {
        $file = $request->files->get('fichier');
        if (!$this->isCsrfTokenValid('admin_import', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Le formulaire a expiré : merci de recommencer.');
        } elseif (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', 'Choisissez un fichier d\'export Calipso (.json).');
        } else {
            $data = json_decode((string) file_get_contents($file->getPathname()), true);
            if (!\is_array($data) || 1 !== ($data['calipso_settings'] ?? null) || !\is_array($data['settings'] ?? null)) {
                $this->addFlash('error', 'Ce fichier n\'est pas un export de réglages Calipso.');
            } else {
                $unknown = array_diff(array_keys($data['settings']), $this->settings->names());
                if ($unknown) {
                    $this->addFlash('error', 'Réglages inconnus dans le fichier : '.implode(', ', $unknown).'. Rien n\'a été importé.');
                } else {
                    foreach ($data['settings'] as $name => $value) {
                        $this->settings->save($name, $value, $this->author());
                    }
                    $this->addFlash('success', sprintf('%d réglage(s) importé(s).', \count($data['settings'])));
                }
            }
        }

        return $this->redirectToRoute('admin_index');
    }

    private function author(): string
    {
        $user = $this->getUser();

        return $user instanceof PortalUser ? mb_substr($user->getUserIdentifier().' ('.$user->name().')', 0, 100) : 'inconnu';
    }
}
