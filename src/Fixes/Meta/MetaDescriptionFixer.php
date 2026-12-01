<?php

declare(strict_types=1);

namespace Dashed\DashedSeo\Fixes\Meta;

use Dashed\DashedSeo\Fixes\BaseFixer;
use Dashed\DashedSeo\Fixes\FixProposal;
use Dashed\DashedSeo\Quality\SeoTextQuality;
use Dashed\DashedSeo\Models\SiteAuditFinding;

/**
 * De meta description laten schrijven op basis van de pagina zelf. Schrijft
 * naar Metadata.description, per taal.
 */
class MetaDescriptionFixer extends BaseFixer
{
    use WritesCheckedText;

    /**
     * Metadata kapt bij elke opslag af op 170 tekens zonder beletselteken (zie
     * Metadata::booted() in dashed-core). Zelfde reden als de grens in
     * MetaTitleFixer.
     */
    protected const MAX_BREEDTE = 170;

    public function checkKeys(): array
    {
        return ['description_missing', 'description_too_long', 'duplicate_description'];
    }

    public function usesAi(): bool
    {
        return true;
    }

    public function label(): string
    {
        return __('Meta description laten schrijven');
    }

    public function propose(SiteAuditFinding $finding): ?FixProposal
    {
        $model = $this->pageModel($finding);

        if (! $model || ! method_exists($model, 'metadata')) {
            return null;
        }

        $locale = $this->localeFor($finding);

        // Zonder taal is er niets te schrijven: zie BaseFixer::localeFor().
        if ($locale === null) {
            return null;
        }

        $context = PageContext::for($model, $locale);

        if ($context === '') {
            return null;
        }

        // Geen em-dashes, geen AI-cliches: die huisstijlregels zet
        // AiProvider::buildSystemPrompt() zelf voor elke aanroep, tenzij
        // disable_brand_rules wordt meegegeven. Niet hier herhalen, anders
        // lopen de twee teksten op den duur uit elkaar. SeoTextQuality toetst
        // het antwoord daarna nog wel mechanisch op streepjes.
        $siteId = $this->siteId($finding);
        $oud = (string) $model->metadata()->first()?->getTranslation('description', $locale);
        $keyword = $this->keywordFor($finding, $siteId);

        // Te lang voor Metadata telt als onbruikbaar en niet als iets om af
        // te kappen: wat voorgesteld en goedgekeurd wordt moet dezelfde tekst
        // zijn als wat er op de site komt te staan. Wat daarbinnen nog niet
        // aan SeoTextQuality voldoet krijgt een herkansing en anders de
        // meldingen mee naar het goedkeurscherm.
        $resultaat = $this->writeCheckedText(
            $this->prompt($context, $siteId, $keyword),
            $this->system(),
            'description',
            SeoTextQuality::FIELD_DESCRIPTION,
            self::MAX_BREEDTE,
            $siteId,
            $keyword,
            $oud,
        );

        if ($resultaat === null) {
            return null;
        }

        $omschrijving = $resultaat['text'];

        $metadata = $model->metadata()->firstOrCreate([]);

        if ($oud === $omschrijving) {
            return null;
        }

        return new FixProposal(
            subject: $metadata,
            locale: $locale,
            before: ['description' => $oud],
            after: ['description' => $omschrijving],
            summary: __('Meta description: ":tekst"', ['tekst' => $omschrijving]),
            qualityNotes: $resultaat['notes'],
        );
    }

    protected function system(): string
    {
        return 'Je schrijft meta descriptions voor een Nederlandse website. Antwoord uitsluitend met JSON in de vorm {"description": "..."}.';
    }

    protected function prompt(string $context, ?string $siteId = null, ?string $keyword = null): string
    {
        // Doel 155 en niet de 160 van de scan, om dezelfde reden als de marge
        // bij de titel. De ondergrens voorkomt een omschrijving van een halve
        // zin.
        [$min, $max] = SeoTextQuality::lengthBounds(SeoTextQuality::FIELD_DESCRIPTION, $siteId);
        $doel = min(155, $max ?? 155);
        $lengte = $min !== null && $min < $doel ? "van {$min} tot {$doel} tekens" : "van maximaal {$doel} tekens";

        return $this->withExtraRules(
            "Schrijf een meta description {$lengte} voor deze pagina. "
            . "Vertel wat de bezoeker op de pagina vindt, in de je-vorm, zonder aanhalingstekens.",
            $siteId,
            $keyword,
        ) . "\n\nPagina:\n" . $context;
    }
}
