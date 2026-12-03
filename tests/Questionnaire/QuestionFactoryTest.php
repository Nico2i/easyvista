<?php

namespace App\Tests\Questionnaire;

use App\Questionnaire\QuestionFactory;
use PHPUnit\Framework\TestCase;

/** Lignes réelles de SD_QUESTION / SD_QUESTION_QUESTION_LIST (questionnaire « Dérogation Firewall »). */
final class QuestionFactoryTest extends TestCase
{
    public function testListWithDefaultSelectedOption(): void
    {
        $q = QuestionFactory::fromRow([
            'QUESTION_ID' => 93, 'QUESTION_FR' => 'Tous les ordinateurs sans restriction', 'VALUE_TYPE' => 'list', 'IS_REST_SUPPORTED' => 0, 'MANDATORY' => 0, 'DISPLAY_ORDER' => 5,
            'VALUE_LIST' => '<MEMO_XML><list data-type="static" selected-type="static" display-item-label="true"><string index="1" selected="true"><EN><![CDATA[[Oui]]]></EN><FR><![CDATA[Oui]]></FR><GE><![CDATA[[Oui]]]></GE><IT><![CDATA[[Oui]]]></IT><PO><![CDATA[[Oui]]]></PO><SP><![CDATA[[Oui]]]></SP><default><![CDATA[Oui]]></default></string><string index="2"><EN><![CDATA[[Non]]]></EN><FR><![CDATA[Non]]></FR><GE><![CDATA[[Non]]]></GE><IT><![CDATA[[Non]]]></IT><PO><![CDATA[[Non]]]></PO><SP><![CDATA[[Non]]]></SP><default><![CDATA[Non]]></default></string></list></MEMO_XML>',
        ]);

        self::assertSame([['index' => '1', 'label' => 'Oui'], ['index' => '2', 'label' => 'Non']], $q->options);
        self::assertSame('1', $q->default);
        self::assertFalse($q->restSupported);
        self::assertSame('Non', $q->optionLabel('2'));
    }

    public function testRadioTakesFrenchLabelsAndHasNoDefault(): void
    {
        $q = QuestionFactory::fromRow([
            'QUESTION_ID' => 114, 'QUESTION_FR' => 'Sens', 'VALUE_TYPE' => 'radio',
            'VALUE_LIST' => '<MEMO_XML><radio data-type="static" selected-type="none" display-item-label="true"><string index="1"><EN><![CDATA[[Interne vers externe]]]></EN><FR><![CDATA[Interne vers externe]]></FR><default><![CDATA[[Interne vers externe]]]></default></string><string index="2"><FR><![CDATA[Externe vers interne]]></FR></string><string index="3"><FR><![CDATA[Bidirectionnel]]></FR></string></radio></MEMO_XML>',
        ]);

        self::assertSame(['Interne vers externe', 'Externe vers interne', 'Bidirectionnel'], array_column($q->options, 'label'));
        self::assertSame('', $q->default);
    }

    public function testTextDefaultCheckboxCommentAndSystem(): void
    {
        $port = QuestionFactory::fromRow(['QUESTION_ID' => 106, 'QUESTION_FR' => 'Port http', 'VALUE_TYPE' => 'text',
            'VALUE_LIST' => '<MEMO_XML><text data-type="static"><string><EN><![CDATA[[80]]]></EN><FR><![CDATA[80]]></FR><default><![CDATA[80]]></default></string></text></MEMO_XML>']);
        self::assertSame('80', $port->default);

        $box = QuestionFactory::fromRow(['QUESTION_ID' => 97, 'QUESTION_FR' => 'Autoriser protocole http ?', 'VALUE_TYPE' => 'checkbox',
            'VALUE_LIST' => '<MEMO_XML><checkbox data-type="static"><string>0</string></checkbox></MEMO_XML>']);
        self::assertSame('0', $box->default);

        $title = QuestionFactory::fromRow(['QUESTION_ID' => 92, 'QUESTION_FR' => '<strong>Acteur(s) interne(s) du dialogue</strong>', 'VALUE_TYPE' => 'comment',
            'VALUE_LIST' => '<MEMO_XML><comment data-type="static"><string><EN><![CDATA[[<strong>Premier acteur du dialogue</strong>]]]></EN><FR><![CDATA[<strong>Acteur(s) interne(s) du dialogue</strong>]]></FR></string></comment></MEMO_XML>']);
        self::assertTrue($title->isDisplayOnly());
        self::assertSame('<strong>Acteur(s) interne(s) du dialogue</strong>', $title->label);
        self::assertSame('Acteur(s) interne(s) du dialogue', $title->plainLabel());

        $hr = QuestionFactory::fromRow(['QUESTION_ID' => 1, 'QUESTION_FR' => 'Ligne de séparation horizontale', 'VALUE_TYPE' => 'system', 'VALUE_LIST' => '<hr>']);
        self::assertTrue($hr->isDisplayOnly());
    }

    public function testConditionIsParsedAndGuidNormalized(): void
    {
        $q = QuestionFactory::fromRow(['QUESTION_ID' => 94, 'QUESTION_FR' => '<span style="color: #000000;">Quels sont les ordinateurs concernés ?</span>', 'VALUE_TYPE' => 'text',
            'CONDITION' => '<conditions><condition><guid>{593E964B-D5C8-4F01-ABA0-2C5EF326C426}</guid><operator>=</operator><value>2</value><separator></separator></condition></conditions>']);

        self::assertCount(1, $q->conditions);
        self::assertSame('593E964B-D5C8-4F01-ABA0-2C5EF326C426', $q->conditions[0]->guid);
        self::assertSame('=', $q->conditions[0]->operator);
        self::assertSame('2', $q->conditions[0]->value);
        self::assertSame('Quels sont les ordinateurs concernés ?', $q->label, 'span et style retirés');
    }

    public function testCleanHtmlKeepsWordEndings(): void
    {
        self::assertSame('Numéro de serveur', QuestionFactory::cleanHtml('<p>Numéro de serveur</p>'));
        self::assertSame('<strong>Lecteur</strong>', QuestionFactory::cleanHtml('<strong style="x">Lecteur</strong><br>'));
        self::assertSame('Texte', QuestionFactory::cleanHtml('Texte<script>alert(1)</script>'));
    }

    public function testInvalidXmlDoesNotBreak(): void
    {
        $q = QuestionFactory::fromRow(['QUESTION_ID' => 5, 'QUESTION_FR' => 'Q', 'VALUE_TYPE' => 'list', 'VALUE_LIST' => '<MEMO_XML><list>', 'CONDITION' => '<conditions>']);

        self::assertSame([], $q->options);
        self::assertSame([], $q->conditions);
    }
}
