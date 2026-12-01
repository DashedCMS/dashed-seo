<?php

/*
 * Hoort bij de root-suite: zet dit bestand bij het samenvoegen in
 * tests/Feature/Seo/Fixes/ van dashed-cms. Het leunt op de helpers daar.
 */

use Livewire\Livewire;
use Dashed\DashedPages\Models\Page;
use Dashed\DashedSeo\SeoFixerRegistry;
use Dashed\DashedSeo\Fixes\FixProposal;
use Dashed\DashedSeo\Models\SiteAuditFix;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedSeo\Quality\SeoTextQuality;
use Dashed\DashedSeo\Fixes\Meta\MetaTitleFixer;
use Dashed\DashedSeo\Jobs\ProposeSiteAuditFixesJob;
use Dashed\DashedSeo\Fixes\Meta\MetaDescriptionFixer;
use Dashed\DashedSeo\Filament\Resources\SiteAuditFixResource\Pages\ListSiteAuditFixes;

require_once __DIR__ . '/../Helpers.php';
require_once __DIR__ . '/FixHelpers.php';

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

if (! class_exists('SeoQueueAiProvider')) {
    /** Geeft per aanroep het volgende antwoord uit de rij, en onthoudt de prompts. */
    class SeoQueueAiProvider extends SeoFakeAiProvider
    {
        public array $answers = [];

        public array $prompts = [];

        public function json(string $prompt, array $options = []): ?array
        {
            $this->calls++;
            $this->lastOptions = $options;
            $this->prompts[] = $prompt;

            return array_shift($this->answers);
        }
    }
}

function copilotAi(array $answers): SeoQueueAiProvider
{
    $provider = new SeoQueueAiProvider();
    $provider->answers = $answers;

    $manager = new \Dashed\DashedAi\AiManager();
    $manager->register($provider);
    app()->instance(\Dashed\DashedAi\AiManager::class, $manager);
    \Dashed\DashedAi\Facades\Ai::clearResolvedInstance(\Dashed\DashedAi\AiManager::class);

    return $provider;
}

function copilotPagina(): Page
{
    $page = new Page();
    $page->setTranslation('name', 'nl', 'Onze diensten');
    $page->setTranslation('slug', 'nl', 'onze-diensten');
    $page->setTranslation('content', 'nl', [
        ['type' => 'text', 'data' => ['text' => '<p>Wij verzorgen onderhoud aan installaties.</p>']],
    ]);
    $page->save();

    return $page;
}

function copilotBevinding(string $checkKey, Page $page): \Dashed\DashedSeo\Models\SiteAuditFinding
{
    $audit = seoFixtureAudit();
    $pagina = seoFixturePage($audit, [
        'url' => 'https://example.test/onze-diensten',
        'locale' => 'nl',
        'model_type' => Page::class,
        'model_id' => (string) $page->id,
    ]);

    return seoFixtureFinding($audit, $pagina, $checkKey);
}

// --- SeoTextQuality ------------------------------------------------------

it('keurt een titel van goede lengte zonder streepjes goed', function () {
    expect(SeoTextQuality::check('title', 'Onderhoud aan installaties door vakmensen', 'site'))->toBe([]);
});

it('meldt te kort en te lang volgens de drempels van de scan', function () {
    expect(SeoTextQuality::check('title', 'Kort', 'site'))->toHaveCount(1)
        ->and(SeoTextQuality::check('title', 'Kort', 'site')[0])->toContain('Te kort');

    expect(SeoTextQuality::check('meta_description', str_repeat('a', 161), 'site')[0])->toContain('Te lang');
});

it('volgt een aangepaste drempel per site', function () {
    Customsetting::set('site_audit_threshold_title_max', 40, 'site');

    expect(SeoTextQuality::check('title', str_repeat('a', 45), 'site')[0])->toContain('maximaal 40');
});

it('meldt een em dash en een en dash', function () {
    expect(SeoTextQuality::check('title', "Onderhoud \u{2014} installaties door vakmensen", 'site'))->not->toBe([]);
    expect(SeoTextQuality::check('title', "Onderhoud \u{2013} installaties door vakmensen", 'site'))->not->toBe([]);
    expect(SeoTextQuality::check('title', 'Onderhoud - installaties door echte vakmensen', 'site'))->toBe([]);
});

