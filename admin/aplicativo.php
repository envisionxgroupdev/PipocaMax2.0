<?php
require __DIR__ . '/_init.php';

if (is_post()) {
    csrf_check();
    $on = isset($_POST['app_update_on']) ? '1' : '0';
    $vCode = max(1, min(999999, in_int('app_version_code', 1)));
    $vName = mb_substr(trim(in_str('app_version_name', '1.0.0')), 0, 32) ?: '1.0.0';
    $apkRaw = trim(in_str('app_apk_url'));
    $apkUrl = $apkRaw === '' ? '' : clean_url($apkRaw);
    if ($apkRaw !== '' && $apkUrl === '') {
        flash('error', 'Informe uma URL http:// ou https:// válida para o arquivo APK.');
        redirect('admin/aplicativo.php');
    }
    set_setting('app_update_on', $on);
    set_setting('app_version_code', (string)$vCode);
    set_setting('app_version_name', $vName);
    set_setting('app_apk_url', $apkUrl);
    set_setting('app_release_notes', mb_substr(trim(in_str('app_release_notes')), 0, 800));
    set_setting('app_force_update', in_str('app_force_update') === '1' ? '1' : '0');
    flash('success', 'Configurações do aplicativo Android salvas.');
    redirect('admin/aplicativo.php');
}

$on = setting('app_update_on', '0') === '1';
$vCode = max(1, (int)setting('app_version_code', '1'));
$vName = (string)setting('app_version_name', '1.0.0');
$apkUrl = (string)setting('app_apk_url', '');
$notes = (string)setting('app_release_notes', '');
$force = setting('app_force_update', '0') === '1';
$active = $on && trim($apkUrl) !== '';

admin_header('App Android (Auto-Update)', 'aplicativo');
?>
<form method="post" class="ads-page">
  <?= csrf_field() ?>

  <section class="panel">
    <div class="panel-head">
      <h2><?= icon('download') ?> Atualização automática do aplicativo Android</h2>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <span class="pill <?= $active ? 'pill-ok' : '' ?>"><?= $active ? 'Ativo • v' . e($vName) . ' (' . $vCode . ')' : 'Desativado' ?></span>
        <a class="btn btn-sm btn-ghost" href="<?= e(page_url('app')) ?>" target="_blank" rel="noopener"><?= icon('external') ?> Ver página de download</a>
        <a class="btn btn-sm btn-ghost" href="<?= e(url('api.php?action=app_update')) ?>" target="_blank" rel="noopener"><?= icon('external') ?> Ver JSON da API</a>
      </div>
    </div>
    <p class="muted small">Quando uma nova versão do APK for lançada, o aplicativo consulta automaticamente o site e oferece o download + instalação dentro do próprio app.</p>

    <label class="toggle-row">
      <div><b>Ativar verificação de atualização no aplicativo</b><small>O app compara o código da versão instalada com o código configurado abaixo.</small></div>
      <input type="checkbox" name="app_update_on" value="1" <?= $on ? 'checked' : '' ?>><span class="switch-ui"></span>
    </label>

    <?php if ($on && trim($apkUrl) === ''): ?>
      <p class="muted small" style="background:rgba(245,166,35,.1);border:1px solid rgba(245,166,35,.35);color:#ffd584;padding:10px 12px;border-radius:8px;margin-bottom:12px">
        A atualização automática está ligada, mas o link direto do arquivo <code>.apk</code> ainda está vazio.
      </p>
    <?php endif; ?>

    <div class="form-grid">
      <label class="field"><span>Código da versão (número inteiro)</span>
        <input type="number" name="app_version_code" min="1" max="999999" value="<?= $vCode ?>" required>
        <small class="muted">Deve ser maior que a versão instalada no usuário (ex.: <code>2</code>, <code>3</code>…).</small>
      </label>
      <label class="field"><span>Nome da versão exibido ao usuário</span>
        <input type="text" name="app_version_name" maxlength="32" value="<?= e($vName) ?>" placeholder="1.1.0" required>
      </label>
      <label class="field"><span>Atualização obrigatória</span>
        <select name="app_force_update">
          <option value="0" <?= !$force ? 'selected' : '' ?>>Opcional (permite tocar em "Depois")</option>
          <option value="1" <?= $force ? 'selected' : '' ?>>Obrigatória (exige atualizar para continuar)</option>
        </select>
      </label>
      <label class="field span-3"><span>Link direto de download do APK (.apk)</span>
        <input type="url" name="app_apk_url" value="<?= e($apkUrl) ?>" placeholder="https://pipocamax.cafe/downloads/PipocaMax.apk">
        <small class="muted">Envie o novo arquivo <code>.apk</code> para uma pasta no seu servidor (ex.: <code>/downloads/PipocaMax.apk</code>) ou para o GitHub Releases e cole o link direto aqui.</small>
      </label>
      <label class="field span-3"><span>Novidades desta versão (exibidas no aviso dentro do app)</span>
        <textarea name="app_release_notes" rows="3" maxlength="800" placeholder="Ex.: Melhorias no player em tela cheia, correções e mais estabilidade."><?= e($notes) ?></textarea>
      </label>
    </div>

    <div class="help" style="margin-top:14px">
      <b>Importante para o auto-update funcionar no Android:</b>
      <ul style="margin:6px 0 0 18px;padding:0;line-height:1.55">
        <li>O novo <code>.apk</code> deve ter o mesmo <code>applicationId</code> (<code>com.pipocamax.app</code>) e ser assinado com a <b>mesma chave keystore</b> do APK anterior.</li>
        <li>O campo <b>Código da versão</b> aqui no painel precisa ser <b>maior</b> que o <code>versionCode</code> compilado dentro do APK antigo.</li>
        <li>Mudanças em filmes, séries, cores, menus e anúncios do site já aparecem automaticamente no app sem precisar gerar APK novo.</li>
      </ul>
    </div>
  </section>

  <div class="save-bar"><button class="btn btn-red btn-lg">Salvar configurações do aplicativo</button></div>
</form>
<?php admin_footer(); ?>
