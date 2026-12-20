<?php

namespace App\Services;

/**
 * Vevőnevek "biztonságos" normalizálása: csak olyan különbségeket tüntet el,
 * amelyek biztosan nem jelentenek másik személyt.
 *
 *  - kis/nagybetű, magyar és szlovák ékezetek ("Čeri" = "ceri", "Tóth" = "toth")
 *  - szóközök, írásjelek, kötőjel ("Matus-Mayer" = "Matus Mayer", "Radv. Éva" = "Radv Éva")
 *  - névsorrend ("Anna Kiss" = "Kiss Anna")
 *  - számok, pl. a napi második rendelés miatti sorszám ("Manci 2" = "Manci"),
 *    a név végén álló római szám is ("Manci II" = "Manci I." = "Manci")
 *  - zárójeles megjegyzés és titulus ("Kürti Ildikó (Lujza)" = "Kürti Ildikó", "dr.")
 *
 * Becenév, elírás, kiejtés szerinti egyezés NEM ide tartozik (pl. "Zuzana" ≠ "Zsuzsa"):
 * azokat a CustomerDuplicateFinder csak javasolja, az admin dönt.
 */
class CustomerNameNormalizer
{
    private const DIACRITICS = [
        'á' => 'a', 'ä' => 'a', 'à' => 'a', 'â' => 'a', 'é' => 'e', 'ě' => 'e', 'è' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ý' => 'y', 'ó' => 'o', 'ö' => 'o', 'ő' => 'o', 'ô' => 'o',
        'õ' => 'o', 'ò' => 'o', 'ú' => 'u', 'ü' => 'u', 'ű' => 'u', 'ů' => 'u', 'û' => 'u', 'ù' => 'u',
        'č' => 'c', 'ć' => 'c', 'š' => 's', 'ś' => 's', 'ž' => 'z', 'ż' => 'z', 'ź' => 'z', 'ď' => 'd',
        'ť' => 't', 'ň' => 'n', 'ń' => 'n', 'ľ' => 'l', 'ĺ' => 'l', 'ł' => 'l', 'ŕ' => 'r', 'ř' => 'r',
    ];

    /**
     * Névtelen (nem vevőhöz köthető) rendelés: üres név, vagy a kassza "#12345" formátuma.
     */
    public static function isAnonymous(?string $name): bool
    {
        $name = trim((string) $name);
        return $name === '' || preg_match('/^#\s*\d+$/', $name) === 1 || self::key($name) === '';
    }

    /**
     * Megjelenítésre tisztított név: felesleges szóközök és a végén álló sorszám nélkül.
     */
    public static function clean(string $name): string
    {
        $name = preg_replace('/\s+/u', ' ', trim($name));
        $cleaned = trim(preg_replace('/\s*\d+$/u', '', $name));
        $cleaned = trim(preg_replace('/\s+(' . self::ROMAN . ')\.?$/iu', '', $cleaned));
        return $cleaned !== '' ? $cleaned : $name;
    }

    /** Napi sorszámként használt római számok (I–X). */
    private const ROMAN = 'i|ii|iii|iv|v|vi|vii|viii|ix|x';

    /**
     * Összehasonlító kulcs: azonos kulcs = ugyanaz a vevő.
     */
    public static function key(?string $name): string
    {
        $s = mb_strtolower(trim((string) $name), 'UTF-8');
        $s = preg_replace('/\(.*?\)/u', ' ', $s);
        $s = strtr($s, self::DIACRITICS);
        $s = preg_replace('/[^a-z]+/', ' ', $s);
        $tokens = preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_values(array_filter($tokens, fn ($t) => !in_array($t, ['dr', 'ifj', 'id', 'ozv'], true)));
        // a név végén álló római sorszám ("Manci II") nem része a névnek, ha van más tag is
        if (count($tokens) > 1 && preg_match('/^(' . self::ROMAN . ')$/', end($tokens))) {
            array_pop($tokens);
        }
        sort($tokens);
        return implode(' ', $tokens);
    }
}
