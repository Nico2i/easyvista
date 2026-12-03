<?php

namespace App\Tests\Questionnaire;

use App\Catalog\Model\ServiceItem;
use App\EasyVista\EasyVistaDatabase;
use App\Questionnaire\DatabaseQuestionnaireProvider;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Lecture SQL sur une base SQLite qui reproduit les tables EasyVista utiles. */
final class DatabaseQuestionnaireProviderTest extends TestCase
{
    private EasyVistaDatabase $db;
    private Connection $c;

    protected function setUp(): void
    {
        $this->db = new EasyVistaDatabase('sqlite:///:memory:');
        $this->c = $this->db->connection();
        foreach ([
            'CREATE TABLE SD_CATALOG (SD_CATALOG_ID INTEGER, CODE TEXT, TITLE_FR TEXT, WORKFLOW_ID INTEGER)',
            'CREATE TABLE SD_QUESTION_LIST_OVERLOAD (QUESTION_LIST_OVERLOAD_ID INTEGER, QUESTION_LIST_ID INTEGER, SD_CATALOG_ID INTEGER)',
            'CREATE TABLE SD_WORKFLOW_QUESTIONNAIRE (WORKFLOW_QUESTIONNAIRE_ID INTEGER, WORKFLOW_ID INTEGER, QUESTION_LIST_ID INTEGER, SD_CATALOG_ID INTEGER)',
            'CREATE TABLE SD_WORKFLOW (WORKFLOW_ID INTEGER, QUESTION_LIST_ID INTEGER)',
            'CREATE TABLE SD_QUESTION_LIST (QUESTION_LIST_ID INTEGER, QUESTION_LIST_FR TEXT, CAPTION_FR TEXT)',
            'CREATE TABLE SD_QUESTION_LIST_LINKS (PARENT_QUESTION_LIST_ID INTEGER, CHILD_QUESTION_LIST_ID INTEGER, RANK INTEGER, NEW_PAGE INTEGER)',
            'CREATE TABLE SD_QUESTION_QUESTION_LIST (QUESTION_ID INTEGER, QUESTION_LIST_ID INTEGER, DISPLAY_ORDER INTEGER, MANDATORY INTEGER, CONDITION TEXT, DISABLED INTEGER)',
            'CREATE TABLE SD_QUESTION (QUESTION_ID INTEGER, QUESTION_GUID TEXT, QUESTION_FR TEXT, VALUE_TYPE TEXT, VALUE_LIST TEXT, IS_REST_SUPPORTED INTEGER)',
        ] as $sql) {
            $this->c->executeStatement($sql);
        }

        // Service → workflow 7 → questionnaire 10, qui enchaîne le questionnaire 11 (seconde section)
        $this->c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 501, 'CODE' => 'S_FW', 'TITLE_FR' => 'Demander une dérogation Firewall', 'WORKFLOW_ID' => 7]);
        $this->c->insert('SD_WORKFLOW', ['WORKFLOW_ID' => 7, 'QUESTION_LIST_ID' => 10]);
        $this->c->insert('SD_QUESTION_LIST', ['QUESTION_LIST_ID' => 10, 'QUESTION_LIST_FR' => 'Dérogation Firewall', 'CAPTION_FR' => '']);
        $this->c->insert('SD_QUESTION_LIST', ['QUESTION_LIST_ID' => 11, 'QUESTION_LIST_FR' => 'Justification', 'CAPTION_FR' => null]);
        $this->c->insert('SD_QUESTION_LIST_LINKS', ['PARENT_QUESTION_LIST_ID' => 10, 'CHILD_QUESTION_LIST_ID' => 11, 'RANK' => 1, 'NEW_PAGE' => 1]);

        $list = '<MEMO_XML><list data-type="static"><string index="1" selected="true"><FR><![CDATA[Oui]]></FR></string><string index="2"><FR><![CDATA[Non]]></FR></string></list></MEMO_XML>';
        $q = fn (int $id, string $guid, string $label, string $type, string $valueList) => $this->c->insert('SD_QUESTION', ['QUESTION_ID' => $id, 'QUESTION_GUID' => $guid, 'QUESTION_FR' => $label, 'VALUE_TYPE' => $type, 'VALUE_LIST' => $valueList, 'IS_REST_SUPPORTED' => 1]);
        $q(116, '11111111-0000-0000-0000-000000000116', 'Date de début', 'date', '<MEMO_XML><date data-type="static"></date></MEMO_XML>');
        $q(93, '593E964B-D5C8-4F01-ABA0-2C5EF326C426', 'Tous les ordinateurs sans restriction', 'list', $list);
        $q(94, '11111111-0000-0000-0000-000000000094', 'Quels sont les ordinateurs concernés ?', 'text', '');
        $q(99, '11111111-0000-0000-0000-000000000099', 'Question désactivée', 'text', '');
        $q(218, '11111111-0000-0000-0000-000000000218', 'Justification', 'memo', '');

        $link = fn (int $list, int $question, int $order, int $mandatory = 0, ?string $condition = null, int $disabled = 0) => $this->c->insert('SD_QUESTION_QUESTION_LIST', ['QUESTION_ID' => $question, 'QUESTION_LIST_ID' => $list, 'DISPLAY_ORDER' => $order, 'MANDATORY' => $mandatory, 'CONDITION' => $condition, 'DISABLED' => $disabled]);
        $link(10, 94, 3, 0, '<conditions><condition><guid>{593e964b-d5c8-4f01-aba0-2c5ef326c426}</guid><operator>=</operator><value>2</value><separator></separator></condition></conditions>');
        $link(10, 116, 1, 1);
        $link(10, 93, 2);
        $link(10, 99, 4, 0, null, 1);
        $link(11, 218, 1, 1);
    }

    public function testQuestionnaireOfServiceThroughWorkflowWithChainedSection(): void
    {
        $qn = $this->provider()->forService(new ServiceItem('Demander une dérogation Firewall', 'secu'));

        self::assertNotNull($qn);
        self::assertSame(10, $qn->id);
        self::assertSame(['Dérogation Firewall', 'Justification'], array_column($qn->sections, 'title'));
        self::assertSame([116, 93, 94], array_map(static fn ($q) => $q->id, $qn->sections[0]['questions']), 'ordre d\'affichage, question désactivée exclue');
        self::assertTrue($qn->question(116)?->mandatory);
        self::assertSame(93, $qn->question(94)?->conditions[0]->questionId, 'condition reliée par GUID (casse indifférente)');
        self::assertSame('1', $qn->question(93)?->default);
    }

    public function testServiceSpecificQuestionnaireWinsOverWorkflow(): void
    {
        $this->c->insert('SD_QUESTION_LIST', ['QUESTION_LIST_ID' => 20, 'QUESTION_LIST_FR' => 'Spécifique', 'CAPTION_FR' => 'Questionnaire spécifique']);
        $this->c->insert('SD_QUESTION_QUESTION_LIST', ['QUESTION_ID' => 218, 'QUESTION_LIST_ID' => 20, 'DISPLAY_ORDER' => 1, 'MANDATORY' => 0, 'DISABLED' => 0]);
        $this->c->insert('SD_QUESTION_LIST_OVERLOAD', ['QUESTION_LIST_OVERLOAD_ID' => 1, 'QUESTION_LIST_ID' => 20, 'SD_CATALOG_ID' => 501]);

        $provider = $this->provider();
        $service = new ServiceItem('Demander une dérogation Firewall', 'secu', code: 'S_FW');
        self::assertSame(['catalog_id' => 501, 'overload' => 20, 'workflow_service' => null, 'workflow' => 10, 'chosen' => 20], $provider->candidates($service));
        self::assertSame('Questionnaire spécifique', $provider->forService($service)?->sections[0]['title']);
    }

    public function testServiceWithoutQuestionnaireOrUnknownGivesNull(): void
    {
        $this->c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 502, 'CODE' => 'S_X', 'TITLE_FR' => 'Sans questionnaire', 'WORKFLOW_ID' => 99]);

        self::assertNull($this->provider()->forService(new ServiceItem('Sans questionnaire', 'proj')));
        self::assertNull($this->provider()->forService(new ServiceItem('Inconnu', 'proj')));
    }

    public function testDatabaseErrorFallsBackToGenericForm(): void
    {
        $this->c->executeStatement('DROP TABLE SD_QUESTION');

        self::assertNull($this->provider()->forService(new ServiceItem('Demander une dérogation Firewall', 'secu')));
    }

    private function provider(): DatabaseQuestionnaireProvider
    {
        return new DatabaseQuestionnaireProvider($this->db, new NullLogger());
    }
}
