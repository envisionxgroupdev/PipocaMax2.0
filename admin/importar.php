<?php
require __DIR__ . '/_init.php';

$aba = in_str('aba', 'falta');
if ($aba === 'listas') $aba = 'ano';
$q = in_str('q');
$kind = in_str('kind', 'movie') === 'tv' ? 'tv' : 'movie';
$list = in_str('lista', 'now_playing');
$page = max(1, min(500, in_int('p', 1)));

// Parâmetros do Explorador por Ano (estilo Duoplay)
$yType = in_str('tipo', 'movie');
if (!in_array($yType, ['movie', 'series', 'anime'], true)) $yType = 'movie';
$yKind = $yType === 'movie' ? 'movie' : 'tv';
$yYear = isset($_GET['ano']) ? max(0, min((int)date('Y') + 1, in_int('ano', (int)date('Y')))) : (int)date('Y');
$yGenre = max(0, in_int('genero', 0));
$ySort = in_str('ordem', 'popularity.desc');
if (!in_array($ySort, ['popularity.desc', 'vote_count.desc', 'vote_average.desc', 'release_desc'], true)) $ySort = 'popularity.desc';
$yVotes = max(0, in_int('votos', 0));
$onlyMissing = in_str('faltam') === '1';

$results = [];
$totalPages = 1;
$totalResults = 0;
$genres = [];
$error = '';

$lists = [
    'now_playing' => ['Filmes nos cinemas', 'movie'],
    'upcoming' => ['Filmes em breve', 'movie'],
    'popular_movies' => ['Filmes populares', 'movie'],
    'on_air' => ['Séries no ar', 'series'],
    'popular_tv' => ['Séries populares', 'series'],
    'anime' => ['Animes populares', 'anime'],
];
if (!isset($lists[$list])) $list = 'now_playing';

