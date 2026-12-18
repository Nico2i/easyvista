<?php

namespace App\Todo;

use App\EasyVista\Dto\Employee;
use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\EasyVistaDatabase;
use App\EasyVista\MockEasyVistaClient;
use App\Text\TextNormalizer;
use Psr\Log\LoggerInterface;

/**
 * Actions EasyVista en attente que l'agent peut traiter, lues dans la base EasyVista (lecture seule) :
 *  - actions non terminées (AM_ACTION.END_DATE_UT vide) d'une demande ou d'un incident en cours ;
 *  - affectées à l'agent (DONE_BY_ID) ou, sans intervenant désigné, à l'un de ses groupes (AM_EMPLGROUP) ;
 *  - approbation quand le type ou le libellé de l'action correspond au réglage types_actions.validation.
 *
 * L'API REST n'expose pas ces listes simplement (GET /actions ne filtre pas par groupe de l'agent).
 * Sans base EasyVista : données de démonstration en mode mock, rien sinon.
 */
class ActionRepository
{
    private const MAX = 300;

    /** @param array<string, mixed> $easyvistaOptions */
    public function __construct(
        private readonly EasyVistaDatabase $db,
        private readonly EasyVistaClientInterface $easyVista,
        private readonly LoggerInterface $logger,
        private readonly array $easyvistaOptions,
    ) {
    }

    /** La liste des actions peut-elle être lue ? */
    public function isAvailable(): bool
    {
        return $this->db->isConfigured() || $this->easyVista->isMock();
    }

    /**
     * @return list<PendingAction> les plus anciennes d'abord
     *
     * @throws \RuntimeException base illisible
     */
    public function pendingFor(Employee $employee): array
    {
        if (!$this->db->isConfigured()) {
            return $this->easyVista->isMock() ? $this->demo() : [];
        }
        if ('' === $employee->id) {
            return [];
        }
        try {
            return array_map(fn (array $r) => $this->hydrate($r, $employee), $this->rows($employee->id));
        } catch (\Throwable $e) {
            $this->logger->error('Actions en attente illisibles en base : {message}', ['message' => $e->getMessage()]);
            throw new \RuntimeException('Les actions à traiter sont illisibles pour le moment.', 0, $e);
        }
    }

    /** Action en attente que cet agent peut traiter (null : terminée, inconnue ou affectée à quelqu'un d'autre). */
    public function findFor(Employee $employee, string $actionId): ?PendingAction
    {
        if (!$this->db->isConfigured()) {
            foreach ($this->easyVista->isMock() ? $this->demo() : [] as $a) {
                if ($a->id === $actionId) {
                    return $a;
                }
            }

            return null;
        }
        if ('' === $employee->id || !ctype_digit($actionId)) {
            return null;
        }
        $rows = $this->rows($employee->id, $actionId);

        return [] !== $rows ? $this->hydrate($rows[0], $employee) : null;
    }

