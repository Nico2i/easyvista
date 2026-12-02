<?php

namespace App\Tests\Settings;

use App\Settings\Settings;
use App\Settings\SettingsStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SettingsTest extends KernelTestCase
{
    private Settings $settings;
    private SettingsStore $store;

    protected function setUp(): void
    {
        self::bootKernel();
        (new Filesystem())->remove(self::getContainer()->getParameter('kernel.project_dir').'/var/test.db');
        $this->store = self::getContainer()->get(SettingsStore::class);
        $this->store->install();
        $this->settings = self::getContainer()->get(Settings::class);
    }

    public function testDefaultsUntilOverridden(): void
    {
        self::assertSame('Calipso', $this->settings->get('calipso.portail')['nom']);
        self::assertNull($this->settings->override('calipso.portail'));
    }

    public function testObjectSettingsAreMergedWithDefaults(): void
    {
        $this->settings->save('calipso.portail', ['nom' => 'Calipso DSN'], 'tester');

        $portail = $this->settings->get('calipso.portail');
        self::assertSame('Calipso DSN', $portail['nom']);
        self::assertSame("Côtes d'Armor · DSN", $portail['organisation'], 'clé non enregistrée : valeur par défaut');
        self::assertSame('tester', $this->settings->override('calipso.portail')['updated_by']);
    }

    public function testListSettingsReplaceDefaults(): void
    {
        $this->settings->save('calipso.rubriques', ['mat' => ['libelle' => 'Matériel', 'description' => '', 'icone' => 'laptop']], 'tester');

        self::assertSame(['mat'], array_keys($this->settings->get('calipso.rubriques')), 'une rubrique supprimée ne revient pas');
    }

    public function testSavingDefaultsRemovesOverrideAndHistoryKeepsEverything(): void
    {
        $default = $this->settings->default('calipso.exemples');
        $this->settings->save('calipso.exemples', ['Une seule phrase'], 'a');
        self::assertSame(['Une seule phrase'], $this->settings->get('calipso.exemples'));

        $this->settings->save('calipso.exemples', $default, 'b');
        self::assertNull($this->settings->override('calipso.exemples'));
        self::assertSame($default, $this->settings->get('calipso.exemples'));

        $history = $this->store->history(['calipso.exemples']);
        self::assertCount(2, $history);
        self::assertNull($history[0]['value'], 'retour aux valeurs par défaut');
        self::assertSame(['Une seule phrase'], $history[1]['value']);
        self::assertSame('a', $history[1]['changed_by']);
    }

    public function testSameTreatsNullAsEmptyButKeepsOrder(): void
    {
        self::assertTrue(Settings::same(['x' => null, 'n' => 5], ['x' => '', 'n' => '5']));
        self::assertFalse(Settings::same([1, 2], [2, 1]), 'l\'ordre des listes compte');
        self::assertFalse(Settings::same(['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]), 'l\'ordre des clés compte (types d\'actions testés dans l\'ordre)');
    }

    public function testReorderingIsSaved(): void
    {
        $easyvista = $this->settings->get('calipso.easyvista');
        $types = $easyvista['types_actions'];
        $easyvista['types_actions'] = array_reverse($types, true);
        $this->settings->save('calipso.easyvista', $easyvista, 'tester');

        self::assertNotNull($this->settings->override('calipso.easyvista'));
        self::assertSame(array_reverse(array_keys($types)), array_keys($this->settings->get('calipso.easyvista')['types_actions']));
    }

    public function testUnknownSettingIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->settings->save('calipso.inconnu', 1, 'x');
    }
}
