<?php

namespace App\Questionnaire;

use App\Catalog\Model\ServiceItem;
use App\EasyVista\EasyVistaDatabase;
use App\Questionnaire\Model\Condition;
use App\Questionnaire\Model\Question;
use App\Questionnaire\Model\Questionnaire;
use Doctrine\DBAL\ArrayParameterType;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Lit le questionnaire d'un service dans la base EasyVista (lecture seule).
 *
 * Service (SD_CATALOG) → questionnaire, par ordre de priorité :
 *   1. questionnaire propre au service (SD_QUESTION_LIST_OVERLOAD) ;
 *   2. questionnaire du workflow pour ce service (SD_WORKFLOW_QUESTIONNAIRE) ;
 *   3. questionnaire du workflow (SD_WORKFLOW.QUESTION_LIST_ID via SD_CATALOG.WORKFLOW_ID).
 * Les questionnaires enchaînés (SD_QUESTION_LIST_LINKS, par RANK) forment les sections suivantes.
 * Questions : SD_QUESTION_QUESTION_LIST (ordre, obligatoire, condition) + SD_QUESTION (libellé, type, MEMO_XML).
 */
class DatabaseQuestionnaireProvider implements QuestionnaireProviderInterface
{
    private const TTL = 600;
    private const MAX_DEPTH = 3;

    public function __construct(
        private readonly EasyVistaDatabase $db,
        private readonly LoggerInterface $logger,
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
    }

    public function source(): string
    {
        return 'base EasyVista';
    }

    public function forService(ServiceItem $service): ?Questionnaire
    {
        $item = $this->cache?->getItem('calipso_questionnaire_'.md5($service->code.'|'.$service->title));
        if ($item && $item->isHit()) {
            return $item->get() ?: null;
        }
        try {
            $questionnaire = $this->load($service);
        } catch (\Throwable $e) {
            // Base injoignable : formulaire générique, sans bloquer l'agent (et sans mettre en cache)
            $this->logger->error('Questionnaire de « {service} » illisible : {message}', ['service' => $service->title, 'message' => $e->getMessage()]);

            return null;
        }
        if ($item && $this->cache) {
            $this->cache->save($item->set($questionnaire ?? false)->expiresAfter(self::TTL));
        }

        return $questionnaire;
    }

    /**
     * Questionnaires candidats d'un service (diagnostic : calipso:easyvista:check).
     *
     * @return array{catalog_id: ?int, overload: ?int, workflow_service: ?int, workflow: ?int, chosen: ?int}
     */
    public function candidates(ServiceItem $service): array
    {
        $c = $this->db->connection();
        $qb = $c->createQueryBuilder()
            ->select('c.SD_CATALOG_ID', 'o.QUESTION_LIST_ID AS QL_OVERLOAD', 'wq.QUESTION_LIST_ID AS QL_WORKFLOW_SERVICE', 'w.QUESTION_LIST_ID AS QL_WORKFLOW')
            ->from($this->db->table('SD_CATALOG'), 'c')
            ->leftJoin('c', $this->db->table('SD_QUESTION_LIST_OVERLOAD'), 'o', 'o.SD_CATALOG_ID = c.SD_CATALOG_ID')
            ->leftJoin('c', $this->db->table('SD_WORKFLOW_QUESTIONNAIRE'), 'wq', 'wq.SD_CATALOG_ID = c.SD_CATALOG_ID AND wq.WORKFLOW_ID = c.WORKFLOW_ID')
            ->leftJoin('c', $this->db->table('SD_WORKFLOW'), 'w', 'w.WORKFLOW_ID = c.WORKFLOW_ID')
            ->orderBy('c.SD_CATALOG_ID', 'DESC')
            ->setMaxResults(1);
        if (null !== $service->code && '' !== $service->code) {
            $qb->where('c.CODE = :code')->setParameter('code', $service->code);
        } else {
            $qb->where('c.TITLE_FR = :title')->setParameter('title', $service->title);
        }
        $row = $qb->fetchAssociative();
        if (false === $row) {
            return ['catalog_id' => null, 'overload' => null, 'workflow_service' => null, 'workflow' => null, 'chosen' => null];
        }
        $row = array_change_key_case($row, \CASE_UPPER);
        $int = static fn ($v) => null === $v || '' === $v ? null : (int) $v;
        $o = $int($row['QL_OVERLOAD']);
        $wq = $int($row['QL_WORKFLOW_SERVICE']);
        $w = $int($row['QL_WORKFLOW']);

        return ['catalog_id' => (int) $row['SD_CATALOG_ID'], 'overload' => $o, 'workflow_service' => $wq, 'workflow' => $w, 'chosen' => $o ?? $wq ?? $w];
    }

