<?php
/** @var string $pageTitle  @var string $active */
require_once __DIR__ . '/icons.php';
if (!empty($fullTitle)) {
    $pageTitle = $fullTitle; // já montado pelo modelo de SEO
} else {
    $pageTitle = isset($pageTitle) && $pageTitle ? seo_fill(seo_tpl('other_title'), ['pagina_nome' => $pageTitle]) : (setting('seo_home_title') ?: seo_home_title_default());
}
$rawDesc = trim(preg_replace('/\s+/', ' ', (string)($metaDescription ?? setting('site_description'))));
$metaDescription = ($rawDesc === '' || $rawDesc === 'Filmes Online - Series Online - Animes Online')
    ? seo_home_desc_default()
    : $rawDesc;
$metaKeywords = trim((string)($metaKeywords ?? ''));
$canonical = $canonical ?? null;
$metaImage = ($metaImage ?? null) ?: (setting('seo_og_image') ?: site_url(url('assets/img/logo-512.png')));
$ogType = $ogType ?? 'website';
$noindex = $noindex ?? false;
$jsonLd = $jsonLd ?? [];
$active = $active ?? '';
$user = current_user();
$nav = [
    'home' => [url(''), 'Início', 'home'],
    'movie' => [page_url('filmes'), 'Filmes', 'film'],
    'series' => [page_url('series'), 'Séries', 'series'],
    'anime' => [page_url('animes'), 'Animes', 'anime'],
    'tv' => [page_url('tv'), 'TV Online', 'live'],
    'pedidos' => [page_url('pedidos'), 'Pedidos', 'plus'],
    'app' => [page_url('app'), 'App Android', 'smartphone'],
];
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0b0b0b">
<title><?= e($pageTitle) ?></title>
<meta name="description" content="<?= e(mb_strimwidth($metaDescription, 0, 160, '…')) ?>">
<?php if ($metaKeywords !== ''): ?><meta name="keywords" content="<?= e($metaKeywords) ?>"><?php endif; ?>
<meta name="author" content="<?= e(site_name()) ?>">
<?php if ($noindex): ?><meta name="robots" content="noindex, follow"><?php else: ?><meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1"><?php endif; ?>
<?php if ($canonical): ?><link rel="canonical" href="<?= e($canonical) ?>"><?php endif; ?>
<meta property="og:site_name" content="<?= e(site_name()) ?>">
<meta property="og:locale" content="pt_BR">
<meta property="og:type" content="<?= e($ogType) ?>">
<meta property="og:title" content="<?= e($pageTitle) ?>">
<meta property="og:description" content="<?= e(mb_strimwidth($metaDescription, 0, 200, '…')) ?>">
<?php if ($canonical): ?><meta property="og:url" content="<?= e($canonical) ?>"><?php endif; ?>
<?php if ($metaImage): ?><meta property="og:image" content="<?= e($metaImage) ?>">
<meta property="og:image:alt" content="<?= e($pageTitle) ?>"><?php endif; ?>
<meta name="twitter:card" content="<?= $metaImage ? 'summary_large_image' : 'summary' ?>">
<meta name="twitter:title" content="<?= e($pageTitle) ?>">
<meta name="twitter:description" content="<?= e(mb_strimwidth($metaDescription, 0, 200, '…')) ?>">
<?php if ($metaImage): ?><meta name="twitter:image" content="<?= e($metaImage) ?>"><?php endif; ?>
<?php if (setting('seo_twitter')): ?><meta name="twitter:site" content="@<?= e(ltrim(setting('seo_twitter'), '@')) ?>"><?php endif; ?>
<?php if (setting('google_verification')): ?><meta name="google-site-verification" content="<?= e(setting('google_verification')) ?>"><?php endif; ?>
<?php if (setting('bing_verification')): ?><meta name="msvalidate.01" content="<?= e(setting('bing_verification')) ?>"><?php endif; ?>
<?php if (setting('yandex_verification')): ?><meta name="yandex-verification" content="<?= e(setting('yandex_verification')) ?>"><?php endif; ?>
<?= schema_render($jsonLd) ?>
<?php if (preg_match('/^G-[A-Z0-9]+$/', (string)setting('google_analytics'))): ?>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config',<?= json_encode(setting('google_analytics')) ?>);
(function(){var done=0;function go(){if(done)return;done=1;var s=document.createElement('script');s.async=1;s.src='https://www.googletagmanager.com/gtag/js?id='+<?= json_encode(rawurlencode(setting('google_analytics'))) ?>;document.head.appendChild(s);}
['scroll','touchstart','pointerdown','keydown'].forEach(function(e){addEventListener(e,go,{once:true,passive:true});});addEventListener('load',function(){setTimeout(go,3500);});})();</script>
<?php endif; ?>
<link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="<?= e(url('assets/img/apple-touch-icon.png')) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="preconnect" href="https://image.tmdb.org" crossorigin>
<link rel="dns-prefetch" href="https://image.tmdb.org">
<?php $fontsUrl = 'https://fonts.googleapis.com/css2?family=Bebas+Neue&family=Inter:wght@400;600;700;800&display=swap'; ?>
<link rel="preload" as="style" href="<?= e($fontsUrl) ?>">
<link rel="stylesheet" href="<?= e($fontsUrl) ?>" media="print" onload="this.media='all'">
<noscript><link rel="stylesheet" href="<?= e($fontsUrl) ?>"></noscript>
<?php if (!empty($preloadHero)): ?>
<link rel="preload" as="image" href="<?= e(img($preloadHero, 'w780')) ?>" media="(max-width: 900px)" fetchpriority="high">
<link rel="preload" as="image" href="<?= e(img($preloadHero, 'w1280')) ?>" media="(min-width: 901px)" fetchpriority="high">
<?php endif; ?>
<?php $cssInline = inline_css('css/style.css'); ?>
<?php if ($cssInline !== ''): ?><style><?= $cssInline ?></style><?php else: ?><link rel="stylesheet" href="<?= e(asset('css/style.css')) ?>"><?php endif; ?>
<?= theme_head() ?>
<?= custom_code('head') ?>
</head>
<body class="<?= e(trim(($bodyClass ?? '') . ' ' . theme_body_class() . (tg_on('float') ? ' tg-float-on' : ''))) ?>">
<?= custom_code('body') ?>
<?php $annList = ann_active(); if (!empty($annList['top'])): ?>
<?= ann_render($annList['top']) ?>
<script>(function(){var b=document.currentScript.previousElementSibling;try{if(localStorage.getItem('pm_ann_x:'+b.dataset.ann)){b.remove();return;}}catch(e){}document.documentElement.style.setProperty('--ann',b.offsetHeight+'px');})();</script>
<?php endif; ?>
<header class="topbar" id="topbar">
  <?= theme_header_extras() ?>
  <div class="topbar-inner">
    <?= logo_html() ?>
    <nav class="mainnav">
      <?php foreach ($nav as $k => [$href, $label]): ?>
        <a href="<?= e($href) ?>" class="<?= $active === $k ? 'active' : '' ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
      <?php if ($user): ?><a href="<?= e(page_url('minha-lista')) ?>" class="<?= $active === 'list' ? 'active' : '' ?>">Minha Lista</a><?php endif; ?>
    </nav>
    <div class="topbar-right">
      <form class="search" action="<?= e(page_url('busca')) ?>" method="get" role="search">
        <button type="button" class="search-toggle" aria-label="Buscar"><?= icon('search') ?></button>
        <input type="search" name="q" placeholder="Títulos, gêneros..." value="<?= e($_GET['q'] ?? '') ?>" autocomplete="off">
      </form>
      <?= notif_bell($user) ?>
      <?php if ($user): ?>
        <div class="usermenu">
          <button class="avatar" style="background:<?= e($user['avatar_color']) ?>" aria-label="Minha conta"><?= e(mb_strtoupper(mb_substr($user['name'], 0, 1))) ?></button>
          <div class="usermenu-drop">
            <div class="usermenu-head"><strong><?= e($user['name']) ?></strong><small><?= e($user['email']) ?></small></div>
            <a href="<?= e(page_url('minha-lista')) ?>"><?= icon('heart') ?> Minha Lista</a>
            <a href="<?= e(page_url('pedidos', 'aba=meus')) ?>"><?= icon('plus') ?> Meus pedidos</a>
            <a href="<?= e(page_url('conta')) ?>"><?= icon('user') ?> Minha conta</a>
            <?php if (is_admin()): ?><a href="<?= e(url('admin/')) ?>"><?= icon('settings') ?> Painel administrativo</a><?php endif; ?>
            <a href="<?= e(url('logout.php?t=' . csrf_token())) ?>"><?= icon('logout') ?> Sair</a>
          </div>
        </div>
      <?php else: ?>
        <a class="btn btn-red btn-sm" href="<?= e(page_url('login')) ?>">Entrar</a>
      <?php endif; ?>
    </div>
  </div>
</header>
<?php if ((setting('maintenance') === '1' && is_admin()) || ads_preview_mode()): ?>
  <div class="maint-stack">
    <?php if (setting('maintenance') === '1' && is_admin()): ?>
      <div class="maint-bar">Modo manutenção ATIVO — só administradores estão vendo o site. <a href="<?= e(url('admin/configuracoes.php')) ?>">Desativar</a></div>
    <?php endif; ?>
    <?php if (ads_preview_mode()): ?>
      <div class="maint-bar ad-preview-bar">Pré-visualização de anúncios ativa — as bordas mostram onde cada banner aparece. <a href="<?= e(url('admin/anuncios.php')) ?>">Voltar ao painel</a> · <a href="<?= e(strtok($_SERVER['REQUEST_URI'], '?') ?: url()) ?>">Sair da prévia</a></div>
    <?php endif; ?>
  </div>
<?php endif; ?>
<main class="main">
<?php $fl = flashes(); if ($fl): ?><div class="container flash-wrap"><?= $fl ?></div><?php endif; ?>
