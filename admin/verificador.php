<?php
require __DIR__ . '/_init.php';

$apiChecks = [];
if (is_post()) {
    csrf_check();
    $action = in_str('action');
    $stBack = in_str('st', 'broken');
    if ($action === 'test_api_templates') {
        foreach (linkcheck_api_templates_sample() as $t) {
            $apiChecks[] = $t + ['res' => linkcheck_probe($t['url'], $t['kind'])];
        }
    } elseif ($action === 'clear') {
        q('UPDATE players SET check_status = NULL, check_code = NULL, check_msg = NULL, checked_at = NULL');
        q('UPDATE channels SET check_status = NULL, check_code = NULL, check_msg = NULL, checked_at = NULL');
        flash('success', 'Histórico de verificação limpo.');
    } elseif ($action === 'delete_item') {
        $id = in_int('id');
        if (in_str('target') === 'channel') {
            q('DELETE FROM channels WHERE id = ?', [$id]);
            flash('success', 'Canal excluído.');
        } else {
            q('DELETE FROM players WHERE id = ?', [$id]);
            flash('success', 'Player excluído.');
        }
    }
    if ($action !== 'test_api_templates') {
        redirect('admin/verificador.php?st=' . urlencode($stBack));
    }
}

$counts = linkcheck_counts();
$st = in_str('st', 'broken');
if (!in_array($st, ['broken', 'warn', 'ok', 'unchecked', 'all'], true)) $st = 'broken';
$search = trim(in_str('q'));

$filterSql = static function (string $alias, string $st): string {
    if ($st === 'all') return '1=1';
    if ($st === 'unchecked') return "{$alias}.check_status IS NULL";
    return "{$alias}.check_status = " . db()->quote($st);
};

$pWhere = $filterSql('p', $st);
$cWhere = $filterSql('ch', $st);
$pParams = [];
$cParams = [];

if ($search !== '') {
    $like = '%' . $search . '%';
    $pWhere .= ' AND (COALESCE(c1.title, c2.title, "") LIKE ? OR p.name LIKE ? OR p.url LIKE ?)';
    $pParams = [$like, $like, $like];
    $cWhere .= ' AND (ch.name LIKE ? OR ch.url LIKE ?)';
    $cParams = [$like, $like];
}

$players = q_all(
    "SELECT 'player' AS target, p.id, p.name, p.url, p.kind, p.maint AS is_hidden,
            p.check_status, p.check_code, p.check_msg, p.checked_at,
            p.content_id, p.episode_id,
            COALESCE(c1.id, c2.id) AS cid,
            COALESCE(c1.title, c2.title) AS title,
            COALESCE(c1.type, c2.type) AS ctype,
            s.season_number, e.episode_number
     FROM players p
     LEFT JOIN contents c1 ON c1.id = p.content_id
     LEFT JOIN episodes e ON e.id = p.episode_id
     LEFT JOIN seasons s ON s.id = e.season_id
     LEFT JOIN contents c2 ON c2.id = e.content_id
     WHERE {$pWhere}
     ORDER BY p.checked_at DESC, p.id DESC
     LIMIT 250",
    $pParams
);

$channels = q_all(
    "SELECT 'channel' AS target, ch.id, ch.name, ch.url, ch.kind,
            (ch.status = 'inactive') AS is_hidden,
            ch.check_status, ch.check_code, ch.check_msg, ch.checked_at
     FROM channels ch
     WHERE {$cWhere}
     ORDER BY ch.checked_at DESC, ch.id DESC
     LIMIT 150",
    $cParams
);

$rows = array_merge($players, $channels);
usort($rows, static function (array $a, array $b): int {
    $ord = ['broken' => 0, 'warn' => 1, '' => 2, 'ok' => 3];
    $oa = $ord[(string)($a['check_status'] ?? '')] ?? 2;
    $ob = $ord[(string)($b['check_status'] ?? '')] ?? 2;
    if ($oa !== $ob) return $oa <=> $ob;
    return strcmp((string)($b['checked_at'] ?? ''), (string)($a['checked_at'] ?? ''));
});
$rows = array_slice($rows, 0, 300);