it('meldt een ontbrekend zoekwoord alleen als het bekend is', function () {
    $tekst = 'Onderhoud aan installaties door vakmensen';

    expect(SeoTextQuality::check('title', $tekst, 'site', 'cv-ketel onderhoud'))->toHaveCount(1);
    expect(SeoTextQuality::check('title', $tekst, 'site', 'ONDERHOUD'))->toBe([]);
    expect(SeoTextQuality::check('title', $tekst, 'site', null))->toBe([]);
});

it('kent standaard geen merkregels', function () {
    expect(SeoTextQuality::brandPromptLines('site'))->toBe([]);
    expect(SeoTextQuality::check('title', 'Goedkoop onderhoud door LOVORA vakmensen', 'site'))->toBe([]);
});

it('toetst merknaam en verboden woorden per site', function () {
    Customsetting::set('seo_brand_name', 'Lovora', 'site');
    Customsetting::set('seo_brand_forbidden_words', "goedkoop\nbeste van Nederland", 'site');

    $meldingen = SeoTextQuality::check('title', 'Goedkoop onderhoud door LOVORA vakmensen', 'site');

    expect($meldingen)->toHaveCount(2);
    expect(implode(' ', $meldingen))->toContain('"Lovora"')->toContain('goedkoop');

    // Op woordgrenzen: "goedkoper" is niet "goedkoop".
    expect(SeoTextQuality::check('title', 'Lovora maakt onderhoud goedkoper voor iedereen', 'site'))->toBe([]);
});

it('zet de merkregels in de prompt van de fixer', function () {
    Customsetting::set('seo_brand_name', 'Lovora', 'site');
    Customsetting::set('seo_brand_rules', 'Altijd de je-vorm.', 'site');
    $ai = copilotAi([['title' => 'Onderhoud aan installaties door vakmensen']]);

    (new MetaTitleFixer())->propose(copilotBevinding('title_missing', copilotPagina()));

    expect($ai->prompts[0])->toContain('"Lovora"')->toContain('Altijd de je-vorm.');
});

// --- Herkansing in de fixers ---------------------------------------------

it('geeft een titel met een em dash een herkansing en neemt de betere', function () {
    $ai = copilotAi([
        ['title' => "Onderhoud \u{2014} installaties door vakmensen"],
        ['title' => 'Onderhoud aan installaties door vakmensen'],
    ]);

    $fixer = new MetaTitleFixer();
    $fixer->resetAiCalls();
    $voorstel = $fixer->propose(copilotBevinding('title_missing', copilotPagina()));

    expect($voorstel->after['title'])->toBe('Onderhoud aan installaties door vakmensen');
    expect($voorstel->qualityNotes)->toBe([]);
    expect($ai->calls)->toBe(2);
    expect($fixer->aiCallsMade())->toBe(2);
    expect($ai->prompts[1])->toContain('voldeed niet');
});

it('houdt de meldingen bij het voorstel als de herkansing niet beter is', function () {
    copilotAi([
        ['description' => 'Te kort.'],
        ['description' => 'Ook te kort.'],
    ]);

    $voorstel = (new MetaDescriptionFixer())->propose(copilotBevinding('description_missing', copilotPagina()));

    expect($voorstel)->toBeInstanceOf(FixProposal::class);
    expect($voorstel->after['description'])->toBe('Te kort.');
    expect($voorstel->qualityNotes)->not->toBe([]);
});

it('doet geen herkansing als het eerste antwoord al goed is', function () {
    $ai = copilotAi([['title' => 'Onderhoud aan installaties door vakmensen']]);

    (new MetaTitleFixer())->propose(copilotBevinding('title_missing', copilotPagina()));

    expect($ai->calls)->toBe(1);
    expect($ai->lastOptions['purpose'] ?? null)->toBe('seo_fix_meta_title');
});

it('vangt een omschrijving tussen 160 en 170 tekens, die de scan anders meteen weer meldt', function () {
    copilotAi([
        ['description' => str_repeat('a', 165)],
        ['description' => str_repeat('b', 150)],
    ]);

    $voorstel = (new MetaDescriptionFixer())->propose(copilotBevinding('description_missing', copilotPagina()));

    expect($voorstel->after['description'])->toBe(str_repeat('b', 150));
});

