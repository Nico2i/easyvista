<?php

namespace App\Tests\Controller;

use App\EasyVista\Dto\Employee;
use App\EasyVista\EasyVistaClientInterface;
use App\Settings\SettingsStore;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Back-office en mode démonstration : agent.demo est membre du groupe administrateur. */
final class AdminTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $dir = self::getContainer()->getParameter('kernel.project_dir');
        (new Filesystem())->remove([$dir.'/var/test.db', $dir.'/var/mock']);
        self::getContainer()->get(SettingsStore::class)->install();
    }

    public function testAdminSeesBackOfficeAndMenuLink(): void
    {
        $this->client->request('GET', '/');
        self::assertSelectorExists('.nav a[href="/admin"]');

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(4, '.ad-card');
        foreach (['orientation', 'catalogue', 'portail', 'easyvista'] as $page) {
            $this->client->request('GET', '/admin/'.$page);
            self::assertResponseIsSuccessful();
        }
    }

    public function testPortalChangeAppliesImmediately(): void
    {
        $crawler = $this->client->request('GET', '/admin/portail');
        $this->client->submit($crawler->filter('form[data-ed-form]')->form([
            'f[portail_nom]' => 'Calipso DSN',
            'f[portail_hotline_numero]' => '02 96 00 12 34',
        ]));
        self::assertResponseRedirects('/admin/portail');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.success', 'Modifications enregistrées');
        self::assertSelectorTextContains('.ed-modified', 'agent.demo');

        $this->client->request('GET', '/');
        self::assertSelectorTextContains('.brand b', 'Calipso DSN');
        self::assertSelectorTextContains('.hotline .num', '02 96 00 12 34');
    }

    public function testDictionaryChangeChangesOrientation(): void
    {
        $this->client->xmlHttpRequest('GET', '/orientation', ['q' => 'la pointeuse ne marche plus']);
        self::assertStringNotContainsString('Accès aux locaux', (string) $this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', '/admin/orientation');
        $form = $crawler->filter('form[data-ed-form]')->form();
        $values = $form->getPhpValues();
        $values['f']['besoins']['nouveau'] = ['mots' => 'pointeuse', 'cibles' => 'i:Accès aux locaux', 'bonus' => ''];
        $this->client->request('POST', '/admin/orientation', $values);
        self::assertResponseRedirects('/admin/orientation');

        $this->client->xmlHttpRequest('GET', '/orientation', ['q' => 'la pointeuse ne marche plus']);
        self::assertSelectorTextContains('.group .row strong', 'Accès aux locaux ne fonctionne pas correctement');
    }

    public function testInvalidValuesAreRefusedAndNothingIsSaved(): void
    {
        $crawler = $this->client->request('GET', '/admin/orientation');
        $this->client->submit($crawler->filter('form[data-ed-form]')->form(['f[ton_probleme]' => 'marche (plus']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert.error', 'Rien n\'a été enregistré');
        self::assertSelectorTextContains('#champ-ton_probleme .ed-error', 'expression régulière invalide');
        self::assertSame([], self::getContainer()->get(SettingsStore::class)->all());
    }

    public function testHistoryRestoreAndReset(): void
    {
        $crawler = $this->client->request('GET', '/admin/portail');
        $this->client->submit($crawler->filter('form[data-ed-form]')->form(['f[portail_nom]' => 'Version 1']));
        $crawler = $this->client->request('GET', '/admin/portail');
        $this->client->submit($crawler->filter('form[data-ed-form]')->form(['f[portail_nom]' => 'Version 2']));

        $crawler = $this->client->request('GET', '/admin/portail/historique');
        self::assertSelectorCount(2, 'tbody tr');
        // La plus ancienne (Version 1) est la dernière ligne
        $this->client->submit($crawler->filter('tbody tr')->last()->filter('form')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.brand b', 'Version 1');

        $crawler = $this->client->request('GET', '/admin/portail');
        $this->client->submit($crawler->filter('form.ed-reset')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.brand b', 'Calipso');
        self::assertSelectorNotExists('.ed-modified');
    }

    public function testExportThenImport(): void
    {
        $crawler = $this->client->request('GET', '/admin/portail');
        $this->client->submit($crawler->filter('form[data-ed-form]')->form(['f[portail_nom]' => 'Calipso export']));

        $this->client->request('GET', '/admin/export');
        $json = (string) $this->client->getInternalResponse()->getContent();
        $data = json_decode($json, true);
        self::assertSame('Calipso export', $data['settings']['calipso.portail']['nom']);

        $crawler = $this->client->request('GET', '/admin/portail');
        $this->client->submit($crawler->filter('form.ed-reset')->form());

        $file = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($file, $json);
        $crawler = $this->client->request('GET', '/admin');
        $form = $crawler->filter('form.ad-import')->form();
        $this->client->request('POST', '/admin/import', ['_token' => $form['_token']->getValue()], ['fichier' => new UploadedFile($file, 'export.json', 'application/json', null, true)]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert.success', '1 réglage(s) importé(s)');
        self::assertSelectorTextContains('.brand b', 'Calipso export');
    }

    public function testNonAdminIsRefused(): void
    {
        $this->client->disableReboot();
        $easyVista = $this->createStub(EasyVistaClientInterface::class);
        $easyVista->method('isMock')->willReturn(false);
        $easyVista->method('findEmployeeByLogin')->willReturn(new Employee('1001', 'agent.demo', 'MARTIN Camille', 'camille@example.org'));
        $easyVista->method('isMemberOfGroup')->willReturn(false);
        $easyVista->method('listTickets')->willReturn([]);
        self::getContainer()->set(EasyVistaClientInterface::class, $easyVista);

        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.nav a[href="/admin"]');
        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
    }
}
