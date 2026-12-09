<?php

namespace App\Tests\EasyVista;

use App\EasyVista\Dto\Employee;
use App\EasyVista\Dto\NewTicket;
use App\EasyVista\Dto\Ticket;
use App\EasyVista\Exception\EasyVistaException;
use App\EasyVista\HttpEasyVistaClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Vérifie les appels envoyés à l'API EasyVista (conformes au swagger) sans serveur réel. */
final class HttpEasyVistaClientTest extends TestCase
{
    private const OPTIONS = [
        'langue' => 'fr',
        'envoyer_demandeur' => true,
        'lancer_workflow' => true,
        'recherche_mes_demandes' => 'requestor.e_mail:"{email}"',
        'nb_max_mes_demandes' => 50,
        'type_action_message' => '17',
        'statuts' => ['ok' => 'clotur|termin', 'wait' => 'attente|valid'],
    ];

    public function testCreateTicketPostsSwaggerPayloadAndReturnsNumber(): void
    {
        $captured = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured) {
            $captured = ['method' => $method, 'url' => $url, 'body' => json_decode($options['body'], true), 'headers' => $options['headers']];

            return new JsonMockResponse(['HREF' => 'https://ev.example/api/v1/50004/requests/I261127_000042'], ['http_code' => 201]);
        }, 'https://ev.example/api/v1/50004/');

        $client = new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger(), token: 'abc');
        $number = $client->createTicket(new NewTicket(
            NewTicket::INCIDENT, 'INC_IMP', 'Imprimante : bourrage', "Ligne 1\nLigne <2>", 'MARTIN Camille', 'camille@example.org',
            new Employee('1001', 'agent.demo', 'MARTIN Camille', 'camille@example.org'), 2, catalogGuid: '{0F05FE8E-E487-4449-888E-2A7C066EC205}',
        ));

        self::assertSame('I261127_000042', $number);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://ev.example/api/v1/50004/requests', $captured['url']);
        self::assertContains('Authorization: Bearer abc', $captured['headers']);
        $r = $captured['body']['requests'][0];
        self::assertSame('{0F05FE8E-E487-4449-888E-2A7C066EC205}', $r['Catalog_GUID'], 'uniquement le GUID');
        self::assertArrayNotHasKey('Catalog_Code', $r);
        self::assertSame(2, $r['Urgency_ID']);
        self::assertSame('camille@example.org', $r['Recipient_Mail']);
        self::assertSame('camille@example.org', $r['Requestor_Mail']);
        self::assertTrue($r['workflow_start']);
        self::assertStringContainsString('Ligne &lt;2&gt;', $r['Description']);
    }

    public function testServiceWithoutCodeIsCreatedWithItsGuid(): void
    {
        $body = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$body) {
            $body = json_decode($options['body'], true);

            return new JsonMockResponse(['HREF' => 'https://ev.example/api/v1/50004/requests/S261203_000001'], ['http_code' => 201]);
        }, 'https://ev.example/api/v1/50004/');

        (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->createTicket(new NewTicket(
            NewTicket::REQUEST, '', 'Demander une dérogation Firewall', 'x', 'MARTIN Camille', startWorkflow: false, catalogGuid: '{6F1C2E3A-0000-4000-8000-00000000FW01}',
        ));

        $r = $body['requests'][0];
        self::assertArrayNotHasKey('Catalog_Code', $r);
        self::assertSame('{6F1C2E3A-0000-4000-8000-00000000FW01}', $r['Catalog_GUID']);
        self::assertFalse($r['workflow_start']);
    }

    public function testGuidRefusedWithBracesIsRetriedWithoutAndErrorsNameTheEndpoint(): void
    {
        $guids = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$guids) {
            $guids[] = json_decode($options['body'], true)['requests'][0]['Catalog_GUID'];

            return new JsonMockResponse(['error' => 'Catalog not found'], ['http_code' => 404]);
        }, 'https://ev.example/api/v1/50004/');

        try {
            (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->createTicket(new NewTicket(
                NewTicket::REQUEST, '', 'Demander une dérogation Firewall', 'x', 'MARTIN Camille', catalogGuid: '{6F1C2E3A-0000-4000-8000-00000000FW01}',
            ));
            self::fail('404 attendu');
        } catch (EasyVistaException $e) {
            self::assertSame('Élément introuvable dans EasyVista (POST /requests : Catalog not found).', $e->getMessage());
        }
        self::assertSame(['{6F1C2E3A-0000-4000-8000-00000000FW01}', '6F1C2E3A-0000-4000-8000-00000000FW01'], $guids);
    }

    public function testListTicketsMapsStatuses(): void
    {
        $url = '';
        $http = new MockHttpClient(function (string $method, string $u) use (&$url) {
            $url = '' !== $url ? $url : urldecode($u);

            return new JsonMockResponse(['records' => [
                ['RFC_NUMBER' => 'S261103_000101', 'SUBMIT_DATE_UT' => '2026-11-03T09:12:00.000Z', 'SD_CATALOG_PATH' => 'Demandes/Matériel/Demander un écran d\'ordinateur', 'STATUS' => ['STATUS_FR' => 'En attente de validation']],
                ['RFC_NUMBER' => 'I261001_000003', 'SUBMIT_DATE_UT' => '2026-10-01T08:00:00.000Z', 'STATUS' => ['STATUS_FR' => 'Clôturé']],
            ]]);
        }, 'https://ev.example/api/v1/50004/');

        $tickets = (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->listTickets(new Employee('1', 'x', 'X', 'x@example.org'));

        self::assertStringContainsString('search=requestor.e_mail:"x@example.org"', $url);
        self::assertSame('Demander un écran d\'ordinateur', $tickets[0]->label);
        self::assertSame(Ticket::STATUS_WAIT, $tickets[0]->status);
        self::assertSame(Ticket::STATUS_DONE, $tickets[1]->status);
        self::assertTrue($tickets[1]->isIncident());
        self::assertSame('2026-11-03', $tickets[0]->submittedAt?->format('Y-m-d'));
    }

    public function testHttpErrorBecomesReadableException(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":"Invalid credentials"}', ['http_code' => 401]), 'https://ev.example/api/v1/50004/');

        $this->expectException(EasyVistaException::class);
        $this->expectExceptionMessage('refusé l\'authentification');
        (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger(), 'svc', 'pwd'))->findEmployeeByLogin('agent');
    }

    public function testCheckAccessReportsForbiddenEndpointsWithoutFailing(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url) {
            return str_contains($url, '/catalog-requests')
                ? new MockResponse('{"error":"Unauthorized method for your profile"}', ['http_code' => 403])
                : new JsonMockResponse(['total_record_count' => '12', 'records' => []]);
        }, 'https://ev.example/api/v1/50004/');

        $access = array_column((new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->checkAccess(), null, 'endpoint');

        self::assertSame(['GET /employees', 'GET /requests', 'GET /catalog-requests', 'GET /urgencies'], array_keys($access));
        self::assertTrue($access['GET /employees']['ok']);
        self::assertSame('12 enregistrement(s)', $access['GET /employees']['detail']);
        self::assertTrue($access['GET /urgencies']['ok']);
        self::assertFalse($access['GET /catalog-requests']['ok']);
        self::assertStringContainsString('profil du compte API n\'autorise pas GET /catalog-requests', $access['GET /catalog-requests']['detail']);
        self::assertStringContainsString('Unauthorized method for your profile', $access['GET /catalog-requests']['detail']);
    }

    public function testEmployeeIsSearchedOnEachConfiguredField(): void
    {
        $searches = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$searches) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $q);
            $searches[] = $q['search'];

            return new JsonMockResponse(['records' => str_starts_with($q['search'], 'identification:')
                ? [['EMPLOYEE_ID' => '42', 'LAST_NAME' => 'DUPONT Jean', 'IDENTIFICATION' => 'jdupont']]
                : []]);
        }, 'https://ev.example/api/v1/50004/');

        $client = new HttpEasyVistaClient($http, ['champs_identifiant' => ['login', 'identification']] + self::OPTIONS, new NullLogger());
        $employee = $client->findEmployeeByLogin('jdupont');

        self::assertSame('42', $employee?->id);
        self::assertSame(['login:"jdupont"', 'identification:"jdupont"'], $searches);
        self::assertSame([['search' => 'login:"jdupont"', 'count' => 0], ['search' => 'identification:"jdupont"', 'count' => 1]], $client->lastEmployeeSearches());
    }

    public function testTicketDetailAndTimelineFollowLinks(): void
    {
        $base = 'https://ev.example/api/v1/50004/';
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$calls, $base) {
            $calls[] = urldecode($url);
            $path = substr(parse_url($url, \PHP_URL_PATH), \strlen('/api/v1/50004/'));

            return match (true) {
                'requests/I261127_000101' === $path => new JsonMockResponse([
                    'RFC_NUMBER' => 'I261127_000101', 'REQUEST_ID' => '987', 'SUBMIT_DATE_UT' => '2026-11-27T07:55:00.000Z',
                    'SD_CATALOG_PATH' => 'Incidents/IT/Equipement de proximité/Impression/Imprimante',
                    'STATUS' => ['STATUS_FR' => 'En cours'],
                    'DESCRIPTION' => ['HREF' => $base.'requests/I261127_000101/description'],
                    'RECIPIENT' => ['HREF' => $base.'employees/1001', 'LAST_NAME' => 'MARTIN Camille', 'E_MAIL' => 'camille@example.org'],
                    'REQUESTOR' => ['HREF' => $base.'employees/1001', 'LAST_NAME' => 'MARTIN Camille', 'E_MAIL' => 'camille@example.org'],
                    'LOCATION' => ['LOCATION_PATH' => 'Saint-Brieuc/Siège'],
                ]),
                'requests/I261127_000101/description' === $path => new JsonMockResponse(['HREF' => 'x', 'DESCRIPTION' => '<p>Bourrage&nbsp;permanent</p><p>2e étage</p>']),
                'actions' === $path => new JsonMockResponse(['records' => [
                    ['ACTION_ID' => '2', 'ACTION_LABEL_FR' => 'Intervention', 'ACTION_TYPE' => ['NAME_FR' => 'Intervention'], 'START_DATE_UT' => '2026-11-27T10:00:00.000Z', 'DONE_BY' => ['LAST_NAME' => 'TANGUY Loïc', 'EMPLOYEE_ID' => '1003'], 'COMMENT' => ['HREF' => $base.'actions/2/comment']],
                    ['ACTION_ID' => '1', 'ACTION_LABEL_FR' => 'Prise en compte', 'ACTION_TYPE' => ['NAME_FR' => 'Prise en compte'], 'START_DATE_UT' => '2026-11-27T08:00:00.000Z', 'END_DATE_UT' => '2026-11-27T08:00:00.000Z'],
                ]]),
                'actions/2/comment' === $path => new JsonMockResponse(['HREF' => 'x', 'PARENT_HREF' => 'y', 'COMMENT' => 'Je passe à 11h<br>Merci']),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, $base);

        $client = new HttpEasyVistaClient($http, self::OPTIONS + ['recherche_actions' => 'request_id:{request_id}', 'champs_actions' => ''], new NullLogger());
        $detail = $client->getTicketDetail('I261127_000101');

        self::assertNotNull($detail);
        self::assertSame("Bourrage permanent\n2e étage", $detail->description);
        self::assertSame('1001', $detail->requestor?->id);
        self::assertTrue($detail->concerns(new Employee('1001', 'x', 'X')));
        self::assertFalse($detail->concerns(new Employee('9', 'y', 'Y', 'autre@example.org')));
        self::assertSame('Saint-Brieuc/Siège', $detail->locationPath);

        $events = $client->listTicketEvents($detail);
        $actionsCall = (string) current(array_filter($calls, static fn (string $c) => str_contains($c, '/actions?')));
        self::assertStringContainsString('search=request_id:987', $actionsCall);
        self::assertStringContainsString('sort=start_date_ut', $actionsCall);
        self::assertSame(['1', '2'], array_map(static fn ($e) => $e->id, $events), 'triés par date');
        self::assertSame("Je passe à 11h\nMerci", $events[1]->comment);
        self::assertTrue($events[1]->isOpen());
        self::assertSame('TANGUY Loïc', $events[1]->authorName);
    }

    public function testListCompletesSubjectAndCommentAndCachesThem(): void
    {
        $base = 'https://ev.example/api/v1/50004/';
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$calls, $base) {
            $path = substr(parse_url($url, \PHP_URL_PATH), \strlen('/api/v1/50004/'));
            $calls[] = $path;

            return match (true) {
                // La liste ne renvoie ni le chemin catalogue ni le texte du descriptif
                'requests' === $path => new JsonMockResponse(['records' => [
                    ['RFC_NUMBER' => 'I261127_000101', 'STATUS' => ['STATUS_FR' => 'En cours'], 'COMMENT' => ['HREF' => $base.'requests/I261127_000101/comment']],
                    ['RFC_NUMBER' => 'S261120_000004', 'SD_CATALOG_PATH' => 'Demandes/Matériel/Demander un écran', 'STATUS' => ['STATUS_FR' => 'Clôturé']],
                ]]),
                'requests/I261127_000101' === $path => new JsonMockResponse(['RFC_NUMBER' => 'I261127_000101', 'SD_CATALOG_PATH' => 'Incidents/IT/Equipement de proximité/Impression/Imprimante']),
                'requests/I261127_000101/comment' === $path => new JsonMockResponse(['HREF' => 'x', 'COMMENT' => '<p>Bourrage au 2e</p>']),
                'requests/S261120_000004/comment' === $path => new JsonMockResponse(['COMMENT' => 'Pour le poste 214']),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, $base);
        $cache = new \Symfony\Component\Cache\Adapter\ArrayAdapter();
        $client = new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger(), cache: $cache);

        $tickets = $client->listTickets(new Employee('1', 'x', 'X', 'x@example.org'));

        self::assertSame('Imprimante', $tickets[0]->label, 'sujet récupéré par le détail');
        self::assertSame('Incidents/IT/Equipement de proximité/Impression/Imprimante', $tickets[0]->catalogPath);
        self::assertSame('Bourrage au 2e', $tickets[0]->comment);
        self::assertSame('Demander un écran', $tickets[1]->label);
        self::assertSame('Pour le poste 214', $tickets[1]->comment);
        self::assertNotContains('requests/S261120_000004', $calls, 'pas de détail quand le sujet est dans la liste');
        self::assertContains('RFC_NUMBER', $client->lastTicketKeys());

        // Deuxième affichage : seule la liste est rappelée, le reste vient du cache
        $calls = [];
        $again = $client->listTickets(new Employee('1', 'x', 'X', 'x@example.org'));
        self::assertSame(['requests'], $calls);
        self::assertSame('Bourrage au 2e', $again[0]->comment);
        self::assertSame('Imprimante', $again[0]->label);
    }

    /** GET /employees/{id}/groups ne renvoie que des liens groups/{id} : chaque groupe est lu pour son GROUP_FR. */
    public function testAdminGroupIsFoundByFollowingGroupLinks(): void
    {
        $base = 'https://ev.example/api/v1/50004/';
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$calls, $base) {
            $path = substr(parse_url($url, \PHP_URL_PATH), \strlen('/api/v1/50004/'));
            $calls[] = $path;

            return match ($path) {
                'employees/1001/groups' => new JsonMockResponse([
                    'HREF' => $base.'employees/1001/groups',
                    'records' => [['HREF' => $base.'groups/12'], ['HREF' => $base.'groups/47']],
                ]),
                'groups/12' => new JsonMockResponse(['HREF' => $base.'groups/12', 'GROUP_ID' => '12', 'GROUP_FR' => 'Hotline N1']),
                'groups/47' => new JsonMockResponse(['HREF' => $base.'groups/47', 'GROUP_ID' => '47', 'GROUP_FR' => 'EASYVISTA - Administrateurs']),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, $base);
        $cache = new \Symfony\Component\Cache\Adapter\ArrayAdapter();
        $client = new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger(), cache: $cache);
        $me = new Employee('1001', 'cardonni', 'CARDON Nicolas');

        self::assertSame(['12' => 'Hotline N1', '47' => 'EASYVISTA - Administrateurs'], $client->groupsOf($me));
        self::assertTrue($client->isMemberOfGroup($me, 'EASYVISTA - Administrateurs'));
        self::assertTrue($client->isMemberOfGroup($me, '  easyvista -  administrateurs '), 'casse et espaces ignorés');
        self::assertTrue($client->isMemberOfGroup($me, '47'), 'identifiant du groupe accepté');
        self::assertFalse($client->isMemberOfGroup($me, 'Calipso - Administrateurs'));
        self::assertNotContains('groups', $calls, 'pas de recherche par le groupe quand l\'agent a des groupes');
        self::assertSame(1, \count(array_keys($calls, 'groups/47')), 'nom du groupe mis en cache');
    }

    public function testFindCatalogEntryReturnsTheGuidOfTheExactTitle(): void
    {
        $http = new MockHttpClient(new JsonMockResponse(['records' => [
            ['CODE' => 'S_OTHER', 'CATALOG_GUID' => '11111111-0000-4000-8000-000000000000', 'TITLE_FR' => 'Demander un écran géant'],
            ['CODE' => '', 'CATALOG_GUID' => '{22222222-0000-4000-8000-00000000abcd}', 'TITLE_FR' => "Demander un écran d'ordinateur"],
        ]]), 'https://ev.example/api/v1/50004/');

        $ref = (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->findCatalogEntry("Demander un écran d'ordinateur");
        self::assertSame('{22222222-0000-4000-8000-00000000ABCD}', $ref?->guid);
    }

    public function testFindCatalogEntryByCodeReadsTheGuidFromTheEntryWhenTheListOmitsIt(): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls) {
            $urls[] = urldecode($url);

            return str_contains($url, 'catalog-requests/321')
                ? new JsonMockResponse(['CATALOG_GUID' => '0F05FE8E-E487-4449-888E-2A7C066EC205', 'CODE' => 'S_321'])
                : new JsonMockResponse(['records' => [['HREF' => 'https://ev.example/api/v1/50004/catalog-requests/321', 'CODE' => 'S_321']]]);
        }, 'https://ev.example/api/v1/50004/');

        $ref = (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->findCatalogEntry('x', null, 'S_321');
        self::assertStringContainsString('search=code:"S_321"', $urls[0]);
        self::assertSame('{0F05FE8E-E487-4449-888E-2A7C066EC205}', $ref?->guid);
        self::assertSame('S_321', $ref?->code);
    }

    public function testFindCatalogEntryWithoutResultIsNull(): void
    {
        $http = new MockHttpClient(new JsonMockResponse(['error' => 'No record found'], ['http_code' => 404]), 'https://ev.example/api/v1/50004/');

        self::assertNull((new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->findCatalogEntry('Inconnu'));
    }

    public function testTicketWithoutGuidIsNotSent(): void
    {
        $http = new MockHttpClient(static fn () => throw new \LogicException('aucun appel attendu'), 'https://ev.example/api/v1/50004/');

        $this->expectException(EasyVistaException::class);
        (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->createTicket(new NewTicket(NewTicket::REQUEST, 'S_321', 'Titre', 'x', 'MARTIN Camille'));
    }

    public function testCatalogIsReadByPagesAndShrinksThePageOnMemoryError(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$calls) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $q);
            $calls[] = $q;
            if (500 === (int) $q['max_rows']) {
                return new JsonMockResponse(['error' => 'Not enough memory to run the API or display as much results.'], ['http_code' => 400]);
            }
            $start = (int) ($q['start'] ?? 0);
            $records = [];
            for ($i = $start; $i < min($start + 250, 300); ++$i) {
                $records[] = ['HREF' => 'https://ev.example/api/v1/50004/catalog-requests/'.$i, 'CODE' => 'C'.$i, 'CATALOG_GUID' => 0 === $i % 3 ? '' : sprintf('%08d-0000-4000-8000-000000000000', $i), 'TITLE_FR' => 'Service '.$i];
            }

            return new JsonMockResponse(['record_count' => (string) \count($records), 'total_record_count' => '300', 'records' => $records]);
        }, 'https://ev.example/api/v1/50004/');

        $entries = (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->listCatalogEntries();
        $codes = array_column(iterator_to_array($entries, false), 'code');

        self::assertSame(['500', '250', '250'], array_column($calls, 'max_rows'), 'page divisée par deux après l\'erreur mémoire');
        self::assertSame('250', $calls[2]['start']);
        self::assertCount(200, $codes, 'entrées sans GUID ignorées');
        self::assertSame(['read' => 300, 'total' => 300], $entries->getReturn());
    }

    public function testCatalogFollowsNextLinkAndStopsWhenPagesRepeat(): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls) {
            $urls[] = $url;
            $page = str_contains($url, 'page=2') ? 2 : 1;

            return new JsonMockResponse([
                'total_record_count' => '900',
                'records' => [['HREF' => 'x/'.$page, 'CODE' => 'C'.$page, 'CATALOG_GUID' => $page.'0000000-0000-4000-8000-000000000000', 'TITLE_FR' => 'T'.$page]],
                // La page 2 renvoie encore le lien vers elle-même : pas de boucle infinie
                'next' => ['HREF' => 'https://ev.example/api/v1/50004/catalog-requests?page=2'],
            ]);
        }, 'https://ev.example/api/v1/50004/');

        $entries = (new HttpEasyVistaClient($http, self::OPTIONS, new NullLogger()))->listCatalogEntries();
        self::assertSame(['C1', 'C2'], array_column(iterator_to_array($entries, false), 'code'));
        self::assertCount(3, $urls);
        self::assertSame(['read' => 2, 'total' => 900], $entries->getReturn(), 'catalogue incomplet signalé');
    }
}
