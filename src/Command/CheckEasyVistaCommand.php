<?php

namespace App\Command;

use App\Catalog\Catalog;
use App\EasyVista\CatalogCodeResolver;
use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\Exception\EasyVistaException;
use App\EasyVista\HttpEasyVistaClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Vérifie la connexion à EasyVista, la recherche d'un agent et la résolution des codes catalogue,
 * sans rien créer. À lancer en premier sur le poste de travail.
 */
#[AsCommand(name: 'calipso:easyvista:check', description: 'Teste la connexion à l\'API EasyVista (lecture seule)')]
final class CheckEasyVistaCommand extends Command
{
    public function __construct(
        private readonly EasyVistaClientInterface $easyVista,
        private readonly CatalogCodeResolver $codes,
        private readonly Catalog $catalog,
        private readonly \App\Security\AdminChecker $admins,
        private readonly \App\EasyVista\EasyVistaDatabase $database,
        private readonly \App\Questionnaire\QuestionnaireProviderInterface $questionnaires,
        private readonly \App\Questionnaire\DatabaseQuestionnaireProvider $databaseQuestionnaires,
        private readonly \App\EasyVista\CatalogDatabaseLookup $catalogLookup,
        private readonly \App\Perimeter\Eligibility $eligibility,
        private readonly \App\EasyVista\RequestHistory $history,
        private readonly \App\Todo\ActionRepository $actions,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('login', InputArgument::OPTIONAL, 'Login Windows d\'un agent à rechercher')
            ->addOption('codes', null, InputOption::VALUE_REQUIRED, 'Nombre de services dont on vérifie le code catalogue', '10')
            ->addOption('service', null, InputOption::VALUE_REQUIRED, 'Intitulé d\'un service dont afficher le questionnaire (lu dans la base EasyVista)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Vérification EasyVista '.($this->easyVista->isMock() ? '(mode démonstration)' : '(API)'));
        $ok = true;

        // 1. Droits du compte API, endpoint par endpoint (lecture seule)
        $access = $this->easyVista->checkAccess();
        $io->section('Droits du compte API (lecture)');
        $io->table(['Endpoint', 'Utilisé pour', 'Résultat'], array_map(static fn (array $a) => [
            $a['endpoint'],
            $a['usage'],
            $a['ok'] ? '<info>OK</info> · '.$a['detail'] : '<error>'.$a['detail'].'</error>',
        ], $access));

        $byEndpoint = array_column($access, 'ok', 'endpoint');
        if (false === ($byEndpoint['GET /employees'] ?? true)) {
            $io->error('Sans accès à GET /employees, le portail ne peut pas identifier les agents. Vérifiez l\'URL, les identifiants et le profil du compte API.');

            return Command::FAILURE;
        }
        foreach (['GET /requests', 'GET /catalog-requests'] as $required) {
            if (false === ($byEndpoint[$required] ?? true)) {
                $ok = false;
            }
        }
        $io->note([
            'Non testés ici (ils créeraient des données) : POST /requests (création), POST /requests/{rfc}/documents (pièces jointes) et POST /requests/{rfc}/actions (messages).',
            'Le profil du compte API doit aussi les autoriser.',
        ]);

        if ($login = $input->getArgument('login')) {
            try {
                $e = $this->easyVista->findEmployeeByLogin($login);
                if ($this->easyVista instanceof HttpEasyVistaClient) {
                    foreach ($this->easyVista->lastEmployeeSearches() as $s) {
                        $io->writeln(sprintf('  GET /employees?search=%s → %d résultat(s)', $s['search'], $s['count']));
                    }
                }
                if ($e) {
                    $io->writeln(sprintf('Agent %s : <info>%s</info> (%s, id %s, login EasyVista « %s »)', $login, $e->name, $e->email ?: 'sans e-mail', $e->id, $e->login));
                    $io->writeln(sprintf('Accès au back-office : %s', $this->admins->isAdmin($e) ? '<info>oui</info>' : '<comment>non</comment> (groupe attendu « '.($this->admins->adminGroup() ?: 'non défini').' »)'));
                    if ($this->database->isConfigured()) {
                        $scope = $this->eligibility->scopeOf(new \App\Security\PortalUser($e));
                        $io->writeln(null === $scope
                            ? '<comment>Périmètres : fiche AM_EMPLOYEE introuvable (EMPLOYEE_ID '.$e->id.') : seules les demandes sans périmètre seront proposées.</comment>'
                            : sprintf('Périmètres : entité <info>%s</info> (LFT %s), localisation LFT %s, fonctions : %s',
                                $scope->departmentLabel ?: '?', $scope->departmentLft ?? '—', $scope->locationLft ?? '—',
                                $scope->functions ? $this->eligibility->functionsLabel($scope->functions) : 'aucune'));
                        try {
                            $pending = $this->actions->pendingFor($e);
                            $kinds = array_count_values(array_map(static fn ($a) => $a->kind, $pending));
                            $io->writeln(sprintf('À traiter : %d approbation(s), %d action(s) personnelle(s), %d action(s) de groupe', $kinds['approval'] ?? 0, $kinds['mine'] ?? 0, $kinds['group'] ?? 0));
                            foreach (\array_slice($pending, 0, 10) as $a) {
                                $io->writeln(sprintf('  #%s %s · %s · « %s » (type : %s)', $a->id, $a->rfc, $a->kind, $a->label, $a->type ?: '?'));
                            }
                        } catch (\RuntimeException $ex) {
                            $io->writeln('<error>À traiter : '.$ex->getMessage().' (voir var/log)</error>');
                        }
                        $frequent = $this->history->mostRequested($e->id);
                        $io->writeln(sprintf('Demandes les plus faites (%d derniers mois, %d intitulés) :', \App\EasyVista\RequestHistory::MONTHS, \count($frequent)));
                        foreach (\array_slice($frequent, 0, 15) as $i => $title) {
                            $io->writeln(sprintf('  %2d. %s%s', $i + 1, $title, null === $this->catalog->byCatalogTitle($title) ? ' <comment>(hors du catalogue Calipso : non affichée)</comment>' : ''));
                        }
                    }
                    if ($this->easyVista instanceof HttpEasyVistaClient) {
                        try {
                            $groups = $this->easyVista->groupsOf($e);
                            $io->writeln(sprintf('  Groupes EasyVista de l\'agent (%d) : %s', \count($groups), $groups
                                ? implode(' · ', array_map(static fn ($id, $name) => sprintf('%s [%s]', '' !== $name ? $name : '(nom illisible)', $id), array_keys($groups), $groups))
                                : 'aucun'));
                        } catch (EasyVistaException $ex) {
                            $io->writeln('  Groupes de l\'agent illisibles : '.$ex->getMessage());
                        }
                    }
                } else {
                    $io->warning([
                        'Agent introuvable : '.$login,
                        'Ouvrez votre fiche dans Postman (GET /employees?search=last_name:"VOTRE NOM") et regardez quel champ contient votre login Windows (LOGIN, IDENTIFICATION…), et sous quelle forme (avec ou sans domaine).',
                        'Réglez ensuite champs_identifiant dans config/calipso/easyvista.yaml.',
                    ]);
                    $ok = false;
                }
                if ($e) {
                    $tickets = $this->easyVista->listTickets($e);
                    $io->writeln(sprintf('Mes demandes : <info>%d</info> trouvée(s)', \count($tickets)));
                    if ($this->easyVista instanceof HttpEasyVistaClient && $this->easyVista->lastTicketKeys()) {
                        $io->writeln('  Champs renvoyés par GET /requests : '.implode(', ', $this->easyVista->lastTicketKeys()));
                    }
                    foreach (\array_slice($tickets, 0, 5) as $t) {
                        $io->writeln(sprintf('  %s  %s  [%s]', $t->number, $t->label, $t->statusLabel));
                        $io->writeln(sprintf('      sujet : %s', $t->catalogPath ?: '<comment>(chemin catalogue introuvable)</comment>'));
                        $io->writeln(sprintf('      descriptif : %s', '' !== $t->comment ? mb_strimwidth(str_replace("\n", ' ', $t->comment), 0, 90, '…') : '<comment>(vide)</comment>'));
                    }
                }
            } catch (EasyVistaException $ex) {
                $io->error($ex->getMessage());
                $ok = false;
            }
        }

        $rows = [];
        try {
            $rows[] = ['Sujet par défaut (incident)', $this->codes->forIncident(null)->label()];
        } catch (EasyVistaException $e) {
            $rows[] = ['Sujet par défaut (incident)', '<error>'.$e->getMessage().'</error>'];
            $ok = false;
        }
        foreach (\array_slice($this->catalog->incidents(), 0, 3) as $s) {
            try {
                $rows[] = [$s->catalogPath($this->codes->incidentPrefix()), $this->codes->forIncident($s)->label()];
            } catch (EasyVistaException $e) {
                $rows[] = [$s->catalogPath($this->codes->incidentPrefix()), '<error>introuvable</error>'];
                $ok = false;
            }
        }
        foreach (\array_slice(array_values($this->catalog->services()), 0, (int) $input->getOption('codes')) as $s) {
            try {
                $rows[] = [$s->title, $this->codes->forService($s->title, $s->code)->label()];
            } catch (EasyVistaException $e) {
                $rows[] = [$s->title, '<error>introuvable</error>'];
                $ok = false;
            }
        }
        $io->table(['Élément du catalogue', 'Catalog_GUID envoyé (code)'], $rows);

        $ok = $this->checkQuestionnaires($io, $input->getOption('service')) && $ok;

        $ok ? $io->success('Tout est en ordre.') : $io->warning('Des points sont à corriger (voir README, « Mise en service »).');

        return $ok ? Command::SUCCESS : Command::FAILURE;
    }

