<?php
require __DIR__ . '/_init.php';

if (is_post() && in_str('form') === 'bot') {
    csrf_check();
    $act = in_str('act');
    try {
        if ($act === 'save') {
            $tok = trim(in_str('tgbot_token'));
            if ($tok !== '' && !str_contains($tok, '•')) {
                if (!preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $tok)) throw new RuntimeException('Token inválido. Copie o token inteiro que o @BotFather mandou (números, dois-pontos e letras).');
                set_setting('tgbot_token', $tok);
            }
            $chat = trim(in_str('tgbot_chat'));
            // Link de tópico/mensagem do grupo: t.me/Grupo/32 ou t.me/Grupo/32/45 → tópico 32
            $thread = trim(in_str('tgbot_thread'));
            if (preg_match('~t\.me/(?:s/)?[A-Za-z][A-Za-z0-9_]{3,}/(\d+)(?:/\d+)?~', $chat, $tm) && $thread === '') $thread = $tm[1];
            if (preg_match('~t\.me/[A-Za-z0-9_]+/(\d+)~', $thread, $tm2)) $thread = $tm2[1];
            set_setting('tgbot_thread', ctype_digit($thread) ? $thread : '0');
            if (preg_match('~t\.me/(\+|joinchat/)~', $chat)) throw new RuntimeException('Esse é um link de convite privado: o robô não consegue usar. Use o @ do canal (canal público) ou o número do grupo que começa com -100.');
            if ($chat !== '' && $chat[0] !== '@' && !preg_match('/^-?\d+$/', $chat) && !str_contains($chat, 't.me/')) $chat = '@' . $chat;
            set_setting('tgbot_chat', $chat);
            if ($chat !== '' && tgbot_chat() === '') throw new RuntimeException('Canal inválido. Use o @ do canal (ex.: @PipocaMaxCanal) ou o link dele (t.me/PipocaMaxCanal).');
            if ($chat !== '') set_setting('tgbot_chat', tgbot_chat()); // guarda já no formato @canal
            $on = isset($_POST['tgbot_on']) ? '1' : '0';
            if ($on === '1' && setting('tgbot_on') !== '1') set_setting('tgbot_since', date('Y-m-d H:i:s')); // só posta o que entrar daqui pra frente
            set_setting('tgbot_on', $on);
            $types = array_values(array_intersect((array)($_POST['tgbot_types'] ?? []), ['movie', 'series', 'anime']));
            set_setting('tgbot_types', json_encode($types ?: ['movie', 'series', 'anime']));
            set_setting('tgbot_gap', (string)max(1, min(720, in_int('tgbot_gap', 15))));
            set_setting('tgbot_daily', (string)max(1, min(200, in_int('tgbot_daily', 20))));
            set_setting('tgbot_btn', mb_substr(trim(in_str('tgbot_btn')), 0, 40));
            set_setting('tgbot_btn_group', isset($_POST['tgbot_btn_group']) ? '1' : '0');
            set_setting('tgbot_base', preg_replace('~^(https?://[^/]+).*$~', '$1', site_url()));
            flash('success', 'Robô salvo.' . ($on === '1' ? ' Ele vai postar cada título novo que entrar no site.' : ''));
        } elseif ($act === 'test') {
            $c = q_one("SELECT id FROM contents WHERE status = 'published' ORDER BY created_at DESC LIMIT 1");
            if (!$c) throw new RuntimeException('Não tem nenhum título publicado para testar.');
            tgbot_post_now((int)$c['id']);
            flash('success', 'Post de teste enviado! Confira o canal.');
        } elseif ($act === 'post') {
            $cid = in_int('cid');
            tgbot_post_now($cid);
            flash('success', 'Título postado no canal.');
        } elseif ($act === 'run') {
            $r = tgbot_run(true, 3);
            flash($r['errors'] ? 'error' : 'success', $r['sent'] . ' post(s) enviado(s). ' . $r['queued'] . ' na fila.' . ($r['msg'] && $r['errors'] ? ' ' . $r['msg'] : ''));
        } elseif ($act === 'search_on') {
            if (!tgbot_token()) throw new RuntimeException('Cole e salve o token do robô primeiro.');
            set_setting('tgbot_base', preg_replace('~^(https?://[^/]+).*$~', '$1', site_url()));
            tgbot_search_enable();
            flash('success', 'Busca ligada! Mande /buscar e o nome de um filme no grupo, ou fale com o robô no privado.');
        } elseif ($act === 'extra_save') {
            set_setting('tgbot_welcome_on', isset($_POST['tgbot_welcome_on']) ? '1' : '0');
            $wt = trim(str_replace("\r", '', (string)($_POST['tgbot_welcome_text'] ?? '')));
            set_setting('tgbot_welcome_text', mb_substr($wt === trim(tgbot_welcome_default()) ? '' : $wt, 0, 900));
            $wth = trim(in_str('tgbot_welcome_thread'));
            if (preg_match('~t\.me/(?:c/\d+|[A-Za-z][A-Za-z0-9_]{3,})/(\d+)~', $wth, $wm)) $wth = $wm[1]; // aceita o link do tópico
            set_setting('tgbot_welcome_thread', ctype_digit($wth) ? $wth : '0');
            set_setting('tgbot_welcome_del', (string)(in_array(in_int('tgbot_welcome_del'), [0, 1, 2, 5, 10, 30], true) ? in_int('tgbot_welcome_del') : 0));
            set_setting('tgbot_pedir_on', isset($_POST['tgbot_pedir_on']) ? '1' : '0');
            if (setting('tgbot_search') === '1' && setting('tgbot_hook_v') !== '2') tgbot_search_enable();
            flash('success', 'Boas-vindas e pedidos salvos.');
        } elseif ($act === 'search_off') {
            tgbot_search_disable();
            flash('success', 'Busca desligada.');
        } elseif ($act === 'retry') {
            q("UPDATE telegram_posts SET status = 'queued', tries = 0, error = NULL WHERE status = 'error'");
            flash('success', 'Os que deram erro voltaram para a fila.');
        } elseif ($act === 'clear') {
            q("UPDATE telegram_posts SET status = 'skipped' WHERE status = 'queued'");
            flash('success', 'Fila limpa: esses títulos não serão postados.');
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/telegram.php' . (str_starts_with($act, 'search') ? '#busca' : ($act === 'extra_save' ? '#extras' : '#robo')));
}

if (is_post()) {
    csrf_check();
    $u = trim(in_str('telegram_url'));
    if ($u !== '' && preg_match('~^@?([A-Za-z0-9_]{4,})$~', $u, $m)) $u = 'https://t.me/' . $m[1]; // aceita só "@PipocaMax"
    if ($u !== '' && !preg_match('~^https://(t\.me|telegram\.me)/[A-Za-z0-9_+/-]+$~', $u)) {
        flash('error', 'Link inválido. Use o link do grupo, por exemplo https://t.me/PipocaMax');
        redirect('admin/telegram.php');
    }
    set_setting('telegram_url', $u);
    foreach (array_keys(tg_places()) as $p) set_setting('telegram_' . $p, isset($_POST['place_' . $p]) ? '1' : '0');
    foreach (['title', 'sub', 'btn'] as $k) set_setting('telegram_' . $k, mb_substr(trim(in_str('telegram_' . $k)), 0, $k === 'sub' ? 160 : 60));
    flash('success', 'Telegram salvo.');
    redirect('admin/telegram.php');
}

admin_header('Telegram', 'telegram');
?>
<form method="post" class="panel">
  <?= csrf_field() ?>
  <h2 class="tgb-h">Convites no site</h2>
  <p class="muted">Convites para o seu grupo do Telegram espalhados pelo site, do jeito que os sites grandes fazem. Deixe o link vazio para tirar tudo.</p>
  <label class="field" style="max-width:520px"><span>Link do grupo</span>
    <input type="text" name="telegram_url" value="<?= e(setting('telegram_url', TG_DEFAULT_URL)) ?>" placeholder="https://t.me/PipocaMax">
  </label>
  <?php if (tg_url()): ?><p class="small"><a href="<?= e(tg_url()) ?>" target="_blank" rel="noopener"><?= icon('external') ?> Testar o link</a></p><?php endif; ?>

  <h3 class="sub-title">Onde aparece</h3>
  <div class="rb-list">
    <?php foreach (tg_places() as $p => [$lbl, $sub, $def]): ?>
      <label class="toggle-row rb-row">
        <div><b><?= e($lbl) ?></b><small><?= e($sub) ?></small></div>
        <input type="checkbox" name="place_<?= $p ?>" value="1" <?= setting('telegram_' . $p, $def) === '1' ? 'checked' : '' ?>><span class="switch-ui"></span>
      </label>
    <?php endforeach; ?>
  </div>

  <h3 class="sub-title">Texto da faixa da página inicial</h3>
  <div class="form-grid" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">
    <label class="field"><span>Título</span><input type="text" name="telegram_title" maxlength="60" value="<?= e(setting('telegram_title', '')) ?>" placeholder="<?= e('Entre no nosso grupo do Telegram') ?>"></label>
    <label class="field"><span>Texto do botão</span><input type="text" name="telegram_btn" maxlength="60" value="<?= e(setting('telegram_btn', '')) ?>" placeholder="Entrar no grupo"></label>
  </div>
  <label class="field"><span>Frase</span><input type="text" name="telegram_sub" maxlength="160" value="<?= e(setting('telegram_sub', '')) ?>" placeholder="Lançamentos, novidades e avisos do site em primeira mão. É grátis!"></label>
  <p class="muted small">Deixe vazio para usar o texto padrão (o que aparece em cinza).</p>
  <div class="seo-save"><button class="btn btn-red btn-lg"><?= icon('check') ?> Salvar</button></div>
</form>
<?php
tgbot_table();
$tok = tgbot_token();
$types = tgbot_types();
$queued = (int)q_val("SELECT COUNT(*) FROM telegram_posts WHERE status = 'queued'");
$errs = (int)q_val("SELECT COUNT(*) FROM telegram_posts WHERE status = 'error'");
$recent = q_all('SELECT t.*, c.title, c.type, c.year FROM telegram_posts t JOIN contents c ON c.id = t.content_id ORDER BY COALESCE(t.sent_at, t.created_at) DESC, t.id DESC LIMIT 15');
$chatUser = ltrim(tgbot_chat(), '@');
?>
<style>
.tgb-h { margin: 0 0 6px; font-size: 19px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.tgb-top { display: flex; gap: 14px; align-items: flex-start; margin-bottom: 14px; }
.tgb-ico { width: 44px; height: 44px; border-radius: 50%; background: #229ed9; color: #fff; display: grid; place-items: center; flex: none; }
.tgb-help { margin: 0 0 16px; padding: 12px 14px; border-radius: 10px; background: rgba(34,158,217,.08); border: 1px solid rgba(34,158,217,.25); }
.tgb-help summary { cursor: pointer; font-weight: 700; }
.tgb-help ol { margin: 10px 0 6px; padding-left: 20px; display: grid; gap: 6px; line-height: 1.5; }
.tgb-help a { color: #4cb8ec; }
.tgb-types { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px; }
.tgb-chip { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border: 1px solid var(--line, #2a2a2a); border-radius: 20px; cursor: pointer; font-weight: 600; font-size: 14px; }
.tgb-chip input { accent-color: var(--red, #e50914); }
.tgb-actions { display: flex; gap: 10px; flex-wrap: wrap; }
.tgb-q-head { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; }
.tgb-q-btns { margin-left: auto; display: flex; gap: 6px; flex-wrap: wrap; }
.tgb-list { display: grid; gap: 6px; margin-bottom: 10px; }
.tgb-item { display: flex; align-items: center; gap: 12px; padding: 9px 12px; border: 1px solid var(--line, #2a2a2a); border-radius: 8px; }
.tgb-it { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.tgb-it b { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tgb-it small { color: var(--muted, #8a8a8a); font-size: 12px; }
.tgb-st { flex: none; font-size: 11px; font-weight: 800; padding: 3px 8px; border-radius: 4px; min-width: 62px; text-align: center; }
.tgb-st.st-sent { background: rgba(70,211,105,.15); color: #46d369; }
.tgb-st.st-queued { background: rgba(34,158,217,.15); color: #4cb8ec; }
.tgb-st.st-error { background: rgba(229,9,20,.15); color: #ff5a5a; }
.tgb-st.st-skipped { background: rgba(255,255,255,.07); color: #999; }
.tgb-how { margin: 0 0 12px; padding-left: 20px; display: grid; gap: 6px; line-height: 1.5; color: #ddd; }
.tgb-warn { background: rgba(229,9,20,.1); border: 1px solid rgba(229,9,20,.35); border-radius: 8px; padding: 10px 12px; }
.tgb-old { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-top: 8px; }
.tgb-old select { flex: 1; min-width: 220px; }
@media (max-width: 600px) { .tgb-item { flex-wrap: wrap; } .tgb-q-btns { margin-left: 0; } }
</style>
<form method="post" class="panel" id="robo">
  <?= csrf_field() ?>
  <input type="hidden" name="form" value="bot"><input type="hidden" name="act" value="save">
  <div class="tgb-top">
    <span class="tgb-ico"><?= icon('send') ?></span>
    <div><h2 class="tgb-h">Robô de postagens <?php if (tgbot_ready()): ?><span class="pill pill-ok">Ligado</span><?php else: ?><span class="pill">Desligado</span><?php endif; ?></h2>
      <p class="muted small">Cada filme, série ou anime novo que entrar no site vira um post no seu canal, com capa, nota, sinopse e o botão <b>▶️ Assistir agora</b>. Ele posta aos poucos para não lotar o canal.</p></div>
  </div>

  <details class="tgb-help"<?= $tok ? '' : ' open' ?>><summary>Como criar o robô (2 minutos)</summary>
    <ol>
      <li>No Telegram, abra o <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> e mande <code>/newbot</code>.</li>
      <li>Escolha um nome (ex.: <i>Pipoca Max Lançamentos</i>) e um usuário terminado em <i>bot</i> (ex.: <i>PipocaMaxPostBot</i>).</li>
      <li>Ele te manda um <b>token</b> (parece <code>123456789:AAH…</code>). Cole no campo abaixo.</li>
      <li>Abra o seu <b>canal</b> (ou grupo) › Administradores › Adicionar administrador › procure o robô e deixe a permissão <b>Postar mensagens</b> ligada.</li>
      <li>Coloque o @ do canal abaixo, ligue o robô e clique em <b>Mandar post de teste</b>.</li>
    </ol>
    <p class="muted small">Dica: canal (só você posta) cresce mais rápido que grupo. Pode usar os dois: o robô posta no canal e o botão “Entrar no grupo” leva para o grupo.</p>
  </details>

  <div class="form-grid" style="grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
    <label class="field"><span>Token do robô</span>
      <input type="text" name="tgbot_token" autocomplete="off" spellcheck="false" value="<?= $tok ? e(substr($tok, 0, 6) . '••••••••••' . substr($tok, -4)) : '' ?>" placeholder="123456789:AAH...">
      <?php if ($tok): ?><small class="muted">Salvo. Para trocar, cole o novo token por cima.</small><?php endif; ?></label>
    <label class="field"><span>Canal ou grupo</span>
      <input type="text" name="tgbot_chat" value="<?= e((string)setting('tgbot_chat')) ?>" placeholder="@PipocaMaxCanal">
      <small class="muted">O @ do canal/grupo, o link t.me ou o número do grupo (-100…).</small></label>
    <label class="field"><span>Tópico do grupo (opcional)</span>
      <input type="text" name="tgbot_thread" value="<?= tgbot_thread() > 1 ? (int)tgbot_thread() : '' ?>" placeholder="Vazio = General">
      <small class="muted">Grupo com tópicos? Abra o tópico, toque em uma mensagem › <i>Copiar link</i> e cole aqui (ou no campo do grupo). Vazio posta no General.</small></label>
  </div>

  <div class="rb-list">
    <label class="toggle-row rb-row"><div><b>Robô ligado</b><small>Posta sozinho tudo o que entrar no site daqui pra frente (o catálogo antigo não é postado).</small></div>
      <input type="checkbox" name="tgbot_on" value="1" <?= setting('tgbot_on') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span></label>
  </div>

  <h3 class="sub-title">O que postar</h3>
  <div class="tgb-types">
    <?php foreach (['movie' => 'Filmes', 'series' => 'Séries', 'anime' => 'Animes'] as $k => $l): ?>
      <label class="tgb-chip"><input type="checkbox" name="tgbot_types[]" value="<?= $k ?>" <?= in_array($k, $types, true) ? 'checked' : '' ?>> <?= $l ?></label>
    <?php endforeach; ?>
  </div>

  <div class="form-grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
    <label class="field"><span>Intervalo entre posts</span>
      <select name="tgbot_gap"><?php foreach ([5 => '5 minutos', 10 => '10 minutos', 15 => '15 minutos', 30 => '30 minutos', 60 => '1 hora', 120 => '2 horas', 240 => '4 horas'] as $v => $l): ?><option value="<?= $v ?>" <?= (int)setting('tgbot_gap', '15') === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
    <label class="field"><span>Máximo de posts por dia</span>
      <select name="tgbot_daily"><?php foreach ([5, 10, 15, 20, 30, 50, 100] as $v): ?><option value="<?= $v ?>" <?= (int)setting('tgbot_daily', '20') === $v ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label class="field"><span>Texto do botão</span>
      <input type="text" name="tgbot_btn" maxlength="40" value="<?= e((string)setting('tgbot_btn')) ?>" placeholder="Assistir agora"></label>
  </div>
  <div class="rb-list">
    <label class="toggle-row rb-row"><div><b>Botão “💬 Entrar no grupo” no post</b><small>Usa o link do grupo configurado acima.</small></div>
      <input type="checkbox" name="tgbot_btn_group" value="1" <?= setting('tgbot_btn_group', '1') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span></label>
  </div>
  <div class="seo-save tgb-actions">
    <button class="btn btn-red btn-lg"><?= icon('check') ?> Salvar robô</button>
    <?php if ($tok && tgbot_chat()): ?>
      <button class="btn btn-lg" name="act" value="test" data-loading="Enviando…"><?= icon('send') ?> Mandar post de teste</button>
    <?php endif; ?>
  </div>
</form>

<?php
if ($tok && setting('tgbot_search') === '1' && setting('tgbot_hook_v') !== '2') {
    try { tgbot_search_enable(); } catch (Throwable $e) {}
}
$searchOn = setting('tgbot_search') === '1'; $st = $searchOn && $tok ? tgbot_search_status() : null; $bot = (string)setting('tgbot_username'); ?>
<form method="post" class="panel" id="busca">
  <?= csrf_field() ?><input type="hidden" name="form" value="bot">
  <div class="tgb-top">
    <span class="tgb-ico"><?= icon('search') ?></span>
    <div><h2 class="tgb-h">Busca pelo robô
      <?php if ($searchOn && $st && $st['ok'] && !$st['error']): ?><span class="pill pill-ok">Ligada</span>
      <?php elseif ($searchOn): ?><span class="pill" style="background:rgba(229,9,20,.15);color:#ff5a5a">Com problema</span>
      <?php else: ?><span class="pill">Desligada</span><?php endif; ?></h2>
      <p class="muted small">As pessoas procuram filmes, séries e animes direto no Telegram e recebem o botão para assistir no site.</p></div>
  </div>
  <ul class="tgb-how">
    <li><b>No grupo:</b> <code>/buscar moana</code></li>
    <li><b>No privado com o robô:</b> é só mandar o nome, ex.: <code>moana</code></li>
    <li><b>Em qualquer conversa:</b> <code>@<?= e($bot ?: 'SeuRobo') ?> moana</code> e escolhe o filme para mandar a um amigo</li>
    <li><b>Não achou?</b> O robô mostra o botão <i>Pedir esse título</i>.</li>
  </ul>
  <?php if ($searchOn && $st): ?>
    <?php if ($st['error']): ?><p class="tgb-warn">⚠️ O Telegram não está conseguindo falar com o site: <b><?= e($st['error']) ?></b>. Clique em <b>Ligar a busca</b> de novo; se continuar, me mande essa mensagem.</p>
    <?php elseif (!$st['ok']): ?><p class="tgb-warn">⚠️ A busca está desligada no Telegram. Clique em <b>Ligar a busca</b> de novo.</p><?php endif; ?>
  <?php endif; ?>
  <p class="muted small">Para a busca com <code>@<?= e($bot ?: 'SeuRobo') ?> nome</code> funcionar em qualquer conversa: no <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> mande <code>/setinline</code>, escolha o robô e escreva <i>Buscar filme ou série…</i>.</p>
  <?php if (!$tok): ?><p class="tgb-warn">Primeiro cole o <b>token do robô</b> lá em cima (Robô de postagens) e clique em <b>Salvar robô</b>. Depois volte aqui e ligue a busca.</p><?php endif; ?>
  <div class="tgb-actions">
    <button class="btn <?= $searchOn ? '' : 'btn-red' ?> btn-lg" name="act" value="search_on" data-loading="Ligando…" <?= $tok ? '' : 'disabled' ?>><?= icon('search') ?> <?= $searchOn ? 'Ligar a busca de novo' : 'Ligar a busca' ?></button>
    <?php if ($searchOn): ?><button class="btn btn-lg" name="act" value="search_off">Desligar a busca</button><?php endif; ?>
  </div>
</form>

<form method="post" class="panel" id="extras">
  <?= csrf_field() ?><input type="hidden" name="form" value="bot"><input type="hidden" name="act" value="extra_save">
  <div class="tgb-top">
    <span class="tgb-ico"><?= icon('users') ?></span>
    <div><h2 class="tgb-h">Boas-vindas e pedidos no grupo</h2>
      <p class="muted small">Funciona junto com a <b>Busca pelo robô</b> (ela precisa estar ligada).</p></div>
  </div>
  <div class="rb-list">
    <label class="toggle-row rb-row"><div><b>Boas-vindas para quem entra</b><small>O robô cumprimenta pelo nome quem entrar no grupo, com o botão do site. A mensagem anterior é apagada para não acumular.</small></div>
      <input type="checkbox" name="tgbot_welcome_on" value="1" <?= setting('tgbot_welcome_on', '0') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span></label>
  </div>
  <label class="field"><span>Mensagem de boas-vindas</span>
    <textarea name="tgbot_welcome_text" rows="6" maxlength="900"><?= e(trim((string)setting('tgbot_welcome_text', '')) ?: tgbot_welcome_default()) ?></textarea>
    <small class="muted"><code>{nome}</code> vira o nome da pessoa (clicável), <code>{site}</code> o nome do site e <code>{grupo}</code> o nome do grupo.</small></label>
  <div class="form-grid" style="grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">
  <label class="field"><span>Tópico onde aparece</span>
    <input type="text" name="tgbot_welcome_thread" value="<?= (int)setting('tgbot_welcome_thread', '0') > 1 ? (int)setting('tgbot_welcome_thread') : '' ?>" placeholder="Vazio = General">
    <small class="muted">Abra o tópico, toque numa mensagem › <i>Copiar link</i> e cole aqui. Vazio manda no General.</small></label>
  <label class="field"><span>Apagar as boas-vindas depois de</span>
    <select name="tgbot_welcome_del"><?php foreach ([0 => 'Não apagar', 1 => '1 minuto', 2 => '2 minutos', 5 => '5 minutos', 10 => '10 minutos', 30 => '30 minutos'] as $v => $l): ?><option value="<?= $v ?>" <?= (int)setting('tgbot_welcome_del', '0') === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
  </div>
  <div class="rb-list">
    <label class="toggle-row rb-row"><div><b>Pedidos pelo Telegram (<code>/pedir nome</code>)</b><small>O robô mostra as opções do título e a pessoa toca no certo. O pedido entra na fila de Pedidos do site, somando com os pedidos do site. A pessoa recebe a confirmação no privado do robô e, quando chegar, o aviso também.</small></div>
      <input type="checkbox" name="tgbot_pedir_on" value="1" <?= setting('tgbot_pedir_on', '1') === '1' ? 'checked' : '' ?>><span class="switch-ui"></span></label>
  </div>
  <div class="seo-save"><button class="btn btn-red btn-lg"><?= icon('check') ?> Salvar</button></div>
</form>

<?php if ($tok): ?>
<div class="panel">
  <div class="tgb-q-head">
    <h3 class="sub-title" style="margin:0">Fila e últimos posts</h3>
    <span class="muted small"><?= $queued ?> na fila • <?= tgbot_sent_today() ?> enviado(s) hoje<?= $errs ? ' • ' . $errs . ' com erro' : '' ?></span>
    <form method="post" class="inline tgb-q-btns"><?= csrf_field() ?><input type="hidden" name="form" value="bot">
      <?php if ($queued): ?><button class="btn btn-sm" name="act" value="run" data-loading="Enviando…">Postar próximos agora</button>
        <button class="btn btn-sm" name="act" value="clear" data-confirm-click="Os títulos da fila não serão postados. Continuar?">Limpar fila</button><?php endif; ?>
      <?php if ($errs): ?><button class="btn btn-sm" name="act" value="retry">Tentar de novo os com erro</button><?php endif; ?>
    </form>
  </div>
  <?php if ($recent): ?>
    <div class="tgb-list">
      <?php foreach ($recent as $r): ?>
        <div class="tgb-item">
          <span class="tgb-st st-<?= e($r['status']) ?>"><?= ['queued' => 'Na fila', 'sent' => 'Postado', 'error' => 'Erro', 'skipped' => 'Pulado'][$r['status']] ?? e($r['status']) ?></span>
          <div class="tgb-it"><b><?= e($r['title']) ?><?= $r['year'] ? ' (' . (int)$r['year'] . ')' : '' ?></b>
            <small><?= e(type_label($r['type'])) ?> • <?= e(time_ago($r['sent_at'] ?: $r['created_at'])) ?><?= $r['error'] && $r['status'] !== 'sent' ? ' • ' . e($r['error']) : '' ?></small></div>
          <?php if ($r['status'] === 'sent' && $r['message_id'] && $chatUser && !ctype_digit(ltrim($chatUser, '-'))): ?>
            <a class="btn btn-sm" href="https://t.me/<?= e($chatUser) ?>/<?= (int)$r['message_id'] ?>" target="_blank" rel="noopener">Ver post</a>
          <?php endif; ?>
          <?php if ($r['status'] !== 'sent'): ?>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="form" value="bot"><input type="hidden" name="act" value="post"><input type="hidden" name="cid" value="<?= (int)$r['content_id'] ?>"><button class="btn btn-sm" data-loading="Enviando…">Postar agora</button></form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <p class="muted small">Nada postado ainda. Quando entrar um título novo no site, ele aparece aqui.</p>
  <?php endif; ?>
  <form method="post" class="tgb-old"><?= csrf_field() ?><input type="hidden" name="form" value="bot"><input type="hidden" name="act" value="post">
    <span class="muted small">Postar um título antigo:</span>
    <select name="cid"><?php foreach (q_all("SELECT id, title, year, type FROM contents WHERE status = 'published' ORDER BY created_at DESC LIMIT 300") as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['title']) ?><?= $o['year'] ? ' (' . (int)$o['year'] . ')' : '' ?> — <?= e(type_label($o['type'])) ?></option><?php endforeach; ?></select>
    <button class="btn btn-sm" data-loading="Enviando…"><?= icon('send') ?> Postar</button>
  </form>
</div>
<?php endif; ?>
<?php admin_footer(); ?>
