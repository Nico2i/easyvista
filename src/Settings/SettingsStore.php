<?php

namespace App\Settings;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * Réglages modifiés depuis le back-office, en base de données (Doctrine DBAL).
 *
 *  - calipso_setting : valeur courante de chaque réglage surchargé (JSON) ;
 *  - calipso_setting_history : chaque modification (qui, quand, valeur), pour l'audit et la restauration.
 *
 * Fonctionne sur SQL Server, MySQL/MariaDB, PostgreSQL et SQLite.
 */
class SettingsStore
{
    public const TABLE = 'calipso_setting';
    public const HISTORY = 'calipso_setting_history';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Crée les tables si elles n'existent pas (sans toucher aux données existantes).
     *
     * @return list<string> tables créées
     */
    public function install(): array
    {
        $this->ensureSqliteDirectory();
        $manager = $this->connection->createSchemaManager();
        $existing = array_map('strtolower', $manager->listTableNames());
        $created = [];

        foreach (self::tables($this->connection->getDatabasePlatform()) as $name => $table) {
            if (!\in_array($name, $existing, true)) {
                $manager->createTable($table);
                $created[] = $name;
            }
        }

        return $created;
    }

    /**
     * Définition des tables pour un moteur donné.
     *
     * @return array<string, Table>
     */
    public static function tables(AbstractPlatform $platform): array
    {
        // SQL Server : DBAL déclare TEXT (et JSON) en VARCHAR(MAX), non Unicode selon la collation du serveur.
        // On impose NVARCHAR(MAX). Ailleurs, TEXT (pas JSON : MySQL réordonnerait les clés).
        $sqlServer = $platform instanceof SQLServerPlatform;
        $text = static fn (string $name, bool $notNull) => Column::editor()
            ->setUnquotedName($name)
            ->setTypeName(Types::TEXT)
            ->setNotNull($notNull)
            ->setColumnDefinition($sqlServer ? 'NVARCHAR(MAX) '.($notNull ? 'NOT NULL' : 'NULL') : null)
            ->create();

        return [
            self::TABLE => Table::editor()
                ->setUnquotedName(self::TABLE)
                ->setColumns(
                    Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(100)->create(),
                    $text('value', true),
                    Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                    Column::editor()->setUnquotedName('updated_by')->setTypeName(Types::STRING)->setLength(100)->create(),
                )
                ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('name')->create())
                ->create(),
            self::HISTORY => Table::editor()
                ->setUnquotedName(self::HISTORY)
                ->setColumns(
                    Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                    Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(100)->create(),
                    // NULL : retour aux valeurs par défaut
                    $text('value', false),
                    Column::editor()->setUnquotedName('changed_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                    Column::editor()->setUnquotedName('changed_by')->setTypeName(Types::STRING)->setLength(100)->create(),
                )
                ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
                ->setIndexes(Index::editor()->setUnquotedName('idx_calipso_setting_history_name')->setUnquotedColumnNames('name')->create())
                ->create(),
        ];
    }

    /** @return array<string, array{value: mixed, updated_at: string, updated_by: string}> */
    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative(sprintf('SELECT name, value, updated_at, updated_by FROM %s', self::TABLE));
        $settings = [];
        foreach ($rows as $row) {
            $settings[(string) $row['name']] = [
                'value' => json_decode((string) $row['value'], true, 512, \JSON_THROW_ON_ERROR),
                'updated_at' => (string) $row['updated_at'],
                'updated_by' => (string) $row['updated_by'],
            ];
        }

