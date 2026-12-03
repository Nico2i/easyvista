<?php

namespace App\EasyVista;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

/**
 * Connexion en LECTURE SEULE à la base d'EasyVista (SQL Server), pour ce que l'API n'expose pas
 * (questionnaires des services). Toutes les écritures passent par l'API REST.
 *
 * EASYVISTA_DATABASE_URL vide = fonction désactivée. Utiliser un compte SQL en lecture seule.
 */
class EasyVistaDatabase
{
    private ?Connection $connection = null;

    public function __construct(
        private readonly string $url = '',
        /** Schéma des tables EasyVista (le numéro de compte, ex. 50004) */
        private readonly string $schema = '',
    ) {
    }

    public function isConfigured(): bool
    {
        return '' !== trim($this->url);
    }

    public function connection(): Connection
    {
        if (!$this->isConfigured()) {
            throw new \LogicException('EASYVISTA_DATABASE_URL n\'est pas renseignée.');
        }

        return $this->connection ??= DriverManager::getConnection((new DsnParser([
            'sqlsrv' => 'pdo_sqlsrv',
            'mssql' => 'pdo_sqlsrv',
            'sqlite' => 'pdo_sqlite',
            'mysql' => 'pdo_mysql',
        ]))->parse($this->url));
    }

    /** Nom de table qualifié par le schéma : [50004].SD_QUESTION sur SQL Server. */
    public function table(string $name): string
    {
        $schema = trim($this->schema);
        if ('' === $schema) {
            return $name;
        }

        return $this->connection()->getDatabasePlatform()->quoteSingleIdentifier($schema).'.'.$name;
    }
}
