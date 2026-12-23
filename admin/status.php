<?php
require __DIR__ . '/_init.php';

if (is_post()) {
    csrf_check();
    $act = in_str('act');
    if ($act === 'deep_check') {
        $res = status_run_deep_check();
        $tv = $res['tv'];
        flash('success', "Diagnóstico concluído: {$tv['online']} canal(is) online, {$tv['degraded']} instável(is), {$tv['offline']} offline.");
    } elseif ($act === 'publish_notice') {
        $svc = in_str('service_key', 'tv');
        $sev = in_str('severity', 'degraded');
        $title = mb_substr(in_str('title'), 0, 160);
        $msg = mb_substr(in_str('message'), 0, 1000);
        if (!isset(status_service_names()[$svc])) $svc = 'tv';
        if (!in_array($sev, ['info', 'degraded', 'outage', 'maintenance'], true)) $sev = 'degraded';
        if ($msg === '') {
            flash('error', 'Escreva a mensagem que vai aparecer para os usuários.');
        } else {
            if ($title === '') {
                $title = ['degraded' => 'Instabilidade temporária', 'maintenance' => 'Manutenção em andamento', 'outage' => 'Serviço temporariamente fora do ar', 'info' => 'Aviso'][$sev];
            }
            // Substitui aviso ativo anterior do mesmo serviço para manter a página limpa
            q("UPDATE service_incidents SET active = 0, resolved_at = NOW() WHERE service_key = ? AND active = 1", [$svc]);
            q('INSERT INTO service_incidents (service_key, title, message, severity, active) VALUES (?, ?, ?, ?, 1)', [$svc, $title, $msg, $sev]);
            flash('success', 'Aviso publicado em "' . status_service_names()[$svc] . '" na página de Status.');
        }
    } elseif ($act === 'resolve_service') {
        $svc = in_str('service_key');
        if (isset(status_service_names()[$svc])) {
            q("UPDATE service_incidents SET active = 0, resolved_at = NOW() WHERE service_key = ? AND active = 1", [$svc]);
            $ov = status_overrides();
            unset($ov[$svc]);
            set_setting('status_overrides', json_encode($ov, JSON_UNESCAPED_UNICODE));
            flash('success', '"' . status_service_names()[$svc] . '" voltou para Operacional.');
        }
    } elseif ($act === 'save_note') {
        set_setting('status_note', mb_substr(in_str('status_note'), 0, 220));
        flash('success', 'Nota geral atualizada.');
    } elseif ($act === 'resolve_incident') {
        q("UPDATE service_incidents SET active = 0, resolved_at = NOW() WHERE id = ?", [in_int('id')]);
        flash('success', 'Aviso marcado como resolvido.');
    } elseif ($act === 'del_incident') {
        q('DELETE FROM service_incidents WHERE id = ?', [in_int('id')]);
        flash('success', 'Registro removido.');
    }
    redirect('admin/status.php');
}

$data = status_collect(true);
$meta = $data['meta'];
$labels = status_meta_map();
$svcNames = status_service_names();
$tv = $data['tv'];

admin_header('Status dos Serviços', 'status');
?>

<div class="panel" style="display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap; margin-bottom:18px;">
  <div>
    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
      <span class="pill <?= $meta['cls'] === 'ok' ? 'pill-ok' : 'pill-warn' ?>"><?= e($meta['label']) ?></span>
      <h2 style="margin:0; font-size:20px;"><?= e($meta['hero']) ?></h2>
    </div>
    <p class="muted small" style="margin:6px 0 0;">
      Última verificação: <b><?= e(status_time_ago($tv['checked_at'])) ?></b> •
      Banco: <b><?= (int)$data['db_ms'] ?> ms</b> •
      Reportes abertos: <b><?= (int)$data['reports_open'] ?></b>
    </p>
  </div>
  <div style="display:flex; gap:8px; flex-wrap:wrap;">
    <a class="btn" href="<?= e(page_url('status')) ?>" target="_blank" rel="noopener"><?= icon('external') ?> Abrir página pública</a>
    <form method="post" style="display:inline;">
      <?= csrf_field() ?><input type="hidden" name="act" value="deep_check">
      <button class="btn btn-red"><?= icon('activity') ?> Verificar serviços agora</button>
    </form>
  </div>
</div>

