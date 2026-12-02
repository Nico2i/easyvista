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
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('login', InputArgument::OPTIONAL, 'Login Windows d\'un agent à rechercher')
            ->addOption('codes', null, InputOption::VALUE_REQUIRED, 'Nombre de services dont on vérifie le code catalogue', '10');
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
            $rows[] = ['Sujet par défaut (incident)', $this->codes->forIncident(null)];
        } catch (EasyVistaException $e) {
            $rows[] = ['Sujet par défaut (incident)', '<error>'.$e->getMessage().'</error>'];
            $ok = false;
        }
        foreach (\array_slice($this->catalog->incidents(), 0, 3) as $s) {
            try {
                $rows[] = [$s->catalogPath($this->codes->incidentPrefix()), $this->codes->forIncident($s)];
            } catch (EasyVistaException $e) {
                $rows[] = [$s->catalogPath($this->codes->incidentPrefix()), '<error>introuvable</error>'];
                $ok = false;
            }
        }
        foreach (\array_slice(array_values($this->catalog->services()), 0, (int) $input->getOption('codes')) as $s) {
            try {
                $rows[] = [$s->title, $this->codes->forService($s->title, $s->code)];
            } catch (EasyVistaException $e) {
                $rows[] = [$s->title, '<error>introuvable</error>'];
                $ok = false;
            }
        }
        $io->table(['Élément du catalogue', 'Code EasyVista'], $rows);

        $ok ? $io->success('Tout est en ordre.') : $io->warning('Des points sont à corriger (voir README, « Mise en service »).');

        return $ok ? Command::SUCCESS : Command::FAILURE;
    }
}
