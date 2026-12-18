<?php

namespace App\Tests\Todo;

use App\EasyVista\Dto\Employee;
use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\EasyVistaDatabase;
use App\Security\PortalUser;
use App\Todo\ActionProcessor;
use App\Todo\ActionRepository;
use App\Todo\PendingAction;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** « À traiter » : actions en attente lues en base (SQLite reproduisant AM_ACTION…) et traitement par l'API. */
final class ActionsTest extends TestCase
{
    private const OPTIONS = [
        'langue' => 'fr',
        'types_actions' => ['validation' => 'valid|approb'],
        'corps_approbation' => '{"end_action": {"choice": "1", "doneby_mail": "{email}", "comment": "{commentaire}"}}',
        'corps_refus' => '',
        // action_id du modèle ignoré : Calipso impose celui de l'action vérifiée
        'corps_fin_action' => '{"end_action": {"action_id": "", "doneby_mail": "{email}", "comment": "{commentaire}", "available_field_1": "{rfc}/{employee_id}"}}',
    ];

    private EasyVistaDatabase $db;

    protected function setUp(): void
    {
        $this->db = new EasyVistaDatabase('sqlite:///:memory:');
        $c = $this->db->connection();
        $c->executeStatement('CREATE TABLE AM_ACTION (ACTION_ID INTEGER, REQUEST_ID INTEGER, DONE_BY_ID INTEGER, GROUP_ID INTEGER, ACTION_TYPE_ID INTEGER, ACTION_LABEL_FR TEXT, E_ACTION_TO_DO TEXT, DESCRIPTION TEXT, CREATION_DATE_UT TEXT, MAX_INTERVENTION_DATE_UT TEXT, END_DATE_UT TEXT)');
        $c->executeStatement('CREATE TABLE SD_REQUEST (REQUEST_ID INTEGER, RFC_NUMBER TEXT, SD_CATALOG_ID INTEGER, RECIPIENT_ID INTEGER, COMMENT TEXT, END_DATE_UT TEXT)');
        $c->executeStatement('CREATE TABLE AM_ACTION_TYPE (ACTION_TYPE_ID INTEGER, NAME_FR TEXT)');
        $c->executeStatement('CREATE TABLE SD_CATALOG (SD_CATALOG_ID INTEGER, TITLE_FR TEXT)');
        $c->executeStatement('CREATE TABLE AM_EMPLOYEE (EMPLOYEE_ID INTEGER, LAST_NAME TEXT)');
        $c->executeStatement('CREATE TABLE AM_GROUP (GROUP_ID INTEGER, GROUP_FR TEXT)');
        $c->executeStatement('CREATE TABLE AM_EMPLGROUP (GROUP_ID INTEGER, EMPLOYEE_ID INTEGER)');

        $c->insert('AM_ACTION_TYPE', ['ACTION_TYPE_ID' => 1, 'NAME_FR' => 'Validation']);
        $c->insert('AM_ACTION_TYPE', ['ACTION_TYPE_ID' => 2, 'NAME_FR' => 'Intervention']);
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 1, 'TITLE_FR' => 'Demander une dérogation Firewall']);
        $c->insert('AM_EMPLOYEE', ['EMPLOYEE_ID' => 50, 'LAST_NAME' => 'MARTIN Claire']);
        $c->insert('AM_GROUP', ['GROUP_ID' => 7, 'GROUP_FR' => 'DSN - Cybersécurité']);
        $c->insert('AM_GROUP', ['GROUP_ID' => 8, 'GROUP_FR' => 'DSN - Réseaux']);
        $c->insert('AM_EMPLGROUP', ['GROUP_ID' => 7, 'EMPLOYEE_ID' => 10]);
        $c->insert('SD_REQUEST', ['REQUEST_ID' => 100, 'RFC_NUMBER' => 'S261201_000001', 'SD_CATALOG_ID' => 1, 'RECIPIENT_ID' => 50, 'COMMENT' => '<p>Flux HTTPS&nbsp;sortant</p>', 'END_DATE_UT' => null]);
        $c->insert('SD_REQUEST', ['REQUEST_ID' => 200, 'RFC_NUMBER' => 'S261201_000002', 'SD_CATALOG_ID' => 1, 'RECIPIENT_ID' => 50, 'COMMENT' => '', 'END_DATE_UT' => '2026-12-01 10:00:00']);

        $add = static function (int $id, int $request, ?int $doneBy, ?int $group, int $type, string $label, ?string $end = null) use ($c): void {
            $c->insert('AM_ACTION', ['ACTION_ID' => $id, 'REQUEST_ID' => $request, 'DONE_BY_ID' => $doneBy, 'GROUP_ID' => $group, 'ACTION_TYPE_ID' => $type, 'ACTION_LABEL_FR' => $label,
                'E_ACTION_TO_DO' => 'Consigne '.$id, 'DESCRIPTION' => '', 'CREATION_DATE_UT' => '2026-12-0'.($id % 9 + 1).' 08:00:00', 'MAX_INTERVENTION_DATE_UT' => null, 'END_DATE_UT' => $end]);
        };
        $add(1, 100, 10, null, 1, 'Validation hiérarchique');          // approbation de l'agent 10
        $add(2, 100, 10, 7, 2, 'Analyser la demande');                 // action de l'agent
        $add(3, 100, null, 7, 2, 'Ouvrir le flux');                    // action de son groupe, sans intervenant
        $add(4, 100, 99, 7, 2, 'Déjà prise par un collègue');          // groupe, mais affectée à quelqu'un d'autre
        $add(5, 100, null, 8, 2, 'Autre groupe');                      // groupe dont il n'est pas membre
        $add(6, 100, 10, null, 2, 'Terminée', '2026-12-02 09:00:00'); // terminée
        $add(7, 200, 10, null, 1, 'Demande close');                    // demande terminée
    }

    private function repository(?EasyVistaClientInterface $api = null): ActionRepository
    {
        return new ActionRepository($this->db, $api ?? $this->createMock(EasyVistaClientInterface::class), new NullLogger(), self::OPTIONS);
    }

    private static function agent(string $id = '10'): PortalUser
    {
        return new PortalUser(new Employee($id, 'login'.$id, 'DUPONT Jean', 'jean.dupont@cd22.fr'));
    }

    public function testPendingActionsOfTheAgentAndHisGroups(): void
    {
        $actions = $this->repository()->pendingFor(self::agent()->employee);

        self::assertSame(['1', '2', '3'], array_map(static fn (PendingAction $a) => $a->id, $actions));
        self::assertSame([PendingAction::APPROVAL, PendingAction::MINE, PendingAction::GROUP], array_map(static fn (PendingAction $a) => $a->kind, $actions));
        self::assertSame('Demander une dérogation Firewall', $actions[0]->title);
        self::assertSame('MARTIN Claire', $actions[0]->recipient);
        self::assertSame('Flux HTTPS sortant', $actions[0]->requestText, 'HTML converti en texte');
        self::assertSame('DSN - Cybersécurité', $actions[2]->group);
        self::assertSame([], $this->repository()->pendingFor(self::agent('11')->employee));
    }

    public function testOnlyActionsWaitingForTheAgentCanBeFound(): void
    {
        $repo = $this->repository();

        self::assertSame('3', $repo->findFor(self::agent()->employee, '3')?->id);
        self::assertNull($repo->findFor(self::agent()->employee, '4'), 'prise par un collègue');
        self::assertNull($repo->findFor(self::agent()->employee, '5'), 'autre groupe');
        self::assertNull($repo->findFor(self::agent()->employee, '6'), 'terminée');
        self::assertNull($repo->findFor(self::agent('11')->employee, '1'));
        self::assertTrue($repo->hasPendingOn(self::agent()->employee, 'S261201_000001'));
        self::assertFalse($repo->hasPendingOn(self::agent()->employee, 'S261201_000002'));
    }

    public function testApprovalSendsTheTemplateWithTheAgentName(): void
    {
        $api = $this->createMock(EasyVistaClientInterface::class);
        $api->expects(self::once())->method('finishAction')->with('S261201_000001', ['end_action' => ['choice' => '1', 'doneby_mail' => 'jean.dupont@cd22.fr', 'comment' => 'Approuvé par DUPONT Jean via Calipso : OK pour moi, "urgent"', 'action_id' => '1']]);

        $message = (new ActionProcessor($this->repository($api), $api, new NullLogger(), self::OPTIONS))
            ->process(self::agent(), '1', ActionProcessor::APPROVE, ' OK pour moi, "urgent" ');

        self::assertSame('Demande S261201_000001 approuvée.', $message);
    }

    public function testFinishingAnActionFillsEveryVariable(): void
    {
        $api = $this->createMock(EasyVistaClientInterface::class);
        $api->expects(self::once())->method('finishAction')->with('S261201_000001', ['end_action' => ['action_id' => '3', 'doneby_mail' => 'jean.dupont@cd22.fr', 'comment' => 'Terminé par DUPONT Jean via Calipso.', 'available_field_1' => 'S261201_000001/10']]);

        (new ActionProcessor($this->repository($api), $api, new NullLogger(), self::OPTIONS))->process(self::agent(), '3', ActionProcessor::FINISH, '');
    }

    public function testRefusalNeedsATemplateAndAReason(): void
    {
        $api = $this->createMock(EasyVistaClientInterface::class);
        $api->expects(self::never())->method('finishAction');
        $processor = new ActionProcessor($this->repository($api), $api, new NullLogger(), self::OPTIONS);
        self::assertFalse($processor->canRefuse());

        foreach ([
            ['1', ActionProcessor::REFUSE, 'Non', 'refusez dans EasyVista'],
            ['1', ActionProcessor::FINISH, '', 'Décision inconnue'],
            ['2', ActionProcessor::APPROVE, '', 'Décision inconnue'],
            ['4', ActionProcessor::FINISH, '', 'n\'est plus à traiter'],
        ] as [$id, $decision, $comment, $expected]) {
            try {
                $processor->process(self::agent(), $id, $decision, $comment);
                self::fail('Exception attendue pour '.$id.' / '.$decision);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }

        $withRefusal = new ActionProcessor($this->repository($api), $api, new NullLogger(), ['corps_refus' => '{"end_action": {"choice": "0", "comment": "{commentaire}"}}'] + self::OPTIONS);
        self::assertTrue($withRefusal->canRefuse());
        $this->expectExceptionMessage('motif du refus');
        $withRefusal->process(self::agent(), '1', ActionProcessor::REFUSE, '  ');
    }
}