    private function load(ServiceItem $service): ?Questionnaire
    {
        $root = $this->candidates($service)['chosen'];
        if (null === $root) {
            return null;
        }

        // Sections : le questionnaire principal puis ses questionnaires enchaînés
        $lists = $this->listInfo([$root]);
        $order = [$root];
        $this->collectChildren($root, $order, $lists, 1);
        $questions = $this->questions($order);

        $sections = [];
        foreach ($order as $listId) {
            if (!empty($questions[$listId])) {
                $sections[] = ['id' => $listId, 'title' => $lists[$listId] ?? '', 'questions' => $questions[$listId]];
            }
        }
        if (!$sections) {
            return null;
        }

        return new Questionnaire($root, $lists[$root] ?? '', $this->resolveConditions($sections));
    }

    /**
     * @param list<int>          $order
     * @param array<int, string> $lists
     */
    private function collectChildren(int $parent, array &$order, array &$lists, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        $rows = $this->db->connection()->createQueryBuilder()
            ->select('l.CHILD_QUESTION_LIST_ID', 'l.RANK')
            ->from($this->db->table('SD_QUESTION_LIST_LINKS'), 'l')
            ->where('l.PARENT_QUESTION_LIST_ID = :parent')
            ->setParameter('parent', $parent)
            ->orderBy('l.RANK', 'ASC')
            ->fetchAllAssociative();
        $children = array_values(array_filter(array_map(static fn ($r) => (int) array_change_key_case($r, \CASE_UPPER)['CHILD_QUESTION_LIST_ID'], $rows), static fn ($id) => !\in_array($id, $order, true)));
        if (!$children) {
            return;
        }
        $lists += $this->listInfo($children);
        foreach ($children as $child) {
            $order[] = $child;
            $this->collectChildren($child, $order, $lists, $depth + 1);
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string> titre de chaque questionnaire
     */
    private function listInfo(array $ids): array
    {
        $rows = $this->db->connection()->createQueryBuilder()
            ->select('ql.QUESTION_LIST_ID', 'ql.QUESTION_LIST_FR', 'ql.CAPTION_FR')
            ->from($this->db->table('SD_QUESTION_LIST'), 'ql')
            ->where('ql.QUESTION_LIST_ID IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
            ->fetchAllAssociative();
        $titles = [];
        foreach ($rows as $r) {
            $r = array_change_key_case($r, \CASE_UPPER);
            $titles[(int) $r['QUESTION_LIST_ID']] = trim(strip_tags((string) ($r['CAPTION_FR'] ?: $r['QUESTION_LIST_FR'])));
        }

        return $titles;
    }

    /**
     * @param list<int> $listIds
     *
     * @return array<int, list<Question>> questions par questionnaire, dans l'ordre d'affichage
     */
    private function questions(array $listIds): array
    {
        $rows = $this->db->connection()->createQueryBuilder()
            ->select('qql.QUESTION_LIST_ID', 'qql.DISPLAY_ORDER', 'qql.MANDATORY', 'qql.CONDITION', 'qql.DISABLED',
                'q.QUESTION_ID', 'q.QUESTION_GUID', 'q.QUESTION_FR', 'q.VALUE_TYPE', 'q.VALUE_LIST', 'q.IS_REST_SUPPORTED')
            ->from($this->db->table('SD_QUESTION_QUESTION_LIST'), 'qql')
            ->innerJoin('qql', $this->db->table('SD_QUESTION'), 'q', 'q.QUESTION_ID = qql.QUESTION_ID')
            ->where('qql.QUESTION_LIST_ID IN (:ids)')
            ->setParameter('ids', $listIds, ArrayParameterType::INTEGER)
            ->orderBy('qql.DISPLAY_ORDER', 'ASC')
            ->fetchAllAssociative();

        $byList = [];
        foreach ($rows as $r) {
            $r = array_change_key_case($r, \CASE_UPPER);
            if ((bool) ($r['DISABLED'] ?? false)) {
                continue;
            }
            $byList[(int) $r['QUESTION_LIST_ID']][] = QuestionFactory::fromRow($r);
        }

        return $byList;
    }

    /**
     * Les conditions désignent une question par son GUID : on y associe son identifiant.
     *
     * @param list<array{id: int, title: string, questions: list<Question>}> $sections
     *
     * @return list<array{id: int, title: string, questions: list<Question>}>
     */
    public static function resolveConditions(array $sections): array
    {
        $byGuid = [];
        foreach ($sections as $s) {
            foreach ($s['questions'] as $q) {
                if ('' !== $q->guid) {
                    $byGuid[$q->guid] = $q->id;
                }
            }
        }
        foreach ($sections as &$s) {
            $s['questions'] = array_map(static fn (Question $q) => $q->conditions ? new Question(
                $q->id, $q->guid, $q->label, $q->type, $q->mandatory, $q->restSupported, $q->options, $q->default,
                array_map(static fn (Condition $c) => $c->withQuestionId($byGuid[$c->guid] ?? null), $q->conditions),
                $q->order,
            ) : $q, $s['questions']);
        }
        unset($s);

        return $sections;
    }
}