<?php if ($data['alerts']): ?>
  <section class="panel" style="border:1px solid rgba(229, 9, 20, .45); background:rgba(229, 9, 20, .06); margin-bottom:18px;">
    <div class="panel-head"><h2>Alertas detectados automaticamente</h2></div>
    <div class="stack">
      <?php foreach ($data['alerts'] as $al): ?>
        <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; padding:8px 10px; border-radius:8px; background:rgba(255,255,255,.04);">
          <span><span class="pill pill-warn"><?= $al['lvl'] === 'bad' ? 'Atenção' : ($al['lvl'] === 'warn' ? 'Alerta' : 'Info') ?></span> <?= e($al['msg']) ?></span>
          <?php if ($al['href'] !== 'admin/status.php'): ?><a class="btn btn-sm" href="<?= e(url($al['href'])) ?>">Verificar ›</a><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>

<div class="cols">
  <form method="post" class="panel stack">
    <?= csrf_field() ?><input type="hidden" name="act" value="publish_notice">
    <div class="panel-head"><h2>Informar instabilidade ou aviso</h2></div>
    <p class="muted small" style="margin:0;">Escolha o serviço afetado, marque a situação e escreva o aviso. Ele aparecerá direto dentro do serviço escolhido em <b>/status</b>.</p>

    <label class="field"><span>Qual serviço?</span>
      <select name="service_key">
        <?php foreach ($svcNames as $sk => $sn): ?>
          <option value="<?= e($sk) ?>"><?= e($sn) ?></option>
        <?php endforeach; ?>
      </select>
    </label>

    <label class="field"><span>Situação</span>
      <select name="severity">
        <option value="degraded">Instável (aviso amarelo)</option>
        <option value="maintenance">Em manutenção (aviso azul)</option>
        <option value="outage">Fora do ar (aviso vermelho)</option>
        <option value="info">Somente informativo</option>
      </select>
    </label>

    <label class="field"><span>Título do aviso (opcional)</span>
      <input name="title" maxlength="160" placeholder="Ex.: Ajuste nos servidores de TV Online">
    </label>

    <label class="field"><span>Mensagem para os visitantes</span>
      <textarea name="message" rows="3" maxlength="1000" required placeholder="Ex.: Alguns canais estão passando por manutenção rápida. Voltamos ao normal em breve."></textarea>
    </label>

    <div><button class="btn btn-red"><?= icon('send') ?> Publicar aviso no serviço</button></div>
  </form>

  <section class="panel stack">
    <div class="panel-head"><h2>Serviços na página pública</h2></div>
    <div class="stack">
      <?php foreach ($data['services'] as $sv):
        $m = $labels[$sv['status']] ?? $labels['operational'];
        $inc = $sv['incident'] ?? null;
      ?>
        <div style="padding:12px; border:1px solid var(--line); border-radius:10px; background:rgba(255,255,255,.02);">
          <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
            <div>
              <b><?= e($sv['name']) ?></b>
              <small class="muted" style="display:block;"><?= e($sv['summary']) ?></small>
            </div>
            <div style="display:flex; align-items:center; gap:8px;">
              <span class="pill <?= $m['cls'] === 'ok' ? 'pill-ok' : 'pill-warn' ?>"><?= e($m['label']) ?></span>
              <?php if ($inc || ($sv['override'] ?? 'auto') !== 'auto'): ?>
                <form method="post" style="display:inline;">
                  <?= csrf_field() ?><input type="hidden" name="act" value="resolve_service"><input type="hidden" name="service_key" value="<?= e($sv['key']) ?>">
                  <button class="btn btn-sm"><?= icon('check') ?> Normalizar</button>
                </form>
              <?php endif; ?>
            </div>
          </div>
          <?php if ($inc): ?>
            <div style="margin-top:8px; padding:8px 10px; border-radius:8px; background:rgba(245,158,11,.1); font-size:13px;">
              <b><?= e($inc['title']) ?>:</b> <?= e($inc['message']) ?>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>

    <form method="post" style="margin-top:6px; display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap;">
      <?= csrf_field() ?><input type="hidden" name="act" value="save_note">
      <label class="field" style="flex:1; min-width:200px; margin:0;"><span>Aviso fixo opcional no topo de /status</span>
        <input name="status_note" value="<?= e($data['note']) ?>" maxlength="220" placeholder="Deixe vazio se não quiser aviso fixo">
      </label>
      <button class="btn"><?= icon('check') ?> Salvar nota</button>
    </form>
  </section>
