<?php

namespace App\Todo;

use App\EasyVista\EasyVistaClientInterface;
use App\EasyVista\Exception\EasyVistaException;
use App\Security\PortalUser;
use Psr\Log\LoggerInterface;

/**
 * Traitement d'une action depuis Calipso : approuver, refuser (approbations) ou terminer (actions).
 *
 * L'action est terminée par l'API (PUT /actions/{rfc_number}, documentation EasyVista « Terminer des actions en cours
 * d'un ticket ») : Calipso vérifie d'abord, dans la base EasyVista, qu'elle est toujours en attente et affectée à
 * l'agent (ou à l'un de ses groupes). Le corps envoyé vient des réglages (modèles JSON) :
 *  - corps_approbation (choice 1), corps_refus (choice 0 ; vide = refus impossible depuis Calipso), corps_fin_action ;
 *  - variables : {commentaire} (« Approuvé par NOM via Calipso : texte »), {texte} (texte seul), {agent},
 *    {employee_id}, {email}, {action_id}, {rfc} ;
 *  - end_action.action_id est toujours renseigné par Calipso : sans lui, EasyVista terminerait toutes les actions du ticket.
 */
class ActionProcessor
{
    public const APPROVE = 'approuver';
    public const REFUSE = 'refuser';
    public const FINISH = 'terminer';

    private const VERBS = [self::APPROVE => 'Approuvé', self::REFUSE => 'Refusé', self::FINISH => 'Terminé'];
    private const SETTINGS = [self::APPROVE => 'corps_approbation', self::REFUSE => 'corps_refus', self::FINISH => 'corps_fin_action'];

    /** @param array<string, mixed> $easyvistaOptions */
    public function __construct(
        private readonly ActionRepository $actions,
        private readonly EasyVistaClientInterface $easyVista,
        private readonly LoggerInterface $logger,
        private readonly array $easyvistaOptions,
    ) {
    }

    /** Le refus d'une approbation est-il possible depuis Calipso ? (modèle corps_refus renseigné) */
    public function canRefuse(): bool
    {
        return null !== $this->template(self::REFUSE);
    }

    /**
     * @return string message de confirmation
     *
     * @throws \InvalidArgumentException message affiché à l'agent
     * @throws EasyVistaException
     */
    public function process(PortalUser $user, string $actionId, string $decision, string $comment): string
    {
        $comment = trim($comment);
        $action = $this->actions->findFor($user->employee, $actionId);
        if (null === $action) {
            throw new \InvalidArgumentException('Cette action n\'est plus à traiter : elle a déjà été traitée ou ne vous est pas affectée.');
        }
        $allowed = $action->isApproval() ? [self::APPROVE, self::REFUSE] : [self::FINISH];
        if (!\in_array($decision, $allowed, true)) {
            throw new \InvalidArgumentException('Décision inconnue pour cette action.');
        }
        if (self::REFUSE === $decision && '' === $comment) {
            throw new \InvalidArgumentException('Indiquez le motif du refus : il est transmis au demandeur.');
        }
        if (mb_strlen($comment) > 4000) {
            throw new \InvalidArgumentException('Commentaire trop long (4000 caractères au plus).');
        }
        $template = $this->template($decision);
        if (null === $template) {
            throw new \InvalidArgumentException(self::REFUSE === $decision
                ? 'Le refus n\'est pas encore possible depuis Calipso (réglage « Corps du refus » à renseigner) : refusez dans EasyVista.'
                : 'Réglage « '.self::SETTINGS[$decision].' » invalide : action impossible.');
        }

        $employee = $user->employee;
        $text = sprintf('%s par %s via Calipso%s', self::VERBS[$decision], $employee->name, '' !== $comment ? ' : '.$comment : '.');
        $body = self::fill($template, [
            '{commentaire}' => $text,
            '{texte}' => $comment,
            '{agent}' => $employee->name,
            '{employee_id}' => $employee->id,
            '{email}' => $employee->email,
            '{action_id}' => $action->id,
            '{rfc}' => $action->rfc,
        ]);
        $body['end_action'] = (\is_array($body['end_action'] ?? null) ? $body['end_action'] : []);
        $body['end_action']['action_id'] = $action->id;

        $this->easyVista->finishAction($action->rfc, $body);
        $this->logger->notice('Action {id} ({kind}, {rfc}) : {decision} par {agent}', ['id' => $action->id, 'kind' => $action->kind, 'rfc' => $action->rfc, 'decision' => $decision, 'agent' => $employee->login]);

        return match ($decision) {
            self::APPROVE => sprintf('Demande %s approuvée.', $action->rfc),
            self::REFUSE => sprintf('Demande %s refusée.', $action->rfc),
            default => sprintf('Action « %s » (%s) terminée.', $action->label, $action->rfc),
        };
    }

    /** @return array<string, mixed>|null modèle JSON du réglage, null si vide ou invalide */
    private function template(string $decision): ?array
    {
        $raw = trim((string) ($this->easyvistaOptions[self::SETTINGS[$decision]] ?? ''));
        if ('' === $raw) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!\is_array($data) || [] === $data) {
            $this->logger->error('Réglage {key} : JSON invalide', ['key' => self::SETTINGS[$decision]]);

            return null;
        }

        return $data;
    }

    /**
     * Remplace les variables dans les textes du modèle (après décodage : pas de souci d'échappement JSON).
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $vars
     *
     * @return array<string, mixed>
     */
    private static function fill(array $data, array $vars): array
    {
        foreach ($data as $k => $v) {
            $data[$k] = match (true) {
                \is_array($v) => self::fill($v, $vars),
                \is_string($v) => strtr($v, $vars),
                default => $v,
            };
        }

        return $data;
    }
}
