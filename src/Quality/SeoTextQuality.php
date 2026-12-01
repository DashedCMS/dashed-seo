<?php

declare(strict_types=1);

namespace Dashed\DashedSeo\Quality;

use Dashed\DashedSeo\Settings\AuditSettings;
use Dashed\DashedCore\Models\Customsetting;

/**
 * Mechanische controle van een door de AI geschreven SEO-tekst, voordat een
 * mens hem te zien krijgt. Zelfde gedachte als BolTitleRules in ec-core: wat
 * te toetsen is, toetsen we in code en niet in de prompt.
 *
 * De lengtegrenzen komen uit de drempels van de sitescan zelf
 * (AuditSettings), zodat een voorstel nooit een tekst is die de volgende scan
 * meteen weer als te lang of te kort meldt.
 *
 * Merkregels zijn per site en standaard leeg: dan geldt er niets extra. Drie
 * instellingen:
 * - seo_brand_name: de merknaam zoals hij geschreven hoort te worden.
 * - seo_brand_forbidden_words: woorden of zinnen die nooit in een tekst mogen,
 *   een per regel.
 * - seo_brand_rules: vrije aanwijzingen voor de AI. Gaan alleen mee in de
 *   prompt, want vrije tekst is niet mechanisch te toetsen.
 *
 * Gebruikt door dashed-seo (MetaTitleFixer, MetaDescriptionFixer) en door
 * dashed-marketing achter class_exists.
 */
final class SeoTextQuality
{
    public const FIELD_TITLE = 'title';

    public const FIELD_DESCRIPTION = 'description';

    /**
     * Onder deze lengte zegt een omschrijving te weinig om in de zoekresultaten
     * iets toe te voegen. De scan kent geen ondergrens voor de omschrijving,
     * dus deze staat in de config en niet in AuditSettings.
     */
    public const DEFAULT_DESCRIPTION_MIN = 70;

    /** Em dash, en dash en de horizontale streep. */
    private const DASHES = ["\u{2014}", "\u{2013}", "\u{2015}"];

    /**
     * De meldingen bij een tekst, leeg als hij door alle controles komt.
     *
     * @return array<int, string>
     */
    public static function check(string $field, string $text, ?string $siteId = null, ?string $keyword = null): array
    {
        $field = self::normaliseField($field);
        $text = trim($text);
        $issues = [];

        if ($text === '') {
            return [__('De tekst is leeg.')];
        }

        $length = mb_strlen($text);
        [$min, $max] = self::lengthBounds($field, $siteId);

        if ($max !== null && $length > $max) {
            $issues[] = __('Te lang: :lengte tekens, maximaal :max.', ['lengte' => $length, 'max' => $max]);
        }

        if ($min !== null && $length < $min) {
            $issues[] = __('Te kort: :lengte tekens, minimaal :min.', ['lengte' => $length, 'min' => $min]);
        }

        foreach (self::DASHES as $dash) {
            if (str_contains($text, $dash)) {
                $issues[] = __('Bevat een lang streepje (em dash of en dash). Gebruik een komma, dubbele punt of gewoon streepje.');

                break;
            }
        }

        $keyword = trim((string) $keyword);

        if ($keyword !== '' && in_array($field, [self::FIELD_TITLE, self::FIELD_DESCRIPTION], true)
            && mb_stripos($text, $keyword) === false) {
            $issues[] = __('Het zoekwoord ":zoekwoord" staat er niet in.', ['zoekwoord' => $keyword]);
        }

        $brand = self::brandName($siteId);

        if ($brand !== null && mb_stripos($text, $brand) !== false && ! str_contains($text, $brand)) {
            $issues[] = __('Schrijf de merknaam als ":merk".', ['merk' => $brand]);
        }

        foreach (self::forbiddenWords($siteId) as $word) {
            if (self::containsWord($text, $word)) {
                $issues[] = __('Bevat ":woord", en dat staat op de lijst met verboden woorden.', ['woord' => $word]);
            }
        }

        return $issues;
    }

