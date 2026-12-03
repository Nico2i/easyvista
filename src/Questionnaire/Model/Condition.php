<?php

namespace App\Questionnaire\Model;

/**
 * Condition d'affichage d'une question (colonne CONDITION de SD_QUESTION_QUESTION_LIST) :
 *   <conditions><condition><guid>{…}</guid><operator>=</operator><value>2</value><separator></separator></condition></conditions>
 * guid = QUESTION_GUID de la question dont dépend l'affichage. Pour une liste ou des boutons radio, value est l'index du choix.
 */
final class Condition
{
    public function __construct(
        /** QUESTION_GUID normalisé (majuscules, sans accolades) */
        public readonly string $guid,
        public readonly string $operator,
        public readonly string $value = '',
        /** Lien avec la condition suivante : AND (défaut) ou OR */
        public readonly string $separator = '',
        /** Identifiant de la question visée, une fois résolu dans le questionnaire */
        public readonly ?int $questionId = null,
    ) {
    }

    public function withQuestionId(?int $id): self
    {
        return new self($this->guid, $this->operator, $this->value, $this->separator, $id);
    }

    /** @return array{q: ?int, op: string, value: string, sep: string} pour le JavaScript */
    public function toArray(): array
    {
        return ['q' => $this->questionId, 'op' => $this->operator, 'value' => $this->value, 'sep' => $this->separator];
    }
}