    /** Base EasyVista (lecture seule) et questionnaire d'un service. */
    private function checkQuestionnaires(SymfonyStyle $io, ?string $serviceTitle): bool
    {
        $io->section('Questionnaires des services');
        $io->writeln('Source : <info>'.$this->questionnaires->source().'</info>');

        if ($this->database->isConfigured()) {
            try {
                $count = $this->database->connection()->createQueryBuilder()
                    ->select('COUNT(*)')->from($this->database->table('SD_QUESTION'), 'q')
                    ->fetchOne();
                $io->writeln(sprintf('Base EasyVista : <info>connectée</info> (%d questions dans SD_QUESTION)', (int) $count));
            } catch (\Throwable $e) {
                $io->error(['Base EasyVista injoignable ou tables illisibles (EASYVISTA_DATABASE_URL, EASYVISTA_DATABASE_SCHEMA).', \App\Settings\SettingsStore::explain($e)]);

                return false;
            }
        }
        if (null === $serviceTitle || '' === $serviceTitle) {
            $io->writeln('Pour afficher le questionnaire d\'un service : --service="derogation firewall" (sans accents : quelques mots de l\'intitulé suffisent)');

            return true;
        }

        $service = $this->findService($io, $serviceTitle);
        if (null === $service) {
            return false;
        }
        $io->writeln('Service : <info>'.$service->title.'</info>');
        if ($this->database->isConfigured()) {
            // Entrées du catalogue portant cet intitulé, et ce qui part dans POST /requests (CODE, sinon GUID)
            $rows = [];
            foreach ($this->catalogLookup->rowsByTitle($service->title) as $r) {
                $rows[] = [$r['id'], '' !== $r['code'] ? $r['code'] : '—', $r['guid'], '' !== $r['end'] ? $r['end'] : '—'];
            }
            $io->writeln('Entrées SD_CATALOG portant cet intitulé :');
            [] !== $rows ? $io->table(['SD_CATALOG_ID', 'CODE', 'CATALOG_GUID', 'END_DATE'], $rows) : $io->writeln('  <error>aucune</error>');
            try {
                $io->writeln(sprintf('Envoyé à POST /requests : <info>%s</info>', $this->codes->forService($service->title, $service->code)->label()));
            } catch (\Throwable $e) {
                $io->writeln('<error>'.$e->getMessage().'</error>');
            }
            $c = $this->databaseQuestionnaires->candidates($service);
            $io->writeln(sprintf(
                'SD_CATALOG_ID %s · questionnaire propre au service : %s · du workflow pour ce service : %s · du workflow : %s → retenu : <info>%s</info>',
                $c['catalog_id'] ?? 'introuvable', $c['overload'] ?? '—', $c['workflow_service'] ?? '—', $c['workflow'] ?? '—', $c['chosen'] ?? 'aucun',
            ));
        }
        $questionnaire = $this->questionnaires->forService($service);
        if (null === $questionnaire) {
            $io->writeln('Aucun questionnaire : le formulaire générique sera affiché.');

            return true;
        }
        foreach ($questionnaire->sections as $section) {
            $io->writeln(sprintf('<comment>Section %d « %s »</comment>', $section['id'], $section['title']));
            $rows = [];
            foreach ($section['questions'] as $q) {
                $rows[] = [
                    $q->id,
                    mb_strimwidth($q->plainLabel(), 0, 50, '…'),
                    $q->type.($q->isSupported() ? '' : ' (texte libre)'),
                    $q->mandatory ? 'oui' : '',
                    implode(', ', array_map(static fn ($o) => $o['label'], $q->options)) ?: ('' !== $q->default ? 'défaut : '.$q->default : ''),
                    implode(' ', array_map(static fn ($c) => sprintf('Q%s %s %s', $c->questionId ?? '?', $c->operator, $c->value), $q->conditions)),
                    $q->isDisplayOnly() ? '' : ($q->restSupported ? 'API' : 'description'),
                ];
            }
            $io->table(['Id', 'Question', 'Type', 'Oblig.', 'Choix / défaut', 'Condition', 'Réponse'], $rows);
        }

        return true;
    }

