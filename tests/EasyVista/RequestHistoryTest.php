<?php

namespace App\Tests\EasyVista;

use App\Catalog\Catalog;
use App\EasyVista\EasyVistaDatabase;
use App\EasyVista\RequestHistory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** « Services fréquents » : demandes les plus faites par l'agent (SQLite reproduisant SD_REQUEST / SD_CATALOG). */
final class RequestHistoryTest extends TestCase
{
    public function testMostRequestedByTheRequester(): void
    {
        $db = new EasyVistaDatabase('sqlite:///:memory:');
        $c = $db->connection();
        $c->executeStatement('CREATE TABLE SD_CATALOG (SD_CATALOG_ID INTEGER, TITLE_FR TEXT)');
        $c->executeStatement('CREATE TABLE SD_REQUEST (REQUEST_ID INTEGER, REQUESTOR_ID INTEGER, RECIPIENT_ID INTEGER, SD_CATALOG_ID INTEGER, INITIAL_SD_CATALOG_ID INTEGER, SUBMIT_DATE_UT TEXT, IS_INPUT_ERROR INTEGER, IS_TEMPLATE INTEGER)');
        foreach ([1 => 'Demander un écran d\'ordinateur', 2 => 'Demander une dérogation Firewall', 3 => 'Demander à accéder à GECO', 4 => 'Autre service', 5 => 'Demander un écran d\'ordinateur'] as $id => $t) {
            $c->insert('SD_CATALOG', ['SD_CATALOG_ID' => $id, 'TITLE_FR' => $t]);
        }
        $recent = (new \DateTimeImmutable('-1 month'))->format('Y-m-d H:i:s');
        $older = (new \DateTimeImmutable('-6 months'))->format('Y-m-d H:i:s');
        $n = 0;
        $add = static function (int $catalog, ?int $initial, string $date, int $requestor = 7, int $error = 0) use ($c, &$n): void {
            $c->insert('SD_REQUEST', ['REQUEST_ID' => ++$n, 'REQUESTOR_ID' => $requestor, 'RECIPIENT_ID' => 7, 'SD_CATALOG_ID' => $catalog, 'INITIAL_SD_CATALOG_ID' => $initial, 'SUBMIT_DATE_UT' => $date, 'IS_INPUT_ERROR' => $error, 'IS_TEMPLATE' => 0]);
        };
        // Écran : 3 demandes sur deux versions de l'entrée (même intitulé)
        $add(1, 1, $older);
        $add(5, 5, $older);
        $add(5, null, $older);
        // Firewall : 2 demandes, dont une requalifiée en « Autre service » (compte pour Firewall)
        $add(2, 2, $recent);
        $add(4, 2, $recent);
        // GECO : 2 demandes, plus anciennes que Firewall
        $add(3, 3, $older);
        $add(3, 3, $older);
        // Écartées : erreur de saisie, trop ancienne, faite par quelqu'un d'autre
        $add(4, 4, $recent, error: 1);
        $add(4, 4, (new \DateTimeImmutable('-5 years'))->format('Y-m-d H:i:s'));
        $add(4, 4, $recent, requestor: 8);

        $history = new RequestHistory($db, new ArrayAdapter(), new NullLogger());

        self::assertSame(['Demander un écran d\'ordinateur', 'Demander une dérogation Firewall', 'Demander à accéder à GECO'], $history->mostRequested('7'));
        self::assertSame([], $history->mostRequested('99'));
        self::assertSame([], (new RequestHistory(new EasyVistaDatabase(''), new ArrayAdapter(), new NullLogger()))->mostRequested('7'));
    }

    public function testCatalogTitlesMatchServicesAndAccessActions(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cat');
        file_put_contents($file, json_encode(['inc' => [], 'svc' => [['t' => 'Demander une dérogation Firewall', 'd' => '', 'g' => '', 'q' => '', 'f' => 'secu']], 'acc' => [['r' => 'GECO', 't' => 'app', 'a' => 3, 'ti' => ['2' => 'Demander la révocation d\'un accès à GECO']]]]));
        $catalog = new Catalog($file, [], [], []);

        self::assertSame('Demander une dérogation Firewall', $catalog->byCatalogTitle('demander une DEROGATION  firewall')['service']->title ?? null);
        self::assertSame(['GECO', 1], [$catalog->byCatalogTitle('Demander à accéder à GECO')['resource']->name ?? null, $catalog->byCatalogTitle('Demander à accéder à GECO')['action'] ?? null]);
        self::assertSame(2, $catalog->byCatalogTitle('Demander la révocation d\'un accès à GECO')['action'] ?? null);
        self::assertNull($catalog->byCatalogTitle('Réserver la salle Argoat'));
        unlink($file);
    }
}
