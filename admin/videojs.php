<?php
require __DIR__ . '/_init.php';

if (is_post()) {
    csrf_check();
    $xtreamAction = in_str('xtream_action');
    if ($xtreamAction !== '') {
        try {
            $server = trim(in_str('xtream_server'));
            $server = $server !== '' ? xtream_validate_server($server) : '';
            $user = mb_substr(in_str('xtream_username'), 0, 120);
            if ($server === '' || $user === '') throw new RuntimeException('Preencha o endereço do servidor e o usuário Xtream.');
            set_setting('xtream_server', $server);
            set_setting('xtream_username', $user);
            if (in_str('xtream_password') !== '') set_setting('xtream_password_enc', xtream_encrypt_password(in_str('xtream_password')));
            set_setting('xtream_on', !empty($_POST['xtream_on']) ? '1' : '0');
            if ($xtreamAction === 'test') {
                $status = xtream_test_connection();
                flash('success', 'Conexão Xtream confirmada. Status: ' . $status['status'] . '.');
            } elseif ($xtreamAction === 'sync') {
                xtream_test_connection();
                $stats = xtream_sync_catalog();
                flash('success', 'Sincronização concluída: ' . $stats['movies'] . ' filmes, ' . $stats['series'] . ' séries e ' . $stats['episodes'] . ' episódios associados. Sem correspondência: ' . $stats['unmatched_movies'] . ' filmes e ' . $stats['unmatched_series'] . ' séries.');
            } else {
                throw new RuntimeException('Ação Xtream inválida.');
            }
        } catch (Throwable $e) {
            flash('error', 'Xtream Codes: ' . $e->getMessage());
        }
        redirect('admin/videojs.php');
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
    // API de vídeo (fica só no servidor)
    set_setting('vjs_api_on', !empty($_POST['api_on']) ? '1' : '0');
    set_setting('vjs_empty_msg', mb_substr(in_str('empty_msg'), 0, 255));
    set_setting('vjs_empty_title', mb_substr(in_str('empty_title'), 0, 80));
    // manutenção do player próprio (filmes e episódios) — a mesma da Ordem dos players
    $mm = player_maint_map();
    foreach (['movie', 'episode'] as $k) {
        if (!empty($_POST['vjs_maint'])) $mm[$k]['vjs'] = ['on' => 1, 'msg' => mb_substr(in_str('vjs_maint_msg'), 0, 255)];
        else unset($mm[$k]['vjs']);
    }
    set_setting('player_maint', json_encode($mm, JSON_UNESCAPED_UNICODE));
    set_setting('vjs_api_name', mb_substr(in_str('api_name'), 0, 40) ?: 'Player Pipoca');
    set_setting('vjs_api_audio', mb_substr(in_str('api_audio'), 0, 30));
    set_setting('vjs_api_movie', mb_substr(trim((string)($_POST['api_movie'] ?? '')), 0, 500));
    set_setting('vjs_api_episode', mb_substr(trim((string)($_POST['api_episode'] ?? '')), 0, 500));
    set_setting('vjs_api_mode', in_str('api_mode') === 'json' ? 'json' : 'direct');
    set_setting('vjs_api_field', mb_substr(in_str('api_field'), 0, 80));
    // Xtream Codes: a senha nunca é exibida novamente no formulário.
    $xtreamServer = trim(in_str('xtream_server'));
    set_setting('xtream_server', $xtreamServer !== '' ? xtream_validate_server($xtreamServer) : '');
    set_setting('xtream_username', mb_substr(in_str('xtream_username'), 0, 120));
    if (in_str('xtream_password') !== '') set_setting('xtream_password_enc', xtream_encrypt_password(in_str('xtream_password')));
    set_setting('xtream_on', !empty($_POST['xtream_on']) ? '1' : '0');
    set_setting('xtream_player_name', mb_substr(in_str('xtream_player_name'), 0, 40) ?: 'Xtream Codes');
    set_setting('vjs_config', json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    flash('success', 'Configurações do player salvas.');
    redirect('admin/videojs.php');
}

$cfg = vjs_config();
$apiOn = setting('vjs_api_on', '1') === '1';
$testTitles = q_all("SELECT id, title, type, year, tmdb_id, imdb_id FROM contents WHERE status = 'published' ORDER BY id DESC LIMIT 100");
$nUse = (int)q_val("SELECT COUNT(*) FROM players WHERE kind = 'videojs'") + (int)q_val("SELECT COUNT(*) FROM channels WHERE kind = 'videojs'");
$tog = function (string $k, string $title, string $help) use ($cfg) {
    echo '<label class="toggle-row"><div><b>' . e($title) . '</b><small>' . e($help) . '</small></div><input type="checkbox" name="' . $k . '" value="1"' . (!empty($cfg[$k]) ? ' checked' : '') . '><span class="switch-ui"></span></label>';
};
admin_header('Player próprio', 'videojs');
?>
<section class="panel">
  <div class="panel-head"><h2><?= icon('play') ?> Player próprio (Video.js)</h2></div>
  <p class="muted">Este é o seu player, feito com o <a href="https://videojs.org" target="_blank" rel="noopener">Video.js</a> e com a cara do Pipoca Max. Ele toca links diretos de vídeo (<code>.mp4</code>) e streaming (<code>.m3u8</code>).
    <b>Os players que você já tem não mudam.</b> Ative abaixo com o link da sua API para ele aparecer em primeiro em todos os filmes e episódios — ou, num título específico, adicione um player do tipo <b>"Player próprio (Video.js)"</b>.</p>
  <p class="muted small">Players usando o player próprio agora: <b><?= $nUse ?></b></p>
</section>

<div class="cols vjs-cols">
<form method="post" class="panel stack">
  <?= csrf_field() ?>
  <h3 class="sub-title">Ativar no site (sua API de vídeo)</h3>
  <p class="muted small">Com o link da API preenchido, o player próprio aparece <b>em primeiro</b> em todos os filmes e episódios. Os outros players continuam logo depois.</p>
  <label class="toggle-row"><div><b>Player próprio ativado</b><small>Aparece sempre em primeiro nos filmes e episódios (a posição pode ser mudada em Configurações › Ordem dos players).</small></div><input type="checkbox" name="api_on" value="1" <?= $apiOn ? 'checked' : '' ?>><span class="switch-ui"></span></label>
  <?php $vm = player_maint_map()['movie']['vjs'] ?? (player_maint_map()['episode']['vjs'] ?? null); ?>
  <label class="toggle-row"><div><b><?= icon('wrench') ?> Em manutenção</b><small>Os visitantes veem o botão com a etiqueta "Manutenção" e a sua mensagem; só você (admin) vê ele funcionando.</small></div><input type="checkbox" name="vjs_maint" value="1" <?= $vm ? 'checked' : '' ?>><span class="switch-ui"></span></label>
  <label class="field"><span>Mensagem da manutenção (vazio = mensagem padrão)</span><input name="vjs_maint_msg" value="<?= e($vm['msg'] ?? '') ?>" maxlength="255" placeholder="<?= e(player_maint_default_msg()) ?>"></label>
  <h3 class="sub-title">Quando o título ainda não tem vídeo neste player</h3>
  <label class="field"><span>Título da mensagem</span><input name="empty_title" value="<?= e(setting('vjs_empty_title')) ?>" maxlength="80" placeholder="<?= e('Em breve no ' . (setting('vjs_api_name') ?: 'Player Pipoca')) ?>"></label>
  <label class="field"><span>Texto da mensagem</span><input name="empty_msg" value="<?= e(setting('vjs_empty_msg')) ?>" maxlength="255" placeholder="Este título ainda não tem vídeo aqui. Escolha um dos outros players acima para assistir agora."></label>
  <div class="cols">
    <label class="field"><span>Nome do player</span><input name="api_name" value="<?= e(setting('vjs_api_name') ?: 'Player Pipoca') ?>" maxlength="40"></label>
    <label class="field"><span>Áudio (opcional)</span><input name="api_audio" value="<?= e(setting('vjs_api_audio')) ?>" maxlength="30" placeholder="Dublado" list="audios"></label>
  </div>
  <label class="field"><span>Link da API para filmes</span><input name="api_movie" value="<?= e(setting('vjs_api_movie')) ?>" placeholder="https://sua-api.com/filme/{tmdb_id}"></label>
  <label class="field"><span>Link da API para episódios</span><input name="api_episode" value="<?= e(setting('vjs_api_episode')) ?>" placeholder="https://sua-api.com/serie/{tmdb_id}/{temporada}/{episodio}"></label>
  <p class="muted small">Variáveis: <code>{tmdb_id}</code> <code>{imdb_id}</code> <code>{id}</code> <code>{slug}</code> — e nos episódios <code>{temporada}</code> <code>{episodio}</code> <code>{temporada2}</code> <code>{episodio2}</code> (com zero: 01, 02…).</p>
  <div class="cols">
    <label class="field"><span>O link da API devolve</span>
      <select name="api_mode">
        <option value="direct" <?= setting('vjs_api_mode', 'direct') === 'direct' ? 'selected' : '' ?>>O próprio vídeo (.mp4 / .m3u8)</option>
        <option value="json" <?= setting('vjs_api_mode') === 'json' ? 'selected' : '' ?>>Um JSON com o link do vídeo</option>
      </select></label>
    <label class="field"><span>Campo do link no JSON (opcional)</span><input name="api_field" value="<?= e(setting('vjs_api_field')) ?>" placeholder="ex: url, data.file, sources.0.file"></label>
  </div>
  <p class="muted small">No modo JSON o site busca o link na sua API (sem expor a API no navegador). Se deixar o campo vazio, ele procura sozinho em <code>url</code>, <code>file</code>, <code>src</code>, <code>link</code>, <code>data.url</code>, <code>sources.0.file</code>…</p>

  <h3 class="sub-title">Conectar Xtream Codes API</h3>
  <p class="muted small">Informe o endereço base do painel Xtream, usuário e senha. O PipocaMax consulta o catálogo e associa somente títulos já cadastrados: primeiro pelo TMDB ID e, como alternativa, por título e ano quando a correspondência for única. Não importa conteúdos novos.</p>
  <label class="toggle-row"><div><b>Ativar Xtream no player próprio</b><small>Quando houver correspondência, o Video.js usará o stream Xtream antes dos outros players.</small></div><input type="checkbox" name="xtream_on" value="1" <?= setting('xtream_on', '0') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span></label>
  <div class="cols">
    <label class="field"><span>Servidor (URL base)</span><input name="xtream_server" value="<?= e(xtream_server()) ?>" placeholder="http://servidor.com:8080" autocomplete="url"></label>
    <label class="field"><span>Nome exibido no player</span><input name="xtream_player_name" value="<?= e(setting('xtream_player_name') ?: 'Xtream Codes') ?>" maxlength="40"></label>
  </div>
  <div class="cols">
    <label class="field"><span>Usuário Xtream</span><input name="xtream_username" value="<?= e(setting('xtream_username')) ?>" autocomplete="off"></label>
    <label class="field"><span>Senha Xtream</span><input type="password" name="xtream_password" value="" placeholder="Deixe vazio para manter a senha atual" autocomplete="new-password"></label>
  </div>
  <p class="muted small">Senha armazenada cifrada no banco. Atenção: o endereço final de reprodução Xtream é enviado ao navegador pelo Video.js e pode revelar as credenciais do provedor a quem estiver assistindo. Use uma conta dedicada, se possível.</p>
  <div class="form-row">
    <button class="btn" type="submit" name="xtream_action" value="test">Testar conexão</button>
    <button class="btn btn-red" type="submit" name="xtream_action" value="sync">Sincronizar catálogo</button>
  </div>
  <p class="muted small">A sincronização não cria títulos: associa filmes, séries e episódios que já existem no PipocaMax, por TMDB ID ou por título/ano quando a correspondência for única. Última sincronização: <b><?= e(setting('xtream_last_sync') ?: 'Ainda não realizada') ?></b>. Associações atuais: <b><?= count(xtream_mapping()) ?></b>.</p>

  <h3 class="sub-title">Aparência</h3>
  <div class="cols">
    <label class="field"><span>Cor principal</span><input type="color" name="color" value="<?= e($cfg['color']) ?>" data-vjs-live></label>
    <label class="field"><span>Botões de avançar/voltar</span>
      <select name="skip" data-vjs-live><?php foreach ([0 => 'Não mostrar', 5 => '5 segundos', 10 => '10 segundos', 15 => '15 segundos', 30 => '30 segundos'] as $v => $l): ?><option value="<?= $v ?>" <?= (int)$cfg['skip'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
  </div>
  <?php $tog('poster', 'Mostrar a capa do filme antes de tocar', 'Usa a imagem de fundo do título como capa do player.'); ?>

  <h3 class="sub-title">Funções</h3>
  <?php
  $tog('autoplay', 'Começar a tocar sozinho', 'Ao clicar no player, o vídeo já começa (alguns celulares podem pedir um toque a mais).');
  $tog('resume', 'Continuar de onde parou', 'Guarda no navegador onde a pessoa parou e volta ali na próxima vez.');
  $tog('next', 'Próximo episódio automático', 'Ao acabar um episódio, mostra a contagem e passa para o próximo.');
  ?>
  <label class="field"><span>Segundos até o próximo episódio</span><input type="number" name="next_seconds" min="3" max="30" value="<?= (int)$cfg['next_seconds'] ?>" class="w-num"></label>
  <?php
  $tog('rates', 'Velocidade (0,5x a 2x)', 'Botão para assistir mais rápido ou mais devagar.');
  $tog('pip', 'Picture-in-Picture', 'Botão para assistir numa janelinha enquanto usa outras coisas.');
  $tog('doubletap', 'Dois toques no celular', 'Dois toques no lado direito avançam, no lado esquerdo voltam.');
  ?>

  <h3 class="sub-title">Marca d'água</h3>
  <div class="cols">
    <label class="field"><span>Texto</span><input name="wm_text" value="<?= e($cfg['wm_text']) ?>" maxlength="40" placeholder="Ex: PIPOCA MAX" data-vjs-live></label>
    <label class="field"><span>ou imagem (logo .png)</span><input name="wm_img" value="<?= e($cfg['wm_img']) ?>" placeholder="https://…/logo.png" data-vjs-live></label>
  </div>
  <div class="cols">
    <label class="field"><span>Posição</span><select name="wm_pos" data-vjs-live><?php foreach (['tr' => 'Canto superior direito', 'tl' => 'Canto superior esquerdo', 'br' => 'Canto inferior direito', 'bl' => 'Canto inferior esquerdo'] as $v => $l): ?><option value="<?= $v ?>" <?= $cfg['wm_pos'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
    <label class="field"><span>Transparência (<span data-op><?= (int)$cfg['wm_opacity'] ?></span>%)</span><input type="range" name="wm_opacity" min="10" max="100" step="5" value="<?= (int)$cfg['wm_opacity'] ?>" data-vjs-live></label>
  </div>

  <h3 class="sub-title">Mensagem de erro</h3>
  <label class="field"><span>Quando o vídeo não carregar</span><input name="error_msg" value="<?= e($cfg['error_msg']) ?>" maxlength="160" placeholder="Não foi possível carregar este vídeo. Tente outro player."></label>

  <button class="btn btn-red btn-lg"><?= icon('check') ?> Salvar</button>
</form>

<section class="panel">
  <div class="panel-head"><h2>Testar o player</h2></div>
  <p class="muted small">Cole um link <code>.mp4</code> ou <code>.m3u8</code> para ver como fica. A prévia usa as opções ao lado, mesmo antes de salvar.</p>
  <div class="form-row">
    <input id="vjs-test-url" class="grow" placeholder="https://…/video.mp4">
    <button type="button" class="btn btn-red" id="vjs-test"><?= icon('play') ?> Testar</button>
  </div>
  <div class="form-row">
    <select id="vjs-test-title" class="grow">
      <option value="">— ou testar a sua API com um título —</option>
      <?php foreach ($testTitles as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e($t['title']) ?><?= $t['year'] ? ' (' . (int)$t['year'] . ')' : '' ?> — <?= e(type_label($t['type'])) ?></option><?php endforeach; ?>
    </select>
    <button type="button" class="btn" id="vjs-test-api">Testar API</button>
  </div>
  <p class="muted small" id="vjs-api-msg"></p>
  <div class="player vjs-preview" data-player-box id="vjs-box"><div class="player-msg">A prévia aparece aqui.</div></div>
</section>
</div>
<script>window.PM = window.PM || {}; PM.base = <?= json_encode(BASE_URL) ?>; PM.vjs = <?= json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<script src="<?= e(url('assets/js/pmplayer.js')) ?>?v=<?= e($cfg['v']) ?>" defer></script>
<?php admin_footer();
