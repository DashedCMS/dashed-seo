<?php

declare(strict_types=1);

namespace Dashed\DashedSeo\Fixes\Meta;

use Dashed\DashedAi\Facades\Ai;
use Dashed\DashedSeo\SearchConsole\PagePath;
use Dashed\DashedSeo\Quality\SeoTextQuality;
use Dashed\DashedSeo\Models\SiteAuditFinding;
use Dashed\DashedSeo\SearchConsole\KeywordStats;

/**
 * Een AI-tekst ophalen en toetsen met SeoTextQuality, met hoogstens één
 * herkansing. Voor de fixers die een meta title of description schrijven.
 *
 * @mixin \Dashed\DashedSeo\Fixes\BaseFixer
 */
trait WritesCheckedText
{
    /**
     * @return array{text: string, notes: array<int, string>}|null null als er
     *                                                              niets bruikbaars terugkwam
     */
    protected function writeCheckedText(
        string $prompt,
        string $system,
        string $jsonKey,
        string $field,
        int $hardMax,
        ?string $siteId,
        ?string $keyword,
        ?string $current = null,
    ): ?array {
        $options = ['system' => $system, 'purpose' => "seo_fix_meta_{$field}"];

        $this->countAiCall();
        $text = $this->readAnswer(Ai::json($prompt, $options), $jsonKey);

        // Te lang voor wat Metadata bewaart is onbruikbaar, en dat blijft
        // zonder herkansing: zie de grens in de fixer zelf.
        if ($text === '' || mb_strwidth($text, 'UTF-8') > $hardMax) {
            return null;
        }

        // Geeft de AI terug wat er al staat, dan vindt hij het goed zo. Geen
        // herkansing: er valt niets voor te stellen.
        if ($current !== null && $text === $current) {
            return ['text' => $text, 'notes' => []];
        }

        $issues = SeoTextQuality::check($field, $text, $siteId, $keyword);

        if ($issues === []) {
            return ['text' => $text, 'notes' => []];
        }

        // Eén herkansing met de meldingen erbij. Telt mee tegen het plafond.
        $this->countAiCall();
        $retry = $this->readAnswer(Ai::json(SeoTextQuality::retryPrompt($prompt, $issues), $options), $jsonKey);

        if ($retry !== '' && mb_strwidth($retry, 'UTF-8') <= $hardMax) {
            $retryIssues = SeoTextQuality::check($field, $retry, $siteId, $keyword);

            if (count($retryIssues) < count($issues)) {
                return ['text' => $retry, 'notes' => $retryIssues];
            }
        }

        return ['text' => $text, 'notes' => $issues];
    }

    /**
     * Het zoekwoord waar de pagina in Search Console de meeste klikken op
     * krijgt, als dat bekend is. Zonder koppeling of zonder rijen null, en
     * dan wordt er ook niet op getoetst.
     */
    protected function keywordFor(SiteAuditFinding $finding, ?string $siteId): ?string
    {
        $url = $finding->page?->url;

        if (! $siteId || ! $url) {
            return null;
        }

        $query = rescue(
            fn () => KeywordStats::forPaths($siteId, [PagePath::from($url)], 28, 1)->first()?->search_query,
            null,
            report: false,
        );

        return is_string($query) && trim($query) !== '' ? trim($query) : null;
    }

    /** Zoekwoord en merkregels van de site achter de opdracht, als die er zijn. */
    protected function withExtraRules(string $opdracht, ?string $siteId, ?string $keyword): string
    {
        $regels = SeoTextQuality::brandPromptLines($siteId);

        if ($keyword !== null) {
            array_unshift($regels, "Gebruik het zoekwoord \"{$keyword}\" letterlijk, waar het natuurlijk past.");
        }

        return $regels === [] ? $opdracht : $opdracht . "\n\nRegels:\n- " . implode("\n- ", $regels);
    }

    private function readAnswer(mixed $answer, string $jsonKey): string
    {
        return is_array($answer) ? trim((string) ($answer[$jsonKey] ?? '')) : '';
    }
}