</div>

<section class="panel" style="margin-top:18px;">
  <div class="panel-head">
    <h2>Resumo técnico (TV Online e sistema)</h2>
    <a class="btn btn-sm" href="<?= e(url('admin/canais.php')) ?>">Gerenciar canais</a>
  </div>
  <p class="muted small" style="margin:0 0 10px;">
    Canais TV Online: <b><?= (int)$tv['online'] ?>/<?= (int)$tv['active'] ?> online</b>
    <?php if ($tv['offline'] > 0): ?> • <b style="color:#ff6b73;"><?= (int)$tv['offline'] ?> offline</b><?php endif; ?>
    <?php if ($tv['degraded'] > 0): ?> • <b style="color:#fde047;"><?= (int)$tv['degraded'] ?> instável(is)</b><?php endif; ?>
    • Erros PHP (24h): <b><?= (int)$data['logs']['count_24h'] ?></b>
  </p>
  <?php if ($tv['source_errors']): ?>
    <div class="alert alert-error" style="margin-bottom:10px;">
      <b>Erros nas listas M3U:</b>
      <?php foreach ($tv['source_errors'] as $se): ?>
        <div>• <?= e($se['name']) ?>: <?= e($se['error']) ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <?php if ($tv['channels']): ?>
    <?php $badChannels = array_values(array_filter($tv['channels'], fn($c) => $c['state'] !== 'online' || $c['reports'] > 0)); ?>
    <?php if ($badChannels): ?>
      <div style="overflow:auto; margin-bottom:10px;">
        <table class="tbl">
          <thead><tr><th>Canal com problema</th><th>Status</th><th>HTTP / Erro</th><th>Reportes</th><th>Ação</th></tr></thead>
          <tbody>
            <?php foreach ($badChannels as $ch): ?>
              <tr>
                <td><b><?= e($ch['name']) ?></b></td>
                <td><span class="pill pill-warn"><?= e($ch['state']) ?></span></td>
                <td><small><?= $ch['code'] ? 'HTTP ' . (int)$ch['code'] : e($ch['error'] ?: '—') ?></small></td>
                <td><?= (int)$ch['reports'] ?></td>
                <td><a class="btn btn-sm" href="<?= e(url('admin/canais.php?editar=' . $ch['id'])) ?>">Editar</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($data['logs']['recent']): ?>
    <details id="logs">
      <summary class="small" style="cursor:pointer; color:var(--muted);">Ver últimos registros do sistema (<?= count($data['logs']['recent']) ?>)</summary>
      <pre style="margin:10px 0 0; padding:12px; background:#0d0d0d; border-radius:8px; overflow:auto; max-height:220px; font-size:12px; color:#ddd;"><?= e(implode("\n", $data['logs']['recent'])) ?></pre>
    </details>
  <?php endif; ?>
</section>

<?php if ($data['incidents']): ?>
<section class="panel" style="margin-top:18px;">
  <div class="panel-head"><h2>Histórico de avisos publicados</h2></div>
  <div class="stack">
    <?php foreach ($data['incidents'] as $inc): ?>
      <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; padding:10px 12px; border:1px solid var(--line); border-radius:8px;">
        <div>
          <span class="pill <?= (int)$inc['active'] === 1 ? 'pill-warn' : 'pill-ok' ?>"><?= (int)$inc['active'] === 1 ? 'Ativo' : 'Resolvido' ?></span>
          <b><?= e($inc['title']) ?></b> <small class="muted">• <?= e($svcNames[$inc['service_key']] ?? $inc['service_key']) ?> • <?= date('d/m H:i', strtotime((string)$inc['created_at'])) ?></small>
          <div class="muted small" style="margin-top:4px;"><?= e($inc['message']) ?></div>
        </div>
        <div style="display:flex; gap:6px; align-items:flex-start;">
          <?php if ((int)$inc['active'] === 1): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="resolve_incident"><input type="hidden" name="id" value="<?= (int)$inc['id'] ?>"><button class="btn btn-sm"><?= icon('check') ?> Resolver</button></form>
          <?php endif; ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="del_incident"><input type="hidden" name="id" value="<?= (int)$inc['id'] ?>"><button class="btn btn-sm btn-red"><?= icon('trash') ?></button></form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php admin_footer(); ?>