if (tmdb_configured() && $aba === 'buscar') {
    try {
        $r = $q !== '' ? tmdb_search($kind, $q, $page) : tmdb_list($list, $page);
        $results = $r['results'];
        $totalPages = $r['total_pages'];
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
} elseif (tmdb_configured() && $aba === 'ano') {
    try {
        $genres = tmdb_genres($yKind);
        $what = ['movie' => 'movie', 'series' => 'tv', 'anime' => 'anime'][$yType];
        $r = tmdb_discover_year($what, $yYear, $page, [
            'genre' => $yGenre,
            'sort' => $ySort,
            'min_votes' => $yVotes,
        ]);
        $results = $r['results'];
        $totalPages = $r['total_pages'];
        $totalResults = (int)($r['total_results'] ?? count($results));
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$existing = [];
if ($results) {
    $ids = array_column($results, 'tmdb_id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    foreach (q_all("SELECT id, tmdb_id, type FROM contents WHERE tmdb_id IN ($in)", $ids) as $r) {
        $existing[$r['tmdb_id'] . '-' . ($r['type'] === 'movie' ? 'movie' : 'tv')] = $r['id'];
    }
}
if ($aba === 'ano') {
    $qs = http_build_query([
        'aba' => 'ano',
        'tipo' => $yType,
        'ano' => $yYear,
        'genero' => $yGenre ?: null,
        'ordem' => $ySort !== 'popularity.desc' ? $ySort : null,
        'votos' => $yVotes ?: null,
        'faltam' => $onlyMissing ? '1' : null,
    ]);
    $self = url('admin/importar.php') . '?' . $qs;
} else {
    $qs = http_build_query(array_filter(['aba' => 'buscar', 'q' => $q, 'kind' => $q ? $kind : null, 'lista' => $q ? null : $list]));
    $self = url('admin/importar.php') . ($qs ? '?' . $qs : '');
}

admin_header('Importar do TMDB', 'importar');
?>
<?php if (!tmdb_configured()): ?>
  <div class="panel center">
    <h2>Configure a API do TMDB</h2>
    <p class="muted">Para buscar e importar títulos automaticamente (pôster, sinopse, temporadas e episódios), cadastre sua chave da API do TMDB.</p>
    <a class="btn btn-red" href="<?= e(url('admin/configuracoes.php#tmdb')) ?>">Ir para Configurações</a>
  </div>
<?php else: ?>

<div class="tabs mb big-tabs">
  <a class="<?= $aba === 'ano' ? 'active' : '' ?>" href="<?= e(url('admin/importar.php?aba=ano')) ?>"><?= icon('film') ?> Explorar por Ano</a>
  <a class="<?= $aba === 'falta' ? 'active' : '' ?>" href="<?= e(url('admin/importar.php')) ?>"><?= icon('download') ?> Importar o que falta</a>
  <a class="<?= $aba === 'buscar' ? 'active' : '' ?>" href="<?= e(url('admin/importar.php?aba=buscar')) ?>"><?= icon('search') ?> Buscar e escolher</a>
  <a class="<?= $aba === 'massa' ? 'active' : '' ?>" href="<?= e(url('admin/importar.php?aba=massa')) ?>"><?= icon('download') ?> Em massa (lista de nomes)</a>
</div>

<?php if ($aba === 'massa'): ?>
<section class="panel">
  <div class="panel-head"><h2>Importação em massa</h2></div>
  <p class="muted">Cole um título por linha: pode ser o <b>nome</b> (com o ano, se quiser acertar o filme certo), o <b>ID do TMDB</b> ou o <b>link do TMDB</b>. Dá para colar 50, 100 ou mais de uma vez.</p>
  <div class="form-grid">
    <label class="field span-2"><span>Títulos (um por linha)</span>
      <textarea id="bulk-items" rows="12" placeholder="Duna: Parte Dois 2024&#10;Oppenheimer&#10;693134&#10;https://www.themoviedb.org/movie/872585"></textarea>
    </label>
    <div>
      <label class="field"><span>Tipo</span>
        <select id="bulk-type"><option value="movie">Filmes</option><option value="series">Séries</option><option value="anime">Animes</option></select>
      </label>
      <div class="opt-list">
        <label class="check"><input type="checkbox" id="bulk-release"> Marcar como lançamento</label>
        <label class="check"><input type="checkbox" id="bulk-featured"> Colocar em destaque</label>
        <label class="check"><input type="checkbox" id="bulk-draft"> Importar como rascunho</label>
        <label class="check"><input type="checkbox" id="bulk-update"> Atualizar os que já existem</label>
      </div>
      <p class="muted small" id="bulk-count">0 títulos</p>
      <button class="btn btn-red btn-lg btn-block" id="bulk-start"><?= icon('download') ?> Importar todos</button>
    </div>
  </div>
</section>

<?php elseif ($aba === 'falta'):
  $counts = [];
  foreach (q_all('SELECT type, COUNT(*) n FROM contents GROUP BY type') as $c) $counts[$c['type']] = (int)$c['n'];
  $types = ['movie' => ['Filmes', 'film'], 'series' => ['Séries', 'series'], 'anime' => ['Animes', 'anime']];
  $where = [];
  foreach ($types as $t => $_) {
      $cur = json_decode((string)setting('imp_cursor_' . $t . '_all_years', ''), true);
      $where[$t] = !is_array($cur) ? 'Começa pelos de ' . date('Y') : (!empty($cur['done']) ? 'Já importou todos os anos' : 'Próximos: ' . (int)$cur['year'] . ' › página ' . (int)$cur['page']);
  }
?>
<section class="panel imp-easy">
  <div class="panel-head"><h2>Importar novidades</h2></div>
  <p class="muted">Marque o que quer e clique em <b>Importar agora</b>. O sistema busca no TMDB do ano mais novo para o mais antigo, <b>pula o que já está no site</b> e lembra onde parou — é só clicar de novo quando quiser mais.</p>

  <div class="imp-types" role="group" aria-label="O que importar">
    <?php foreach ($types as $t => [$label, $ico]): ?>
      <label class="imp-type">
        <input type="checkbox" value="<?= $t ?>" data-imp-type checked>
        <span class="imp-type-box">
          <span class="imp-type-top"><?= icon($ico) ?><b><?= $label ?></b><span class="imp-check"><?= icon('check') ?></span></span>
          <strong><?= number_format($counts[$t] ?? 0, 0, ',', '.') ?></strong><small>no site</small>
          <em data-imp-where="<?= $t ?>"><?= e($where[$t]) ?></em>
        </span>
      </label>
    <?php endforeach; ?>
  </div>

  <div class="imp-qty">
    <span class="muted">Quantos títulos novos (no total)</span>
    <div class="seg" role="radiogroup">
      <?php foreach ([20, 50, 100, 200] as $n): ?>
        <label><input type="radio" name="imp-qty" value="<?= $n ?>" <?= $n === 50 ? 'checked' : '' ?>><span><?= $n ?></span></label>
      <?php endforeach; ?>
    </div>
  </div>

  <button class="btn btn-red btn-lg imp-go" id="nf-start"><?= icon('download') ?> Importar agora</button>
  <div class="imp-progress" id="nf-progress" hidden></div>
  <p class="muted small" id="nf-status"></p>
  <p class="muted small" id="nf-last"></p>

  <details class="box-details imp-adv">
    <summary><?= icon('settings') ?> Opções avançadas</summary>
    <div class="imp-adv-body">
      <div class="imp-grid">
        <label class="field"><span>De onde buscar</span>
          <select id="nf-src">
            <option value="all_years">Todos os anos, do mais novo ao mais antigo (padrão)</option>
            <option value="one_year">Só de um ano</option>
            <option value="popular">Mais populares agora</option>
            <option value="top_rated">Mais bem avaliados de todos os tempos</option>
            <option value="trending">Em alta na semana</option>
            <option value="now">Nos cinemas / no ar agora</option>
          </select></label>
        <label class="field" id="nf-year-f" hidden><span>Ano</span><input type="number" id="nf-year" value="<?= date('Y') ?>" min="1950" max="<?= date('Y') + 1 ?>"></label>
      </div>
      <label class="check"><input type="checkbox" id="nf-release"> Marcar os importados como lançamento</label>
      <label class="check"><input type="checkbox" id="nf-restart"> Começar do início (voltar para <?= date('Y') ?>, para pegar lançamentos novos)</label>
    </div>
  </details>
</section>

<?php elseif ($aba === 'ano'):
  $yearListKey = ['movie' => 'year_movie', 'series' => 'year_tv', 'anime' => 'year_anime'][$yType];
  $onSitePage = 0; $missingPage = 0;
  foreach ($results as $r) {
      $k = $r['tmdb_id'] . '-' . ($yKind === 'tv' ? 'tv' : 'movie');
      if (isset($existing[$k])) $onSitePage++; else $missingPage++;
  }
?>
<section class="panel" style="margin-bottom:16px;">
  <div class="panel-head">
    <h2>Explorar catálogo completo por ano</h2>
    <span class="muted small">Veja o pôster de cada título, identifique o que falta e importe com 1 clique</span>
  </div>
  <form class="year-exp-filters" method="get" id="year-exp-form">
    <input type="hidden" name="aba" value="ano">
    <label class="field"><span>Tipo</span>
      <select name="tipo">
        <option value="movie" <?= $yType === 'movie' ? 'selected' : '' ?>>Filmes</option>
        <option value="series" <?= $yType === 'series' ? 'selected' : '' ?>>Séries</option>
        <option value="anime" <?= $yType === 'anime' ? 'selected' : '' ?>>Animes</option>
      </select>
    </label>
    <label class="field"><span>Ano</span>
      <select name="ano">
        <option value="0" <?= $yYear === 0 ? 'selected' : '' ?>>Todos os anos</option>
        <?php for ($yy = (int)date('Y') + 1; $yy >= 1950; $yy--): ?>
          <option value="<?= $yy ?>" <?= $yYear === $yy ? 'selected' : '' ?>><?= $yy ?></option>
        <?php endfor; ?>
      </select>
    </label>
    <label class="field"><span>Gênero</span>
      <select name="genero">
        <option value="0">Todos os gêneros</option>
        <?php foreach ($genres as $g): ?>
          <option value="<?= (int)$g['id'] ?>" <?= $yGenre === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="field"><span>Ordenar por</span>
      <select name="ordem">
        <option value="popularity.desc" <?= $ySort === 'popularity.desc' ? 'selected' : '' ?>>Mais populares</option>
        <option value="vote_count.desc" <?= $ySort === 'vote_count.desc' ? 'selected' : '' ?>>Mais votados</option>
        <option value="vote_average.desc" <?= $ySort === 'vote_average.desc' ? 'selected' : '' ?>>Melhor nota</option>
        <option value="release_desc" <?= $ySort === 'release_desc' ? 'selected' : '' ?>>Mais recentes</option>
      </select>
    </label>
    <label class="field"><span>Votos no TMDB</span>
      <select name="votos">
        <option value="0" <?= $yVotes === 0 ? 'selected' : '' ?>>Todos (catálogo máximo)</option>
        <option value="5" <?= $yVotes === 5 ? 'selected' : '' ?>>5+ votos</option>
        <option value="20" <?= $yVotes === 20 ? 'selected' : '' ?>>20+ votos</option>
      </select>
    </label>
    <div class="year-exp-go">
      <label class="check"><input type="checkbox" name="faltam" value="1" <?= $onlyMissing ? 'checked' : '' ?>> Só os que faltam</label>
      <button class="btn btn-red"><?= icon('search') ?> Filtrar</button>
    </div>
  </form>
  <div class="year-quick-pills">
    <span class="muted small">Atalhos:</span>
    <?php foreach ([date('Y'), date('Y') - 1, date('Y') - 2, date('Y') - 3, date('Y') - 4, 2020, 2015, 2010, 2000, 0] as $qy): ?>
      <a class="chip-btn <?= $yYear === $qy ? 'active' : '' ?>" href="<?= e(url('admin/importar.php?aba=ano&tipo=' . $yType . '&ano=' . $qy . ($yGenre ? '&genero=' . $yGenre : '') . ($yVotes ? '&votos=' . $yVotes : '') . ($onlyMissing ? '&faltam=1' : ''))) ?>">
        <?= $qy === 0 ? 'Todos' : $qy ?>
      </a>
    <?php endforeach; ?>
  </div>
</section>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($results): ?>
  <div class="year-summary-strip">
    <div>
      <b><?= number_format($totalResults, 0, ',', '.') ?></b> título(s) no TMDB
      • Página <b><?= $page ?></b> de <b><?= $totalPages ?></b>
      • Nesta página: <span class="pill pill-ok"><?= $onSitePage ?> no site</span>
      <span class="pill pill-warn"><?= $missingPage ?> faltando</span>
    </div>
    <div class="year-bulk-range" data-year-bulk
         data-list="<?= e($yearListKey) ?>"
         data-type="<?= e($yType) ?>"
         data-year="<?= $yYear ?>"
         data-genre="<?= $yGenre ?>"
         data-sort="<?= e($ySort) ?>"
         data-votes="<?= $yVotes ?>"
         data-total-pages="<?= $totalPages ?>">
      <span>Pág.</span>
      <input type="number" id="ye-from" min="1" max="<?= $totalPages ?>" value="<?= $page ?>">
      <span>até</span>
      <input type="number" id="ye-to" min="1" max="<?= $totalPages ?>" value="<?= min($totalPages, $page + 4) ?>">
      <button type="button" class="btn btn-red" id="year-import-all"><?= icon('download') ?> Importar tudo (pág. selecionadas)</button>
    </div>
  </div>

  <div class="import-bar">
    <label class="check"><input type="checkbox" data-check-all="sel"> Selecionar faltantes</label>
    <label class="check"><input type="checkbox" id="sel-release"> Marcar como lançamento</label>
    <label class="check"><input type="checkbox" id="sel-featured"> Colocar em destaque</label>
    <div style="display:flex; gap:8px; flex-wrap:wrap; margin-left:auto;">
      <button type="button" class="btn" id="sel-start"><?= icon('download') ?> Importar selecionados</button>
      <button type="button" class="btn btn-red" id="year-import-page" <?= $missingPage === 0 ? 'disabled' : '' ?>><?= icon('download') ?> Importar faltantes desta página (<?= $missingPage ?>)</button>
    </div>
  </div>

  <?php $visibleCount = 0; ?>
  <div class="tmdb-grid">
    <?php foreach ($results as $r):
        $has = $existing[$r['tmdb_id'] . '-' . ($yKind === 'tv' ? 'tv' : 'movie')] ?? null;
        if ($onlyMissing && $has) continue;
        $visibleCount++; ?>
      <div class="tmdb-item<?= $has ? ' has' : '' ?>" data-tmdb="<?= (int)$r['tmdb_id'] ?>">
        <label class="tmdb-poster">
          <img loading="lazy" src="<?= e(img($r['poster'], 'w185')) ?>" alt="">
          <?php if (!$has): ?><input type="checkbox" name="sel[]" value="<?= (int)$r['tmdb_id'] ?>" class="tmdb-check"><?php endif; ?>
          <?php if ($has): ?><span class="tmdb-has">✓ No site</span><?php else: ?><span class="tmdb-missing">Falta</span><?php endif; ?>
          <?php if ($r['rating']): ?><span class="tmdb-rating">★ <?= e($r['rating']) ?></span><?php endif; ?>
        </label>
        <div class="tmdb-info">
          <b title="<?= e($r['title']) ?>"><?= e($r['title']) ?></b>
          <small><?= e($r['year'] ?: '—') ?> • ID <?= (int)$r['tmdb_id'] ?></small>
          <input type="hidden" data-type value="<?= e($yType) ?>">
          <?php if ($has): ?>
            <a class="btn btn-sm" href="<?= e(url('admin/conteudo.php?id=' . $has)) ?>">Editar</a>
          <?php else: ?>
            <button type="button" class="btn btn-sm btn-red" data-import-one>Importar</button>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if ($onlyMissing && $visibleCount === 0): ?>
    <div class="panel center muted" style="margin-top:14px;">Todos os 20 títulos desta página já estão no site! Avance para a próxima página abaixo.</div>
  <?php endif; ?>
  <div class="year-bottom-bar">
    <?= paginate($totalPages * 20, 20, $page, $self) ?>
    <?php if ($missingPage > 0): ?>
      <button type="button" class="btn btn-red" data-year-import-page-dup><?= icon('download') ?> Importar tudo desta página (<?= $missingPage ?>)</button>
    <?php endif; ?>
  </div>
<?php elseif (!$error): ?>
  <div class="panel center muted">Nenhum título encontrado para esse filtro.</div>
<?php endif; ?>

<?php else: ?>
<form class="filterbar big" method="get">
  <input type="hidden" name="aba" value="buscar">
  <select name="kind">
    <option value="movie" <?= $kind === 'movie' ? 'selected' : '' ?>>Filmes</option>
    <option value="tv" <?= $kind === 'tv' ? 'selected' : '' ?>>Séries / Animes</option>
  </select>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="Busque no TMDB pelo nome… (ex: Duna, One Piece, The Last of Us)" autofocus>
  <button class="btn btn-red"><?= icon('search') ?> Buscar</button>
</form>

<div class="tabs mb">
  <?php foreach ($lists as $k => [$l]): ?>
    <a class="<?= !$q && $list === $k ? 'active' : '' ?>" href="<?= e(url('admin/importar.php?aba=buscar&lista=' . $k)) ?>"><?= e($l) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($results): ?>
  <div class="import-bar">
    <label class="check"><input type="checkbox" data-check-all="sel"> Selecionar todos desta página</label>
    <label class="check"><input type="checkbox" id="sel-release"> Marcar como lançamento</label>
    <label class="check"><input type="checkbox" id="sel-featured"> Colocar em destaque</label>
    <button class="btn btn-red" id="sel-start"><?= icon('download') ?> Importar selecionados</button>
  </div>

  <div class="tmdb-grid">
    <?php foreach ($results as $r):
        $isTv = $q !== '' ? $kind === 'tv' : ($r['kind'] ?? 'movie') === 'tv';
        $has = $existing[$r['tmdb_id'] . '-' . ($isTv ? 'tv' : 'movie')] ?? null;
        $defType = $isTv ? (!empty($r['is_anime']) ? 'anime' : 'series') : 'movie'; ?>
      <div class="tmdb-item<?= $has ? ' has' : '' ?>" data-tmdb="<?= (int)$r['tmdb_id'] ?>">
        <label class="tmdb-poster">
          <img loading="lazy" src="<?= e(img($r['poster'], 'w185')) ?>" alt="">
          <?php if (!$has): ?><input type="checkbox" name="sel[]" value="<?= (int)$r['tmdb_id'] ?>" class="tmdb-check"><?php endif; ?>
          <?php if ($has): ?><span class="tmdb-has">No site</span><?php endif; ?>
          <?php if ($r['rating']): ?><span class="tmdb-rating">★ <?= e($r['rating']) ?></span><?php endif; ?>
        </label>
        <div class="tmdb-info">
          <b title="<?= e($r['title']) ?>"><?= e($r['title']) ?></b>
          <small><?= e($r['year'] ?: '—') ?> • ID <?= (int)$r['tmdb_id'] ?></small>
          <?php if ($isTv): ?>
            <select class="sm" data-type>
              <option value="series" <?= $defType === 'series' ? 'selected' : '' ?>>Série</option>
              <option value="anime" <?= $defType === 'anime' ? 'selected' : '' ?>>Anime</option>
            </select>
          <?php else: ?>
            <input type="hidden" data-type value="movie">
          <?php endif; ?>
          <?php if ($has): ?>
            <a class="btn btn-sm" href="<?= e(url('admin/conteudo.php?id=' . $has)) ?>">Editar</a>
          <?php else: ?>
            <button class="btn btn-sm btn-red" data-import-one>Importar</button>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?= paginate($totalPages * 20, 20, $page, $self) ?>
<?php elseif (!$error): ?>
  <div class="panel center muted">Nenhum resultado. Tente outro nome.</div>
<?php endif; ?>
<?php endif; ?>

<!-- Fila de importação -->
<div class="modal-q" id="queue" hidden>
  <div class="queue-box">
    <div class="queue-head">
      <h2 id="q-title">Importando…</h2>
      <span class="muted" id="q-status"></span>
    </div>
    <div class="progress"><span id="q-bar"></span></div>
    <div class="queue-stats">
      <span><b id="q-ok">0</b> importados</span>
      <span><b id="q-skip">0</b> já existiam</span>
      <span class="err"><b id="q-err">0</b> com erro</span>
    </div>
    <ul class="queue-log" id="q-log"></ul>
    <div class="btn-row">
      <button class="btn" id="q-stop">Parar</button>
      <a class="btn btn-red" id="q-done" href="<?= e(url('admin/conteudos.php')) ?>" hidden>Ver conteúdos</a>
      <button class="btn" id="q-close" hidden>Fechar</button>
    </div>
    <p class="muted small">Pode deixar esta janela aberta enquanto importa. Séries e animes demoram um pouco mais porque vêm com todos os episódios.</p>
  </div>
</div>
<?php endif; ?>
<?php admin_footer(); ?>