    /** L'agent a-t-il une action en attente sur cette demande ? (droit de la consulter) */
    public function hasPendingOn(Employee $employee, string $rfc): bool
    {
        try {
            foreach ($this->pendingFor($employee) as $a) {
                if (0 === strcasecmp($a->rfc, $rfc)) {
                    return true;
                }
            }
        } catch (\RuntimeException) {
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $employeeId, ?string $actionId = null): array
    {
        $lang = strtoupper((string) ($this->easyvistaOptions['langue'] ?? 'fr')) ?: 'FR';
        $lang = 1 === preg_match('/^[A-Z]{2}$/', $lang) ? $lang : 'FR';
        $t = fn (string $table) => $this->db->table($table);
        $qb = $this->db->connection()->createQueryBuilder()
            ->select(
                'a.ACTION_ID', 'a.DONE_BY_ID', 'a.ACTION_LABEL_'.$lang.' AS LABEL', 'a.E_ACTION_TO_DO AS TO_DO', 'a.DESCRIPTION AS ACTION_TEXT',
                'a.CREATION_DATE_UT', 'a.MAX_INTERVENTION_DATE_UT', 'ty.NAME_'.$lang.' AS TYPE_NAME', 'r.RFC_NUMBER', 'r.COMMENT AS REQUEST_TEXT',
                'c.TITLE_'.$lang.' AS TITLE', 'e.LAST_NAME AS RECIPIENT', 'g.GROUP_'.$lang.' AS GROUP_NAME',
            )
            ->from($t('AM_ACTION'), 'a')
            ->innerJoin('a', $t('SD_REQUEST'), 'r', 'r.REQUEST_ID = a.REQUEST_ID')
            ->leftJoin('a', $t('AM_ACTION_TYPE'), 'ty', 'ty.ACTION_TYPE_ID = a.ACTION_TYPE_ID')
            ->leftJoin('r', $t('SD_CATALOG'), 'c', 'c.SD_CATALOG_ID = r.SD_CATALOG_ID')
            ->leftJoin('r', $t('AM_EMPLOYEE'), 'e', 'e.EMPLOYEE_ID = r.RECIPIENT_ID')
            ->leftJoin('a', $t('AM_GROUP'), 'g', 'g.GROUP_ID = a.GROUP_ID')
            ->where('a.END_DATE_UT IS NULL')
            ->andWhere('r.END_DATE_UT IS NULL')
            ->andWhere(sprintf('a.DONE_BY_ID = :me OR (a.DONE_BY_ID IS NULL AND a.GROUP_ID IN (SELECT eg.GROUP_ID FROM %s eg WHERE eg.EMPLOYEE_ID = :me))', $t('AM_EMPLGROUP')))
            ->setParameter('me', $employeeId)
            ->orderBy('a.CREATION_DATE_UT', 'ASC')
            ->addOrderBy('a.ACTION_ID', 'ASC')
            ->setMaxResults(self::MAX);
        if (null !== $actionId) {
            $qb->andWhere('a.ACTION_ID = :action')->setParameter('action', $actionId);
        }

        return array_map(static fn (array $r) => array_change_key_case($r, \CASE_UPPER), $qb->fetchAllAssociative());
    }

    /** @param array<string, mixed> $r */
    private function hydrate(array $r, Employee $employee): PendingAction
    {
        $label = self::text($r['LABEL'] ?? '');
        $type = self::text($r['TYPE_NAME'] ?? '');
        $kind = match (true) {
            $this->isApproval($type.' '.$label) => PendingAction::APPROVAL,
            (string) ($r['DONE_BY_ID'] ?? '') === $employee->id => PendingAction::MINE,
            default => PendingAction::GROUP,
        };
        $toDo = self::text($r['TO_DO'] ?? '');

        return new PendingAction(
            (string) $r['ACTION_ID'],
            $kind,
            '' !== $label ? $label : $type,
            $type,
            trim((string) ($r['RFC_NUMBER'] ?? '')),
            self::text($r['TITLE'] ?? ''),
            self::text($r['RECIPIENT'] ?? ''),
            self::text($r['GROUP_NAME'] ?? ''),
            self::date($r['CREATION_DATE_UT'] ?? null),
            self::date($r['MAX_INTERVENTION_DATE_UT'] ?? null),
            '' !== $toDo ? $toDo : self::text($r['ACTION_TEXT'] ?? ''),
            self::text($r['REQUEST_TEXT'] ?? ''),
        );
    }

    private function isApproval(string $text): bool
    {
        $pattern = (string) (((array) ($this->easyvistaOptions['types_actions'] ?? []))['validation'] ?? 'valid|approb');

        return '' !== $pattern && 1 === preg_match('/'.$pattern.'/', TextNormalizer::norm($text));
    }

    /** Texte EasyVista (souvent du HTML) en texte brut */
    private static function text(mixed $v): string
    {
        $v = (string) $v;
        $v = preg_replace('#<br\s*/?>|</p>|</div>|</li>#i', "\n", $v) ?? $v;
        $v = html_entity_decode(strip_tags($v), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $v = preg_replace("/[ \t\x{00A0}]+/u", ' ', $v) ?? $v;

        return trim(preg_replace("/\n\s*\n+/", "\n\n", $v) ?? $v);
    }

    private static function date(mixed $v): ?\DateTimeImmutable
    {
        if (null === $v || '' === (string) $v) {
            return null;
        }
        try {
            return new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /** @return list<PendingAction> */
    private function demo(): array
    {
        $done = $this->easyVista instanceof MockEasyVistaClient ? $this->easyVista->finishedActions() : [];
        $d = static fn (string $s) => new \DateTimeImmutable($s);
        $all = [
            new PendingAction('9001', PendingAction::APPROVAL, 'Validation hiérarchique', 'Validation', 'S261103_000101', 'Demander le référencement d\'un nouvel espace GECO', 'MARTIN Claire', '', $d('-2 days'), $d('+3 days'),
                'Valider la création de l\'espace GECO demandée par un agent de votre service.', "Création d'un espace GECO pour le projet « Archives numériques 2027 ».\nMembres : 6 agents du pôle usages."),
            new PendingAction('9002', PendingAction::APPROVAL, 'Validation hiérarchique', 'Validation', 'S261102_000052', 'Demander le référencement d\'un nouvel espace GECO', 'LE GALL Yann', '', $d('-1 day'), $d('+4 days'),
                'Valider la création de l\'espace GECO.', "Espace GECO pour la commission permanente du 12 décembre.\nAccès en lecture pour le secrétariat des élus."),
            new PendingAction('9003', PendingAction::MINE, 'Installer le certificat sur le serveur', 'Intervention', 'S261028_000033', 'Demander un certificat serveur SSL RGS', 'AGENT Démo', 'DSN - Systèmes', $d('-5 days'), $d('-1 day'),
                'Déposer le certificat renouvelé et redémarrer le service web.', 'Renouvellement du certificat du portail des aides (expire le 15/12/2026).'),
            new PendingAction('9004', PendingAction::GROUP, 'Ouvrir le flux sur le pare-feu', 'Intervention', 'S260922_000059', 'Demander une dérogation Firewall', 'AGENT Démo', 'DSN - Cybersécurité et protection des données', $d('-8 days'), $d('+2 days'),
                'Ouvrir le flux HTTPS sortant demandé, après analyse.', "Ouverture du flux HTTPS sortant vers l'API du prestataire de paie."),
        ];

        return array_values(array_filter($all, static fn (PendingAction $a) => !isset($done[$a->id])));
    }
}
