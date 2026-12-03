<?php

namespace App\Questionnaire;

use App\Questionnaire\Model\Question;
use App\Questionnaire\Model\Questionnaire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Réponses saisies dans le formulaire d'un service : validation (visibilité, obligatoire, format),
 * récapitulatif lisible pour la description de la demande et valeurs à écrire dans EasyVista
 * (POST /questions-result/{demande}/{question}).
 */
final class QuestionnaireForm
{
    /**
     * Champs SD_QUESTION_RESULT renseignés pour chaque type (réglage easyvista « reponses_questionnaire »).
     * Le format de la valeur dépend du champ : RESULT_DATE (date), RESULT_NUMBER (nombre), RESULT_BIT (0/1),
     * RESULT / RESULT_STRING_xx (texte, libellé du choix).
     */
    public const DEFAULT_RESULT_FIELDS = [
        'text' => ['RESULT'], 'memo' => ['RESULT'], 'int' => ['RESULT_NUMBER'], 'float' => ['RESULT_NUMBER'],
        'date' => ['RESULT_DATE'], 'datetime' => ['RESULT_DATE'], 'checkbox' => ['RESULT_BIT'],
        'list' => ['RESULT', 'RESULT_STRING_FR'], 'radio' => ['RESULT', 'RESULT_STRING_FR'],
    ];

    /**
     * @param array<int|string, mixed>        $raw    contenu de « q » dans la requête
     * @param array<int|string, UploadedFile> $files  contenu de « qf » (questions de type document)
     *
     * @return array{errors: array<int, string>, answers: list<array{question: Question, value: string, display: string}>, files: list<array{question: Question, file: UploadedFile}>, values: array<int, string>}
     */
    public static function handle(Questionnaire $questionnaire, array $raw, array $files = []): array
    {
        // Valeurs envoyées. Une question masquée n'est pas envoyée (champ désactivé) : absente de $values,
        // elle retrouvera sa valeur par défaut si le formulaire est réaffiché.
        $values = [];
        foreach ($questionnaire->questions() as $q) {
            if ($q->isDisplayOnly() || !\array_key_exists($q->id, $raw)) {
                continue;
            }
            $v = $raw[$q->id];
            $values[$q->id] = \is_array($v) ? implode(', ', array_map('strval', $v)) : trim((string) $v);
        }
        $visible = Visibility::compute($questionnaire, $values);

        $errors = [];
        $answers = [];
        $uploads = [];
        foreach ($questionnaire->questions() as $q) {
            if ($q->isDisplayOnly() || !($visible[$q->id] ?? true)) {
                continue;
            }
            if ('document' === $q->type) {
                $file = $files[$q->id] ?? null;
                if ($file instanceof UploadedFile && \UPLOAD_ERR_NO_FILE !== $file->getError()) {
                    $uploads[] = ['question' => $q, 'file' => $file];
                } elseif ($q->mandatory) {
                    $errors[$q->id] = 'Joignez un fichier.';
                }
                continue;
            }

            $value = $values[$q->id] ?? ('checkbox' === $q->type ? '0' : '');
            if ('' === $value || ('checkbox' === $q->type && '0' === $value)) {
                if ($q->mandatory && 'checkbox' !== $q->type) {
                    $errors[$q->id] = 'Réponse obligatoire.';
                } elseif ($q->mandatory && 'checkbox' === $q->type) {
                    $errors[$q->id] = 'Cochez cette case pour continuer.';
                }
                if ('checkbox' === $q->type) {
                    $answers[] = ['question' => $q, 'value' => '0', 'display' => 'Non'];
                }
                continue;
            }

            $error = self::checkFormat($q, $value);
            if (null !== $error) {
                $errors[$q->id] = $error;
                continue;
            }
            $answers[] = ['question' => $q, 'value' => $value, 'display' => self::display($q, $value)];
        }

        return ['errors' => $errors, 'answers' => $answers, 'files' => $uploads, 'values' => $values];
    }

