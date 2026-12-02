<?php

namespace App\Tests\Settings;

use App\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

/** Les erreurs de base de données courantes sont expliquées, avec la marche à suivre. */
final class SettingsStoreExplainTest extends TestCase
{
    public function testMissingDriverTellsToRebuildTheImage(): void
    {
        $text = SettingsStore::explain(new \RuntimeException('An exception occurred in the driver: could not find driver'));

        self::assertStringContainsString('pdo_mysql', $text);
        self::assertStringContainsString('docker compose up -d --build', $text);
    }

    public function testOtherCommonErrors(): void
    {
        self::assertStringContainsString('DATABASE_URL', SettingsStore::explain(new \RuntimeException("SQLSTATE[HY000] [1045] Access denied for user 'calipso'")));
        self::assertStringContainsString('docker compose ps', SettingsStore::explain(new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused')));
        self::assertStringContainsString('calipso:db:init', SettingsStore::explain(new \RuntimeException("Table 'calipso.calipso_setting' doesn't exist")));
        self::assertSame('Autre erreur', SettingsStore::explain(new \RuntimeException('Autre erreur')));
    }
}
