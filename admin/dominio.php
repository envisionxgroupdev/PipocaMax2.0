<?php
require __DIR__ . '/_init.php';

$host = domain_current_host();
$httpsNow = domain_request_https();

if (is_post()) {
    csrf_check();
    $action = in_str('action');
    try {
        switch ($action) {
            case 'save':
                $new = domain_clean(in_str('domain_main'));
                if (in_str('domain_main') !== '' && $new === '') {
                    throw new RuntimeException('Domínio inválido. Digite só o domínio, ex.: pipocamax.com');
                }
                $prev = domain_clean((string)setting('domain_main'));
                $old = array_values(array_unique(array_filter(
                    array_map('domain_clean', preg_split('/\R/', (string)($_POST['domain_old'] ?? ''))),
                    fn($d) => $d !== '' && $d !== $new
                )));
                // O domínio que estava ativo entra automaticamente na lista de antigos
                if ($prev !== '' && $prev !== $new && setting('domain_active') === '1' && !in_array($prev, $old, true)) {
                    $old[] = $prev;
                }
                set_setting('domain_old', implode("\n", $old));
                set_setting('domain_https', isset($_POST['domain_https']) ? '1' : '0');
                set_setting('domain_redirect_code', in_str('domain_redirect_code') === '302' ? '302' : '301');
                set_setting('domain_auto_links', isset($_POST['domain_auto_links']) ? '1' : '0');
                set_setting('domain_auto_tg', isset($_POST['domain_auto_tg']) ? '1' : '0');

                if ($new !== $prev) {
                    set_setting('domain_prev_active', $prev !== '' && setting('domain_active') === '1' ? $prev : '');
                    set_setting('domain_main', $new);
                    // Ativa direto se você já está acessando pelo domínio novo
                    set_setting('domain_active', $new !== '' && $host === $new ? '1' : '0');
                }
                cache_bump();
                if ($new === '') {
                    flash('success', 'Domínio oficial removido: o site usa o endereço por onde for acessado.');
                } elseif (setting('domain_active') === '1' && $new !== $prev) {
                    $autoLinks = setting('domain_auto_links', '1') === '1';
                    $autoTg = setting('domain_auto_tg', '1') === '1';
                    $linksMoved = 0;
                    if ($autoLinks && $prev !== '') {
                        $res = domain_replace_links($prev, $new, true);
                        $linksMoved = array_sum(array_column($res, 'n'));
                    }
                    $tgMsg = '';
                    if ($autoTg) {
                        $tg = domain_sync_telegram(domain_scheme(), $new);
                        $tgMsg = ' ' . $tg['msg'];
                    }
                    domain_history_add($prev ?: $host, $new, $linksMoved, domain_redirect_code(), 'Troca direta');
                    flash('success', "Domínio oficial atualizado para {$new}!" . ($linksMoved ? " {$linksMoved} link(s) atualizado(s) no banco." : '') . $tgMsg);
                } elseif (setting('domain_active') === '1') {
                    flash('success', "Configurações salvas. O domínio oficial continua {$new}.");
                } else {
                    flash('success', "Salvo. Agora teste e abra o painel pelo domínio {$new} para ativar (passo 2).");
                }
                break;

            case 'activate':
                $main = domain_clean((string)setting('domain_main'));
                if ($main === '' || $host !== $main) {
                    throw new RuntimeException("Para ativar com segurança, abra este painel pelo endereço https://{$main}/admin/dominio.php");
                }
                if (setting('domain_https', '1') === '1' && !$httpsNow) {
                    throw new RuntimeException('O HTTPS ainda não está funcionando neste domínio. Ative o SSL na hospedagem ou desligue "Forçar HTTPS".');
                }
                $prev = domain_clean((string)setting('domain_prev_active'));
                if ($prev === '') {
                    $olds = domain_old_list();
                    $prev = $olds[0] ?? '';
                }
                set_setting('domain_active', '1');
                set_setting('domain_prev_active', '');

                $linksMoved = 0;
                if (setting('domain_auto_links', '1') === '1' && $prev !== '' && $prev !== $main) {
                    $res = domain_replace_links($prev, $main, true);
                    $linksMoved = array_sum(array_column($res, 'n'));
                }
                $tgMsg = '';
                if (setting('domain_auto_tg', '1') === '1') {
                    $tg = domain_sync_telegram(domain_scheme(), $main);
                    $tgMsg = ' ' . $tg['msg'];
                }
                domain_history_add($prev ?: '—', $main, $linksMoved, domain_redirect_code(), 'Ativação confirmada');
                cache_bump();
                flash('success', "Pronto! {$main} é agora o domínio oficial (" . domain_redirect_code() . ")." . ($linksMoved ? " {$linksMoved} link(s) trocado(s) no banco." : '') . $tgMsg);
                break;

            case 'deactivate':
                set_setting('domain_active', '0');
                cache_bump();
                flash('success', 'Redirecionamento desligado. O site responde em qualquer domínio que aponte para ele.');
                break;

            case 'sync_tg':
                $target = domain_main() ?: $host;
                $tg = domain_sync_telegram($target === domain_main() ? domain_scheme() : ($httpsNow ? 'https' : 'http'), $target);
                flash($tg['webhook'] === 'error' ? 'error' : 'success', $tg['msg']);
                break;

            case 'links_check':
            case 'links_apply':
                $old = domain_clean(in_str('old'));
                $new = domain_clean(in_str('new'));
                if ($old === '' || $new === '' || $old === $new) {
                    throw new RuntimeException('Informe o domínio antigo e o novo (diferentes).');
                }
                $res = domain_replace_links($old, $new, $action === 'links_apply');
                $total = array_sum(array_column($res, 'n'));
                $_SESSION['domain_links'] = ['old' => $old, 'new' => $new, 'res' => $res, 'applied' => $action === 'links_apply'];
                if ($action === 'links_apply' && $total > 0) {
                    domain_history_add($old, $new, $total, domain_redirect_code(), 'Troca manual de links');
                }
                flash(
                    $total ? 'success' : 'info',
                    $action === 'links_apply'
                        ? "Links trocados: {$total} registro(s) agora usam {$new}."
                        : ($total ? "Encontrei {$total} registro(s) com {$old}. Confira abaixo e clique em Trocar." : "Nenhum link com {$old} salvo no banco.")
                );
                redirect('admin/dominio.php#links');

            case 'clear_history':
                set_setting('domain_history', '[]');
                flash('success', 'Histórico de trocas limpo.');
                break;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/dominio.php');
}

$main = domain_clean((string)setting('domain_main'));
$active = domain_main() !== '';
$killed = is_file(DOMAIN_KILL_FILE);
$olds = domain_old_list();
$history = domain_history();
$redCode = domain_redirect_code();
$links = $_SESSION['domain_links'] ?? null;
unset($_SESSION['domain_links']);
$suggestOld = $olds[0] ?? ($main !== '' && $host !== $main ? $host : '');
$effectiveBase = ($active ? domain_scheme() . '://' . $main : ($httpsNow ? 'https' : 'http') . '://' . $host) . BASE_URL;
$cronKey = (string)setting('auto_cron_key');

$checklistItems = [
    ['Registrar e apontar o domínio novo na hospedagem', 'Adicione o domínio novo ao mesmo site (Hostinger › Sites › Domínios) ou aponte o DNS A/CNAME no Cloudflare.'],
    ['Ativar o certificado SSL (HTTPS)', 'Confira no Diagnóstico ao lado se o SSL já está ativo e válido antes de ligar o redirecionamento.'],
    ['Manter o domínio antigo apontando para esta hospedagem', 'Se possível, mantenha o antigo ativo por meses para os redirecionamentos 301/302 levarem visitantes e SEO ao novo.'],
    ['Testar DNS + SSL + Identidade e ativar (passos 1 e 2)', 'A ativação só libera quando o domínio novo realmente abre este mesmo site.'],
    ['Conferir links no banco e Robô do Telegram', 'Com a sincronização automática ligada, links e webhook do Telegram atualizam juntos na ativação.'],
    ['Google Search Console: verificar o novo domínio', 'Adicione a nova propriedade e cole a tag em <a href="' . e(url('admin/seo.php#buscadores')) . '">SEO › Buscadores</a>.'],
    ['Google Search Console: "Mudança de endereço"', 'Se a troca for definitiva (301), avise o Google na propriedade antiga › Configurações › Mudança de endereço.'],
    ['Enviar novo Sitemap aos buscadores', 'Copie o link do Sitemap acima e envie no Google Search Console e Bing Webmaster.'],
    ['CAPTCHA e Cloudflare Turnstile', 'Se usa CAPTCHA (<a href="' . e(url('admin/seguranca.php')) . '">Segurança</a>), inclua o domínio novo na lista de domínios autorizados.'],
    ['Anúncios, redes sociais e grupos', 'Atualize o domínio na bio, canal/grupo do Telegram e nos painéis de anúncios que validam domínio.'],
];

admin_header('Domínio', 'dominio');
?>
<section class="panel dom-status">
  <div class="dom-cards dom-cards-4">
    <div>
      <small>Acesso atual</small>
      <b><?= $httpsNow ? 'https' : 'http' ?>://<?= e($host) ?></b>
      <span class="pill <?= $httpsNow ? 'pill-ok' : 'pill-warn' ?>"><?= $httpsNow ? 'HTTPS ativo' : 'Sem HTTPS' ?></span>
    </div>
    <div>
      <small>Domínio oficial</small>
      <b><?= $main !== '' ? e(domain_scheme() . '://' . $main) : '— (usa o endereço acessado)' ?></b>
      <?php if ($main !== ''): ?>
        <span class="pill <?= $active ? 'pill-ok' : ($killed ? 'pill-red' : 'pill-warn') ?>">
          <?= $active ? "Ativo • HTTP {$redCode}" : ($killed ? 'Desligado (emergência)' : 'Aguardando ativação') ?>
        </span>
      <?php endif; ?>
    </div>
    <div>
      <small>Domínios antigos (<?= $redCode ?>)</small>
      <b><?= count($olds) ?></b>
      <span class="muted small"><?= $active ? 'Redirecionando ao oficial' : 'Inativos no momento' ?></span>
    </div>
    <div>
      <small>Última troca</small>
      <b><?= !empty($history[0]['to']) ? e($history[0]['to']) : 'Nenhuma' ?></b>
      <span class="muted small"><?= !empty($history[0]['at']) ? e(time_ago($history[0]['at'])) : 'Sem histórico' ?></span>
    </div>
  </div>

  <div class="dom-urls">
    <span class="muted small">Links rápidos deste domínio:</span>
    <?php foreach ([
      ['Sitemap', $effectiveBase . '/sitemap_v2.xml'],
      ['Robots', $effectiveBase . '/robots.txt'],
      ['Webhook TG', $effectiveBase . '/tgwebhook.php'],
      ['Cron', $effectiveBase . '/cron.php' . ($cronKey ? '?key=' . $cronKey : '')],
    ] as [$lbl, $u]): ?>
      <button type="button" class="dom-copy-chip" data-copy-text="<?= e($u) ?>" title="<?= e($u) ?>">
        <b><?= e($lbl) ?></b>
        <code><?= e(preg_replace('~^https?://~', '', $u)) ?></code>
      </button>
    <?php endforeach; ?>
  </div>
</section>

<div class="cols dom-cols">
  <div class="stack">
    <form method="post" class="panel stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <h2><span class="dom-step">1</span> Configurar domínio e rotação</h2>

      <div class="cols">
        <label class="field">
          <span>Domínio oficial (sem https://)</span>
          <input name="domain_main" id="dom-main-input" value="<?= e($main) ?>" placeholder="pipocamax.com" autocomplete="off">
        </label>
        <label class="field">
          <span>Tipo de redirecionamento</span>
          <select name="domain_redirect_code">
            <option value="301" <?= $redCode === 301 ? 'selected' : '' ?>>301 Permanente (recomendado p/ Google SEO)</option>
            <option value="302" <?= $redCode === 302 ? 'selected' : '' ?>>302 Temporário (ideal p/ troca frequente sem cache)</option>
          </select>
        </label>
      </div>

      <label class="toggle-row">
        <div><b>Forçar HTTPS (cadeado)</b><small>Redireciona HTTP para HTTPS automaticamente quando o SSL estiver ativo.</small></div>
        <input type="checkbox" name="domain_https" id="dom-https-input" value="1" <?= setting('domain_https', '1') === '1' ? 'checked' : '' ?>>
        <span class="switch-ui"></span>
      </label>

      <label class="toggle-row">
        <div><b>Trocar links salvos no banco ao ativar</b><small>Atualiza automaticamente players, imagens, avisos e configurações do domínio anterior para o novo.</small></div>
        <input type="checkbox" name="domain_auto_links" value="1" <?= setting('domain_auto_links', '1') === '1' ? 'checked' : '' ?>>
        <span class="switch-ui"></span>
      </label>

      <label class="toggle-row">
        <div><b>Sincronizar Robô e Webhook do Telegram ao ativar</b><small>Atualiza o endereço do robô e re-registra o webhook no novo domínio (se HTTPS estiver ativo).</small></div>
        <input type="checkbox" name="domain_auto_tg" value="1" <?= setting('domain_auto_tg', '1') === '1' ? 'checked' : '' ?>>
        <span class="switch-ui"></span>
      </label>

      <label class="field">
        <span>Domínios antigos que redirecionam para o oficial (um por linha)</span>
        <textarea name="domain_old" rows="3" placeholder="pipocamax.im"><?= e(implode("\n", $olds)) ?></textarea>
        <small class="muted">Sempre que você ativar um domínio novo, o domínio anterior entra automaticamente nesta lista.</small>
      </label>

      <div class="btn-row">
        <button class="btn btn-red"><?= icon('check') ?> Salvar configurações</button>
      </div>
    </form>

    <section class="panel stack" id="ativar">
      <h2><span class="dom-step">2</span> Diagnóstico técnico e ativação</h2>
      <?php $diagDomain = $main !== '' ? $main : $host; ?>
      <p class="muted small">Verifica pelo servidor se o <b>DNS</b>, o <b>SSL (HTTPS)</b> e a <b>identidade do site</b> já estão respondendo corretamente antes de ativar.</p>

      <div class="btn-row">
        <button type="button" class="btn" id="dom-diag-btn" data-dom-target="<?= e($diagDomain) ?>"><?= icon('search') ?> Executar diagnóstico (<?= e($diagDomain) ?>)</button>
        <?php if (setting('tgbot_search') === '1' || setting('tgbot_on') === '1'): ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="sync_tg"><button class="btn"><?= icon('send') ?> Sincronizar Telegram</button></form>
        <?php endif; ?>
      </div>

      <div class="dom-diag-grid" id="dom-diag-out" hidden>
        <div class="dom-diag-card" data-diag="dns"><b>DNS</b><span class="pill">…</span><small class="muted"></small></div>
        <div class="dom-diag-card" data-diag="ssl"><b>SSL / HTTPS</b><span class="pill">…</span><small class="muted"></small></div>
        <div class="dom-diag-card" data-diag="ping"><b>Identidade</b><span class="pill">…</span><small class="muted"></small></div>
      </div>

      <?php if ($main === ''): ?>
        <p class="muted small">Defina o domínio oficial no passo 1 para habilitar o redirecionamento automático.</p>
      <?php elseif ($active): ?>
        <div class="alert alert-success" style="margin-bottom:8px">
          <b><?= e($main) ?></b> está ativo como domínio oficial (HTTP <?= $redCode ?>).
        </div>
        <form method="post" data-confirm="Desligar o redirecionamento para o domínio oficial?">
          <?= csrf_field() ?><input type="hidden" name="action" value="deactivate">
          <button class="btn">Desligar redirecionamento</button>
        </form>
      <?php else: ?>
        <?php if ($host === $main): ?>
          <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="activate">
            <button class="btn btn-red btn-lg"><?= icon('check') ?> Ativar <?= e($main) ?> como oficial agora</button>
          </form>
        <?php else: ?>
          <p class="small">Quando o diagnóstico ficar verde, abra o painel <b>pelo domínio novo</b> para confirmar a ativação:</p>
          <a class="btn btn-red" href="<?= e((setting('domain_https', '1') === '1' ? 'https' : 'http') . '://' . $main . BASE_URL . '/admin/dominio.php#ativar') ?>" target="_blank" rel="noopener"><?= icon('external') ?> Abrir painel em <?= e($main) ?></a>
        <?php endif; ?>
      <?php endif; ?>

      <details class="box-details">
        <summary>Emergência: como destravar o site se algo der errado</summary>
        <div style="padding:12px 16px" class="muted small">Na hospedagem (Gerenciador de Arquivos › <code>includes/</code>), crie um arquivo vazio chamado <code>dominio-desligado.txt</code>. O redirecionamento para imediatamente e o site volta a abrir em qualquer domínio.</div>
      </details>
    </section>

    <form method="post" class="panel stack" id="links">
      <?= csrf_field() ?>
      <h2><span class="dom-step">3</span> Trocar links salvos no banco</h2>
      <p class="muted small">Varre configurações, players, pôsteres, canais de TV, notificações e avisos para substituir links antigos pelo domínio novo.</p>
      <div class="cols">
        <label class="field">
          <span>De (antigo)</span>
          <input name="old" value="<?= e($links['old'] ?? $suggestOld) ?>" placeholder="pipocamax.im" list="dom-old-suggestions">
          <datalist id="dom-old-suggestions">
            <?php foreach ($olds as $o): ?><option value="<?= e($o) ?>"><?php endforeach; ?>
          </datalist>
        </label>
        <label class="field">
          <span>Para (novo)</span>
          <input name="new" value="<?= e($links['new'] ?? ($main ?: $host)) ?>" placeholder="pipocamax.com">
        </label>
      </div>
      <?php if ($links && $links['res']): ?>
        <ul class="seo-checks">
          <?php foreach ($links['res'] as $r): ?>
            <li class="<?= $links['applied'] ? 'ok' : 'no' ?>"><span><?= $links['applied'] ? icon('check') : '!' ?></span><?= e($r['label']) ?>: <b><?= (int)$r['n'] ?></b></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <div class="btn-row">
        <button class="btn" name="action" value="links_check"><?= icon('search') ?> Simular / Verificar</button>
        <button class="btn btn-red" name="action" value="links_apply" data-confirm-click="Trocar todos os links encontrados pelo novo domínio?"><?= icon('check') ?> Aplicar troca no banco</button>
      </div>
    </form>
  </div>

  <div class="stack">
    <section class="panel stack">
      <div class="panel-head">
        <h2><span class="dom-step">4</span> Histórico de trocas</h2>
        <?php if ($history): ?>
          <form method="post" class="inline" data-confirm="Apagar histórico de trocas?"><?= csrf_field() ?><input type="hidden" name="action" value="clear_history"><button class="btn btn-sm">Limpar</button></form>
        <?php endif; ?>
      </div>
      <?php if ($history): ?>
        <div class="table-wrap" style="margin-bottom:0">
          <table class="table compact" style="min-width:0">
            <thead><tr><th>Troca</th><th>Links</th><th>Modo</th><th>Quando</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($history, 0, 12) as $h): ?>
                <tr>
                  <td><b><?= e($h['from']) ?></b> → <b><?= e($h['to']) ?></b><?php if (!empty($h['note'])): ?><small class="block muted"><?= e($h['note']) ?></small><?php endif; ?></td>
                  <td><?= (int)($h['links'] ?? 0) ?></td>
                  <td><span class="pill"><?= (int)($h['code'] ?? 301) ?></span></td>
                  <td class="muted small"><?= e(time_ago($h['at'] ?? '')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php else: ?>
        <p class="muted small">Nenhuma troca registrada ainda. Cada ativação ou substituição em lote aparece aqui.</p>
      <?php endif; ?>
    </section>

    <section class="panel" id="lista">
      <div class="panel-head">
        <h2><span class="dom-step">5</span> Checklist da troca de domínio</h2>
        <span class="pill" id="dom-chk-count">0 / <?= count($checklistItems) ?></span>
      </div>
      <div class="progress" style="margin-bottom:12px"><span id="dom-chk-bar" style="width:0%"></span></div>
      <p class="muted small">Passos externos recomendados após trocar o domínio (progresso salvo automaticamente):</p>
      <ol class="dom-list" data-dom-list>
        <?php foreach ($checklistItems as $i => [$t, $d]): ?>
          <li><label><input type="checkbox" data-k="<?= $i ?>"><span><b><?= e($t) ?></b><small><?= $d ?></small></span></label></li>
        <?php endforeach; ?>
      </ol>
      <button type="button" class="btn btn-sm" data-dom-reset>Desmarcar tudo</button>
    </section>
  </div>
</div>
<?php admin_footer(); ?>
