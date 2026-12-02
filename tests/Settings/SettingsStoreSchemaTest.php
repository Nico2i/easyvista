<?php

namespace App\Tests\Settings;

use App\Settings\SettingsStore;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQL120Platform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use PHPUnit\Framework\TestCase;

/** SQL généré pour les serveurs de production possibles (sans connexion). */
final class SettingsStoreSchemaTest extends TestCase
{
    public function testSqlServerUsesUnicodeColumns(): void
    {
        $sql = $this->ddl(new SQLServerPlatform());

        self::assertStringContainsString('CREATE TABLE calipso_setting (name NVARCHAR(100) NOT NULL, value NVARCHAR(MAX) NOT NULL', $sql);
        self::assertStringContainsString('id INT IDENTITY NOT NULL', $sql);
        self::assertStringContainsString('value NVARCHAR(MAX) NULL', $sql);
        self::assertStringNotContainsString(' VARCHAR(MAX)', $sql);
        self::assertStringContainsString('CREATE INDEX idx_calipso_setting_history_name', $sql);
    }

    public function testMySqlAndPostgresKeepTextToPreserveKeyOrder(): void
    {
        self::assertStringContainsString('value LONGTEXT NOT NULL', $this->ddl(new MySQL80Platform()));
        // MariaDB (conteneur Docker) : texte, pas de colonne JSON
        self::assertStringContainsString('value LONGTEXT NOT NULL', $this->ddl(new \Doctrine\DBAL\Platforms\MariaDB1060Platform()));
        self::assertStringContainsString('value TEXT NOT NULL', $this->ddl(new PostgreSQL120Platform()));
    }

    private function ddl(\Doctrine\DBAL\Platforms\AbstractPlatform $platform): string
    {
        $sql = [];
        foreach (SettingsStore::tables($platform) as $table) {
            array_push($sql, ...$platform->getCreateTableSQL($table));
        }

        return implode(";\n", $sql);
    }
}
