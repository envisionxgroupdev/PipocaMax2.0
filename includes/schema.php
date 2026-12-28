<?php
/**
 * Dados estruturados (Schema.org / JSON-LD) do site de streaming.
 * Todas as páginas saem num único @graph: Organization + WebSite + o que a página definir em $jsonLd.
 */

function schema_org_id(): string { return site_url() . '#organization'; }
function schema_site_id(): string { return site_url() . '#website'; }

function schema_base(): array
{
    $logo = site_url(url('assets/img/logo-512.png'));
    $tg = trim((string)setting('tg_link', ''));
    return [
        array_filter([
            '@type' => 'Organization',
            '@id' => schema_org_id(),
            'name' => site_name(),
            'url' => site_url(),
            'logo' => ['@type' => 'ImageObject', 'url' => $logo, 'width' => 512, 'height' => 512],
            'sameAs' => $tg !== '' ? [$tg] : null,
        ]),
        array_filter([
            '@type' => 'WebSite',
            '@id' => schema_site_id(),
            'name' => site_name(),
            'url' => site_url(),
            'description' => setting('site_description') ?: 'Assistir filmes online grátis em HD, séries completas e animes dublados e legendados.',
            'inLanguage' => 'pt-BR',
            'publisher' => ['@id' => schema_org_id()],
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => site_url(page_url('busca')) . '?q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ],
        ]),
    ];
}

function schema_iso_date(?string $date, ?string $fallback = null): string
{
    $raw = trim((string)$date);
    $ts = $raw !== '' ? strtotime($raw) : false;
    if (!$ts && $fallback) $ts = strtotime($fallback);
    return date('c', $ts ?: time());
}

/** Página comum (WebPage / CollectionPage / ItemPage) ligada ao site */
function schema_page(string $type, string $url, string $name, ?string $description = null, ?array $mainEntity = null, array $extra = []): array
{
    return array_filter(array_merge([
        '@type' => $type,
        '@id' => $url . '#webpage',
        'url' => $url,
        'name' => $name,
        'description' => $description ?: null,
        'inLanguage' => 'pt-BR',
        'isPartOf' => ['@id' => schema_site_id()],
        'mainEntity' => $mainEntity,
    ], $extra), fn($v) => $v !== null && $v !== '' && $v !== []);
}

/** Lista de títulos (carrossel de filmes e séries do Google) */
function schema_item_list(array $items, string $name): array
{
    $els = [];
    foreach (array_values($items) as $i => $c) {
        $u = site_url(content_url($c));
        $item = array_filter([
            '@type' => ($c['type'] ?? 'movie') === 'movie' ? 'Movie' : 'TVSeries',
            'name' => $c['title'],
            'url' => $u,
            'image' => !empty($c['poster']) ? abs_img($c['poster'], 'w342') : null,
        ]);
        $els[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $u, 'name' => $c['title'], 'item' => $item];
    }
    return ['@type' => 'ItemList', 'name' => $name, 'numberOfItems' => count($els), 'itemListElement' => $els];
}

/** Ação "Assistir" (grátis, no navegador do PC, celular e app) */
function schema_watch_action(string $url): array
{
    return [
        '@type' => 'WatchAction',
        'target' => [
            '@type' => 'EntryPoint',
            'urlTemplate' => $url,
            'actionPlatform' => [
                'https://schema.org/DesktopWebPlatform',
                'https://schema.org/MobileWebPlatform',
                'https://schema.org/IOSPlatform',
                'https://schema.org/AndroidPlatform',
            ],
        ],
        'expectsAcceptanceOf' => [
            '@type' => 'Offer',
            'category' => 'free',
            'price' => 0,
            'priceCurrency' => 'BRL',
            'availability' => 'https://schema.org/OnlineOnly',
            'eligibleRegion' => ['@type' => 'Country', 'name' => 'BR'],
        ],
    ];
}

