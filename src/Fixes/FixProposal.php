<?php

declare(strict_types=1);

namespace Dashed\DashedSeo\Fixes;

use Illuminate\Database\Eloquent\Model;

/**
 * Wat een fixer voorstelt te veranderen. Het subject mag null zijn bij een fix
 * die een record aanmaakt in plaats van wijzigt; dan blijft before leeg en
 * wordt het subject pas bij toepassen ingevuld.
 */
final class FixProposal
{
    public function __construct(
        public readonly ?Model $subject,
        public readonly ?string $locale,
        public readonly array $before,
        public readonly array $after,
        public readonly string $summary,
        /**
         * Meldingen van SeoTextQuality bij een AI-tekst die na een herkansing
         * nog niet aan alle regels voldoet. Leeg is in orde. Een voorstel met
         * meldingen wordt nooit vanzelf doorgevoerd.
         *
         * @var array<int, string>
         */
        public readonly array $qualityNotes = [],
    ) {
    }
}
