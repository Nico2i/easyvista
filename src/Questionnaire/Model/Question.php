<?php

namespace App\Questionnaire\Model;

/**
 * Question d'un questionnaire EasyVista (SD_QUESTION + SD_QUESTION_QUESTION_LIST).
 *
 * Types EasyVista (VALUE_TYPE) : text, memo, int, float, date, datetime, list, radio, checkbox,
 * comment (texte affiché), system (séparateur), document, sql, grid.
 */
final class Question
{
    /** Types sans réponse (affichage seul) */
    public const DISPLAY_ONLY = ['comment', 'system'];

    /**
     * @param list<array{index: string, label: string}> $options     choix (list, radio)
     * @param list<Condition>                          $conditions  conditions d'affichage
     */
    public function __construct(
        public readonly int $id,
        public readonly string $guid,
        /** Libellé, HTML nettoyé (gras, italique, retours à la ligne) */
        public readonly string $label,
        public readonly string $type,
        public readonly bool $mandatory = false,
        public readonly bool $restSupported = true,
        public readonly array $options = [],
        /** Valeur par défaut (index pour list/radio, "1"/"0" pour checkbox) */
        public readonly string $default = '',
        public readonly array $conditions = [],
        public readonly int $order = 0,
    ) {
    }

    public function isDisplayOnly(): bool
    {
        return \in_array($this->type, self::DISPLAY_ONLY, true);
    }

    /** Le portail sait-il afficher ce type de question avec un champ adapté ? */
    public function isSupported(): bool
    {
        return \in_array($this->type, ['text', 'memo', 'int', 'float', 'date', 'datetime', 'list', 'radio', 'checkbox', 'comment', 'system', 'document'], true);
    }

    /** Libellé sans balises (récapitulatif, description de la demande). */
    public function plainLabel(): string
    {
        return trim(html_entity_decode(strip_tags($this->label), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
    }

    public function optionLabel(string $index): string
    {
        foreach ($this->options as $o) {
            if ($o['index'] === $index) {
                return $o['label'];
            }
        }

        return $index;
    }
}
