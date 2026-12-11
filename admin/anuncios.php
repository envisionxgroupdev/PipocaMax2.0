<?php
require __DIR__ . '/_init.php';

if (is_post()) {
    csrf_check();
    foreach (['head', 'body', 'footer'] as $w) {
        set_setting('code_' . $w, (string)($_POST['code_' . $w] ?? ''));
        set_setting('code_' . $w . '_on', isset($_POST['code_' . $w . '_on']) ? '1' : '0');
    }
    foreach (array_keys(ad_slots()) as $k) {
        set_setting('ad_' . $k, (string)($_POST['ad_' . $k] ?? ''));
        set_setting('ad_' . $k . '_on', isset($_POST['ad_' . $k . '_on']) ? '1' : '0');
        $dev = in_str('ad_' . $k . '_dev');
        set_setting('ad_' . $k . '_dev', in_array($dev, ['all', 'desktop', 'mobile'], true) ? $dev : 'all');
    }
    set_setting('ads_hide_admin', isset($_POST['ads_hide_admin']) ? '1' : '0');
    set_setting('code_skip_admin', isset($_POST['code_skip_admin']) ? '1' : '0');
    $vastMode = in_str('vast_mode');
    set_setting('vast_mode', in_array($vastMode, ['vast', 'banner', 'alternate'], true) ? $vastMode : 'vast');
    $vastUrl = clean_url(in_str('vast_url'));
    set_setting('vast_on', isset($_POST['vast_on']) ? '1' : '0');
    set_setting('vast_url', $vastUrl);
    set_setting('vast_banner', (string)($_POST['vast_banner'] ?? ''));
    set_setting('vast_skip_url', clean_url(in_str('vast_skip_url')));
    $vastSkip = in_int('vast_skip', 5);
    if ($vastSkip < -1) $vastSkip = -1;
    if ($vastSkip > 120) $vastSkip = 120;
    set_setting('vast_skip', (string)$vastSkip);
    set_setting('vast_notice_sec', (string)max(0, min(10, in_int('vast_notice_sec', 2))));
    set_setting('vast_notice_text', mb_substr(trim(in_str('vast_notice_text')), 0, 220));
    $vastFreq = in_str('vast_freq');
    set_setting('vast_freq', in_array($vastFreq, ['always', 'once_content', '3m', '5m', '10m', '30m'], true) ? $vastFreq : 'once_content');
    set_setting('vast_on_tv', isset($_POST['vast_on_tv']) ? '1' : '0');
    flash('success', 'Anúncios e códigos salvos.');
    redirect('admin/anuncios.php');
}

$activeAds = 0;
foreach (array_keys(ad_slots()) as $k) if (setting('ad_' . $k . '_on') === '1' && trim((string)setting('ad_' . $k)) !== '') $activeAds++;

