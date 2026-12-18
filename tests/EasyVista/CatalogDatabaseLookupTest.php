<?php

namespace App\Tests\EasyVista;

use App\EasyVista\CatalogCodeResolver;
use App\EasyVista\CatalogDatabaseLookup;
use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\EasyVistaDatabase;
use App\Catalog\Model\IncidentSubject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** Recherche d'une entrée du catalogue dans la base EasyVista (SQLite reproduisant SD_CATALOG / SD_CATALOG_PATH). */
final class CatalogDatabaseLookupTest extends TestCase
{
    private CatalogDatabaseLookup $lookup;

    protected function setUp(): void
    {
        $db = new EasyVistaDatabase('sqlite:///:memory:');
        $c = $db->connection();
        $c->executeStatement('CREATE TABLE SD_CATALOG (SD_CATALOG_ID INTEGER, CODE TEXT, CATALOG_GUID TEXT, TITLE_FR TEXT, END_DATE TEXT)');
        $c->executeStatement('CREATE TABLE SD_CATALOG_PATH (SD_CATALOG_ID INTEGER, SD_CATALOG_PATH_FR TEXT)');
        // Service sans code (cas fréquent), ancienne version terminée, service avec code, sujet d'incident
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 10, 'CODE' => null, 'CATALOG_GUID' => '6f1c2e3a-0000-4000-8000-00000000fw01', 'TITLE_FR' => 'Demander une dérogation Firewall', 'END_DATE' => null]);
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 11, 'CODE' => 'OLD', 'CATALOG_GUID' => 'aaaaaaaa-0000-4000-8000-000000000000', 'TITLE_FR' => 'Demander une dérogation Firewall', 'END_DATE' => '2020-01-01 00:00:00']);
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 20, 'CODE' => 'S_ECRAN', 'CATALOG_GUID' => 'bbbbbbbb-0000-4000-8000-000000000000', 'TITLE_FR' => 'Demander un écran d\'ordinateur', 'END_DATE' => null]);
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 30, 'CODE' => '', 'CATALOG_GUID' => 'cccccccc-0000-4000-8000-000000000030', 'TITLE_FR' => 'Imprimante', 'END_DATE' => null]);
        $c->insert('SD_CATALOG_PATH', ['SD_CATALOG_ID' => 30, 'SD_CATALOG_PATH_FR' => 'Incidents/IT/Equipement de proximité/Impression/Imprimante']);
        $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => 31, 'CODE' => 'I_IMP_AUTRE', 'CATALOG_GUID' => 'dddddddd-0000-4000-8000-000000000031', 'TITLE_FR' => 'Imprimante', 'END_DATE' => null]);
        $c->insert('SD_CATALOG_PATH', ['SD_CATALOG_ID' => 31, 'SD_CATALOG_PATH_FR' => 'Demandes/Matériel/Imprimante']);

        $this->lookup = new CatalogDatabaseLookup($db, new NullLogger());
    }

    public function testServiceWithoutCodeIsFoundByItsGuid(): void
    {
        $ref = $this->lookup->byTitle('Demander une dérogation Firewall');

        self::assertSame('', $ref?->code, 'la version terminée (avec code OLD) est écartée');
        self::assertSame('{6F1C2E3A-0000-4000-8000-00000000FW01}', $ref?->guid);
    }

    public function testServiceWithCode(): void
    {
        self::assertSame('S_ECRAN', $this->lookup->byTitle('Demander un écran d\'ordinateur')?->code);
        self::assertNull($this->lookup->byTitle('Inconnu'));
    }

    public function testServiceIsTakenUnderTheManagedPath(): void
    {
        self::assertSame('{DDDDDDDD-0000-4000-8000-000000000031}', $this->lookup->byTitle('Imprimante', 'Demandes/Matériel/')?->guid, 'pas le sujet d\'incident du même nom');
        self::assertNull($this->lookup->byTitle('Demander un écran d\'ordinateur', 'Demandes/Matériel'), 'aucune entrée sous ce chemin');
    }

    public function testIncidentSubjectIsFoundByPathNotJustName(): void
    {
        $ref = $this->lookup->byPath('Incidents/IT/Equipement de proximité/Impression/Imprimante', 'Imprimante');

        self::assertSame('{CCCCCCCC-0000-4000-8000-000000000030}', $ref?->guid, 'pas l\'« Imprimante » du catalogue des demandes');
    }

    public function testResolverPrefersTheDatabaseAndReturnsTheGuid(): void
    {
        $api = $this->createMock(EasyVistaClientInterface::class);
        $api->expects(self::never())->method('findCatalogEntry');
        $resolver = new CatalogCodeResolver($api, new ArrayAdapter(), '/nexiste/pas.json', ['prefixe_incidents' => 'Incidents/IT'], $this->lookup);

        $ref = $resolver->forService('Demander une dérogation Firewall');
        self::assertSame('{6F1C2E3A-0000-4000-8000-00000000FW01}', $ref->guid);
        self::assertSame('{6F1C2E3A-0000-4000-8000-00000000FW01}', $ref->label());

        $incident = $resolver->forIncident(new IncidentSubject('Imprimante', 'Equipement de proximité/Impression', 'eqp'));
        self::assertSame('{CCCCCCCC-0000-4000-8000-000000000030}', $incident->guid);
    }

    public function testKnownCodeOnlyServesToFindTheGuid(): void
    {
        $api = $this->createMock(EasyVistaClientInterface::class);
        $api->expects(self::never())->method('findCatalogEntry');
        $resolver = new CatalogCodeResolver($api, new ArrayAdapter(), '/nexiste/pas.json', ['code_incident_defaut' => 'I_IMP_AUTRE'], $this->lookup);

        // Code de l'export CSV : le GUID de l'entrée est envoyé, pas le code
        $ref = $resolver->forService('Demander un écran d\'ordinateur', 'S_ECRAN');
        self::assertSame('{BBBBBBBB-0000-4000-8000-000000000000}', $ref->guid);
        self::assertSame('S_ECRAN', $ref->code);

        self::assertSame('{DDDDDDDD-0000-4000-8000-000000000031}', $resolver->forIncident(null)->guid, 'code_incident_defaut → GUID');
    }

    public function testWithoutDatabaseTheGuidComesFromTheApiAndIsCached(): void
    {
        $api = $this->createMock(EasyVistaClientInterface::class);
        $api->expects(self::once())->method('findCatalogEntry')
            ->with('Demander une dérogation Firewall', null, null)
            ->willReturn(new \App\EasyVista\Dto\CatalogRef('6f1c2e3a-0000-4000-8000-000000000001'));
        $resolver = new CatalogCodeResolver($api, new ArrayAdapter(), '/nexiste/pas.json', []);

        self::assertSame('{6F1C2E3A-0000-4000-8000-000000000001}', $resolver->forService('Demander une dérogation Firewall')->guid);
        self::assertSame('{6F1C2E3A-0000-4000-8000-000000000001}', $resolver->forService('Demander une dérogation Firewall')->guid);
    }

    public function testMissingGuidIsReported(): void
    {
        $api = $this->createMock(EasyVistaClientInterface::class);
        $api->method('findCatalogEntry')->willReturn(null);
        $resolver = new CatalogCodeResolver($api, new ArrayAdapter(), '/nexiste/pas.json', []);

        $this->expectException(\App\EasyVista\Exception\CatalogCodeNotFoundException::class);
        $resolver->forService('Inconnu');
    }
}
