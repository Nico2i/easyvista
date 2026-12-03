<?php

namespace App\Questionnaire;

use App\Questionnaire\Model\Condition;
use App\Questionnaire\Model\Question;
use App\Questionnaire\Model\Questionnaire;

/**
 * Évalue les conditions d'affichage avec les réponses saisies (même logique que public/js/calipso.js).
 * Une question dont dépend une question masquée est elle-même masquée : on calcule dans l'ordre d'affichage.
 */
final class Visibility
{
    public const SUPPORTED_OPERATORS = ['=', '==', '!=', '<>', 'checked', 'unchecked', 'notchecked', '>', '<', '>=', '<=', 'empty', 'notempty'];

    /**
     * @param array<int|string, mixed> $answers réponses brutes, par identifiant de question
     *
     * @return array<int, bool> question => visible
     */
    public static function compute(Questionnaire $questionnaire, array $answers): array
    {
        $visible = [];
        foreach ($questionnaire->questions() as $q) {
            $visible[$q->id] = self::isVisible($q, $answers, $visible);
        }

        return $visible;
    }

    /**
     * @param array<int|string, mixed> $answers
     * @param array<int, bool>         $visible visibilité des questions précédentes
     */
    public static function isVisible(Question $question, array $answers, array $visible = []): bool
    {
        if (!$question->conditions) {
            return true;
        }
        $result = null;
        $pending = 'AND';
        foreach ($question->conditions as $c) {
            $ok = self::test($c, $answers, $visible);
            $result = null === $result ? $ok : ('OR' === $pending ? ($result || $ok) : ($result && $ok));
            $pending = 'OR' === $c->separator ? 'OR' : 'AND';
        }

        return (bool) $result;
    }

    /**
     * @param array<int|string, mixed> $answers
     * @param array<int, bool>         $visible
     */
    private static function test(Condition $c, array $answers, array $visible): bool
    {
        // Question visée introuvable dans le questionnaire : on ne masque pas (prudence)
        if (null === $c->questionId) {
            return true;
        }
        if (false === ($visible[$c->questionId] ?? true)) {
            return false;
        }
        $value = $answers[$c->questionId] ?? '';
        $value = \is_array($value) ? implode(',', $value) : trim((string) $value);

        return match ($c->operator) {
            '=', '==' => $value === $c->value,
            '!=', '<>' => $value !== $c->value,
            'checked' => '1' === $value,
            'unchecked', 'notchecked' => '1' !== $value,
            '>' => is_numeric($value) && (float) $value > (float) $c->value,
            '<' => is_numeric($value) && (float) $value < (float) $c->value,
            '>=' => is_numeric($value) && (float) $value >= (float) $c->value,
            '<=' => is_numeric($value) && (float) $value <= (float) $c->value,
            'empty' => '' === $value,
            'notempty' => '' !== $value,
            // Opérateur inconnu : la question reste affichée
            default => true,
        };
    }
}