admin_header('Anúncios e códigos', 'anuncios');
?>
<form method="post" class="ads-page">
  <?= csrf_field() ?>

  <section class="panel">
    <div class="panel-head"><h2><?= icon('database') ?> Códigos do site</h2><span class="muted small">Analytics, AdSense, pixel, verificações, chat…</span></div>
    <p class="muted small">Cole aqui códigos que precisam ir em todas as páginas do site. Eles não aparecem no painel administrativo.</p>
    <?php foreach (['head' => ['Dentro do &lt;head&gt;', 'Para códigos que pedem "cole antes de &lt;/head&gt;": AdSense, Google Analytics, Meta Pixel, verificação de domínio.'],
                    'body' => ['Logo após abrir o &lt;body&gt;', 'Para códigos que pedem "cole logo depois de &lt;body&gt;", como o Google Tag Manager (noscript).'],
                    'footer' => ['Antes de fechar o &lt;/body&gt; (rodapé)', 'Para scripts que devem carregar por último: pop-under, chat, banners flutuantes.']] as $w => [$label, $help]): ?>
      <div class="code-box">
        <div class="code-head">
          <div><b><?= $label ?></b><small><?= $help ?></small></div>
          <label class="mini-toggle"><input type="checkbox" name="code_<?= $w ?>_on" value="1" <?= setting('code_' . $w . '_on', '1') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span></label>
        </div>
        <textarea name="code_<?= $w ?>" rows="5" spellcheck="false" placeholder="<script>…</script>"><?= e(setting('code_' . $w)) ?></textarea>
      </div>
    <?php endforeach; ?>
    <label class="check"><input type="checkbox" name="code_skip_admin" value="1" <?= setting('code_skip_admin') === '1' ? 'checked' : '' ?>> Não carregar esses códigos quando eu (administrador) estiver navegando no site</label>
  </section>

  <section class="panel">
    <div class="panel-head">
      <h2><?= icon('grid') ?> Espaços de anúncio</h2>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <span class="pill <?= $activeAds ? 'pill-ok' : '' ?>"><?= $activeAds ?> ativo(s)</span>
        <a class="btn btn-sm btn-ghost" href="<?= e(url('?ver_anuncios=1')) ?>" target="_blank" rel="noopener"><?= icon('eye') ?> Pré-visualizar no site</a>
      </div>
    </div>
    <p class="muted small">Cole o código do banner (HTML, iframe ou script de banner) no espaço onde quer que ele apareça e ligue a chave para ativar. Tags globais sem banner (como pop-under) devem ficar em <b>Códigos do site</b> acima.</p>
    <?php if (setting('ads_hide_admin', '1') === '1'): ?>
      <p class="muted small" style="background:rgba(245,166,35,.1);border:1px solid rgba(245,166,35,.35);color:#ffd584;padding:10px 12px;border-radius:8px;margin-bottom:12px">
        A opção <b>Esconder os anúncios quando eu estiver logado</b> está marcada abaixo — navegando normalmente como administrador você não verá os banners. Use <b>Pré-visualizar no site</b> acima (ou abra em aba anônima) para conferir os espaços sem sair da conta.
      </p>
    <?php endif; ?>
    <div class="slots">
      <?php foreach (ad_slots() as $k => [$label, $help]): $rawCode = (string)setting('ad_' . $k); $hasCode = trim($rawCode) !== ''; $on = setting('ad_' . $k . '_on') === '1'; $dev = setting('ad_' . $k . '_dev', 'all'); ?>
        <div class="slot<?= $on ? ' on' : '' ?>">
          <div class="code-head">
            <div><b><?= e($label) ?></b><small><?= e($help) ?></small></div>
            <label class="mini-toggle"><input type="checkbox" name="ad_<?= $k ?>_on" value="1" <?= $on ? 'checked' : '' ?>><span class="switch-ui"></span></label>
          </div>
          <textarea name="ad_<?= $k ?>" rows="4" spellcheck="false" placeholder="Código do anúncio…"><?= e($rawCode) ?></textarea>
          <?php if ($on && !$hasCode): ?>
            <small style="display:block;margin-top:6px;color:#e3b341">Chave ligada, mas nenhum código foi colado neste espaço.</small>
          <?php elseif (!$on && $hasCode): ?>
            <small style="display:block;margin-top:6px;color:#e3b341">Código salvo, mas a chave acima está desligada.</small>
          <?php endif; ?>
          <div class="seg small">
            <?php foreach (['all' => 'PC e celular', 'desktop' => 'Só PC', 'mobile' => 'Só celular'] as $dk => $dl): ?>
              <label><input type="radio" name="ad_<?= $k ?>_dev" value="<?= $dk ?>" <?= $dev === $dk ? 'checked' : '' ?>><span><?= $dl ?></span></label>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <label class="check" style="margin-top:14px"><input type="checkbox" name="ads_hide_admin" value="1" <?= setting('ads_hide_admin', '1') === '1' ? 'checked' : '' ?>> Esconder os anúncios quando eu (administrador) estiver logado <small class="muted">(evita cliques inválidos)</small></label>
  </section>

  <?php
    $vastOn = setting('vast_on') === '1';
    $vastModeVal = setting('vast_mode', 'vast');
    $vastUrlVal = (string)setting('vast_url');
    $vastBannerVal = (string)setting('vast_banner');
    $vastSkipUrlVal = (string)setting('vast_skip_url');
    $vastHasSource = ($vastModeVal === 'banner')
        ? (trim($vastBannerVal) !== '' || trim($vastSkipUrlVal) !== '')
        : (trim($vastUrlVal) !== '' || trim($vastBannerVal) !== '' || trim($vastSkipUrlVal) !== '');
    $vastSkipVal = (string)setting('vast_skip', '5');
    $vastNoticeSecVal = (int)setting('vast_notice_sec', '2');
    $vastNoticeTextVal = (string)setting('vast_notice_text', 'Para manter o site gratuito, você verá um breve anúncio antes do vídeo.');
    $vastFreqVal = setting('vast_freq', 'once_content');
    $vastTvVal = setting('vast_on_tv', '0') === '1';
  ?>
  <section class="panel">
    <div class="panel-head">
      <h2><?= icon('film') ?> Anúncio antes do player (VAST e Banner)</h2>
      <span class="pill <?= ($vastOn && $vastHasSource) ? 'pill-ok' : '' ?>"><?= ($vastOn && $vastHasSource) ? 'Ativo' : 'Desativado' ?></span>
    </div>
    <p class="muted small">Exibe um aviso rápido com as cores do site e mostra um anúncio em vídeo (VAST) ou um banner (HTML, script, iframe ou imagem) com contagem regressiva para pular antes de abrir o filme ou episódio.</p>
    <label class="toggle-row">
      <div><b>Ativar anúncio antes do player (VAST / Banner)</b><small>Se a tag VAST não retornar vídeo ou falhar, usa automaticamente o banner alternativo (se preenchido) ou abre o player normalmente.</small></div>
      <input type="checkbox" name="vast_on" value="1" <?= $vastOn ? 'checked' : '' ?>><span class="switch-ui"></span>
    </label>
    <?php if ($vastOn && !$vastHasSource): ?>
      <p class="muted small" style="background:rgba(245,166,35,.1);border:1px solid rgba(245,166,35,.35);color:#ffd584;padding:10px 12px;border-radius:8px;margin-bottom:12px">
        O pré-roll está ligado, mas nenhuma URL VAST ou código de banner foi salvo para o modo selecionado.
      </p>
    <?php endif; ?>
    <div class="form-grid">
      <label class="field span-3"><span>Tipo de anúncio antes do player</span>
        <select name="vast_mode">
          <option value="vast" <?= $vastModeVal === 'vast' ? 'selected' : '' ?>>Vídeo VAST (usa o banner abaixo se não carregar vídeo)</option>
          <option value="banner" <?= $vastModeVal === 'banner' ? 'selected' : '' ?>>Somente Banner (HTML / Script / Imagem) com botão de pular</option>
          <option value="alternate" <?= $vastModeVal === 'alternate' ? 'selected' : '' ?>>Alternar automaticamente entre Vídeo VAST e Banner</option>
        </select>
      </label>
      <label class="field span-3"><span>Link da tag VAST (XML)</span>
        <input type="url" name="vast_url" value="<?= e($vastUrlVal) ?>" placeholder="https://smugtone.com/...">
      </label>
      <label class="field span-3"><span>Código do banner antes do player (opcional no modo VAST, recomendado no modo Banner)</span>
        <textarea name="vast_banner" rows="4" spellcheck="false" placeholder="Cole aqui o código HTML, <iframe>, <img> ou <script> do banner…"><?= e($vastBannerVal) ?></textarea>
      </label>
      <label class="field span-3"><span>Direct Link ao clicar em "Pular anúncio" (opcional)</span>
        <input type="url" name="vast_skip_url" value="<?= e($vastSkipUrlVal) ?>" placeholder="https://...">
        <small class="muted">Cole aqui o Direct Link / Smartlink da sua plataforma (URL). Ao clicar em <b>Pular anúncio ›</b>, abre 1 nova aba do patrocinador e libera o player. Para scripts <code>&lt;script&gt;</code> de pop-under, use <b>Códigos do site</b> no topo.</small>
      </label>
      <label class="field span-2"><span>Mensagem de aviso antes do anúncio</span>
        <input type="text" name="vast_notice_text" maxlength="220" value="<?= e($vastNoticeTextVal) ?>" placeholder="Para manter o site gratuito, você verá um breve anúncio antes do vídeo.">
      </label>
      <label class="field"><span>Segundos do aviso inicial</span>
        <input type="number" name="vast_notice_sec" min="0" max="10" value="<?= $vastNoticeSecVal ?>">
      </label>
      <label class="field"><span>Botão "Pular anúncio"</span>
        <select name="vast_skip">
          <option value="5" <?= $vastSkipVal === '5' ? 'selected' : '' ?>>Liberar após 5 segundos</option>
          <option value="8" <?= $vastSkipVal === '8' ? 'selected' : '' ?>>Liberar após 8 segundos</option>
          <option value="10" <?= $vastSkipVal === '10' ? 'selected' : '' ?>>Liberar após 10 segundos</option>
          <option value="15" <?= $vastSkipVal === '15' ? 'selected' : '' ?>>Liberar após 15 segundos</option>
          <option value="0" <?= $vastSkipVal === '0' ? 'selected' : '' ?>>Usar tempo da tag VAST (ou 5s)</option>
          <option value="-1" <?= $vastSkipVal === '-1' ? 'selected' : '' ?>>Não permitir pular (até terminar)</option>
        </select>
      </label>
      <label class="field"><span>Frequência por visitante</span>
        <select name="vast_freq">
          <option value="once_content" <?= $vastFreqVal === 'once_content' ? 'selected' : '' ?>>1x por filme/episódio (não repete ao trocar player)</option>
          <option value="always" <?= $vastFreqVal === 'always' ? 'selected' : '' ?>>Sempre que abrir um player</option>
          <option value="3m" <?= $vastFreqVal === '3m' ? 'selected' : '' ?>>No máximo a cada 3 minutos</option>
          <option value="5m" <?= $vastFreqVal === '5m' ? 'selected' : '' ?>>No máximo a cada 5 minutos</option>
          <option value="10m" <?= $vastFreqVal === '10m' ? 'selected' : '' ?>>No máximo a cada 10 minutos</option>
          <option value="30m" <?= $vastFreqVal === '30m' ? 'selected' : '' ?>>No máximo a cada 30 minutos</option>
        </select>
      </label>
      <label class="field"><span>Canais de TV ao vivo</span>
        <select name="vast_on_tv">
          <option value="0" <?= !$vastTvVal ? 'selected' : '' ?>>Somente filmes, séries e animes</option>
          <option value="1" <?= $vastTvVal ? 'selected' : '' ?>>Incluir canais de TV ao vivo</option>
        </select>
      </label>
    </div>
    <p class="muted small" style="margin-top:10px">Para testar logado mesmo com "Esconder anúncios para administrador" marcado, abra qualquer filme/série com <code>?ver_anuncios=1</code> no final do endereço.</p>
  </section>

  <div class="save-bar"><button class="btn btn-red btn-lg">Salvar anúncios e códigos</button></div>
</form>
<?php admin_footer(); ?>