    /**
     * Récapitulatif pour la description de la demande : section par section, questions affichées et renseignées.
     *
     * @param list<array{question: Question, value: string, display: string}> $answers
     * @param list<array{question: Question, file: UploadedFile}>             $files
     */
    public static function summary(Questionnaire $questionnaire, array $answers, array $files = []): string
    {
        $byQuestion = [];
        foreach ($answers as $a) {
            // Case non cochée : sans intérêt dans le récapitulatif
            if ('checkbox' === $a['question']->type && '0' === $a['value']) {
                continue;
            }
            $byQuestion[$a['question']->id] = $a['display'];
        }
        foreach ($files as $f) {
            $byQuestion[$f['question']->id] = 'pièce jointe « '.$f['file']->getClientOriginalName().' »';
        }

        $lines = [];
        foreach ($questionnaire->sections as $section) {
            $sectionLines = [];
            // Titres intermédiaires (questions « comment ») repris s'ils sont suivis de réponses :
            // ils distinguent par exemple « acteurs internes » et « acteurs externes »
            $heading = null;
            foreach ($section['questions'] as $q) {
                if ('comment' === $q->type) {
                    $heading = $q->plainLabel();
                    continue;
                }
                if (isset($byQuestion[$q->id])) {
                    if (null !== $heading && '' !== $heading) {
                        $sectionLines[] = '['.$heading.']';
                        $heading = null;
                    }
                    $sectionLines[] = $q->plainLabel().' : '.$byQuestion[$q->id];
                }
            }
            if ($sectionLines) {
                $lines[] = '— '.('' !== $section['title'] ? $section['title'] : 'Questionnaire');
                array_push($lines, ...$sectionLines);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Champs SD_QUESTION_RESULT à envoyer pour une réponse.
     *
     * @param array<string, list<string>> $fieldsByType
     *
     * @return array<string, scalar>
     */
    public static function resultFields(Question $q, string $value, array $fieldsByType): array
    {
        $fields = $fieldsByType[$q->type] ?? self::DEFAULT_RESULT_FIELDS[$q->type] ?? ['RESULT'];
        $out = [];
        foreach ($fields as $field) {
            $field = strtoupper(trim((string) $field));
            $out[$field] = match (true) {
                'RESULT_DATE' === $field => self::isoDate($q, $value),
                'RESULT_NUMBER' === $field => (float) str_replace(',', '.', $value),
                'RESULT_BIT' === $field => '1' === $value ? 1 : 0,
                'RESULT_ORDER' === $field => (int) $value,
                default => self::display($q, $value),
            };
        }

        return $out;
    }

    private static function checkFormat(Question $q, string $value): ?string
    {
        return match ($q->type) {
            'int' => preg_match('/^-?\d+$/', $value) ? null : 'Nombre entier attendu.',
            'float' => is_numeric(str_replace(',', '.', $value)) ? null : 'Nombre attendu.',
            'date' => false !== \DateTimeImmutable::createFromFormat('!Y-m-d', $value) ? null : 'Date invalide.',
            'datetime' => false !== \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value) ? null : 'Date et heure invalides.',
            'list', 'radio' => \in_array($value, array_column($q->options, 'index'), true) ? null : 'Choix invalide.',
            'memo', 'text' => mb_strlen($value) > 4000 ? 'Texte trop long (4 000 caractères au plus).' : null,
            default => null,
        };
    }

    private static function display(Question $q, string $value): string
    {
        return match ($q->type) {
            'checkbox' => '1' === $value ? 'Oui' : 'Non',
            'list', 'radio' => $q->optionLabel($value),
            'date' => ($d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value)) ? $d->format('d/m/Y') : $value,
            'datetime' => ($d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value)) ? $d->format('d/m/Y H:i') : $value,
            default => $value,
        };
    }

    private static function isoDate(Question $q, string $value): string
    {
        $d = 'datetime' === $q->type
            ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value)
            : \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d ? $d->format('Y-m-d H:i:s') : $value;
    }
}
