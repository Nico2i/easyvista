<?php

namespace App\Tests\Questionnaire;

use App\Questionnaire\DemoQuestionnaireProvider;
use App\Questionnaire\QuestionnaireForm;
use App\Questionnaire\Visibility;
use PHPUnit\Framework\TestCase;

final class QuestionnaireFormTest extends TestCase
{
    public function testConditionsAreResolvedToQuestionIds(): void
    {
        $q = DemoQuestionnaireProvider::firewall()->question(94);

        self::assertSame(93, $q?->conditions[0]->questionId);
    }

    public function testVisibilityFollowsAnswers(): void
    {
        $qn = DemoQuestionnaireProvider::firewall();

        $visible = Visibility::compute($qn, ['93' => '1', '97' => '0']);
        self::assertFalse($visible[94]);
        self::assertFalse($visible[106]);
        self::assertTrue($visible[96]);

        $visible = Visibility::compute($qn, [93 => '2', 97 => '1', 104 => '1']);
        self::assertTrue($visible[94]);
        self::assertTrue($visible[106]);
        self::assertTrue($visible[105]);
        self::assertTrue($visible[113]);
        self::assertFalse($visible[107]);
    }

    public function testRequiredAndFormatErrorsOnlyForVisibleQuestions(): void
    {
        $result = QuestionnaireForm::handle(DemoQuestionnaireProvider::firewall(), [
            116 => '31/12/2026', 93 => '1', 94 => '', 218 => '',
        ]);

        self::assertSame('Date invalide.', $result['errors'][116]);
        self::assertSame('Réponse obligatoire.', $result['errors'][218]);
        self::assertArrayNotHasKey(94, $result['errors'], 'question masquée : pas de contrôle');
    }

    public function testHiddenQuestionsAreIgnoredAndKeepTheirDefaultWhenRedisplayed(): void
    {
        // Le navigateur n'envoie pas les champs masqués (désactivés)
        $result = QuestionnaireForm::handle(DemoQuestionnaireProvider::firewall(), [
            116 => '2026-12-15', 93 => '1', 97 => '1', 106 => '8080', 98 => '0', 218 => 'Paie',
        ]);

        self::assertSame([], $result['errors']);
        $answered = array_map(static fn ($a) => $a['question']->id, $result['answers']);
        self::assertContains(106, $answered);
        self::assertNotContains(107, $answered, 'https non coché : port https masqué');
        self::assertArrayNotHasKey(107, $result['values'], 'valeur par défaut (443) reprise au réaffichage');
    }

    public function testSummaryKeepsSectionsAndSubHeadings(): void
    {
        $qn = DemoQuestionnaireProvider::firewall();
        $result = QuestionnaireForm::handle($qn, [
            116 => '2026-12-15', 93 => '2', 94 => 'PC-214', 96 => 'api.prestataire.fr', 98 => '1', 107 => '443', 114 => '3', 218 => 'Paie',
        ]);
        $summary = QuestionnaireForm::summary($qn, $result['answers']);

        self::assertStringContainsString("— Dérogation Firewall\nDate de début : 15/12/2026", $summary);
        self::assertStringContainsString("[Acteur(s) interne(s) du dialogue]\nTous les ordinateurs sans restriction : Non\nQuels sont les ordinateurs concernés ? : PC-214", $summary);
        self::assertStringContainsString("[Acteur(s) externe(s) du dialogue]\nQuels sont les ordinateurs concernés ? : api.prestataire.fr", $summary);
        self::assertStringContainsString('Port https : 443', $summary);
        self::assertStringContainsString('Sens : Bidirectionnel', $summary);
        self::assertStringNotContainsString('protocole http ?', $summary, 'case non cochée omise');
        self::assertStringContainsString("— Justification\nJustification : Paie", $summary);
    }

    public function testResultFieldsByType(): void
    {
        $qn = DemoQuestionnaireProvider::firewall();
        $defaults = QuestionnaireForm::DEFAULT_RESULT_FIELDS;

        self::assertSame(['RESULT_DATE' => '2026-12-15 00:00:00'], QuestionnaireForm::resultFields($qn->question(116), '2026-12-15', $defaults));
        self::assertSame(['RESULT_BIT' => 1], QuestionnaireForm::resultFields($qn->question(97), '1', $defaults));
        self::assertSame(['RESULT' => 'Bidirectionnel', 'RESULT_STRING_FR' => 'Bidirectionnel'], QuestionnaireForm::resultFields($qn->question(114), '3', $defaults));
        self::assertSame(['RESULT_ORDER' => 3], QuestionnaireForm::resultFields($qn->question(114), '3', ['radio' => ['RESULT_ORDER']]), 'champs réglables');
    }
}
