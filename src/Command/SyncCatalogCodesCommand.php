<?php

namespace App\Command;

use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\Exception\EasyVistaException;
use App\Text\TextNormalizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Télécharge le catalogue EasyVista (GET /catalog-requests) et écrit data/catalog-codes.json :
 * la correspondance intitulé / chemin → GUID du catalogue (Catalog_GUID) utilisé à la création des demandes.
 * Lecture par pages (le serveur EasyVista manque de mémoire sur une requête unique). À relancer quand le catalogue évolue.
 * Facultatif quand la base EasyVista est configurée : codes et GUID y sont lus directement.
 */
#[AsCommand(name: 'calipso:catalogue:sync-codes', description: 'Récupère les GUID du catalogue depuis l\'API EasyVista')]
final class SyncCatalogCodesCommand extends Command
{
    public function __construct(
        private readonly EasyVistaClientInterface $easyVista,
        #[Autowire('%calipso.codes_file%')] private readonly string $codesFile,
        /** @var array<string, mixed> */
        private readonly array $easyvistaOptions = [],
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($this->easyVista->isMock()) {
            $io->error('EASYVISTA_MODE=mock : passez en mode api (dans .env.local) pour synchroniser les codes.');

            return Command::FAILURE;
        }

        $titles = [];
        $managed = [];
        $paths = [];
        $n = 0;
        // Intitulé porté par plusieurs entrées : celle rangée sous le chemin des demandes gérées l'emporte
        $requestPath = trim((string) ($this->easyvistaOptions['chemin_demandes'] ?? ''), ' /');
        try {
            $entries = $this->easyVista->listCatalogEntries();
            foreach ($entries as $entry) {
                ++$n;
                if ('' !== $entry['title']) {
                    $key = TextNormalizer::key($entry['title']);
                    if ('' !== $requestPath && str_starts_with($entry['path'], $requestPath.'/')) {
                        $managed[$key] ??= $entry['guid'];
                    }
                    $titles[$key] ??= $entry['guid'];
                }
                if ('' !== $entry['path']) {
                    $paths[TextNormalizer::key($entry['path'])] ??= $entry['guid'];
                    if ('' !== $entry['title'] && !str_ends_with($entry['path'], $entry['title'])) {
                        $paths[TextNormalizer::key($entry['path'].'/'.$entry['title'])] ??= $entry['guid'];
                    }
                }
            }
        } catch (EasyVistaException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        // Lecture par pages : signaler un catalogue incomplet (pagination non suivie par cette version d'EasyVista)
        $info = $entries instanceof \Generator ? $entries->getReturn() : null;
        if (\is_array($info) && $info['read'] < $info['total']) {
            $io->warning(sprintf('Seules %d entrées sur %d ont pu être lues : la pagination de l\'API n\'a pas abouti. Les services absents seront retrouvés par la base EasyVista (EASYVISTA_DATABASE_URL) ou par l\'API au moment de la demande.', $info['read'], $info['total']));
        }

        file_put_contents($this->codesFile, json_encode([
            'generated' => date('c'),
            'titles' => array_replace($titles, $managed),
            'paths' => $paths,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

        $io->success(sprintf('%d entrées lues, %d intitulés et %d chemins enregistrés dans %s.', $n, \count($titles), \count($paths), $this->codesFile));

        return Command::SUCCESS;
    }
}
