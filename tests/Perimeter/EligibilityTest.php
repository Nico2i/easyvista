<?php

namespace App\Tests\Perimeter;

use App\Catalog\Model\AccessResource;
use App\EasyVista\Dto\Employee;
use App\EasyVista\EasyVistaDatabase;
use App\Perimeter\Eligibility;
use App\Perimeter\PerimeterRepository;
use App\Security\PortalUser;
use App\Service\Beneficiary;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

/**
 * Périmètres d'entité / de localisation et demandes réservées à des fonctions,
 * sur une base SQLite qui reproduit les tables EasyVista utiles.
 */
final class EligibilityTest extends TestCase
{
    private const OPTIONS = [
        'perimetres' => true,
        'fonctions' => ['chef_service' => 'E_IS_SERVICE_CHIEF', 'directeur' => 'E_IS_DIRECTOR'],
        'services_reserves' => [
            ['services' => ['Demander une étude d\'opportunité MAREVA', 'GestionServeurs@cotesdarmor.fr'], 'fonctions' => ['chef_service', 'directeur']],
        ],
    ];

    private EasyVistaDatabase $db;

    protected function setUp(): void
    {
        $this->db = new EasyVistaDatabase('sqlite:///:memory:');
        $c = $this->db->connection();
        $c->executeStatement('CREATE TABLE AM_DEPARTMENT (DEPARTMENT_ID INTEGER, DEPARTMENT_FR TEXT, LFT INTEGER, RGT INTEGER)');
        $c->executeStatement('CREATE TABLE AM_LOCATION (LOCATION_ID INTEGER, LOCATION_FR TEXT, LFT INTEGER, RGT INTEGER)');
        $c->executeStatement('CREATE TABLE AM_EMPLOYEE (EMPLOYEE_ID INTEGER, DEPARTMENT_ID INTEGER, LOCATION_ID INTEGER, E_MAIL TEXT, E_IS_SERVICE_CHIEF INTEGER, E_IS_DIRECTOR INTEGER)');
        $c->executeStatement('CREATE TABLE SD_CATALOG (SD_CATALOG_ID INTEGER, TITLE_FR TEXT, END_DATE TEXT)');
        $c->executeStatement('CREATE TABLE SD_CATALOG_PATH (SD_CATALOG_ID INTEGER, SD_CATALOG_PATH_FR TEXT)');
        $c->executeStatement('CREATE TABLE SD_CATALOG_DEPARTMENT (SD_CATALOG_ID INTEGER, DEPARTMENT_ID INTEGER, END_DATE TEXT)');
        $c->executeStatement('CREATE TABLE SD_CATALOG_LOCATION (SD_CATALOG_ID INTEGER, LOCATION_ID INTEGER, END_DATE TEXT)');

        // Arbre des entités : Département (1-100) > DSN (10-20) > Études (12-13) ; DRH (30-40)
        foreach ([[1, 'Département', 1, 100], [53, 'DSN', 10, 20], [54, 'DSN Études', 12, 13], [60, 'DRH', 30, 40]] as [$id, $n, $l, $r]) {
            $c->insert('AM_DEPARTMENT', ['DEPARTMENT_ID' => $id, 'DEPARTMENT_FR' => $n, 'LFT' => $l, 'RGT' => $r]);
        }
        // Localisations : Côtes-d'Armor (1-50) > Saint-Brieuc (2-9) ; Dinan (10-19)
        foreach ([[1, 'Côtes-d\'Armor', 1, 50], [2, 'Saint-Brieuc', 2, 9], [3, 'Dinan', 10, 19]] as [$id, $n, $l, $r]) {
            $c->insert('AM_LOCATION', ['LOCATION_ID' => $id, 'LOCATION_FR' => $n, 'LFT' => $l, 'RGT' => $r]);
        }
        $c->insert('AM_EMPLOYEE', ['EMPLOYEE_ID' => 1, 'DEPARTMENT_ID' => 54, 'LOCATION_ID' => 2, 'E_MAIL' => 'agent.dsn@cd22.fr', 'E_IS_SERVICE_CHIEF' => 0, 'E_IS_DIRECTOR' => 0]);
        $c->insert('AM_EMPLOYEE', ['EMPLOYEE_ID' => 2, 'DEPARTMENT_ID' => 60, 'LOCATION_ID' => 3, 'E_MAIL' => 'Agent.DRH@cd22.fr', 'E_IS_SERVICE_CHIEF' => 1, 'E_IS_DIRECTOR' => 0]);

        // Boîte de la DSN : 4 actions, périmètre DSN
        foreach ([10 => 'Demander à accéder à ContactDSN@cotesdarmor.fr', 11 => 'Demander la révocation d\'un accès à ContactDSN@cotesdarmor.fr'] as $id => $title) {
            $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => $id, 'TITLE_FR' => $title, 'END_DATE' => null]);
            $c->insert('SD_CATALOG_DEPARTMENT', ['SD_CATALOG_ID' => $id, 'DEPARTMENT_ID' => 53, 'END_DATE' => null]);
        }
        // Ouvert à tous
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 20, 'TITLE_FR' => 'Demander un écran d\'ordinateur', 'END_DATE' => null]);
        // Entité DSN ET site de Dinan
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 30, 'TITLE_FR' => 'Réserver la salle Jerzual à Dinan', 'END_DATE' => null]);
        $c->insert('SD_CATALOG_DEPARTMENT', ['SD_CATALOG_ID' => 30, 'DEPARTMENT_ID' => 1, 'END_DATE' => null]);
        $c->insert('SD_CATALOG_LOCATION', ['SD_CATALOG_ID' => 30, 'LOCATION_ID' => 3, 'END_DATE' => null]);
        // Périmètre DRH terminé : il ne compte plus, seul celui de la DSN reste
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 40, 'TITLE_FR' => 'Demander un bastion', 'END_DATE' => null]);
        $c->insert('SD_CATALOG_DEPARTMENT', ['SD_CATALOG_ID' => 40, 'DEPARTMENT_ID' => 60, 'END_DATE' => '2020-01-01 00:00:00']);
        $c->insert('SD_CATALOG_DEPARTMENT', ['SD_CATALOG_ID' => 40, 'DEPARTMENT_ID' => 53, 'END_DATE' => null]);
        // Service réservé, ouvert à toutes les entités
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 50, 'TITLE_FR' => 'Demander une étude d\'opportunité MAREVA', 'END_DATE' => null]);

        // Rangement dans le catalogue : la salle de Dinan est hors de la DSI
        foreach ([10 => 'DSI/.Logiciels/ContactDSN', 11 => 'DSI/.Logiciels/ContactDSN', 20 => 'DSI/Matériel/Ecran', 30 => 'AUTO/Réserver la salle Jerzual à Dinan', 40 => 'DSI/SIC/Bastion', 50 => 'DSI/Projets/MAREVA'] as $id => $path) {
            $c->insert('SD_CATALOG_PATH', ['SD_CATALOG_ID' => $id, 'SD_CATALOG_PATH_FR' => 'Demande de service/'.$path]);
        }
    }

    private function eligibility(array $options = self::OPTIONS, ?EasyVistaDatabase $db = null): Eligibility
    {
        return new Eligibility(new PerimeterRepository($db ?? $this->db, new ArrayAdapter(), new NullLogger()), $options);
    }

    private static function user(string $id): PortalUser
    {
        return new PortalUser(new Employee($id, 'login'.$id, 'AGENT '.$id, 'agent'.$id.'@cd22.fr'));
    }

    private static function forColleague(string $raw): Beneficiary
    {
        return Beneficiary::fromRequest(new Request(request: ['pour' => 'collegue', 'collegue' => $raw]), self::user('1'));
    }

    public function testEntityPerimeterIncludesSubEntities(): void
    {
        $e = $this->eligibility();

        self::assertTrue($e->allows(self::user('1'), 'Demander à accéder à ContactDSN@cotesdarmor.fr'), 'DSN Études est sous la DSN');
        self::assertFalse($e->allows(self::user('2'), 'Demander à accéder à ContactDSN@cotesdarmor.fr'), 'la DRH n\'y a pas droit');
        self::assertTrue($e->allows(self::user('2'), 'Demander un écran d\'ordinateur'), 'sans périmètre : ouvert à tous');
        self::assertTrue($e->allows(self::user('2'), 'Intitulé inconnu de la base'));
        self::assertFalse($e->allows(self::user('999'), 'Demander à accéder à ContactDSN@cotesdarmor.fr'), 'agent absent de AM_EMPLOYEE');
    }

    public function testEntityAndLocationMustBothMatch(): void
    {
        $e = $this->eligibility();

        self::assertTrue($e->allows(self::user('2'), 'Réserver la salle Jerzual à Dinan'), 'DRH à Dinan');
        self::assertFalse($e->allows(self::user('1'), 'Réserver la salle Jerzual à Dinan'), 'bonne entité, mauvais site');
    }

    public function testEndedPerimeterLinesAreIgnored(): void
    {
        $e = $this->eligibility();

        self::assertTrue($e->allows(self::user('1'), 'Demander un bastion'));
        self::assertFalse($e->allows(self::user('2'), 'Demander un bastion'));
    }

    public function testAccessResourcesAreFilteredPerAction(): void
    {
        $e = $this->eligibility();
        $box = new AccessResource('ContactDSN@cotesdarmor.fr', 'bal', AccessResource::GRANT | AccessResource::REVOKE);

        self::assertTrue($e->allowsAccess(self::user('1'), $box, AccessResource::GRANT));
        self::assertFalse($e->allowsAccess(self::user('2'), $box, AccessResource::REVOKE));
    }

    public function testPerimeterIsCheckedOnTheBeneficiaryAtSubmission(): void
    {
        $e = $this->eligibility();
        $title = 'Demander à accéder à ContactDSN@cotesdarmor.fr';

        $e->assertCanRequest(self::user('1'), $title, Beneficiary::self(self::user('1')));
        // Agent de la DSN qui demande pour un·e collègue de la DRH (adresse en majuscules : comparaison insensible)
        try {
            $e->assertCanRequest(self::user('1'), $title, self::forColleague('DURAND Léa <agent.drh@cd22.fr>'));
            self::fail('collègue hors périmètre accepté');
        } catch (\InvalidArgumentException $ex) {
            self::assertStringContainsString('DURAND Léa (DRH)', $ex->getMessage());
        }
        $this->expectExceptionMessage('choisissez votre collègue dans la liste');
        $e->assertCanRequest(self::user('1'), $title, self::forColleague('DURAND Léa'));
    }

    public function testReservedRequestsNeedAFunctionOfTheRequester(): void
    {
        $e = $this->eligibility();

        self::assertTrue($e->allows(self::user('2'), 'Demander une étude d\'opportunité MAREVA'), 'chef de service');
        self::assertFalse($e->allows(self::user('1'), 'Demander une étude d\'opportunité MAREVA'));
        // Réserve posée sur le nom de la ressource : toutes ses actions
        $box = new AccessResource('GestionServeurs@cotesdarmor.fr', 'bal', AccessResource::GRANT);
        self::assertFalse($e->allowsAccess(self::user('1'), $box, AccessResource::GRANT));

        $this->expectExceptionMessage('réservée aux chef·fe de service et directeur·rice');
        $e->assertCanRequest(self::user('1'), 'Demander une étude d\'opportunité MAREVA', Beneficiary::self(self::user('1')));
    }

    public function testWithoutDatabasePerimetersAreOffAndReservedRequestsHidden(): void
    {
        $e = $this->eligibility(db: new EasyVistaDatabase(''));

        self::assertTrue($e->allows(self::user('2'), 'Demander à accéder à ContactDSN@cotesdarmor.fr'));
        self::assertFalse($e->allows(self::user('2'), 'Demander une étude d\'opportunité MAREVA'), 'fonction invérifiable');
    }

    public function testOnlyRequestsUnderTheManagedPathAreOffered(): void
    {
        $e = $this->eligibility(['chemin_demandes' => 'Demande de service/DSI/'] + self::OPTIONS);

        self::assertTrue($e->allows(self::user('2'), 'Demander un écran d\'ordinateur'));
        self::assertFalse($e->allows(self::user('2'), 'Réserver la salle Jerzual à Dinan'), 'rangée sous AUTO');
        self::assertFalse($e->allows(self::user('2'), 'Intitulé inconnu de la base'));
        self::assertTrue($e->allows(self::user('2'), 'Demande générique'));
        self::assertTrue($e->allows(self::user('1'), 'Demander à accéder à ContactDSN@cotesdarmor.fr'), 'périmètres toujours appliqués');
        self::assertFalse($e->allows(self::user('2'), 'Demander à accéder à ContactDSN@cotesdarmor.fr'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Demande de service/DSI');
        $e->assertCanRequest(self::user('2'), 'Réserver la salle Jerzual à Dinan', self::forColleague('Agent DRH <agent.drh@cd22.fr>'));
    }

    public function testManagedPathIsIgnoredWithoutDatabase(): void
    {
        $e = $this->eligibility(['chemin_demandes' => 'Demande de service/DSI'] + self::OPTIONS, new EasyVistaDatabase(''));

        self::assertTrue($e->allows(self::user('2'), 'Réserver la salle Jerzual à Dinan'), 'le catalogue de Calipso fait foi');
    }

    public function testPerimetersCanBeSwitchedOff(): void
    {
        $e = $this->eligibility(['perimetres' => false] + self::OPTIONS);

        self::assertTrue($e->allows(self::user('2'), 'Demander à accéder à ContactDSN@cotesdarmor.fr'));
    }
}
