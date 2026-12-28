<?php
/**
 * Página de catálogo reutilizável.
 * Defina $catType ('movie' | 'series' | 'anime' | 'release') antes de incluir.
 */
require_once __DIR__ . '/bootstrap.php';
check_maintenance();

$catType = $catType ?? 'movie';
$titles = [
    'movie' => ['Filmes', 'movie'],
    'series' => ['Séries', 'series'],
    'anime' => ['Animes', 'anime'],
    'release' => ['Lançamentos', 'home'],
];
[$heading, $active] = $titles[$catType];

$where = ["status = 'published'"];
$params = [];
if ($catType === 'release') {
    $where[] = 'is_release = 1';
} else {
    $where[] = 'type = ?';
    $params[] = $catType;
}

// Gêneros disponíveis
$genreList = cache_remember('genres:' . $catType, 1800, function () use ($where, $params) {
    $list = [];
    foreach (q_all('SELECT DISTINCT genres FROM contents WHERE ' . implode(' AND ', $where) . " AND genres IS NOT NULL AND genres <> ''", $params) as $g) {
        foreach (explode(',', $g['genres']) as $x) {
            $x = trim($x);
            if ($x !== '') $list[$x] = true;
        }
    }
    $list = array_keys($list);
    sort($list, SORT_LOCALE_STRING);
    return $list;
});

$genre = in_str('genero');
$year = in_int('ano');
$sort = in_str('ordem', 'recentes');

if ($genre !== '') {
    $where[] = 'genres LIKE ?';
    $params[] = '%' . $genre . '%';
}
if ($year > 0) {
    $where[] = 'year = ?';
    $params[] = $year;
}
$orders = [
    'recentes' => 'created_at DESC',
    'lancamento' => 'COALESCE(release_date, created_at) DESC',
    'populares' => 'views DESC',
    'nota' => 'rating DESC',
    'az' => 'title ASC',
];
$order = $orders[$sort] ?? $orders['recentes'];

$perPage = max(12, (int)setting('items_per_page', 30));
$page = max(1, in_int('p', 1));
$whereSql = implode(' AND ', $where);
$total = (int)q_val("SELECT COUNT(*) FROM contents WHERE $whereSql", $params);
$items = q_all(
    "SELECT id, type, title, slug, poster, year, rating, is_release FROM contents WHERE $whereSql ORDER BY $order LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
    $params
);
$years = cache_remember('years', 1800, fn() => q_all('SELECT DISTINCT year FROM contents WHERE year IS NOT NULL AND status = \'published\' ORDER BY year DESC'));

$qs = http_build_query(array_filter(['genero' => $genre, 'ano' => $year ?: null, 'ordem' => $sort !== 'recentes' ? $sort : null]));
$pageUrl = strtok($_SERVER['REQUEST_URI'], '?') . ($qs ? '?' . $qs : '');

$listHeading = $heading
    . ($genre !== '' ? ' de ' . $genre : '')
    . ($year > 0 ? ' de ' . $year : '');
$fullTitle = seo_fill(seo_tpl('list_title'), ['lista' => $listHeading, 'pagina' => seo_page_suffix($page)]);
$pageTitle = $fullTitle;
$pageNames = ['movie' => 'filmes', 'series' => 'series', 'anime' => 'animes', 'release' => 'lancamentos'];
$canonParams = array_filter(['genero' => $genre ?: null, 'ano' => $year ?: null, 'p' => $page > 1 ? $page : null]);
$canonical = site_url(page_url($pageNames[$catType], $canonParams ? http_build_query($canonParams) : ''));
$metaDescription = seo_cut_desc(seo_fill(seo_tpl('list_desc'), ['lista' => $listHeading]));
$metaKeywords = mb_strtolower($listHeading) . ' online gratis, assistir ' . mb_strtolower($listHeading) . ' hd, ' . mb_strtolower($heading) . ' dublados e legendados, ' . site_name();
// Permite indexar páginas de categoria/gênero/ano no Google; bloqueia apenas ordenações alternativas ou páginas vazias
$noindex = ($sort !== 'recentes' || $total === 0);
$trail = [['Início', site_url()], [$heading, site_url(page_url($pageNames[$catType]))]];
if ($genre !== '' || $year > 0) $trail[] = [$listHeading, $canonical];
$jsonLd = [
    schema_page('CollectionPage', $canonical, $pageTitle, $metaDescription, $items ? ['@id' => $canonical . '#lista'] : null),
    $items ? ['@id' => $canonical . '#lista'] + schema_item_list($items, $listHeading) : null,
    schema_breadcrumb($trail),
];
require __DIR__ . '/header.php';
?>
<div class="container page">
  <?= ad_slot('list_top') ?>
  <div class="page-head">
    <h1><?= e($listHeading) ?> <small><?= $total ?> título<?= $total === 1 ? '' : 's' ?></small></h1>
    <form class="filters" method="get">
      <select name="genero" onchange="this.form.submit()">
        <option value="">Todos os gêneros</option>
        <?php foreach ($genreList as $g): ?><option <?= $g === $genre ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?>
      </select>
      <select name="ano" onchange="this.form.submit()">
        <option value="">Ano</option>
        <?php foreach ($years as $y): ?><option value="<?= (int)$y['year'] ?>" <?= (int)$y['year'] === $year ? 'selected' : '' ?>><?= (int)$y['year'] ?></option><?php endforeach; ?>
      </select>
      <select name="ordem" onchange="this.form.submit()">
        <option value="recentes" <?= $sort === 'recentes' ? 'selected' : '' ?>>Adicionados recentemente</option>
        <option value="lancamento" <?= $sort === 'lancamento' ? 'selected' : '' ?>>Data de lançamento</option>
        <option value="populares" <?= $sort === 'populares' ? 'selected' : '' ?>>Mais assistidos</option>
        <option value="nota" <?= $sort === 'nota' ? 'selected' : '' ?>>Melhor avaliados</option>
        <option value="az" <?= $sort === 'az' ? 'selected' : '' ?>>A–Z</option>
      </select>
    </form>
  </div>

  <?php if ($items): ?>
    <div class="grid">
      <?php foreach ($items as $c) echo render_card($c); ?>
    </div>
    <?= paginate($total, $perPage, $page, $pageUrl) ?>
  <?php else: ?>
    <div class="empty"><?= icon('film', 'ico ico-xl') ?><p>Nenhum título encontrado por aqui ainda.</p></div>
  <?php endif; ?>

  <section class="seo-box-public" style="margin-top:34px;">
    <span class="seo-pill"><?= e($heading) ?> • <?= e(site_name()) ?></span>
    <h2>Assistir <?= e($listHeading) ?> Online Grátis em HD Dublado e Legendado</h2>
    <p>Explore o catálogo completo de <b><?= e(mb_strtolower($listHeading)) ?></b> no <?= e(site_name()) ?> com carregamento rápido em qualquer tela. Filtre por gênero ou ano acima para encontrar exatamente o que assistir agora.</p>
    <?php if ($genreList): ?>
      <div class="seo-chips">
        <?php foreach (array_slice($genreList, 0, 10) as $gn): ?>
          <a href="<?= e(page_url($pageNames[$catType], 'genero=' . rawurlencode($gn))) ?>"><?= e($gn) ?></a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/footer.php'; ?>
