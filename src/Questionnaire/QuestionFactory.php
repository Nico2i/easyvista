<?php

namespace App\Questionnaire;

use App\Questionnaire\Model\Condition;
use App\Questionnaire\Model\Question;

/**
 * Construit une question à partir d'une ligne SQL (SD_QUESTION + SD_QUESTION_QUESTION_LIST).
 *
 * VALUE_LIST contient un MEMO_XML propre au type, par exemple :
 *  - list / radio : <list …><string index="1" selected="true"><FR><![CDATA[Oui]]></FR>…</string>…</list>
 *  - text / memo  : <text><string><FR><![CDATA[80]]></FR><default>…</default></string></text>  (valeur par défaut)
 *  - checkbox     : <checkbox><string>0</string></checkbox>
 *  - comment      : <comment><string><FR><![CDATA[<strong>Titre</strong>]]></FR></string></comment>
 *  - system       : « <hr> » (ligne de séparation)
 * Les traductions absentes sont notées entre crochets ([Oui]) : on prend FR, puis default.
 */
final class QuestionFactory
{
    /** @param array<string, mixed> $row colonnes QUESTION_ID, QUESTION_GUID, QUESTION_FR, VALUE_TYPE, VALUE_LIST, IS_REST_SUPPORTED, MANDATORY, CONDITION, DISPLAY_ORDER */
    public static function fromRow(array $row, string $lang = 'FR'): Question
    {
        $row = array_change_key_case($row, \CASE_UPPER);
        $type = strtolower(trim((string) ($row['VALUE_TYPE'] ?? 'text')));
        $xml = self::xml((string) ($row['VALUE_LIST'] ?? ''));
        $label = (string) ($row['QUESTION_'.$lang] ?? $row['QUESTION_FR'] ?? '');

        $options = [];
        $default = '';
        if (null !== $xml) {
            $node = $xml->children()[0] ?? null; // <list>, <text>, <checkbox>…
            if (null !== $node) {
                if (\in_array($type, ['list', 'radio'], true)) {
                    foreach ($node->string as $s) {
                        $index = (string) ($s['index'] ?? \count($options) + 1);
                        $options[] = ['index' => $index, 'label' => self::text($s, $lang)];
                        if ('true' === strtolower((string) ($s['selected'] ?? ''))) {
                            $default = $index;
                        }
                    }
                } elseif ('checkbox' === $type) {
                    $default = '1' === trim((string) $node->string) ? '1' : '0';
                } elseif ('comment' === $type) {
                    $text = self::text($node->string, $lang);
                    $label = '' !== $text ? $text : $label;
                } elseif (isset($node->string)) {
                    $default = self::text($node->string, $lang);
                }
            }
        }

        return new Question(
            (int) $row['QUESTION_ID'],
            self::guid((string) ($row['QUESTION_GUID'] ?? '')),
            self::cleanHtml($label),
            $type,
            (bool) ($row['MANDATORY'] ?? false),
            (bool) ($row['IS_REST_SUPPORTED'] ?? true),
            $options,
            $default,
            self::conditions((string) ($row['CONDITION'] ?? '')),
            (int) ($row['DISPLAY_ORDER'] ?? 0),
        );
    }

    /** @return list<Condition> */
    public static function conditions(string $xml): array
    {
        $doc = self::xml($xml);
        if (null === $doc) {
            return [];
        }
        $conditions = [];
        foreach ($doc->xpath('//condition') ?: [] as $c) {
            $guid = self::guid((string) $c->guid);
            if ('' !== $guid) {
                $conditions[] = new Condition($guid, strtolower(trim((string) $c->operator)), trim((string) $c->value), strtoupper(trim((string) $c->separator)));
            }
        }

        return $conditions;
    }

    /** GUID comparable : majuscules, sans accolades (SQL Server les renvoie sans, les conditions avec). */
    public static function guid(string $guid): string
    {
        return strtoupper(trim($guid, " \t{}"));
    }

    /** Garde la mise en forme simple (gras, italique, souligné, retours à la ligne), sans attributs. */
    public static function cleanHtml(string $html): string
    {
        // Blocs de script ou de style : contenu supprimé avec la balise
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? $html;
        $html = strip_tags($html, '<strong><b><em><i><u><br><p>');
        $html = preg_replace('#<(/?)(strong|b|em|i|u|br|p)\b[^>]*>#i', '<$1$2>', $html) ?? $html;
        $html = preg_replace('#<p>\s*</p>#i', '', $html) ?? $html;

        $html = str_ireplace(['<p>', '</p>'], ['', '<br>'], $html);

        // Retours à la ligne en trop au début et à la fin
        return trim(preg_replace('#^(\s|<br>)+|(\s|<br>)+$#i', '', $html) ?? $html);
    }

    private static function text(?\SimpleXMLElement $string, string $lang): string
    {
        if (null === $string) {
            return '';
        }
        foreach ([$lang, 'FR', 'default'] as $tag) {
            if (isset($string->{$tag})) {
                $value = trim((string) $string->{$tag});
                if ('' !== $value) {
                    // [Oui] : traduction manquante, recopiée du libellé d'origine
                    return preg_match('/^\[(.*)\]$/s', $value, $m) ? $m[1] : $value;
                }
            }
        }

        return trim((string) $string);
    }

    private static function xml(string $xml): ?\SimpleXMLElement
    {
        $xml = trim($xml);
        if ('' === $xml || '<' !== $xml[0]) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, \LIBXML_NOCDATA | \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return false === $doc ? null : $doc;
    }
}
