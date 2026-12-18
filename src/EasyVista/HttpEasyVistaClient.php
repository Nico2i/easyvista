<?php

namespace App\EasyVista;

use App\EasyVista\Dto\CatalogRef;
use App\EasyVista\Dto\Employee;
use App\EasyVista\Dto\NewTicket;
use App\EasyVista\Dto\Ticket;
use App\EasyVista\Dto\TicketDetail;
use App\EasyVista\Dto\TicketDocument;
use App\EasyVista\Dto\TicketEvent;
use App\EasyVista\Exception\EasyVistaException;
use App\Text\TextNormalizer;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Client de l'API REST EasyVista Service Manager v1 (https://{serveur}/api/v1/{compte}/).
 *
 * Référence : docs/easyvista-swagger.json. Les noms de champs et la syntaxe de « search »
 * suivent les exemples du swagger ; les points dépendant du paramétrage de l'instance
 * sont réglables dans config/calipso/easyvista.yaml.
 */
class HttpEasyVistaClient implements EasyVistaClientInterface
{
    private const EMPLOYEE_FIELDS = 'employee_id,last_name,e_mail,login,identification,phone_number,department_path,location_path';
    private const CATALOG_PAGE_SIZE = 500;
    private const CATALOG_PAGE_MIN = 50;

    /** @var list<array{search: string, count: int}> recherches d'agent effectuées (diagnostic) */
    private array $employeeSearches = [];
    /** @var list<string> champs de la première demande du dernier listTickets() (diagnostic) */
    private array $lastTicketKeys = [];

