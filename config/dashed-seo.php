<?php

return [
    'crawler' => [
        // 0 betekent geen limiet. Een webshop met duizenden producten moet
        // volledig gescand kunnen worden, dus de standaard is ruim genoeg voor
        // een gewone shop en per site op 0 te zetten voor "scan alles".
        'max_pages' => 5000,
        'max_depth' => 5,
        'delay_ms' => 200,
        'timeout' => 15,
        'batch_size' => 10,
        // Hoe lang een batch hoogstens pagina's ophaalt voordat hij de rest aan
        // de volgende batch laat. Ruim onder de negentig seconden die een
        // wachtrij standaard aanhoudt voordat hij een lopende job opnieuw
        // uitdeelt; anders eindigt een trage site als "has been attempted too
        // many times" terwijl de scan gewoon zijn werk deed.
        'max_batch_seconds' => 60,
        'max_external_links' => 200,
        // Externe links: hooguit zoveel per host per scan, met minstens zoveel
        // milliseconden tussen twee verzoeken naar dezelfde host.
        'max_external_per_host' => 25,
        'external_host_delay_ms' => 1000,
        // Bovengrens op het aantal bronbestanden (css/js/afbeeldingen) dat een
        // enkele audit ophaalt, over alle batches heen. Zonder plafond is een
        // volledige-body GET op elk distinct bronbestand van een shop met
        // duizenden productafbeeldingen een denial-of-service tegen de eigen
        // origin van de klant.
        'max_assets' => 300,
        'user_agent' => 'DashedSEO/1.0 (+https://dashed.nl)',
        // Header die de origin-cache omzeilt, zodat de audit de huidige staat
        // meet en niet een gecachte versie van een net gewijzigde pagina.
        'bypass_cache_header' => 'X-Dashed-Cache-Bypass',
    ],

    // Welke eigenschappen een schematype minimaal gevuld moet hebben
    // (SchemaMissingPropertiesCheck), en welk type een CMS-pagina van een
    // bepaald model hoort mee te sturen (Product-/ArticleSchemaMissingCheck).
    // Typen staan in kleine letters en als familie: onlinestore telt als
    // organization, blogposting als article.
    'structured_data' => [
        'required' => [
            'organization' => ['name', 'url'],
            'website' => ['name', 'url'],
            'product' => ['name'],
            'productgroup' => ['name', 'hasVariant'],
            'article' => ['headline', 'datePublished'],
            'faqpage' => ['mainEntity'],
            'breadcrumblist' => ['itemListElement'],
            'person' => ['name'],
            'profilepage' => ['mainEntity'],
            'jobposting' => ['title', 'datePosted', 'hiringOrganization'],
        ],
        'expected' => [
            'Dashed\\DashedEcommerceCore\\Models\\Product' => ['product', 'productgroup'],
            'Dashed\\DashedEcommerceCore\\Models\\ProductGroup' => ['product', 'productgroup'],
            'Dashed\\DashedArticles\\Models\\Article' => ['article'],
        ],
    ],

    'thresholds' => [
        'title_max' => 70,
        'title_min' => 30,
        'description_max' => 160,
        'min_words' => 300,
        'slow_response_ms' => 1000,
        'html_max_bytes' => 200 * 1024,
        'css_max_bytes' => 150 * 1024,
        'js_max_bytes' => 300 * 1024,
        'max_redirect_hops' => 2,
    ],

    /*
     * Kwaliteitscontrole op AI-teksten (SeoTextQuality). De lengtegrenzen van
     * titel en omschrijving komen uit de drempels hierboven; de scan kent geen
     * ondergrens voor de omschrijving, die staat daarom hier.
     */
    'quality' => [
        'description_min' => 70,
    ],

    'weights' => [
        'error' => 10,
        'warning' => 3,
        'notice' => 1,
    ],

    'retention' => [
        'keep_full_audits' => 10,
        'stale_after_minutes' => 30,
    ],
];