admin_header('Verificador de links', 'verificador');
?>
<div class="stats">
  <div class="stat"><span class="stat-ico"><?= icon('link') ?></span><b><?= $counts['total'] ?></b><small>Links cadastrados</small></div>
  <a class="stat<?= $counts['broken'] ? ' stat-alert' : '' ?>" href="<?= e(url('admin/verificador.php?st=broken')) ?>"><span class="stat-ico"><?= icon('flag') ?></span><b><?= $counts['broken'] ?></b><small>Quebrados</small></a>
  <a class="stat" href="<?= e(url('admin/verificador.php?st=warn')) ?>"><span class="stat-ico"><?= icon('info') ?></span><b><?= $counts['warn'] ?></b><small>Atenção (403/3xx)</small></a>
  <a class="stat" href="<?= e(url('admin/verificador.php?st=ok')) ?>"><span class="stat-ico"><?= icon('check') ?></span><b><?= $counts['ok'] ?></b><small>Online</small></a>
  <a class="stat" href="<?= e(url('admin/verificador.php?st=unchecked')) ?>"><span class="stat-ico"><?= icon('search') ?></span><b><?= $counts['unchecked'] ?></b><small>Não verificados</small></a>
</div>

<section class="panel">
  <div class="panel-head">
    <h2>Testar players e canais automaticamente</h2>
    <?php if ($counts['total'] - $counts['unchecked'] > 0): ?>
      <form method="post" class="inline" data-confirm="Limpar o status de verificação de todos os links?">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="clear">
        <input type="hidden" name="st" value="<?= e($st) ?>">
        <button class="btn btn-sm">Limpar histórico</button>
      </form>
    <?php endif; ?>
  </div>
  <p class="muted small mb">Faz uma requisição leve (sem baixar vídeos inteiros) para detectar links fora do ar antes dos usuários reportarem. Links com proteção anti-bot (403) aparecem como <b>Atenção</b> para conferência manual.</p>
  <div class="filterbar">
    <select id="lc-scope">
      <option value="pending">Não verificados e com problema (<?= $counts['unchecked'] + $counts['broken'] + $counts['warn'] ?>)</option>
      <option value="all">Todos os links (<?= $counts['total'] ?>)</option>
      <option value="players">Somente players de filmes/séries (<?= $counts['players_total'] ?>)</option>
      <option value="channels">Somente canais de TV (<?= $counts['channels_total'] ?>)</option>
    </select>
    <button type="button" class="btn btn-red" id="lc-start"><?= icon('play') ?> Iniciar verificação</button>
  </div>

  <div class="queue-box lc-queue" id="lc-queue" hidden>
    <div class="queue-head">
      <h2 id="lc-title">Verificando links…</h2>
      <span class="muted small" id="lc-status">0 de 0</span>
    </div>
    <div class="progress"><span id="lc-bar"></span></div>
    <div class="queue-stats">
      <div><b id="lc-ok">0</b> Online</div>
      <div><b id="lc-warn">0</b> Atenção</div>
      <div class="err"><b id="lc-err">0</b> Quebrados</div>
    </div>
    <ul class="queue-log" id="lc-log"></ul>
    <div class="btn-row">
      <button type="button" class="btn btn-sm" id="lc-stop">Parar</button>
      <button type="button" class="btn btn-sm btn-red" id="lc-reload" hidden>Atualizar tabela</button>
    </div>
  </div>
</section>

<section class="panel">
  <div class="panel-head">
    <h2>Testar modelos da API de players</h2>
    <form method="post" class="inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="test_api_templates">
      <input type="hidden" name="st" value="<?= e($st) ?>">
      <button class="btn btn-sm btn-red"><?= icon('play') ?> Testar API de players agora</button>
    </form>
  </div>
  <p class="muted small">Verifica os players globais configurados em <a href="<?= e(url('admin/configuracoes.php#players')) ?>" style="text-decoration:underline">Configurações › API de players</a> (Player 1, Player 2, Player 3, etc.) usando um título real do catálogo, incluindo detecção de 404 e bloqueio <code>X-Frame-Options</code>.</p>
  <?php if ($apiChecks): ?>
    <div class="table-wrap" style="margin-top:12px;margin-bottom:0">
      <table class="table compact">
        <thead><tr><th>Player</th><th>Teste em</th><th>URL</th><th>Resultado</th></tr></thead>
        <tbody>
          <?php foreach ($apiChecks as $ac): ?>
            <tr>
              <td><b><?= e($ac['name']) ?></b></td>
              <td class="muted small"><?= e($ac['scope']) ?></td>
              <td><div class="ellipsis" title="<?= e($ac['url']) ?>"><code><?= e($ac['url']) ?></code></div></td>
              <td><?= linkcheck_pill($ac['res']['status'], $ac['res']['code'], $ac['res']['msg']) ?> <small class="muted"><?= e($ac['res']['msg']) ?></small></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<div class="toolbar">
  <div class="tabs">
    <a class="<?= $st === 'broken' ? 'active' : '' ?>" href="<?= e(url('admin/verificador.php?st=broken')) ?>">Quebrados <small>(<?= $counts['broken'] ?>)</small></a>
    <a class="<?= $st === 'warn' ? 'active' : '' ?>" href="<?= e(url('admin/verificador.php?st=warn')) ?>">Atenção <small>(<?= $counts['warn'] ?>)</small></a>
    <a class="<?= $st === 'ok' ? 'active' : '' ?>" href="<?= e(url('admin/verificador.php?st=ok')) ?>">Online <small>(<?= $counts['ok'] ?>)</small></a>
    <a class="<?= $st === 'unchecked' ? 'active' : '' ?>" href="<?= e(url('admin/verificador.php?st=unchecked')) ?>">Não verificados <small>(<?= $counts['unchecked'] ?>)</small></a>
    <a class="<?= $st === 'all' ? 'active' : '' ?>" href="<?= e(url('admin/verificador.php?st=all')) ?>">Todos <small>(<?= $counts['total'] ?>)</small></a>
  </div>
  <form class="filterbar" method="get" style="margin:0">
    <input type="hidden" name="st" value="<?= e($st) ?>">
    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Filtrar título ou URL…">
    <button class="btn btn-sm">Buscar</button>
  </form>
