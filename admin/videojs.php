<?php
require __DIR__ . '/_init.php';

$aba = in_str('aba', 'xtream');
if (!in_array($aba, ['xtream', 'player'], true)) $aba = 'xtream';

if (is_post()) {
    csrf_check();
    $aba = in_str('aba', 'xtream');
    if (!in_array($aba, ['xtream', 'player'], true)) $aba = 'xtream';

    $saveXtream = function (): string {
        $raw = trim(in_str('xtream_server'));
        $server = $raw !== '' ? xtream_validate_server($raw) : '';
        $user = mb_substr(in_str('xtream_username'), 0, 120);
        set_setting('xtream_server', $server);
        set_setting('xtream_username', $user);
        if (in_str('xtream_password') !== '') {
            set_setting('xtream_password_enc', xtream_encrypt_password(in_str('xtream_password')));
        }
        set_setting('xtream_on', !empty($_POST['xtream_on']) ? '1' : '0');
        set_setting('xtream_player_name', mb_substr(in_str('xtream_player_name'), 0, 40) ?: 'Player PipocaMax');
        set_setting('xtream_player_audio', mb_substr(in_str('xtream_player_audio'), 0, 30));
        set_setting('xtream_player_quality', mb_substr(in_str('xtream_player_quality'), 0, 20));
        return $server;
    };

    $xtreamAction = in_str('xtream_action');
    if ($xtreamAction !== '') {
        try {
            $server = $saveXtream();
            if ($server === '' || trim((string)setting('xtream_username')) === '') {
                throw new RuntimeException('Preencha o servidor e o usuário Xtream.');
            }
            if ($xtreamAction === 'test') {
                $status = xtream_test_connection();
                flash('success', 'Conexão confirmada (' . $status['status'] . ').');
            } elseif ($xtreamAction === 'sync') {
                xtream_test_connection();
                $stats = xtream_sync_catalog();
                $pm = number_format((int)($stats['provider_movies'] ?? 0), 0, ',', '.');
                $ps = number_format((int)($stats['provider_series'] ?? 0), 0, ',', '.');
                if ((int)$stats['total'] > 0) {
                    $srcLabel = ($stats['mode'] ?? '') === 'redemuvi_tmdb' ? 'TMDB API' : 'Xtream';
                    $noteOn = setting('xtream_on', '0') !== '1' ? ' Ative o interruptor acima e salve para exibir no site.' : '';
                    flash('success', "Sincronizado ({$srcLabel}): {$stats['movies']} filmes, {$stats['series']} séries ({$stats['episodes']} episódios sob demanda). Servidor: {$pm} filmes e {$ps} séries.{$noteOn}");
                } elseif ((int)($stats['local_contents'] ?? 0) === 0) {
                    flash('error', "Conectado! O servidor listou {$pm} filmes e {$ps} séries, mas seu site ainda não tem títulos publicados para vincular. Importe filmes/séries no painel primeiro.");
                } else {
                    flash('error', "Conectado! O servidor listou {$pm} filmes e {$ps} séries, mas nenhum coincidiu com os {$stats['local_contents']} títulos publicados (verifique se possuem TMDB ID).");
                }
            } else {
                throw new RuntimeException('Ação inválida.');
            }
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('admin/videojs.php?aba=xtream');
    }

    $d = vjs_defaults();
    $c = [];
    foreach (['rates', 'resume', 'next', 'doubletap', 'pip', 'autoplay', 'poster'] as $k) $c[$k] = !empty($_POST[$k]) ? 1 : 0;
    $color = in_str('color');
    $c['color'] = preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : $d['color'];
    $c['skip'] = in_array(in_int('skip'), [0, 5, 10, 15, 30], true) ? in_int('skip') : 10;
    $c['next_seconds'] = max(3, min(30, in_int('next_seconds', 8)));
    $c['wm_text'] = mb_substr(in_str('wm_text'), 0, 40);
    $c['wm_img'] = clean_url(in_str('wm_img'), true);
    $c['wm_pos'] = in_array(in_str('wm_pos'), ['tr', 'tl', 'br', 'bl'], true) ? in_str('wm_pos') : 'tr';
    $c['wm_opacity'] = max(10, min(100, in_int('wm_opacity', 60)));
    $c['error_msg'] = mb_substr(in_str('error_msg'), 0, 160);
    set_setting('vjs_config', json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $mm = player_maint_map();
    foreach (['movie', 'episode'] as $k) {
        if (!empty($_POST['vjs_maint'])) $mm[$k]['vjs'] = ['on' => 1, 'msg' => mb_substr(in_str('vjs_maint_msg'), 0, 255)];
        else unset($mm[$k]['vjs']);
    }
    set_setting('player_maint', json_encode($mm, JSON_UNESCAPED_UNICODE));

    if (isset($_POST['api_movie'])) {
        set_setting('vjs_api_on', !empty($_POST['api_on']) ? '1' : '0');
        set_setting('vjs_api_movie', mb_substr(trim((string)$_POST['api_movie']), 0, 500));
        set_setting('vjs_api_episode', mb_substr(trim((string)($_POST['api_episode'] ?? '')), 0, 500));
        set_setting('vjs_api_mode', in_str('api_mode') === 'json' ? 'json' : 'direct');
        set_setting('vjs_api_field', mb_substr(in_str('api_field'), 0, 80));
    }

    try {
        $saveXtream();
        flash('success', 'Configurações salvas.');
    } catch (Throwable $e) {
        flash('error', 'Player salvo, mas confira o servidor Xtream: ' . $e->getMessage());
    }
    redirect('admin/videojs.php?aba=' . $aba);
}

$cfg = vjs_config();
$xtreamOn = setting('xtream_on', '0') === '1';
$xtreamCount = count(xtream_mapping());
$xtreamName = setting('xtream_player_name') ?: 'Player PipocaMax';
$hasLegacyApi = trim((string)setting('vjs_api_movie')) !== '' || trim((string)setting('vjs_api_episode')) !== '';
$testTitles = q_all("SELECT id, title, type, year FROM contents WHERE status = 'published' ORDER BY id DESC LIMIT 100");
$tog = function (string $k, string $title) use ($cfg) {
    echo '<label class="toggle-row"><div><b>' . e($title) . '</b></div><input type="checkbox" name="' . $k . '" value="1"' . (!empty($cfg[$k]) ? ' checked' : '') . '><span class="switch-ui"></span></label>';
};

admin_header('Player próprio', 'videojs');
?>

<div class="toolbar">
  <div class="tabs big-tabs">
    <a href="?aba=xtream" data-vjs-tab="xtream" class="<?= $aba === 'xtream' ? 'active' : '' ?>"><?= icon('link') ?> Conectar Xtream Code</a>
    <a href="?aba=player" data-vjs-tab="player" class="<?= $aba === 'player' ? 'active' : '' ?>"><?= icon('play') ?> Configurar Player Próprio</a>
  </div>
  <span class="pill <?= ($xtreamOn && $xtreamCount > 0) ? 'pill-ok' : '' ?>">
    <?= $xtreamOn ? 'Ativo • ' . $xtreamCount . ' vinculado(s)' : 'Desativado' ?>
  </span>
</div>

<div class="cols vjs-cols">
<form method="post" class="panel stack">
  <?= csrf_field() ?>
  <input type="hidden" name="aba" value="<?= e($aba) ?>">

  <div data-vjs-pane="xtream" class="stack" <?= $aba !== 'xtream' ? 'hidden' : '' ?>>
    <label class="toggle-row">
      <div><b>Ativar Player Próprio via Xtream Code</b><small>Quando ativo, aparece no site em filmes e séries sincronizados.</small></div>
      <input type="checkbox" name="xtream_on" value="1" <?= $xtreamOn ? 'checked' : '' ?>><span class="switch-ui"></span>
    </label>

    <div class="cols">
      <label class="field"><span>Nome exibido no site</span>
        <input name="xtream_player_name" value="<?= e($xtreamName) ?>" maxlength="40" list="vjs-names" placeholder="Player PipocaMax">
        <datalist id="vjs-names">
          <option value="Player PipocaMax">
          <option value="Player Próprio">
        </datalist>
      </label>
      <div class="cols">
        <label class="field"><span>Áudio (opcional)</span><input name="xtream_player_audio" value="<?= e(setting('xtream_player_audio')) ?>" maxlength="30" placeholder="Dublado" list="audios"></label>
        <label class="field"><span>Qualidade (opcional)</span><input name="xtream_player_quality" value="<?= e(setting('xtream_player_quality')) ?>" maxlength="20" placeholder="HD" list="qualities"></label>
      </div>
    </div>
    <div class="form-row" style="margin-top:0">
      <small class="muted">Sugestões:</small>
      <button type="button" class="btn btn-sm btn-ghost" data-vjs-preset="Player PipocaMax">Player PipocaMax</button>
      <button type="button" class="btn btn-sm btn-ghost" data-vjs-preset="Player Próprio">Player Próprio</button>
    </div>

    <label class="field"><span>Servidor Xtream (URL base)</span>
      <input name="xtream_server" value="<?= e(xtream_server()) ?>" placeholder="https://api.redemuvi.lat" autocomplete="url">
    </label>
    <div class="cols">
      <label class="field"><span>Usuário</span><input name="xtream_username" value="<?= e(setting('xtream_username')) ?>" autocomplete="off"></label>
      <label class="field"><span>Senha</span><input type="password" name="xtream_password" value="" placeholder="Deixe vazio para manter a atual" autocomplete="new-password"></label>
    </div>

    <div class="form-row">
      <button class="btn btn-red" type="submit"><?= icon('check') ?> Salvar</button>
      <button class="btn" type="submit" name="xtream_action" value="test">Testar conexão</button>
      <button class="btn" type="submit" name="xtream_action" value="sync"><?= icon('download') ?> Sincronizar catálogo</button>
    </div>
    <?php $syncMeta = xtream_sync_meta(); ?>
    <p class="muted small">Última sincronização: <b><?= e(setting('xtream_last_sync') ?: 'Nunca') ?></b> • Vinculados: <b><?= $xtreamCount ?></b><?php if ($syncMeta): ?> (<?= (int)($syncMeta['movies'] ?? 0) ?> filmes, <?= (int)($syncMeta['series'] ?? 0) ?> séries)<?php endif; ?></p>
  </div>

  <div data-vjs-pane="player" class="stack" <?= $aba !== 'player' ? 'hidden' : '' ?>>
    <div class="cols">
      <label class="field"><span>Cor do player</span><input type="color" name="color" value="<?= e($cfg['color']) ?>" data-vjs-live></label>
      <label class="field"><span>Avançar / voltar</span>
        <select name="skip" data-vjs-live><?php foreach ([0 => 'Não mostrar', 5 => '5 segundos', 10 => '10 segundos', 15 => '15 segundos', 30 => '30 segundos'] as $v => $l): ?><option value="<?= $v ?>" <?= (int)$cfg['skip'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
      </label>
    </div>

    <?php
      $tog('poster', 'Mostrar capa antes de tocar');
      $tog('autoplay', 'Iniciar automaticamente');
      $tog('resume', 'Continuar de onde parou');
      $tog('next', 'Próximo episódio automático');
    ?>
    <label class="field"><span>Segundos para próximo episódio</span><input type="number" name="next_seconds" min="3" max="30" value="<?= (int)$cfg['next_seconds'] ?>" class="w-num"></label>
    <?php
      $tog('rates', 'Controle de velocidade (0,5x a 2x)');
      $tog('pip', 'Picture-in-Picture');
      $tog('doubletap', 'Dois toques no celular');
    ?>

    <h3 class="sub-title">Marca d'água</h3>
    <div class="cols">
      <label class="field"><span>Texto</span><input name="wm_text" value="<?= e($cfg['wm_text']) ?>" maxlength="40" placeholder="PIPOCA MAX" data-vjs-live></label>
      <label class="field"><span>ou Logo (.png)</span><input name="wm_img" value="<?= e($cfg['wm_img']) ?>" placeholder="https://…/logo.png" data-vjs-live></label>
    </div>
    <div class="cols">
      <label class="field"><span>Posição</span><select name="wm_pos" data-vjs-live><?php foreach (['tr' => 'Superior direito', 'tl' => 'Superior esquerdo', 'br' => 'Inferior direito', 'bl' => 'Inferior esquerdo'] as $v => $l): ?><option value="<?= $v ?>" <?= $cfg['wm_pos'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
      <label class="field"><span>Transparência (<span data-op><?= (int)$cfg['wm_opacity'] ?></span>%)</span><input type="range" name="wm_opacity" min="10" max="100" step="5" value="<?= (int)$cfg['wm_opacity'] ?>" data-vjs-live></label>
    </div>

    <h3 class="sub-title">Manutenção e erro</h3>
    <?php $vm = player_maint_map()['movie']['vjs'] ?? (player_maint_map()['episode']['vjs'] ?? null); ?>
    <label class="toggle-row"><div><b><?= icon('wrench') ?> Colocar player em manutenção</b></div><input type="checkbox" name="vjs_maint" value="1" <?= $vm ? 'checked' : '' ?>><span class="switch-ui"></span></label>
    <label class="field"><span>Mensagem da manutenção</span><input name="vjs_maint_msg" value="<?= e($vm['msg'] ?? '') ?>" maxlength="255" placeholder="<?= e(player_maint_default_msg()) ?>"></label>
    <label class="field"><span>Mensagem quando o vídeo falhar</span><input name="error_msg" value="<?= e($cfg['error_msg']) ?>" maxlength="160" placeholder="Não foi possível carregar este vídeo. Tente outro player."></label>

    <?php if ($hasLegacyApi): ?>
      <details class="box-details">
        <summary>API externa personalizada (legado)</summary>
        <div class="stack" style="padding:12px 14px">
          <label class="toggle-row"><div><b>Usar API externa</b></div><input type="checkbox" name="api_on" value="1" <?= setting('vjs_api_on', '1') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span></label>
          <label class="field"><span>API filmes</span><input name="api_movie" value="<?= e(setting('vjs_api_movie')) ?>"></label>
          <label class="field"><span>API episódios</span><input name="api_episode" value="<?= e(setting('vjs_api_episode')) ?>"></label>
          <div class="cols">
            <label class="field"><span>Formato</span><select name="api_mode"><option value="direct" <?= setting('vjs_api_mode', 'direct') === 'direct' ? 'selected' : '' ?>>Direto</option><option value="json" <?= setting('vjs_api_mode') === 'json' ? 'selected' : '' ?>>JSON</option></select></label>
            <label class="field"><span>Campo JSON</span><input name="api_field" value="<?= e(setting('vjs_api_field')) ?>"></label>
          </div>
        </div>
      </details>
    <?php endif; ?>

    <button class="btn btn-red btn-lg" type="submit"><?= icon('check') ?> Salvar configurações</button>
  </div>
</form>

<section class="panel">
  <div class="panel-head"><h2>Prévia do Player</h2></div>
  <div class="form-row">
    <input id="vjs-test-url" class="grow" placeholder="Cole um link .mp4 ou .m3u8">
    <button type="button" class="btn btn-red" id="vjs-test"><?= icon('play') ?> Testar</button>
  </div>
  <div class="form-row">
    <select id="vjs-test-title" class="grow">
      <option value="">— Testar título sincronizado no Xtream —</option>
      <?php foreach ($testTitles as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e($t['title']) ?><?= $t['year'] ? ' (' . (int)$t['year'] . ')' : '' ?> — <?= e(type_label($t['type'])) ?></option><?php endforeach; ?>
    </select>
    <button type="button" class="btn" id="vjs-test-api">Testar</button>
  </div>
  <p class="muted small" id="vjs-api-msg"></p>
  <div class="player vjs-preview" data-player-box id="vjs-box"><div class="player-msg">A prévia aparece aqui.</div></div>
</section>
</div>
<script>window.PM = window.PM || {}; PM.base = <?= json_encode(BASE_URL) ?>; PM.vjs = <?= json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<script src="<?= e(url('assets/js/pmplayer.js')) ?>?v=<?= e($cfg['v']) ?>" defer></script>
<?php admin_footer();
