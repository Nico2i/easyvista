<?php

namespace App\Questionnaire\Model;

/** Questionnaire d'un service : ses sections (questionnaires EasyVista enchaînés) et leurs questions. */
final class Questionnaire
{
    /** @param list<array{id: int, title: string, questions: list<Question>}> $sections */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly array $sections,
    ) {
    }

    /** @return list<Question> */
    public function questions(): array
    {
        return array_merge(...array_map(static fn (array $s) => $s['questions'], $this->sections ?: [['questions' => []]]));
    }

    public function question(int $id): ?Question
    {
        foreach ($this->questions() as $q) {
            if ($q->id === $id) {
                return $q;
            }
        }

        return null;
    }

    /** Questions qui attendent une réponse (hors textes et séparateurs). */
    public function hasAnswerableQuestions(): bool
    {
        foreach ($this->questions() as $q) {
            if (!$q->isDisplayOnly()) {
                return true;
            }
        }

        return false;
    }
}
