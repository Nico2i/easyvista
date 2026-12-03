<?php

namespace App\Questionnaire;

use App\Catalog\Model\ServiceItem;
use App\Questionnaire\Model\Questionnaire;

/**
 * Mode démonstration (EASYVISTA_MODE=mock, sans base EasyVista) : questionnaire de la
 * « Demande de dérogation Firewall », recopié de la structure réelle (SD_QUESTION…), pour montrer
 * le formulaire dynamique. Les autres services gardent le formulaire générique.
 */
class DemoQuestionnaireProvider implements QuestionnaireProviderInterface
{
    public const SERVICE = 'Demander une dérogation Firewall';

    private const GUID = [
        93 => '593E964B-D5C8-4F01-ABA0-2C5EF326C426', 97 => '4F94D2DC-8C46-4C6D-A51F-4187C7941842',
        98 => 'FDC24AC3-8BE6-4516-B941-A2B7303314A9', 99 => 'DA696E0D-B2A3-4C5C-AD9C-890159BD31CC',
        101 => 'EED91D59-DCCB-4E01-9327-012AA00B01E3', 102 => '2122909E-5047-436E-A7C4-B8EBC1FB4E01',
        103 => '609F5508-B586-4B61-8A18-EFAAA1325663', 104 => '54E210F9-AB45-423C-815D-353CFC24D6B0',
    ];

    public function source(): string
    {
        return 'démonstration';
    }

    public function forService(ServiceItem $service): ?Questionnaire
    {
        return self::SERVICE === $service->title ? self::firewall() : null;
    }

    public static function firewall(): Questionnaire
    {
        $text = static fn (string $default = '') => '<MEMO_XML><text data-type="static"><string><FR><![CDATA['.$default.']]></FR><default><![CDATA['.$default.']]></default></string></text></MEMO_XML>';
        $comment = static fn (string $html) => '<MEMO_XML><comment data-type="static"><string><FR><![CDATA['.$html.']]></FR></string></comment></MEMO_XML>';
        $checkbox = '<MEMO_XML><checkbox data-type="static"><string>0</string></checkbox></MEMO_XML>';
        $checked = static fn (int $q) => '<conditions><condition><guid>{'.self::GUID[$q].'}</guid><operator>checked</operator><value></value><separator></separator></condition></conditions>';
        $option = static fn (int $i, string $l, bool $sel = false) => '<string index="'.$i.'"'.($sel ? ' selected="true"' : '').'><FR><![CDATA['.$l.']]></FR><default><![CDATA['.$l.']]></default></string>';

        $rows = [
            [1, 1, 116, 'Date de début', 'date', '<MEMO_XML><date data-type="static"></date></MEMO_XML>', 1, null],
            [2, 0, 117, 'Date de fin', 'date', '<MEMO_XML><date data-type="static"></date></MEMO_XML>', 1, null],
            [3, 0, 1, 'Ligne de séparation horizontale', 'system', '<hr>', 1, null],
            [4, 0, 92, '<strong>Acteur(s) interne(s) du dialogue</strong>', 'comment', $comment('<strong>Acteur(s) interne(s) du dialogue</strong>'), 1, null],
            [5, 0, 93, 'Tous les ordinateurs sans restriction', 'list', '<MEMO_XML><list data-type="static">'.$option(1, 'Oui', true).$option(2, 'Non').'</list></MEMO_XML>', 0, null],
            [6, 0, 94, '<span style="color: #000000;">Quels sont les ordinateurs concernés ?</span>', 'text', $text(), 1,
                '<conditions><condition><guid>{'.self::GUID[93].'}</guid><operator>=</operator><value>2</value><separator></separator></condition></conditions>'],
            [7, 0, 95, '<strong>Acteur(s) externe(s) du dialogue</strong>', 'comment', $comment('<strong>Acteur(s) externe(s) du dialogue</strong>'), 1, null],
            [8, 0, 96, 'Quels sont les ordinateurs concernés ?', 'text', $text(), 1, null],
            [9, 0, 115, '<strong>Autorisations demandées</strong>', 'comment', $comment('<strong>Autorisations demandées</strong>'), 1, null],
            [10, 0, 97, 'Autoriser protocole http ?', 'checkbox', $checkbox, 1, null],
            [11, 0, 106, 'Port http', 'text', $text('80'), 1, $checked(97)],
            [12, 0, 98, 'Autoriser protocole https ?', 'checkbox', $checkbox, 1, null],
            [13, 0, 107, 'Port https', 'text', $text('443'), 1, $checked(98)],
            [14, 0, 99, 'Autoriser protocole ftp ?', 'checkbox', $checkbox, 1, null],
            [15, 0, 108, 'Port ftp', 'text', $text('21'), 1, $checked(99)],
            [16, 0, 101, 'Autoriser protocole sftp ?', 'checkbox', $checkbox, 1, null],
            [17, 0, 110, 'Port sftp', 'text', $text('115'), 1, $checked(101)],
            [18, 0, 102, 'Autoriser protocole ldap ?', 'checkbox', $checkbox, 1, null],
            [19, 0, 111, 'Port ldap', 'text', $text('389'), 1, $checked(102)],
            [20, 0, 103, 'Autoriser protocole ldaps ?', 'checkbox', $checkbox, 1, null],
            [21, 0, 112, 'Port ldaps', 'text', $text('636'), 1, $checked(103)],
            [22, 0, 104, 'Autoriser autre protocole ?', 'checkbox', $checkbox, 1, null],
            [23, 0, 105, 'Protocole', 'text', $text(), 1, $checked(104)],
            [24, 0, 113, 'Port', 'text', $text(), 1, $checked(104)],
            [25, 0, 114, 'Sens', 'radio', '<MEMO_XML><radio data-type="static">'.$option(1, 'Interne vers externe').$option(2, 'Externe vers interne').$option(3, 'Bidirectionnel').'</radio></MEMO_XML>', 1, null],
        ];
        $justification = [[1, 1, 218, 'Justification', 'memo', '<MEMO_XML><memo data-type="static"><string><FR /><default /></string></memo></MEMO_XML>', 1, null]];

        $build = static fn (array $list) => array_map(static fn (array $r) => QuestionFactory::fromRow([
            'DISPLAY_ORDER' => $r[0], 'MANDATORY' => $r[1], 'QUESTION_ID' => $r[2], 'QUESTION_FR' => $r[3], 'VALUE_TYPE' => $r[4],
            'VALUE_LIST' => $r[5], 'IS_REST_SUPPORTED' => $r[6], 'CONDITION' => $r[7], 'QUESTION_GUID' => self::GUID[$r[2]] ?? '',
        ]), $list);

        return new Questionnaire(900, 'Dérogation Firewall', DatabaseQuestionnaireProvider::resolveConditions([
            ['id' => 900, 'title' => 'Dérogation Firewall', 'questions' => $build($rows)],
            ['id' => 901, 'title' => 'Justification', 'questions' => $build($justification)],
        ]));
    }
}
