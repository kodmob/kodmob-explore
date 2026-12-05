<?php

namespace Kodmob\News;

use App\Core\Exceptions\DomainException;

/**
 * Sayfadan okuma için CSS seçicisinin küçük bir alt kümesi → XPath (kişi XPath bilmesin): etiket, `#kimlik`, `.sınıf`,
 * `[öznitelik]`, `[öznitelik=değer]`, iç içe (boşluk), doğrudan çocuk (`>`), birden çok seçici (`,`). Örnek:
 * `div.arsivdt-container`, `.itemBody > p`, `img[itemprop=image]`.
 */
final class Selector
{
    /** Bağlam düğümüne göre XPath (`.//…`). */
    public static function toXPath(string $css): string
    {
        $groups = [];
        foreach (explode(',', $css) as $group) {
            $group = trim($group);
            if ($group === '') {
                continue;
            }
            $groups[] = self::sequence($group);
        }
        if (! $groups) {
            throw new DomainException('news_selector', 'Seçici boş.');
        }

        return implode(' | ', $groups);
    }

    private static function sequence(string $css): string
    {
        // ">" etrafındaki boşlukları birleştir: "a > b" → "a>b"; sonra boşlukla parçala.
        $css = preg_replace('/\s*>\s*/', '>', $css) ?? $css;
        $tokens = preg_split('/(\s+|>)/', $css, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $xpath = '.';
        $axis = '//';
        foreach ($tokens as $token) {
            if (trim($token) === '') {
                $axis = '//';

                continue;
            }
            if ($token === '>') {
                $axis = '/';

                continue;
            }
            $xpath .= $axis.self::compound($token);
            $axis = '//';
        }

        return $xpath;
    }

    private static function compound(string $token): string
    {
        if (! preg_match('/^([a-zA-Z][a-zA-Z0-9-]*|\*)?((?:[#.][a-zA-Z0-9_-]+|\[[a-zA-Z_:][a-zA-Z0-9_:.-]*(?:=(?:"[^"]*"|\'[^\']*\'|[^\]]*))?\])*)$/', $token, $m)) {
            throw new DomainException('news_selector', 'Bu seçici desteklenmiyor: '.$token.' (etiket, #kimlik, .sınıf, [öznitelik=değer], boşluk ve > kullanın).');
        }
        $tag = $m[1] !== '' ? strtolower($m[1]) : '*';
        $conditions = [];
        preg_match_all('/#([a-zA-Z0-9_-]+)|\.([a-zA-Z0-9_-]+)|\[([a-zA-Z_:][a-zA-Z0-9_:.-]*)(?:=("[^"]*"|\'[^\']*\'|[^\]]*))?\]/', $m[2], $parts, PREG_SET_ORDER);
        foreach ($parts as $p) {
            if (($p[1] ?? '') !== '') {
                $conditions[] = '@id='.self::literal($p[1]);
            } elseif (($p[2] ?? '') !== '') {
                $conditions[] = 'contains(concat(" ", normalize-space(@class), " "), '.self::literal(' '.$p[2].' ').')';
            } elseif (($p[3] ?? '') !== '') {
                $value = isset($p[4]) ? trim($p[4], '"\'') : null;
                $conditions[] = $value === null ? '@'.$p[3] : '@'.$p[3].'='.self::literal($value);
            }
        }

        return $tag.implode('', array_map(static fn ($c) => '['.$c.']', $conditions));
    }

    private static function literal(string $value): string
    {
        if (! str_contains($value, '"')) {
            return '"'.$value.'"';
        }
        if (! str_contains($value, "'")) {
            return "'".$value."'";
        }

        return 'concat("'.str_replace('"', '", \'"\', "', $value).'")';
    }
}