    /**
     * Extra regels voor in de prompt: de lengte, het zoekwoord en de
     * merkregels van de site. Leeg als er niets extra te zeggen valt.
     */
    public static function promptRules(string $field, ?string $siteId = null, ?string $keyword = null): string
    {
        $field = self::normaliseField($field);
        $regels = [];
        [$min, $max] = self::lengthBounds($field, $siteId);

        if ($min !== null && $max !== null) {
            $regels[] = "Lengte: tussen {$min} en {$max} tekens.";
        } elseif ($max !== null) {
            $regels[] = "Lengte: hoogstens {$max} tekens.";
        }

        $keyword = trim((string) $keyword);

        if ($keyword !== '') {
            $regels[] = "Gebruik het zoekwoord \"{$keyword}\" letterlijk.";
        }

        $regels = array_merge($regels, self::brandPromptLines($siteId));

        return $regels === [] ? '' : "Regels:\n- " . implode("\n- ", $regels);
    }

    /**
     * Alleen de merkregels als promptregels, voor een prompt die zijn eigen
     * lengte- en zoekwoordregels al heeft.
     *
     * @return array<int, string>
     */
    public static function brandPromptLines(?string $siteId = null): array
    {
        $regels = [];
        $brand = self::brandName($siteId);

        if ($brand !== null) {
            $regels[] = "Schrijf de merknaam altijd precies als \"{$brand}\".";
        }

        $verboden = self::forbiddenWords($siteId);

        if ($verboden !== []) {
            $regels[] = 'Gebruik deze woorden nooit: ' . implode(', ', $verboden) . '.';
        }

        $vrij = trim((string) self::setting('seo_brand_rules', $siteId));

        if ($vrij !== '') {
            $regels[] = 'Merkregels van de site: ' . preg_replace('/\s+/u', ' ', $vrij);
        }

        return $regels;
    }

    /**
     * De vervolgvraag na een afgekeurd antwoord: de oorspronkelijke prompt met
     * de meldingen erachter.
     *
     * @param  array<int, string>  $issues
     */
    public static function retryPrompt(string $prompt, array $issues): string
    {
        return $prompt
            . "\n\nJe vorige antwoord voldeed niet:\n- " . implode("\n- ", $issues)
            . "\nSchrijf een nieuwe versie die hier wel aan voldoet.";
    }

    /** @return array{0: ?int, 1: ?int} */
    public static function lengthBounds(string $field, ?string $siteId = null): array
    {
        $field = self::normaliseField($field);

        if ($field === self::FIELD_TITLE) {
            $t = AuditSettings::forSite($siteId)->thresholds;

            return [self::positive($t['title_min'] ?? null), self::positive($t['title_max'] ?? null)];
        }

        if ($field === self::FIELD_DESCRIPTION) {
            $t = AuditSettings::forSite($siteId)->thresholds;

            return [
                self::positive(config('dashed-seo.quality.description_min', self::DEFAULT_DESCRIPTION_MIN)),
                self::positive($t['description_max'] ?? null),
            ];
        }

        return [null, null];
    }

    public static function brandName(?string $siteId = null): ?string
    {
        $brand = trim((string) self::setting('seo_brand_name', $siteId));

        return $brand === '' ? null : $brand;
    }

    /** @return array<int, string> */
    public static function forbiddenWords(?string $siteId = null): array
    {
        $raw = (string) self::setting('seo_brand_forbidden_words', $siteId);

        return array_values(array_unique(array_filter(array_map(
            'trim',
            preg_split('/[\r\n,]+/u', $raw) ?: [],
        ), fn (string $woord): bool => $woord !== '')));
    }

    /** meta_title en meta_description (dashed-marketing) tellen als title en description. */
    public static function normaliseField(string $field): string
    {
        return match ($field) {
            'meta_title', self::FIELD_TITLE => self::FIELD_TITLE,
            'meta_description', self::FIELD_DESCRIPTION => self::FIELD_DESCRIPTION,
            default => $field,
        };
    }

    /**
     * Op woordgrenzen, zodat "gratis" niet op "ongratis" afgaat en een woord
     * van drie letters niet midden in een ander woord matcht.
     */
    private static function containsWord(string $text, string $word): bool
    {
        return (bool) preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu', $text);
    }

    private static function positive(mixed $value): ?int
    {
        $value = (int) $value;

        return $value > 0 ? $value : null;
    }

    private static function setting(string $name, ?string $siteId): mixed
    {
        return rescue(fn () => Customsetting::get($name, $siteId), null, report: false);
    }
}
