<?php
require __DIR__ . '/_init.php';

if (is_post()) {
    csrf_check();
    $act = in_str('act');
    if ($act === 'settings') {
        set_setting('comments_on', !empty($_POST['comments_on']) ? '1' : '0');
        set_setting('comments_moderate', !empty($_POST['comments_moderate']) ? '1' : '0');
        set_setting('comments_block_links', !empty($_POST['comments_block_links']) ? '1' : '0');
        flash('success', 'Configurações de comentários salvas.');
    } elseif ($act === 'approve') {
        $id = in_int('id');
        q("UPDATE comments SET status = 'visible', reports_count = 0 WHERE id = ?", [$id]);
        q('DELETE FROM comment_reports WHERE comment_id = ?', [$id]);
        flash('success', 'Comentário aprovado.');
    } elseif ($act === 'hide') {
        q("UPDATE comments SET status = 'hidden' WHERE id = ?", [in_int('id')]);
        flash('success', 'Comentário ocultado.');
    } elseif ($act === 'clear_reports') {
        $id = in_int('id');
        q('UPDATE comments SET reports_count = 0 WHERE id = ?', [$id]);
        q('DELETE FROM comment_reports WHERE comment_id = ?', [$id]);
        flash('success', 'Denúncias descartadas.');
    } elseif ($act === 'delete') {
        $id = in_int('id');
        q('DELETE FROM comments WHERE id = ? OR parent_id = ?', [$id, $id]);
        flash('success', 'Comentário excluído.');
    }
    redirect('admin/comentarios.php' . (in_str('f') !== '' ? '?f=' . urlencode(in_str('f')) : ''));
}

$filter = in_str('f', 'all');
if (!in_array($filter, ['all', 'pending', 'reported', 'hidden'], true)) $filter = 'all';

$seenBefore = comments_admin_seen_id();
if (!is_post() && $filter === 'all') {
    comments_mark_admin_seen();
}

$where = '1=1';
if ($filter === 'pending') $where = "c.status = 'pending'";
elseif ($filter === 'reported') $where = "c.reports_count > 0 AND c.status <> 'hidden'";
elseif ($filter === 'hidden') $where = "c.status = 'hidden'";

$counts = [
    'all' => (int)q_val('SELECT COUNT(*) FROM comments'),
    'pending' => (int)q_val("SELECT COUNT(*) FROM comments WHERE status = 'pending'"),
    'reported' => (int)q_val("SELECT COUNT(*) FROM comments WHERE reports_count > 0 AND status <> 'hidden'"),
    'hidden' => (int)q_val("SELECT COUNT(*) FROM comments WHERE status = 'hidden'"),
];

$rows = q_all(
    "SELECT c.*, u.name AS author_name, u.email AS author_email, u.role AS author_role,
            ct.title AS content_title, ct.type AS content_type, ct.slug AS content_slug
     FROM comments c
     JOIN users u ON u.id = c.user_id
     JOIN contents ct ON ct.id = c.content_id
     WHERE $where
     ORDER BY (c.status = 'pending') DESC, (c.reports_count > 0) DESC, c.id DESC
     LIMIT 100"
);

admin_header('Comentários', 'comentarios');
?>

<form method="post" class="panel stack">
  <?= csrf_field() ?>
  <input type="hidden" name="act" value="settings">
  <div class="panel-head">
    <h2>Configurações dos comentários</h2>
    <span class="pill <?= comments_enabled() ? 'pill-ok' : '' ?>"><?= comments_enabled() ? 'Ativo' : 'Desativado' ?></span>
  </div>
  <label class="toggle-row">
    <div><b>Ativar sistema de comentários</b><small>Exibe a área de comentários abaixo dos players em filmes, séries e animes.</small></div>
    <input type="checkbox" name="comments_on" value="1" <?= setting('comments_on', '1') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span>
  </label>
  <label class="toggle-row">
    <div><b>Exigir aprovação antes de publicar</b><small>Quando ligado, novos comentários só aparecem para todos após você aprovar aqui.</small></div>
    <input type="checkbox" name="comments_moderate" value="1" <?= setting('comments_moderate', '0') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span>
  </label>
  <label class="toggle-row">
    <div><b>Bloquear links nos comentários (anti-spam)</b><small>Impede que usuários enviem URLs externas ou links de divulgação.</small></div>
    <input type="checkbox" name="comments_block_links" value="1" <?= setting('comments_block_links', '1') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span>
  </label>
  <div><button class="btn btn-red"><?= icon('check') ?> Salvar configurações</button></div>