    /**
     * Service désigné par son intitulé exact ou par quelques mots, accents facultatifs : les terminaux Windows
     * (PowerShell 5.1, terminal de VS Code) transmettent souvent mal les caractères accentués.
     */
    private function findService(SymfonyStyle $io, string $query): ?\App\Catalog\Model\ServiceItem
    {
        // Saisie en Windows-1252 (page de code du terminal) plutôt qu'en UTF-8
        if (!mb_check_encoding($query, 'UTF-8')) {
            $query = mb_convert_encoding($query, 'UTF-8', 'Windows-1252');
        }
        $exact = $this->catalog->service($query);
        if (null !== $exact) {
            return $exact;
        }
        $key = \App\Text\TextNormalizer::key($query);
        $matches = array_values(array_filter(
            $this->catalog->services(),
            static fn ($s) => \App\Text\TextNormalizer::key($s->title) === $key || \App\Text\TextNormalizer::containsAll($s->title, $query),
        ));
        $same = array_values(array_filter($matches, static fn ($s) => \App\Text\TextNormalizer::key($s->title) === $key));
        if (1 === \count($same) || 1 === \count($matches)) {
            return $same[0] ?? $matches[0];
        }
        if ([] === $matches) {
            $io->warning(sprintf('Aucun service ne correspond à « %s ». Essayez quelques mots sans accents, par exemple --service="derogation firewall".', $query));

            return null;
        }
        $io->warning(sprintf('%d services correspondent à « %s » ; précisez :', \count($matches), $query));
        $io->listing(array_map(static fn ($s) => $s->title, \array_slice($matches, 0, 15)));

        return null;
    }
}