</div>

<div class="table-wrap">
  <table class="table">
    <thead>
      <tr>
        <th>Onde</th>
        <th>Player / Tipo</th>
        <th>URL</th>
        <th>Status</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r):
      $isCh = $r['target'] === 'channel';
      $slotKey = $r['target'] . '-' . (int)$r['id'];
      $editUrl = $isCh
          ? url('admin/canais.php?id=' . (int)$r['id'])
          : url(!empty($r['episode_id']) ? 'admin/episodio.php?id=' . (int)$r['episode_id'] : 'admin/conteudo.php?id=' . (int)$r['cid'] . '#players');
      $maintLabel = $isCh
          ? (!empty($r['is_hidden']) ? 'Reativar' : 'Desativar')
          : (!empty($r['is_hidden']) ? 'Tirar manutenção' : 'Em manutenção');
    ?>
      <tr>
        <td>
          <?php if ($isCh): ?>
            <a href="<?= e($editUrl) ?>"><b><?= e($r['name']) ?></b></a>
            <small class="block muted">Canal de TV</small>
          <?php else: ?>
            <a href="<?= e($editUrl) ?>"><b><?= e($r['title'] ?: '(Sem título)') ?></b></a>
            <small class="block muted"><?= e(type_label((string)($r['ctype'] ?? 'movie'))) ?><?= !empty($r['episode_number']) ? ' • T' . (int)$r['season_number'] . ':E' . (int)$r['episode_number'] : '' ?></small>
          <?php endif; ?>
        </td>
        <td>
          <b><?= e($r['name']) ?></b>
          <small class="block muted"><?= e(strtoupper((string)$r['kind'])) ?></small>
        </td>
        <td>
          <div class="ellipsis" title="<?= e($r['url']) ?>"><code><?= e($r['url']) ?></code></div>
        </td>
        <td>
          <span class="lc-slot" data-lc-slot="<?= e($slotKey) ?>"><?= linkcheck_pill($r['check_status'] ?? null, isset($r['check_code']) ? (int)$r['check_code'] : null, $r['check_msg'] ?? null) ?></span>
          <small class="block muted" data-lc-msg="<?= e($slotKey) ?>"><?= e($r['check_msg'] ?: 'Ainda não testado') ?><?= !empty($r['checked_at']) ? ' • ' . e(time_ago($r['checked_at'])) : '' ?></small>
        </td>
        <td class="actions">
          <button type="button" class="btn btn-sm" data-lc-btn="<?= e($r['target']) ?>" data-lc-id="<?= (int)$r['id'] ?>">Testar</button>
          <button type="button" class="btn btn-sm<?= !empty($r['is_hidden']) ? ' btn-red' : '' ?>" data-lc-maint="<?= e($r['target']) ?>" data-lc-id="<?= (int)$r['id'] ?>"><?= e($maintLabel) ?></button>
          <a class="btn-ghost" href="<?= e($r['url']) ?>" target="_blank" rel="noopener" title="Abrir link"><?= icon('external') ?></a>
          <?= delete_button('', ['action' => 'delete_item', 'target' => $r['target'], 'id' => $r['id'], 'st' => $st], 'Excluir', 'Excluir este link definitivamente?') ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
      <tr><td colspan="5" class="empty-cell">Nenhum link nesta categoria. <?= $st === 'broken' ? '🎉' : '' ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?php admin_footer(); ?>
