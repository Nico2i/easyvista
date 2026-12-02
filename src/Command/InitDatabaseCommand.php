<?php

namespace App\Command;

use App\Settings\SettingsStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Crée les tables du back-office si elles n'existent pas. Sans risque : ne modifie jamais les données. */
#[AsCommand(name: 'calipso:db:init', description: 'Crée les tables des réglages du back-office (si absentes)')]
final class InitDatabaseCommand extends Command
{
    public function __construct(private readonly SettingsStore $store)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $created = $this->store->install();
        } catch (\Throwable $e) {
            $io->error(['Base de données des réglages inutilisable.', SettingsStore::explain($e), 'Détail : '.$e->getMessage()]);

            return Command::FAILURE;
        }
        $created
            ? $io->success('Tables créées : '.implode(', ', $created))
            : $io->success('Les tables existent déjà, rien à faire.');

        return Command::SUCCESS;
    }
}
