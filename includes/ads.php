<?php
/** Espaços de anúncio e códigos personalizados (head/body/footer) */

function ad_slots(): array
{
    return [
        'home_top' => ['Início — abaixo do destaque', 'Aparece logo depois do banner grande da página inicial.'],
        'home_middle' => ['Início — entre as fileiras', 'No meio das fileiras de filmes, séries e animes.'],
        'list_top' => ['Catálogos — topo', 'Topo das páginas Filmes, Séries, Animes, Lançamentos e Busca.'],
        'player_above' => ['Acima do player', 'Em filmes, episódios e canais, logo acima do vídeo.'],
        'player_below' => ['Abaixo do player', 'Logo abaixo do vídeo.'],
        'footer' => ['Rodapé (todas as páginas)', 'Antes do rodapé, em todas as páginas do site.'],
    ];
}

function ads_preview_mode(): bool
{
    return is_admin() && isset($_GET['ver_anuncios']) && $_GET['ver_anuncios'] === '1';
}

function ads_visible(): bool
{
    if (ads_preview_mode()) return true;
    return !(setting('ads_hide_admin', '1') === '1' && is_admin());
}

function ad_slot(string $name): string
{
    $preview = ads_preview_mode();
    if (!$preview && (setting('ad_' . $name . '_on') !== '1' || !ads_visible())) return '';
    $code = (string)setting('ad_' . $name);
    if (!$preview && trim($code) === '') return '';
    $dev = setting('ad_' . $name . '_dev', 'all');
    $cls = 'ad-slot ad-' . e($name) . ' ad-dev-' . e($dev);
    if ($preview) {
        $slots = ad_slots();
        $label = $slots[$name][0] ?? $name;
        $on = setting('ad_' . $name . '_on') === '1';
        $hasCode = trim($code) !== '';
        $status = !$on ? 'desativado' : (!$hasCode ? 'sem código' : 'ativo');
        $cls .= ' ad-preview';
        $inner = $hasCode ? $code : '<span class="ad-preview-empty">Nenhum código salvo neste espaço.</span>';
        return '<div class="' . $cls . '" data-ad-preview="' . e($label . ' • ' . $status) . '">' . $inner . '</div>';
    }
    return '<div class="' . $cls . '">' . $code . '</div>';
}

function custom_code(string $where): string
{
    if (setting('code_' . $where . '_on', '1') !== '1') return '';
    if (setting('code_skip_admin') === '1' && is_admin()) return '';
    return (string)setting('code_' . $where);
}

function vast_config(): ?array
{
    if (setting('vast_on') !== '1' || !ads_visible()) return null;
    $mode = setting('vast_mode', 'vast');
    if (!in_array($mode, ['vast', 'banner', 'alternate'], true)) $mode = 'vast';
    $url = clean_url((string)setting('vast_url'));
    $banner = trim((string)setting('vast_banner'));
    $skipUrl = clean_url((string)setting('vast_skip_url'));
    if ($url === '' && $banner === '' && $skipUrl === '') return null;
    if ($mode === 'banner' && $banner === '' && $skipUrl === '') return null;
    $skipRaw = setting('vast_skip', '5');
    $skip = $skipRaw === '' ? 5 : (int)$skipRaw;
    $noticeSec = max(0, min(10, (int)setting('vast_notice_sec', '2')));
    $freq = setting('vast_freq', 'once_content');
    if (!in_array($freq, ['always', 'once_content', '3m', '5m', '10m', '30m'], true)) $freq = 'once_content';
    return [
        'mode' => $mode,
        'url' => $url,
        'banner' => $banner,
        'skipUrl' => $skipUrl,
        'skip' => $skip,
        'noticeSec' => $noticeSec,
        'noticeText' => trim((string)setting('vast_notice_text')) ?: 'Para manter o site gratuito, você verá um breve anúncio antes do vídeo.',
        'freq' => $freq,
        'tv' => setting('vast_on_tv', '0') === '1',
        'color' => setting('vjs_color') ?: '#e50914',
    ];
}