        return $settings;
    }

    /** Enregistre la nouvelle valeur d'un réglage (et l'historise). */
    public function save(string $name, mixed $value, string $author): void
    {
        $json = json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        $now = new \DateTimeImmutable();

        $this->connection->transactional(function (Connection $c) use ($name, $json, $now, $author): void {
            $exists = (bool) $c->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE name = ?', self::TABLE), [$name]);
            $data = ['value' => $json, 'updated_at' => $now, 'updated_by' => $author];
            $types = ['updated_at' => Types::DATETIME_IMMUTABLE];
            $exists
                ? $c->update(self::TABLE, $data, ['name' => $name], $types)
                : $c->insert(self::TABLE, ['name' => $name] + $data, $types);
            $c->insert(self::HISTORY, ['name' => $name, 'value' => $json, 'changed_at' => $now, 'changed_by' => $author], ['changed_at' => Types::DATETIME_IMMUTABLE]);
        });
    }

    /** Supprime la surcharge : le réglage revient à sa valeur par défaut (fichiers config/calipso). */
    public function reset(string $name, string $author): void
    {
        $this->connection->transactional(function (Connection $c) use ($name, $author): void {
            $c->delete(self::TABLE, ['name' => $name]);
            $c->insert(self::HISTORY, ['name' => $name, 'value' => null, 'changed_at' => new \DateTimeImmutable(), 'changed_by' => $author], ['changed_at' => Types::DATETIME_IMMUTABLE]);
        });
    }

    /**
     * Historique d'un ou plusieurs réglages, du plus récent au plus ancien.
     *
     * @param list<string> $names
     *
     * @return list<array{id: int, name: string, value: mixed, changed_at: string, changed_by: string}>
     */
    public function history(array $names, int $limit = 50): array
    {
        if (!$names) {
            return [];
        }
        $qb = $this->connection->createQueryBuilder()
            ->select('id', 'name', 'value', 'changed_at', 'changed_by')
            ->from(self::HISTORY)
            ->where('name IN (:names)')
            ->setParameter('names', $names, \Doctrine\DBAL\ArrayParameterType::STRING)
            ->orderBy('id', 'DESC')
            ->setMaxResults($limit);

        return array_map(static fn (array $r) => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'value' => null === $r['value'] ? null : json_decode((string) $r['value'], true),
            'changed_at' => (string) $r['changed_at'],
            'changed_by' => (string) $r['changed_by'],
        ], $qb->fetchAllAssociative());
    }

    /** @return array{id: int, name: string, value: mixed, changed_at: string, changed_by: string}|null */
    public function historyEntry(int $id): ?array
    {
        $r = $this->connection->fetchAssociative(sprintf('SELECT id, name, value, changed_at, changed_by FROM %s WHERE id = ?', self::HISTORY), [$id]);

        return false === $r ? null : [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'value' => null === $r['value'] ? null : json_decode((string) $r['value'], true),
            'changed_at' => (string) $r['changed_at'],
            'changed_by' => (string) $r['changed_by'],
        ];
    }

    /** Explication compréhensible d'une erreur de base de données, avec la marche à suivre. */
    public static function explain(\Throwable $e): string
    {
        $message = $e->getMessage();
        $lower = strtolower($message);

        return match (true) {
            str_contains($lower, 'could not find driver') => sprintf(
                'Le pilote PHP de la base est absent (pdo_mysql pour MariaDB ; pilotes présents : %s). Avec Docker, l\'image date d\'avant le passage à MariaDB : reconstruisez-la avec « docker compose up -d --build ». Sans Docker, activez l\'extension pdo_mysql dans php.ini.',
                implode(', ', \PDO::getAvailableDrivers()) ?: 'aucun'
            ),
            str_contains($lower, 'access denied') => 'Identifiants de la base refusés : vérifiez DATABASE_URL (ou CALIPSO_DB_USER / CALIPSO_DB_PASSWORD avec Docker).',
            str_contains($lower, 'connection refused'), str_contains($lower, 'getaddrinfo'), str_contains($lower, 'name or service not known'), str_contains($lower, 'no such host') => 'Serveur de base injoignable : vérifiez qu\'il est démarré (docker compose ps) et l\'adresse dans DATABASE_URL.',
            str_contains($lower, 'no such table'), str_contains($lower, "doesn't exist"), str_contains($lower, 'base table or view not found') => 'Tables absentes : lancez php bin/console calipso:db:init.',
            default => $message,
        };
    }

    /** SQLite ne crée pas le dossier du fichier de base : on s'en charge. */
    private function ensureSqliteDirectory(): void
    {
        $params = $this->connection->getParams();
        $path = $params['path'] ?? null;
        if (\is_string($path) && '' !== $path && ':memory:' !== $path && !is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0777, true);
        }
    }
}
