<?php

namespace App\Tests\Admin;

use App\Admin\SettingsForm;
use App\Admin\SettingsSchema;
use App\Settings\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SettingsFormTest extends KernelTestCase
{
    public static function pages(): iterable
    {
        foreach (array_keys(SettingsSchema::pages()) as $page) {
            yield $page => [$page];
        }
    }

    /** Afficher puis enregistrer une page sans rien changer doit redonner exactement les valeurs par défaut. */
    #[DataProvider('pages')]
    public function testRoundTripKeepsDefaults(string $page): void
    {
        $form = $this->form();
        $settings = self::getContainer()->get(Settings::class);

        $result = $form->handle($page, $this->asSubmitted($form, $page));

        self::assertSame([], $result['errors']);
        foreach ($result['params'] as $name => $value) {
            self::assertTrue(Settings::same($value, $settings->default($name)), $name.' modifié par un simple enregistrement');
        }
    }

    public function testWholeWordMarkerIsKept(): void
    {
        $form = $this->form();
        $submitted = $this->asSubmitted($form, 'orientation');
        self::assertStringContainsString('son$', implode(' ', array_column($submitted['besoins'], 'mots')));

        $result = $form->handle('orientation', $submitted);
        $all = array_merge(...array_column($result['params']['calipso.besoins'], 'mots'));
        self::assertContains('son ', $all, 'son$ redevient « son » + espace (mot entier)');
    }

    public function testValidationErrors(): void
    {
        $form = $this->form();

        $submitted = $this->asSubmitted($form, 'orientation');
        $submitted['ton_probleme'] = 'marche (plus';
        $submitted['besoins'][] = ['mots' => '', 'cibles' => 'i:Imprimante', 'bonus' => 'beaucoup'];
        $errors = $form->handle('orientation', $submitted)['errors'];
        self::assertArrayHasKey('ton_probleme', $errors);
        self::assertStringContainsString('Mots reconnus', implode(' ', $errors['besoins']));
        self::assertStringContainsString('nombre entier', implode(' ', $errors['besoins']));

        $submitted = $this->asSubmitted($form, 'catalogue');
        $submitted['situations'] = "mat\ninexistante";
        $submitted['rubriques'][] = ['_key' => 'Pas Bon', 'libelle' => 'x', 'description' => '', 'icone' => 'cube'];
        $errors = $form->handle('catalogue', $submitted)['errors'];
        self::assertStringContainsString('inexistante', implode(' ', $errors['situations']));
        self::assertStringContainsString('minuscules', implode(' ', $errors['rubriques']));

        $submitted = $this->asSubmitted($form, 'easyvista');
        $submitted['ev_urgences'] = [['_key' => 'bloquant', '_value' => '1']];
        $submitted['ev_nb_max_mes_demandes'] = '0';
        $errors = $form->handle('easyvista', $submitted)['errors'];
        self::assertStringContainsString('« gene » est obligatoire', implode(' ', $errors['ev_urgences']));
        self::assertArrayHasKey('ev_nb_max_mes_demandes', $errors);
    }

    public function testUnknownTargetsAreWarningsNotErrors(): void
    {
        $form = $this->form();
        $submitted = $this->asSubmitted($form, 'orientation');
        $submitted['besoins'][] = ['mots' => 'badgeuse', 'cibles' => "i:Accès aux locaux\ns:Service imaginaire", 'bonus' => ''];

        $result = $form->handle('orientation', $submitted);

        self::assertSame([], $result['errors']);
        self::assertStringContainsString('s:Service imaginaire', implode(' ', $result['warnings']));
        $last = end($result['params']['calipso.besoins']);
        self::assertSame(['badgeuse'], $last['mots']);
        self::assertArrayNotHasKey('bonus', $last, 'bonus vide = pas de bonus');
    }

    private function form(): SettingsForm
    {
        self::bootKernel();

        return self::getContainer()->get(SettingsForm::class);
    }

    /** Valeurs affichées, sous la forme où le navigateur les renvoie. */
    private function asSubmitted(SettingsForm $form, string $page): array
    {
        $out = [];
        foreach ($form->values($page) as $id => $value) {
            $out[$id] = \is_bool($value) ? ($value ? '1' : '0') : $value;
        }

        return $out;
    }
}