// --- Opslaan en automatisch toepassen ------------------------------------

it('slaat de meldingen op en past een voorstel met meldingen nooit vanzelf toe', function () {
    Customsetting::set('site_audit_fixes_enabled', true, 'site');
    app(SeoFixerRegistry::class)->flush();

    $fixer = seoTestFixer(['title_missing'], [
        'mode' => SiteAuditFix::MODE_AUTO,
        'proposal' => fn () => new FixProposal(
            subject: null,
            locale: 'nl',
            before: ['title' => ''],
            after: ['title' => 'Kort'],
            summary: 'Meta title: "Kort"',
            qualityNotes: ['Te kort: 4 tekens, minimaal 30.'],
        ),
    ]);

    $audit = seoFixtureAudit();
    seoFixtureFinding($audit, seoFixturePage($audit), 'title_missing');

    (new ProposeSiteAuditFixesJob($audit->id))->handle();

    $fix = SiteAuditFix::sole();

    expect($fix->mode)->toBe(SiteAuditFix::MODE_SUGGESTION);
    expect($fix->status)->toBe(SiteAuditFix::STATUS_PENDING);
    expect($fix->quality_notes)->toBe(['Te kort: 4 tekens, minimaal 30.']);
    expect($fixer->applied)->toBe([]);
});

// --- Afwijzen met wie, wanneer en waarom ---------------------------------

it('legt bij afwijzen wie, wanneer en de reden vast', function () {
    $user = seoActingAsAdmin();
    $fix = seoFixtureFix(seoFixtureAudit(), 'title_missing');

    Livewire::test(ListSiteAuditFixes::class)
        ->callTableAction('afwijzen', $fix, data: ['reason' => 'Past niet bij onze toon']);

    $fix->refresh();

    expect($fix->status)->toBe(SiteAuditFix::STATUS_REJECTED);
    expect($fix->rejected_by)->toBe($user->id);
    expect($fix->rejected_at)->not->toBeNull();
    expect($fix->rejection_reason)->toBe('Past niet bij onze toon');
});

it('wijst in bulk af, met dezelfde vastlegging, en laat doorgevoerde voorstellen staan', function () {
    $user = seoActingAsAdmin();
    $audit = seoFixtureAudit();
    $a = seoFixtureFix($audit, 'title_missing');
    $b = seoFixtureFix($audit, 'description_missing', ['before' => ['x' => 'b'], 'fingerprint' => SiteAuditFix::fingerprintFor(['x' => 'b'])]);
    $klaar = seoFixtureFix($audit, 'title_too_long', ['status' => SiteAuditFix::STATUS_APPLIED]);

    Livewire::test(ListSiteAuditFixes::class)
        ->callTableBulkAction('afwijzenInBulk', [$a, $b, $klaar], data: ['reason' => '']);

    expect($a->fresh()->status)->toBe(SiteAuditFix::STATUS_REJECTED)
        ->and($a->fresh()->rejected_by)->toBe($user->id)
        ->and($a->fresh()->rejection_reason)->toBeNull()
        ->and($b->fresh()->status)->toBe(SiteAuditFix::STATUS_REJECTED)
        ->and($klaar->fresh()->status)->toBe(SiteAuditFix::STATUS_APPLIED)
        ->and($klaar->fresh()->rejected_at)->toBeNull();
});

it('weigert een al doorgevoerd voorstel af te wijzen via het model', function () {
    $fix = seoFixtureFix(seoFixtureAudit(), 'title_missing', ['status' => SiteAuditFix::STATUS_APPLIED]);

    expect($fix->reject(1, 'te laat'))->toBeFalse();
    expect($fix->fresh()->status)->toBe(SiteAuditFix::STATUS_APPLIED);
});

it('toont de kwaliteitsmeldingen in de was-wordt', function () {
    seoActingAsAdmin();
    $fix = seoFixtureFix(seoFixtureAudit(), 'title_missing', ['quality_notes' => ['Te kort: 4 tekens, minimaal 30.']]);

    $html = view('dashed-seo::filament.modals.fix-diff', ['fix' => $fix])->render();

    expect($html)->toContain('Te kort: 4 tekens, minimaal 30.');
});