</form>

<div class="tabs-bar" style="margin:18px 0 12px; display:flex; gap:8px; flex-wrap:wrap;">
  <?php foreach ([
      'all' => 'Todos',
      'pending' => 'Aguardando aprovação',
      'reported' => 'Denunciados',
      'hidden' => 'Ocultos',
  ] as $fk => $fl): ?>
    <a href="?f=<?= $fk ?>" class="btn btn-sm <?= $filter === $fk ? 'btn-red' : '' ?>"><?= e($fl) ?> (<?= $counts[$fk] ?>)</a>
  <?php endforeach; ?>
</div>

<section class="panel">
  <?php if (!$rows): ?>
    <p class="muted" style="margin:0">Nenhum comentário encontrado neste filtro.</p>
  <?php else: ?>
    <div class="stack">
      <?php foreach ($rows as $r): ?>
        <article class="panel" style="background:rgba(255,255,255,.02); border:1px solid var(--line); padding:14px;">
          <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:8px;">
            <div>
              <b><?= e($r['author_name']) ?></b>
              <small class="muted"> (<?= e($r['author_email']) ?>)</small>
              <?php if ($r['author_role'] === 'admin'): ?><span class="pill pill-ok">Admin</span><?php endif; ?>
              <?php if ((int)$r['id'] > $seenBefore && $r['author_role'] !== 'admin'): ?><span class="pill pill-red">Novo</span><?php endif; ?>
              <?php if ($r['status'] === 'pending'): ?><span class="pill pill-warn">Aguardando</span><?php endif; ?>
              <?php if ($r['status'] === 'hidden'): ?><span class="pill">Oculto</span><?php endif; ?>
              <?php if ((int)$r['reports_count'] > 0): ?><span class="pill pill-warn"><?= (int)$r['reports_count'] ?> denúncia(s)</span><?php endif; ?>
              <?php if ($r['is_spoiler']): ?><span class="pill">Spoiler</span><?php endif; ?>
              <?php if ($r['episode_label']): ?><span class="pill"><?= e($r['episode_label']) ?></span><?php endif; ?>
            </div>
            <small class="muted"><?= date('d/m/Y H:i', strtotime($r['created_at'])) ?></small>
          </div>
          <p style="margin:0 0 8px; white-space:pre-wrap; line-height:1.45;"><?= e($r['body']) ?></p>
          <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
            <a class="small" href="<?= e(content_url(['id' => $r['content_id'], 'type' => $r['content_type'], 'slug' => $r['content_slug']]) . '#comentarios') ?>" target="_blank" rel="noopener">
              <?= icon('external') ?> <?= e($r['content_title']) ?>
            </a>
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
              <?php if ($r['status'] !== 'visible'): ?>
                <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="f" value="<?= e($filter) ?>"><input type="hidden" name="act" value="approve"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm"><?= icon('check') ?> Aprovar</button></form>
              <?php endif; ?>
              <?php if ($r['status'] === 'visible'): ?>
                <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="f" value="<?= e($filter) ?>"><input type="hidden" name="act" value="hide"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm">Ocultar</button></form>
              <?php endif; ?>
              <?php if ((int)$r['reports_count'] > 0): ?>
                <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="f" value="<?= e($filter) ?>"><input type="hidden" name="act" value="clear_reports"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm">Limpar denúncias</button></form>
              <?php endif; ?>
              <form method="post" style="display:inline" onsubmit="return confirm('Excluir este comentário?');"><?= csrf_field() ?><input type="hidden" name="f" value="<?= e($filter) ?>"><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-red"><?= icon('trash') ?> Excluir</button></form>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
<?php admin_footer(); ?>