    /** @param array<string, mixed> $easyvistaOptions */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly array $easyvistaOptions,
        private readonly LoggerInterface $logger,
        private readonly string $login = '',
        private readonly string $password = '',
        private readonly string $token = '',
        /** Cache des compléments (sujet, descriptif) : évite de rappeler EasyVista à chaque affichage */
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
    }

    public function isMock(): bool
    {
        return false;
    }

    public function checkAccess(): array
    {
        $lang = $this->lang();
        $probes = [
            ['GET /employees', 'Identification des agents, recherche de collègues', 'employees', ['max_rows' => 1, 'fields' => 'employee_id']],
            ['GET /requests', 'Mes demandes', 'requests', ['max_rows' => 1, 'fields' => 'rfc_number']],
            ['GET /catalog-requests', 'Codes catalogue', 'catalog-requests', ['max_rows' => 1, 'fields' => 'code,title_'.$lang]],
            // Le swagger indique /urgency, mais l'instance expose /urgencies ; /version n'existe pas.
            ['GET /urgencies', 'Liste des urgences (réglage « urgences »)', 'urgencies', []],
        ];

        $results = [];
        foreach ($probes as [$endpoint, $usage, $path, $query]) {
            try {
                $data = $this->getJson($path, $query);
                $detail = isset($data['total_record_count']) ? $data['total_record_count'].' enregistrement(s)' : 'accessible';
                $results[] = ['endpoint' => $endpoint, 'usage' => $usage, 'ok' => true, 'detail' => $detail];
            } catch (EasyVistaException $e) {
                $results[] = ['endpoint' => $endpoint, 'usage' => $usage, 'ok' => false, 'detail' => $e->getMessage()];
            }
        }

        return $results;
    }

    public function findEmployeeByLogin(string $login): ?Employee
    {
        $this->employeeSearches = [];
        $fields = array_filter(array_map('strval', (array) ($this->easyvistaOptions['champs_identifiant'] ?? ['login'])));
        foreach ($fields ?: ['login'] as $field) {
            $search = sprintf('%s:"%s"', strtolower($field), self::quote($login));
            $data = $this->getJson('employees', ['max_rows' => 2, 'fields' => self::EMPLOYEE_FIELDS, 'search' => $search]);
            $records = array_values(array_filter($data['records'] ?? [], 'is_array'));
            $this->employeeSearches[] = ['search' => $search, 'count' => \count($records)];
            $this->logger->info('EasyVista : recherche agent {search} : {count} résultat(s)', ['search' => $search, 'count' => \count($records)]);
            if ($records) {
                return $this->toEmployee($records[0]);
            }
        }

        return null;
    }

    /**
     * Recherches effectuées lors du dernier findEmployeeByLogin() (affichées par calipso:easyvista:check).
     *
     * @return list<array{search: string, count: int}>
     */
    public function lastEmployeeSearches(): array
    {
        return $this->employeeSearches;
    }

    /**
     * 1. Les groupes de l'agent : GET /employees/{id}/groups renvoie des liens groups/{id},
     *    que l'on appelle pour lire GROUP_FR (voir groupsOf()) ;
     * 2. à défaut (endpoint refusé ou vide), les membres du groupe : GET /groups?search=… puis GET /groups/{id}/employees.
     */
    public function isMemberOfGroup(Employee $employee, string $group): bool
    {
        $group = trim($group);
        if ('' === $group || '' === $employee->id) {
            return false;
        }

        // 1. Groupes de l'agent
        $groups = null;
        try {
            $groups = $this->groupsOf($employee);
            foreach ($groups as $id => $name) {
                if ((string) $id === $group || self::sameName($name, $group)) {
                    return true;
                }
            }
        } catch (EasyVistaException $e) {
            $this->logger->info('EasyVista : groupes de l\'agent illisibles ({message}), recherche par le groupe', ['message' => $e->getMessage()]);
        }
        if ($groups) {
            // L'agent a des groupes, et aucun ne correspond : inutile d'interroger le groupe lui-même
            return false;
        }
        $lang = strtoupper($this->lang());

        // 2. Membres du groupe
        $groupId = ctype_digit($group) ? $group : null;
        if (null === $groupId) {
            $groups = $this->getJson('groups', ['max_rows' => 5, 'search' => sprintf('group_%s:"%s"', strtolower($lang), self::quote($group))]);
            foreach (array_filter($groups['records'] ?? [], 'is_array') as $record) {
                $groupId = (string) (self::field($record, 'GROUP_ID') ?? '');
                if ('' === $groupId && preg_match('#/groups/(\d+)#', (string) self::field($record, 'HREF'), $m)) {
                    $groupId = $m[1];
                }
                if ('' !== $groupId) {
                    break;
                }
            }
        }
        if (null === $groupId || '' === $groupId) {
            $this->logger->warning('EasyVista : groupe administrateur « {group} » introuvable', ['group' => $group]);

            return false;
        }
        $members = $this->getJson(sprintf('groups/%s/employees', rawurlencode($groupId)), ['max_rows' => 2000]);
        foreach (array_filter($members['records'] ?? [], 'is_array') as $record) {
            $id = (string) (self::field($record, 'EMPLOYEE_ID') ?? '');
            if ('' === $id && preg_match('#/employees/(\d+)#', (string) self::field($record, 'HREF'), $m)) {
                $id = $m[1];
            }
            if ($id === $employee->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groupes EasyVista de l'agent, identifiant => nom (GROUP_xx).
     *
     * GET /employees/{id}/groups ne renvoie que des liens vers groups/{id} : chaque groupe est appelé
     * (en parallèle) pour lire son nom. Les noms sont mis en cache 24 h.
     *
     * @return array<string, string>
     *
     * @throws EasyVistaException
     */
    public function groupsOf(Employee $employee): array
    {
        $data = $this->getJson(sprintf('employees/%s/groups', rawurlencode($employee->id)), ['max_rows' => 500]);
        $lang = strtoupper($this->lang());

        // Identifiants : liens …/groups/{id} n'importe où dans la réponse, ou GROUP_ID ; noms éventuellement déjà présents
        $groups = [];
        $walk = function (mixed $node) use (&$walk, &$groups, $lang): void {
            if (\is_string($node) && preg_match('#/groups/(\d+)(?:[/?\#]|$)#', $node, $m)) {
                $groups[$m[1]] ??= null;
            } elseif (\is_array($node)) {
                $id = self::field($node, 'GROUP_ID');
                if (null !== $id && '' !== (string) $id) {
                    $name = self::field($node, 'GROUP_'.$lang) ?? self::field($node, 'GROUP_FR');
                    $groups[(string) $id] = null !== $name ? (string) $name : ($groups[(string) $id] ?? null);
                }
                foreach ($node as $child) {
                    $walk($child);
                }
            }
        };
        $walk($data);

        // Noms manquants : cache, puis GET groups/{id} en parallèle
        $responses = [];
        foreach ($groups as $id => $name) {
            if (null !== $name) {
                continue;
            }
            $item = $this->cache?->getItem('calipso_group_'.$id);
            if ($item && $item->isHit()) {
                $groups[$id] = (string) $item->get();
                continue;
            }
            $responses[$id] = $this->client->request('GET', sprintf('groups/%s', rawurlencode((string) $id)), $this->authOptions());
        }
        foreach ($responses as $id => $response) {
            $record = $this->jsonFromResponse($response);
            $name = (string) (self::field($record, 'GROUP_'.$lang) ?? self::field($record, 'GROUP_FR') ?? self::field($record, 'GROUP_EN') ?? '');
            $groups[$id] = $name;
            if ('' !== $name && $this->cache) {
                $this->cache->save($this->cache->getItem('calipso_group_'.$id)->set($name)->expiresAfter(86400));
            }
        }

        return array_map('strval', $groups);
    }

    /** Comparaison de noms de groupes : sans tenir compte de la casse ni des espaces en trop. */
    private static function sameName(string $a, string $b): bool
    {
        $clean = static fn (string $s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? $s));

        return '' !== $clean($a) && $clean($a) === $clean($b);
    }

    public function searchEmployees(string $query, int $max = 10): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }
        $data = $this->getJson('employees', [
            'max_rows' => $max,
            'fields' => self::EMPLOYEE_FIELDS,
            'sort' => 'last_name+asc',
            'search' => sprintf('last_name~"*%s*"', self::quote($query)),
        ]);

        return array_values(array_map(fn (array $r) => $this->toEmployee($r), array_filter($data['records'] ?? [], 'is_array')));
    }

    public function createTicket(NewTicket $ticket): string
    {
        // Uniquement le GUID : EasyVista ne retrouve pas l'entrée du catalogue par Catalog_Code (anomalie EasyVista)
        if ('' === $ticket->catalogGuid) {
            throw new EasyVistaException(sprintf('GUID du catalogue inconnu pour « %s » : la demande ne peut pas être créée.', '' !== $ticket->subject ? $ticket->subject : $ticket->title));
        }
        $payload = array_filter([
            'Catalog_GUID' => $ticket->catalogGuid,
            'TITLE' => mb_substr($ticket->title, 0, 250),
            'Description' => nl2br(htmlspecialchars($ticket->description, \ENT_QUOTES)),
            'Recipient_Name' => $ticket->recipientName,
            'Recipient_Mail' => $ticket->recipientEmail,
            'Urgency_ID' => $ticket->urgencyId,
        ], static fn ($v) => null !== $v && '' !== $v);

        if (($this->easyvistaOptions['envoyer_demandeur'] ?? false) && null !== $ticket->requestor) {
            $payload['Requestor_Name'] = $ticket->requestor->name;
            if ('' !== $ticket->requestor->email) {
                $payload['Requestor_Mail'] = $ticket->requestor->email;
            }
        }
        $payload['workflow_start'] = $ticket->startWorkflow ?? (bool) ($this->easyvistaOptions['lancer_workflow'] ?? true);

        try {
            $response = $this->request('POST', 'requests', ['json' => ['requests' => [$payload]]]);
        } catch (EasyVistaException $e) {
            // GUID refusé avec accolades (format de la base) : nouvel essai sans accolades (format des exemples de l'API)
            if (404 !== $e->getStatusCode() || !str_starts_with($payload['Catalog_GUID'], '{')) {
                throw $e;
            }
            $payload['Catalog_GUID'] = trim($payload['Catalog_GUID'], '{}');
            $response = $this->request('POST', 'requests', ['json' => ['requests' => [$payload]]]);
        }
        $data = $this->decode($response);
        $href = (string) ($data['HREF'] ?? $data['href'] ?? ($response->getHeaders(false)['location'][0] ?? ''));
        $number = basename(parse_url($href, \PHP_URL_PATH) ?: $href);

        if ('' === $number) {
            throw new EasyVistaException('EasyVista n\'a pas renvoyé le numéro de la demande créée.');
        }
        $this->logger->info('EasyVista : {number} créé (catalogue {guid}, code {code})', ['number' => $number, 'guid' => $payload['Catalog_GUID'], 'code' => $ticket->catalogCode]);

        return $number;
    }

    public function answerQuestion(string $requestId, int $questionId, array $fields): void
    {
        $path = sprintf('questions-result/%s/%d', rawurlencode($requestId), $questionId);
        try {
            $this->request('POST', $path, ['json' => $fields]);
        } catch (EasyVistaException $e) {
            // La ligne de réponse peut déjà exister (créée par EasyVista à la création de la demande) : mise à jour
            if (!\in_array($e->getStatusCode(), [400, 405, 409, 500], true)) {
                throw $e;
            }
            $this->request('PUT', $path, ['json' => $fields]);
        }
    }

    public function finishAction(string $rfc, array $body): void
    {
        // Sans action_id, EasyVista terminerait TOUTES les actions en cours du ticket
        if ('' === (string) ($body['end_action']['action_id'] ?? '')) {
            throw new EasyVistaException('Action non désignée (end_action.action_id manquant) : envoi annulé.');
        }
        $this->request('PUT', sprintf('actions/%s', rawurlencode($rfc)), ['json' => $body]);
        $this->logger->info('EasyVista : action {id} du ticket {rfc} terminée', ['id' => $body['end_action']['action_id'], 'rfc' => $rfc, 'body' => $body]);
    }

    public function startWorkflow(string $number): void
    {
        $this->request('PUT', sprintf('requests/%s/workflowstart', rawurlencode($number)));
    }

    public function attachDocument(string $number, string $filename, string $content): void
    {
        // À VÉRIFIER : le swagger ne détaille pas le corps attendu ; format JSON base64 de l'exemple de réponse.
        $this->request('POST', sprintf('requests/%s/documents', rawurlencode($number)), ['json' => [
            'documents' => [['filename' => $filename, 'filedata' => base64_encode($content)]],
        ]]);
    }

    public function listTickets(Employee $employee): array
    {
        $search = strtr((string) ($this->easyvistaOptions['recherche_mes_demandes'] ?? 'requestor.e_mail:"{email}"'), [
            '{employee_id}' => self::quote($employee->id),
            '{email}' => self::quote($employee->email),
            '{login}' => self::quote($employee->login),
        ]);
        $query = [
            'max_rows' => (int) ($this->easyvistaOptions['nb_max_mes_demandes'] ?? 100),
            'sort' => 'submit_date_ut+desc',
            'search' => $search,
        ];
        $fields = $this->ticketFields();
        try {
            $data = $this->getJson('requests', '' !== $fields ? $query + ['fields' => $fields] : $query);
        } catch (EasyVistaException $e) {
            // Un champ inconnu de l'instance fait échouer la requête : nouvel essai avec les champs par défaut
            if ('' === $fields || !\in_array($e->getStatusCode(), [400, 500], true)) {
                throw $e;
            }
            $this->logger->warning('EasyVista : champs_mes_demandes refusés ({message}), nouvel essai sans « fields »', ['message' => $e->getMessage()]);
            $data = $this->getJson('requests', $query);
        }

        $records = array_values(array_filter($data['records'] ?? [], 'is_array'));
        $this->lastTicketKeys = isset($records[0]) ? self::keysOf($records[0]) : [];

        return $this->complete(array_map(fn (array $r) => $this->toTicket($r), $records), $records);
    }

    /**
     * Champs renvoyés pour la première demande du dernier listTickets() (diagnostic, calipso:easyvista:check).
     *
     * @return list<string>
     */
    public function lastTicketKeys(): array
    {
        return $this->lastTicketKeys;
    }

    /**
     * Complète les demandes avec ce que la liste ne fournit pas directement :
     *  - le descriptif (SD_REQUEST.COMMENT), qui n'est qu'un lien : GET /requests/{rfc}/comment ;
     *  - le sujet, si SD_CATALOG_PATH est absent de la liste : GET /requests/{rfc} (tous les champs).
     * Les appels partent en parallèle et le résultat est mis en cache.
     *
     * @param list<Ticket>               $tickets
     * @param list<array<string, mixed>> $records
     *
     * @return list<Ticket>
     */
    private function complete(array $tickets, array $records): array
    {
        $max = (int) ($this->easyvistaOptions['nb_max_complements'] ?? 100);
        $extras = [];
        $toFetch = [];
        foreach ($tickets as $i => $t) {
            if ($i >= $max) {
                break;
            }
            $cached = $this->cache?->getItem(self::extraKey($t->number));
            if ($cached && $cached->isHit()) {
                $extras[$t->number] = $cached->get();
                continue;
            }
            $commentHref = (string) (self::field($records[$i], 'COMMENT.HREF') ?? '');
            $inlineComment = self::field($records[$i], 'COMMENT');
            $toFetch[$t->number] = [
                'comment' => \is_string($inlineComment) ? null : ('' !== $commentHref ? $commentHref : sprintf('requests/%s/comment', rawurlencode($t->number))),
                'inlineComment' => \is_string($inlineComment) ? self::htmlToText($inlineComment) : null,
                'detail' => '' === $t->catalogPath ? sprintf('requests/%s', rawurlencode($t->number)) : null,
                'closed' => !$t->isOpen(),
            ];
        }

        if ($toFetch) {
            // Toutes les requêtes sont créées avant d'être lues : HttpClient les exécute en parallèle
            $responses = [];
            foreach ($toFetch as $number => $f) {
                foreach (['comment', 'detail'] as $kind) {
                    if (null !== $f[$kind]) {
                        $responses[$number][$kind] = $this->client->request('GET', ltrim($f[$kind], '/'), $this->authOptions());
                    }
                }
            }
            foreach ($toFetch as $number => $f) {
                $extra = ['comment' => $f['inlineComment'] ?? '', 'path' => ''];
                if (isset($responses[$number]['comment'])) {
                    $extra['comment'] = $this->textFromResponse($responses[$number]['comment']);
                }
                if (isset($responses[$number]['detail'])) {
                    $detail = $this->jsonFromResponse($responses[$number]['detail']);
                    $extra['path'] = (string) (self::field($detail, 'SD_CATALOG_PATH') ?? self::field($detail, 'INITIAL_SD_CATALOG_PATH') ?? '');
                    $extra['title'] = (string) (self::field($detail, 'TITLE') ?? '');
                }
                $extras[$number] = $extra;
                if ($this->cache) {
                    $item = $this->cache->getItem(self::extraKey($number));
                    $this->cache->save($item->set($extra)->expiresAfter($f['closed'] ? 86400 : 900));
                }
            }
        }

        return array_map(function (Ticket $t) use ($extras): Ticket {
            $extra = $extras[$t->number] ?? null;
            if (null === $extra) {
                return $t;
            }
            $path = '' !== $t->catalogPath ? $t->catalogPath : (string) ($extra['path'] ?? '');
            $label = $t->label;
            if ($label === $t->number || '' === $label) {
                $label = self::lastSegment($path) ?: ((string) ($extra['title'] ?? '') ?: $t->number);
            }

            return $t->with($label, $path, (string) ($extra['comment'] ?? ''));
        }, $tickets);
    }

    private function textFromResponse(ResponseInterface $response): string
    {
        try {
            if ($response->getStatusCode() >= 400) {
                return '';
            }

            return $this->extractText($response->getContent(false));
        } catch (HttpExceptionInterface $e) {
            $this->logger->warning('EasyVista : descriptif illisible ({message})', ['message' => $e->getMessage()]);

            return '';
        }
    }

    /** @return array<string, mixed> */
    private function jsonFromResponse(ResponseInterface $response): array
    {
        try {
            if ($response->getStatusCode() >= 400) {
                return [];
            }
            $data = json_decode($response->getContent(false), true);

            return \is_array($data) ? $data : [];
        } catch (HttpExceptionInterface) {
            return [];
        }
    }

    private static function extraKey(string $number): string
    {
        return 'calipso_ticket_extra_'.preg_replace('/[^A-Za-z0-9_]/', '_', $number);
    }

    private static function lastSegment(string $path): string
    {
        $parts = array_values(array_filter(explode('/', $path), static fn ($p) => '' !== trim($p)));

        return $parts ? trim((string) end($parts)) : '';
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return list<string>
     */
    private static function keysOf(array $record, string $prefix = ''): array
    {
        $keys = [];
        foreach ($record as $k => $v) {
            $keys[] = $prefix.$k;
            if (\is_array($v) && '' === $prefix) {
                foreach (array_keys($v) as $sub) {
                    $keys[] = $k.'.'.$sub;
                }
            }
        }

        return $keys;
    }

    public function getTicket(string $number): ?Ticket
    {
        try {
            $data = $this->getJson(sprintf('requests/%s', rawurlencode($number)), ['fields' => $this->ticketFields()]);
        } catch (EasyVistaException $e) {
            if (404 === $e->getStatusCode()) {
                return null;
            }
            throw $e;
        }

        return [] === $data ? null : $this->toTicket($data);
    }

    public function getTicketDetail(string $number): ?TicketDetail
    {
        try {
            // Sans « fields », EasyVista renvoie tous les champs de la demande
            $r = $this->getJson(sprintf('requests/%s', rawurlencode($number)));
        } catch (EasyVistaException $e) {
            if (404 === $e->getStatusCode()) {
                return null;
            }
            throw $e;
        }
        if ([] === $r || '' === (string) self::field($r, 'RFC_NUMBER')) {
            return null;
        }

        return new TicketDetail(
            $this->toTicket($r),
            (string) self::field($r, 'REQUEST_ID'),
            // Le descriptif saisi à la création est dans SD_REQUEST.COMMENT ; DESCRIPTION en secours
            $this->textOf($r, 'COMMENT') ?: $this->textOf($r, 'DESCRIPTION'),
            $this->person($r, 'RECIPIENT'),
            $this->person($r, 'REQUESTOR'),
            (string) (self::field($r, 'LOCATION.LOCATION_PATH') ?? self::field($r, 'LOCATION_PATH') ?? ''),
            (string) (self::field($r, 'DEPARTMENT.DEPARTMENT_PATH') ?? self::field($r, 'DEPARTMENT_PATH') ?? ''),
            self::date(self::field($r, 'MAX_RESOLUTION_DATE_UT')),
            (string) (self::field($r, 'REQUESTOR_PHONE') ?? ''),
        );
    }

    public function listTicketEvents(TicketDetail $detail): array
    {
        $lang = strtoupper($this->lang());
        $search = strtr((string) ($this->easyvistaOptions['recherche_actions'] ?? 'request_id:{request_id}'), [
            '{request_id}' => self::quote($detail->requestId),
            '{rfc}' => self::quote($detail->ticket->number),
        ]);
        $query = ['max_rows' => 100, 'sort' => 'start_date_ut+asc', 'search' => $search];
        $fields = (string) ($this->easyvistaOptions['champs_actions'] ?? '');

        try {
            $data = $this->getJson('actions', '' !== $fields ? $query + ['fields' => $fields] : $query);
        } catch (EasyVistaException $e) {
            // Un champ inconnu de l'instance fait échouer la requête : on réessaie avec les champs par défaut
            if ('' === $fields || !\in_array($e->getStatusCode(), [400, 500], true)) {
                throw $e;
            }
            $this->logger->warning('EasyVista : champs_actions refusés ({message}), nouvel essai sans « fields »', ['message' => $e->getMessage()]);
            $data = $this->getJson('actions', $query);
        }

        $events = [];
        $follow = 0;
        foreach (array_filter($data['records'] ?? [], 'is_array') as $r) {
            // Les commentaires sont des liens à suivre : on en limite le nombre
            $comment = $follow < 40 ? $this->textOf($r, 'COMMENT') : '';
            if ('' === $comment && $follow < 40) {
                $comment = $this->textOf($r, 'RESOLUTION');
            }
            ++$follow;
            $events[] = new TicketEvent(
                (string) self::field($r, 'ACTION_ID'),
                (string) (self::field($r, 'ACTION_LABEL_'.$lang) ?? self::field($r, 'ACTION_LABEL_FR') ?? self::field($r, 'ACTION_LABEL_EN') ?? ''),
                (string) (self::field($r, 'ACTION_TYPE.NAME_'.$lang) ?? self::field($r, 'ACTION_TYPE.NAME_FR') ?? self::field($r, 'ACTION_TYPE.NAME_EN') ?? ''),
                self::date(self::field($r, 'START_DATE_UT') ?? self::field($r, 'CREATION_DATE_UT') ?? self::field($r, 'EXPECTED_START_DATE_UT')),
                self::date(self::field($r, 'END_DATE_UT')),
                (string) (self::field($r, 'DONE_BY.LAST_NAME') ?? ''),
                (string) (self::field($r, 'DONE_BY.EMPLOYEE_ID') ?? self::field($r, 'DONE_BY_ID') ?? ''),
                $comment,
            );
        }
        usort($events, static fn (TicketEvent $a, TicketEvent $b) => ($a->startedAt?->getTimestamp() ?? 0) <=> ($b->startedAt?->getTimestamp() ?? 0));

        return $events;
    }

    public function listDocuments(string $number): array
    {
        $data = $this->getJson(sprintf('requests/%s/documents', rawurlencode($number)));
        $list = self::rawField($data, 'Documents') ?? self::rawField($data, 'records') ?? [];

        $documents = [];
        foreach (\is_array($list) ? $list : [] as $d) {
            if (!\is_array($d)) {
                continue;
            }
            $id = (string) (self::field($d, 'DOCUMENT_ID') ?? basename((string) self::field($d, 'HREF')));
            if ('' !== $id) {
                $documents[] = new TicketDocument($id, (string) (self::field($d, 'DOCUMENT') ?? self::field($d, 'FILENAME') ?? 'document-'.$id));
            }
        }

        return $documents;
    }

    public function downloadDocument(string $number, string $documentId): array
    {
        $response = $this->request('GET', sprintf('requests/%s/documents/%s', rawurlencode($number), rawurlencode($documentId)));
        $headers = $response->getHeaders(false);
        $filename = 'document-'.$documentId;
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $headers['content-disposition'][0] ?? '', $m)) {
            $filename = rawurldecode($m[1]);
        }

        return [
            'filename' => $filename,
            'content' => $response->getContent(false),
            'contentType' => $headers['content-type'][0] ?? 'application/octet-stream',
        ];
    }

    public function addMessage(string $number, string $message, Employee $author): void
    {
        $type = (string) ($this->easyvistaOptions['type_action_message'] ?? '');
        if ('' === $type) {
            throw new EasyVistaException('L\'envoi de message n\'est pas configuré (type_action_message).');
        }
        $this->request('POST', sprintf('requests/%s/actions', rawurlencode($number)), ['json' => ['action' => [
            'action_type_id' => $type,
            'description' => sprintf('Message de %s via Calipso', $author->name),
            'comment' => $message,
        ]]]);
    }

    public function findCatalogEntry(string $title, ?string $path = null, ?string $code = null): ?CatalogRef
    {
        $lang = $this->lang();
        $search = match (true) {
            null !== $code && '' !== $code => sprintf('code:"%s"', self::quote($code)),
            null !== $path => sprintf('catalog_requests_path.sd_catalog_path_%s:"%s"', $lang, self::quote($path)),
            default => sprintf('title_%s:"%s"', $lang, self::quote($title)),
        };

        try {
            $data = $this->getJson('catalog-requests', ['max_rows' => 10, 'fields' => 'code,catalog_guid,title_'.$lang, 'search' => $search]);
        } catch (EasyVistaException $e) {
            // Recherche sans résultat : EasyVista répond 404
            if (404 === $e->getStatusCode()) {
                return null;
            }
            throw $e;
        }
        $wanted = TextNormalizer::key($title);
        $chosen = null;
        foreach ($data['records'] ?? [] as $record) {
            if (!\is_array($record)) {
                continue;
            }
            $exact = (null !== $code && '' !== $code) || TextNormalizer::key((string) self::field($record, 'TITLE_'.strtoupper($lang))) === $wanted;
            if ($exact) {
                $chosen = $record;
                break;
            }
            // Par le chemin, le premier résultat convient ; par l'intitulé, seule une correspondance exacte
            $chosen ??= null !== $path ? $record : null;
        }
        if (null === $chosen) {
            return null;
        }

        $guid = (string) (self::field($chosen, 'CATALOG_GUID') ?? '');
        $href = (string) (self::field($chosen, 'HREF') ?? '');
        if ('' === $guid && '' !== $href) {
            // GUID absent de la liste : fiche de l'entrée (GET /catalog-requests/{id})
            $detail = $this->decode($this->request('GET', $href));
            $record = \is_array($detail['records'][0] ?? null) ? $detail['records'][0] : $detail;
            $guid = (string) (self::field($record, 'CATALOG_GUID') ?? '');
        }
        $ref = new CatalogRef($guid, (string) (self::field($chosen, 'CODE') ?? ''));

        return $ref->hasGuid() ? $ref : null;
    }

    /**
     * Le catalogue par pages : une seule requête (max_rows élevé) épuise la mémoire PHP du serveur EasyVista
     * (HTTP 400 « Not enough memory… »). Page suivante par le lien renvoyé s'il y en a un, sinon par le paramètre
     * « start » ; arrêt dès qu'une page n'apporte rien de nouveau. Taille de page divisée par deux sur une erreur 400.
     * Valeur de retour du générateur : ['read' => entrées lues, 'total' => total annoncé par EasyVista].
     */
    public function listCatalogEntries(): iterable
    {
        $lang = $this->lang();
        $size = self::CATALOG_PAGE_SIZE;
        $base = ['fields' => sprintf('code,catalog_guid,title_%s,catalog_request_path', $lang)];
        $path = 'catalog-requests';
        $query = $base + ['max_rows' => $size];
        $seen = [];
        $read = 0;
        $total = null;
        while (true) {
            try {
                $data = $this->getJson($path, $query);
            } catch (EasyVistaException $e) {
                if (400 === $e->getStatusCode() && 0 === $read && $size > self::CATALOG_PAGE_MIN) {
                    $size = intdiv($size, 2);
                    $query['max_rows'] = $size;
                    continue;
                }
                throw $e;
            }
            if (isset($data['total_record_count']) && is_numeric($data['total_record_count'])) {
                $total ??= (int) $data['total_record_count'];
            }
            $records = \is_array($data['records'] ?? null) ? $data['records'] : [];
            $new = 0;
            foreach ($records as $record) {
                $key = (string) (self::field($record, 'HREF') ?? json_encode($record));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                ++$new;
                ++$read;
                $guid = CatalogRef::normalize((string) (self::field($record, 'CATALOG_GUID') ?? ''));
                if ('' === $guid) {
                    continue;
                }
                yield [
                    'guid' => $guid,
                    'code' => (string) (self::field($record, 'CODE') ?? ''),
                    'title' => (string) self::field($record, 'TITLE_'.strtoupper($lang)),
                    'path' => (string) (self::field($record, 'CATALOG_REQUEST_PATH') ?? self::field($record, 'CATALOG_REQUESTS_PATH.SD_CATALOG_PATH_'.strtoupper($lang)) ?? ''),
                ];
            }
            $done = null !== $total ? $read >= $total : \count($records) < $size;
            if (0 === $new || $done) {
                break;
            }
            $next = self::nextPage($data);
            if (null !== $next) {
                [$path, $query] = [$next, []];
            } else {
                [$path, $query] = ['catalog-requests', $base + ['max_rows' => $size, 'start' => $read]];
            }
        }

        return ['read' => $read, 'total' => $total ?? $read];
    }

    /** Lien vers la page suivante, si la réponse en donne un. */
    private static function nextPage(array $data): ?string
    {
        foreach (['next', 'NEXT', 'nextpage', 'NEXTPAGE', 'next_page'] as $key) {
            $value = $data[$key] ?? null;
            if (\is_array($value)) {
                $value = $value['HREF'] ?? $value['href'] ?? null;
            }
            if (\is_string($value) && preg_match('#^https?://#', $value)) {
                return $value;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------

    private function ticketFields(): string
    {
        return str_replace('{lang}', $this->lang(), (string) ($this->easyvistaOptions['champs_mes_demandes']
            ?? 'rfc_number,submit_date_ut,end_date_ut,status.status_{lang},sd_catalog_path,title,comment,recipient.last_name'));
    }

    /**
     * Personne d'une demande (RECIPIENT, REQUESTOR) : l'identifiant est la fin de son HREF.
     *
     * @param array<string, mixed> $record
     */
    private function person(array $record, string $key): ?Employee
    {
        $name = (string) (self::field($record, $key.'.LAST_NAME') ?? '');
        $email = (string) (self::field($record, $key.'.E_MAIL') ?? '');
        if ('' === $name && '' === $email) {
            return null;
        }
        $id = (string) (self::field($record, $key.'.EMPLOYEE_ID') ?? '');
        if ('' === $id && preg_match('#/employees/(\d+)#', (string) self::field($record, $key.'.HREF'), $m)) {
            $id = $m[1];
        }

        return new Employee($id, '', $name, $email, (string) (self::field($record, $key.'.PHONE_NUMBER') ?? ''), (string) (self::field($record, $key.'.DEPARTMENT_PATH') ?? ''));
    }

    /**
     * Texte d'un champ long (DESCRIPTION, COMMENT, RESOLUTION) : soit directement une chaîne,
     * soit un objet { HREF } qu'il faut appeler. Le HTML est converti en texte brut.
     * Une erreur ne bloque pas l'affichage : le texte est alors vide.
     *
     * @param array<string, mixed> $record
     */
    private function textOf(array $record, string $key): string
    {
        $value = self::field($record, $key);
        if (\is_string($value) && '' !== trim($value)) {
            return self::htmlToText($value);
        }
        $href = (string) (self::field($record, $key.'.HREF') ?? '');
        if ('' === $href) {
            return '';
        }

        try {
            $body = $this->request('GET', $href)->getContent(false);
        } catch (EasyVistaException $e) {
            $this->logger->warning('EasyVista : {key} illisible ({message})', ['key' => $key, 'message' => $e->getMessage()]);

            return '';
        }
        return $this->extractText($body);
    }

    /** Texte d'une réponse { "HREF": …, "PARENT_HREF": …, "COMMENT": "…" } (ou d'un corps texte/HTML). */
    private function extractText(string $body): string
    {
        $data = json_decode($body, true);
        if (\is_array($data)) {
            // On prend le premier texte qui n'est pas un lien
            foreach ($data as $k => $v) {
                if (\is_string($v) && !\in_array(strtoupper((string) $k), ['HREF', 'PARENT_HREF'], true)) {
                    return self::htmlToText($v);
                }
            }

            return '';
        }

        return self::htmlToText($body);
    }

    private static function htmlToText(string $html): string
    {
        $text = preg_replace('#<\s*(br|/p|/div|/li|/tr|/h\d)\b[^>]*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */", "\n", $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    /**
     * Comme field(), mais renvoie aussi les tableaux.
     *
     * @param array<string, mixed> $record
     */
    private static function rawField(array $record, string $key): mixed
    {
        foreach ($record as $k => $v) {
            if (0 === strcasecmp((string) $k, $key)) {
                return $v;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $record */
    private function toEmployee(array $record): Employee
    {
        return new Employee(
            (string) self::field($record, 'EMPLOYEE_ID'),
            (string) self::field($record, 'LOGIN'),
            (string) self::field($record, 'LAST_NAME'),
            (string) self::field($record, 'E_MAIL'),
            (string) self::field($record, 'PHONE_NUMBER'),
            (string) self::field($record, 'DEPARTMENT_PATH'),
            (string) self::field($record, 'LOCATION_PATH'),
        );
    }

    /** @param array<string, mixed> $record */
    private function toTicket(array $record): Ticket
    {
        $lang = strtoupper($this->lang());
        $statusLabel = (string) (self::field($record, 'STATUS.STATUS_'.$lang) ?? self::field($record, 'STATUS.STATUS_EN') ?? '');
        // Le sujet peut venir sous plusieurs noms selon la version et les champs demandés
        $catalogPath = '';
        foreach (['SD_CATALOG_PATH', 'CATALOG_REQUEST_PATH', 'CATALOG_REQUEST.SD_CATALOG_PATH_'.$lang, 'CATALOG_REQUESTS_PATH.SD_CATALOG_PATH_'.$lang, 'INITIAL_SD_CATALOG_PATH'] as $key) {
            $value = self::field($record, $key);
            if (\is_string($value) && '' !== trim($value)) {
                $catalogPath = trim($value);
                break;
            }
        }
        $number = (string) self::field($record, 'RFC_NUMBER');
        $title = (string) (self::field($record, 'CATALOG_REQUEST.TITLE_'.$lang) ?? '');
        $comment = self::field($record, 'COMMENT');

        return new Ticket(
            $number,
            self::lastSegment($catalogPath) ?: ($title ?: $number),
            self::date(self::field($record, 'SUBMIT_DATE_UT')),
            $statusLabel,
            $this->statusClass($statusLabel),
            self::date(self::field($record, 'END_DATE_UT')),
            $catalogPath,
            (string) (self::field($record, 'RECIPIENT.LAST_NAME') ?? ''),
            \is_string($comment) ? self::htmlToText($comment) : '',
        );
    }

    private function statusClass(string $label): string
    {
        $norm = TextNormalizer::norm($label);
        foreach (['ok' => Ticket::STATUS_DONE, 'wait' => Ticket::STATUS_WAIT] as $key => $status) {
            $pattern = (string) ($this->easyvistaOptions['statuts'][$key] ?? '');
            if ('' !== $pattern && '' !== $norm && preg_match('/'.$pattern.'/', $norm)) {
                return $status;
            }
        }

        return Ticket::STATUS_RUNNING;
    }

    private function lang(): string
    {
        return strtolower((string) ($this->easyvistaOptions['langue'] ?? '')) ?: 'fr';
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>
     */
    private function getJson(string $path, array $query = []): array
    {
        return $this->decode($this->request('GET', $path, ['query' => $query]));
    }

    /** @return array<string, mixed> */
    private function authOptions(): array
    {
        if ('' !== $this->token) {
            return ['auth_bearer' => $this->token];
        }

        return '' !== $this->login ? ['auth_basic' => [$this->login, $this->password]] : [];
    }

    /** @param array<string, mixed> $options */
    private function request(string $method, string $path, array $options = []): ResponseInterface
    {
        $options += $this->authOptions();

        try {
            $response = $this->client->request($method, ltrim($path, '/'), $options);
            $status = $response->getStatusCode();
        } catch (HttpExceptionInterface $e) {
            $this->logger->error('EasyVista injoignable : {message}', ['message' => $e->getMessage(), 'path' => $path]);
            throw new EasyVistaException('EasyVista est injoignable pour le moment.', null, $e);
        }

        if ($status >= 400) {
            $body = $response->getContent(false);
            $error = json_decode($body, true);
            $detail = \is_array($error) ? (string) ($error['error'] ?? $error['message'] ?? $body) : $body;
            $this->logger->error('EasyVista {method} {path} : HTTP {status} {detail}', ['method' => $method, 'path' => $path, 'status' => $status, 'detail' => mb_substr($detail, 0, 500)]);
            $endpoint = $method.' /'.preg_replace('#/.*$#', '', ltrim($path, '/'));
            $message = match (true) {
                401 === $status => 'EasyVista a refusé l\'authentification du portail (identifiants ou jeton invalides).',
                // 403 : le compte est reconnu mais son profil n'autorise pas cet endpoint
                403 === $status => sprintf('Le profil du compte API n\'autorise pas %s (HTTP 403%s).', $endpoint, '' !== trim($detail) ? ' : '.mb_substr(trim($detail), 0, 120) : ''),
                404 === $status => sprintf('Élément introuvable dans EasyVista (%s%s).', $endpoint, '' !== trim($detail) ? ' : '.mb_substr(trim($detail), 0, 160) : ''),
                default => sprintf('EasyVista a renvoyé une erreur (%d) sur %s.', $status, $endpoint),
            };
            throw new EasyVistaException($message, $status);
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function decode(ResponseInterface $response): array
    {
        $content = $response->getContent(false);
        if ('' === trim($content)) {
            return [];
        }
        $data = json_decode($content, true);
        if (!\is_array($data)) {
            throw new EasyVistaException('Réponse EasyVista illisible.');
        }

        return $data;
    }

    /**
     * Lecture d'un champ, insensible à la casse, avec notation pointée pour les objets imbriqués.
     *
     * @param array<string, mixed> $record
     */
    private static function field(array $record, string $path): mixed
    {
        $value = $record;
        foreach (explode('.', $path) as $segment) {
            if (!\is_array($value)) {
                return null;
            }
            $found = null;
            foreach ($value as $k => $v) {
                if (0 === strcasecmp((string) $k, $segment)) {
                    $found = $v;
                    break;
                }
            }
            if (null === $found) {
                return null;
            }
            $value = $found;
        }

        return \is_array($value) ? null : $value;
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || '' === trim($value)) {
            return null;
        }
        foreach (['Y-m-d\TH:i:s.u\Z', 'Y-m-d\TH:i:s\Z', 'Y-m-d H:i:s', 'm/d/Y H:i:s', 'd/m/Y H:i:s'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));
            if (false !== $date) {
                return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            }
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private static function quote(string $value): string
    {
        return str_replace('"', '', $value);
    }
}