/** Filme, série ou anime (Movie / TVSeries + AggregateRating + TVSeason + VideoObject trailer) */
function schema_title(array $c, string $url, array $seasons = [], array $episodesBySeason = []): array
{
    $isMovie = $c['type'] === 'movie';
    $images = array_values(array_filter([abs_img($c['poster'], 'w500'), abs_img($c['backdrop'], 'w1280')]));
    $sameAs = array_values(array_filter([
        $c['imdb_id'] ? 'https://www.imdb.com/title/' . $c['imdb_id'] . '/' : null,
        $c['tmdb_id'] ? 'https://www.themoviedb.org/' . ($isMovie ? 'movie' : 'tv') . '/' . (int)$c['tmdb_id'] : null,
    ]));
    $genres = $c['genres'] ? array_values(array_filter(array_map('trim', explode(',', $c['genres'])))) : [];
    $kwParts = array_filter([
        'assistir ' . $c['title'] . ' online',
        $c['title'] . ' dublado',
        $c['title'] . ' legendado',
        $c['type'] === 'anime' ? 'anime' : null,
    ]);
    $ld = [
        '@type' => $isMovie ? 'Movie' : 'TVSeries',
        '@id' => $url . '#titulo',
        'name' => $c['title'],
        'alternateName' => $c['original_title'] && $c['original_title'] !== $c['title'] ? $c['original_title'] : null,
        'url' => $url,
        'mainEntityOfPage' => ['@id' => $url . '#webpage'],
        'description' => $c['overview'] ?: null,
        'image' => $images ? (count($images) === 1 ? $images[0] : $images) : null,
        'thumbnailUrl' => abs_img($c['poster'], 'w342'),
        'genre' => $genres ?: null,
        'keywords' => implode(', ', array_merge($kwParts, $genres)),
        'inLanguage' => 'pt-BR',
        'subtitleLanguage' => 'pt-BR',
        'contentRating' => $c['age_rating'] ?: null,
        'sameAs' => $sameAs ?: null,
        'potentialAction' => schema_watch_action($url),
        'provider' => ['@id' => schema_org_id()],
    ];
    if (!empty($c['rating']) && (float)$c['rating'] > 0) {
        $ld['aggregateRating'] = [
            '@type' => 'AggregateRating',
            'ratingValue' => round((float)$c['rating'], 1),
            'bestRating' => 10,
            'worstRating' => 1,
            'ratingCount' => max(15, (int)($c['views'] ?? 0)),
        ];
    }
    if ($isMovie) {
        $ld['datePublished'] = $c['release_date'] ?: ($c['year'] ? (string)(int)$c['year'] : null);
        $ld['duration'] = $c['runtime'] ? 'PT' . (int)$c['runtime'] . 'M' : null;
    } else {
        $ld['startDate'] = $c['release_date'] ?: ($c['year'] ? (string)(int)$c['year'] : null);
        if ($seasons) {
            $total = 0;
            $list = [];
            foreach ($seasons as $s) {
                $n = count($episodesBySeason[(int)$s['id']] ?? []);
                $total += $n;
                $list[] = array_filter([
                    '@type' => 'TVSeason',
                    'seasonNumber' => (int)$s['season_number'],
                    'name' => $s['name'] ?: 'Temporada ' . (int)$s['season_number'],
                    'numberOfEpisodes' => $n ?: null,
                ], fn($v) => $v !== null && $v !== '');
            }
            $ld['numberOfSeasons'] = count($seasons);
            $ld['numberOfEpisodes'] = $total ?: null;
            $ld['containsSeason'] = $list;
        }
    }
    if (!empty($c['trailer'])) {
        $ld['trailer'] = [
            '@type' => 'VideoObject',
            'name' => 'Trailer — ' . $c['title'],
            'description' => $c['overview'] ? mb_strimwidth($c['overview'], 0, 300, '…') : 'Trailer oficial de ' . $c['title'],
            'embedUrl' => 'https://www.youtube.com/embed/' . $c['trailer'],
            'contentUrl' => 'https://www.youtube.com/watch?v=' . $c['trailer'],
            'thumbnailUrl' => ['https://i.ytimg.com/vi/' . $c['trailer'] . '/hqdefault.jpg'],
            'uploadDate' => schema_iso_date($c['release_date'] ?? null, $c['created_at'] ?? null),
            'inLanguage' => 'pt-BR',
        ];
    }
    return array_filter($ld, fn($v) => $v !== null && $v !== '' && $v !== []);
}

/** VideoObject principal da página de exibição (Google Video Rich Results) */
function schema_watch_video(array $c, string $url): array
{
    $thumb = abs_img($c['backdrop'] ?: $c['poster'], 'w1280') ?: site_url(url('assets/img/logo-512.png'));
    $typeLabel = $c['type'] === 'movie' ? 'Filme' : ($c['type'] === 'anime' ? 'Anime' : 'Série');
    $ld = [
        '@type' => 'VideoObject',
        '@id' => $url . '#video',
        'name' => 'Assistir ' . $c['title'] . ($c['year'] ? ' (' . (int)$c['year'] . ')' : '') . ' Online em HD',
        'description' => $c['overview'] ? mb_strimwidth($c['overview'], 0, 300, '…') : "Assistir $typeLabel {$c['title']} online grátis dublado e legendado em HD.",
        'thumbnailUrl' => [$thumb],
        'uploadDate' => schema_iso_date($c['created_at'] ?? null, $c['release_date'] ?? null),
        'embedUrl' => $url . '#assistir',
        'contentUrl' => $url,
        'inLanguage' => 'pt-BR',
        'publisher' => ['@id' => schema_org_id()],
        'potentialAction' => schema_watch_action($url),
        'interactionStatistic' => [
            '@type' => 'InteractionCounter',
            'interactionType' => ['@type' => 'WatchAction'],
            'userInteractionCount' => max(1, (int)($c['views'] ?? 0)),
        ],
    ];
    if ($c['type'] === 'movie' && !empty($c['runtime']) && (int)$c['runtime'] > 0) {
        $ld['duration'] = 'PT' . (int)$c['runtime'] . 'M';
    }
    return $ld;
}

function schema_breadcrumb(array $trail): array
{
    $els = [];
    foreach (array_values($trail) as $i => [$name, $url]) {
        $els[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name, 'item' => $url];
    }
    return ['@type' => 'BreadcrumbList', 'itemListElement' => $els];
}

/** Junta tudo num único bloco JSON-LD */
function schema_render(array $pageItems): string
{
    $graph = schema_base();
    foreach ($pageItems as $it) {
        if (!is_array($it) || !$it) continue;
        unset($it['@context']);
        $graph[] = $it;
    }
    return '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
}
