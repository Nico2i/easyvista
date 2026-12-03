<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Formulaire dynamique d'un service en démonstration (questionnaire « Dérogation Firewall »). */
final class QuestionnaireFlowTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        (new Filesystem())->remove(self::getContainer()->getParameter('kernel.project_dir').'/var/mock');
    }

    public function testFormFollowsTheServiceQuestionnaire(): void
    {
        $this->client->request('GET', '/demande', ['service' => 'Demander une dérogation Firewall']);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, 'fieldset.qn-section');
        self::assertSelectorTextContains('fieldset.qn-section legend', 'Dérogation Firewall');
        self::assertSelectorExists('input[type="date"][name="q[116]"][required]');
        self::assertSelectorExists('select[name="q[93]"] option[value="1"][selected]');
        self::assertSelectorExists('[data-q="94"][data-q-conditions]');
        self::assertSelectorExists('input[name="q[106]"][value="80"]');
        self::assertSelectorCount(3, '[data-q="114"] input[type="radio"]');
        self::assertSelectorExists('textarea[name="q[218]"][required]');
        self::assertSelectorTextContains('label[for="desc"]', 'Informations complémentaires');
    }

    public function testMultiSectionQuestionnaireIsAWizardWithoutTechnicalLabels(): void
    {
        $this->client->request('GET', '/demande', ['service' => 'Demander une dérogation Firewall']);

        self::assertSelectorExists('form[data-wizard][data-wizard-start="0"]');
        self::assertSame(['Dérogation Firewall', 'Justification', 'Vérification et envoi'], $this->client->getCrawler()->filter('[data-wizard-steps] .wz-label')->each(static fn ($n) => $n->text()));
        self::assertSelectorExists('[data-wizard-final] [data-wizard-recap]');
        self::assertSelectorExists('[data-wizard-final] [data-beneficiary]', 'bénéficiaire à la dernière étape');
        self::assertSelectorNotExists('.qn .tag', 'pas d\'identifiant ni de type de question dans l\'interface');
        self::assertStringNotContainsString('system', (string) $this->client->getCrawler()->filter('.qn')->text());
    }

    public function testWizardReopensTheStepWithTheError(): void
    {
        $crawler = $this->client->request('GET', '/demande', ['service' => 'Demander une dérogation Firewall']);
        $values = $crawler->filter('form.formcard')->form()->getPhpValues();
        $values['q'][116] = '2026-12-15';
        $values['q'][218] = '';
        $this->client->request('POST', '/demande', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('form[data-wizard-start="1"]', 'erreur dans la section « Justification »');
    }

    public function testOtherServicesKeepTheGenericForm(): void
    {
        $this->client->request('GET', '/demande', ['service' => 'Demander un écran d\'ordinateur']);

        self::assertSelectorNotExists('[data-questionnaire]');
        self::assertSelectorTextContains('label[for="desc"]', 'Précisions utiles');
    }

    public function testMissingAnswersAreRefused(): void
    {
        $crawler = $this->client->request('GET', '/demande', ['service' => 'Demander une dérogation Firewall']);
        $form = $crawler->filter('form.formcard')->form();
        $values = $form->getPhpValues();
        $values['q'][116] = '';
        $values['q'][218] = '';
        $this->client->request('POST', '/demande', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-q="116"] .ed-error', 'obligatoire');
        self::assertSelectorTextContains('[data-q="218"] .ed-error', 'obligatoire');
        self::assertFileDoesNotExist(self::getContainer()->getParameter('kernel.project_dir').'/var/mock/tickets.json');
    }

    public function testAnswersAreWrittenBeforeTheWorkflowStarts(): void
    {
        $crawler = $this->client->request('GET', '/demande', ['service' => 'Demander une dérogation Firewall']);
        $values = $crawler->filter('form.formcard')->form()->getPhpValues();
        // Ce qu'envoie le navigateur : champs masqués exclus
        $values['q'] = [116 => '2026-12-15', 117 => '', 93 => '2', 94 => 'PC-214', 96 => 'api.prestataire.fr',
            97 => '0', 98 => '1', 107 => '443', 99 => '0', 101 => '0', 102 => '0', 103 => '0', 104 => '0', 114 => '1', 218 => 'Paie'];
        $this->client->request('POST', '/demande', $values);

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Votre demande est envoyée');

        $tickets = json_decode((string) file_get_contents(self::getContainer()->getParameter('kernel.project_dir').'/var/mock/tickets.json'), true);
        $t = end($tickets);
        self::assertFalse($t['workflow_start'], 'demande créée sans démarrer le workflow');
        self::assertTrue($t['workflow_started']);
        self::assertSame(\count($t['answers']), $t['workflow_started_after_answers'], 'workflow démarré après toutes les réponses');
        self::assertArrayNotHasKey('93', $t['answers'], 'liste non modifiable par l\'API (IS_REST_SUPPORTED = 0)');
        self::assertSame(['RESULT_DATE' => '2026-12-15 00:00:00'], $t['answers']['116']);
        self::assertSame(['RESULT' => '443'], $t['answers']['107']);
        self::assertStringContainsString('Tous les ordinateurs sans restriction : Non', $t['description'], 'réponse non écrite par l\'API : dans la description');
        self::assertStringContainsString('[Acteur(s) externe(s) du dialogue]', $t['description']);
    }
}
