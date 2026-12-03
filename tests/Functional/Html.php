<?php

declare(strict_types=1);

namespace Tests\Functional;

/**
 * Conferências de HTML usadas pelos testes funcionais.
 */
final class Html
{
    /**
     * Tags com algum atributo repetido (ex.: dois aria-describedby). O navegador usa só o primeiro
     * e descarta o resto em silêncio, então o erro não aparece na tela: só um teste pega.
     *
     * @return list<string>
     */
    public static function duplicateAttributes(string $html): array
    {
        $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
        preg_match_all('/<[a-z][a-z0-9-]*\s[^>]*>/i', $html, $tags);
        $found = [];
        foreach ($tags[0] as $tag) {
            $bare = (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '""', $tag);
            preg_match_all('/\s([a-z][a-z0-9_:.-]*)(?=[\s=>\/])/i', $bare, $attributes);
            $names = array_map('strtolower', $attributes[1]);
            if (count($names) !== count(array_unique($names))) {
                $found[] = $tag;
            }
        }

        return $found;
    }
}
