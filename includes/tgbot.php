<?php
/**
 * Robô do Telegram: posta sozinho no canal/grupo cada filme, série ou anime novo do site.
 *  - Fila em telegram_posts (um post por título). Só entram títulos publicados depois de ligar o robô.
 *  - Envia aos poucos (intervalo + limite por dia) para não lotar o canal quando importa muita coisa de uma vez.
 *  - Roda pelo cron.php e também “de carona” nas visitas do site (depois de entregar a página).
 * Configura em Painel › Telegram › Robô de postagens.
 */

/** Cria a tabela da fila na primeira vez que o robô é usado */
function tgbot_table(): void
{
    static $done = false;
    if ($done || setting('tgbot_table') === '1') { $done = true; return; }
    q("CREATE TABLE IF NOT EXISTS telegram_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        content_id INT UNSIGNED NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'queued',
        tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
        message_id BIGINT NULL,
        error VARCHAR(255) NULL,
        created_at DATETIME NOT NULL,
        sent_at DATETIME NULL,
        UNIQUE KEY uq_content (content_id),
        KEY idx_status (status, id),
        CONSTRAINT fk_tp_content FOREIGN KEY (content_id) REFERENCES contents(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('tgbot_table', '1');
    $done = true;
}

function tgbot_api_base(): string
{
    return rtrim((string)setting('tgbot_api_base', 'https://api.telegram.org'), '/');
}

function tgbot_token(): string
{
    $t = trim((string)setting('tgbot_token'));
    return preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $t) ? $t : '';
}

function tgbot_chat(): string
{
    $c = trim((string)setting('tgbot_chat'));
    // Aceita link do canal, de uma mensagem do canal (t.me/Canal/32) ou da prévia (t.me/s/Canal)
    if (preg_match('~^(?:https?://)?(?:www\.)?(?:t|telegram)\.me/(?:s/)?([A-Za-z][A-Za-z0-9_]{3,})(?:/\d+)?/?(?:\?.*)?$~', $c, $m)) $c = '@' . $m[1];
    return preg_match('/^(@[A-Za-z0-9_]{4,}|-?\d{5,})$/', $c) ? $c : '';
}

/** Tópico do grupo (grupos com tópicos). 0 = General / canal comum */
function tgbot_thread(): int
{
    return max(0, (int)setting('tgbot_thread', '0'));
}

function tgbot_ready(): bool
{
    return setting('tgbot_on') === '1' && tgbot_token() !== '' && tgbot_chat() !== '';
}

function tgbot_types(): array
{
    $t = json_decode((string)setting('tgbot_types', ''), true);
    return is_array($t) && $t ? array_values(array_intersect($t, ['movie', 'series', 'anime'])) : ['movie', 'series', 'anime'];
}

/** Chama a API do Telegram. Devolve a resposta (ok=true) ou lança erro com a mensagem do Telegram. */
function tgbot_call(string $method, array $data): array
{
    $token = tgbot_token();
    if ($token === '') throw new RuntimeException('Token do robô inválido.');
    if (!function_exists('curl_init')) throw new RuntimeException('A extensão cURL precisa estar ativada na hospedagem.');
    $ch = curl_init(tgbot_api_base() . '/bot' . $token . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : '{}',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('Sem conexão com o Telegram: ' . $err);
    $j = json_decode((string)$body, true);
    if (!is_array($j)) throw new RuntimeException('Resposta estranha do Telegram.');
    if (empty($j['ok'])) {
        $d = (string)($j['description'] ?? 'erro desconhecido');
        $hint = '';
        if (stripos($d, 'chat not found') !== false) $hint = ' (confira o @ do canal e se o robô foi adicionado nele)';
        elseif (stripos($d, 'not enough rights') !== false || stripos($d, 'administrator') !== false) $hint = ' (deixe o robô como administrador do canal com permissão de postar)';
        elseif (stripos($d, 'Unauthorized') !== false) $hint = ' (o token está errado; copie de novo no @BotFather)';
        elseif (stripos($d, 'thread not found') !== false || stripos($d, 'topic') !== false) $hint = ' (o tópico não existe nesse grupo: confira o link do tópico ou deixe o campo Tópico vazio)';
        throw new RuntimeException('Telegram: ' . $d . $hint);
    }
    return $j;
}

function tgbot_runtime(?int $min): string
{
    if (!$min) return '';
    return $min >= 60 ? intdiv($min, 60) . 'h' . ($min % 60 ? sprintf('%02d', $min % 60) . 'min' : '') : $min . 'min';
}

function tgbot_hashtag(string $s): string
{
    $s = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_convert_case($s, MB_CASE_TITLE, 'UTF-8'));
    return $s !== '' ? '#' . $s : '';
}

/** Monta a mensagem de um título: [foto, legenda HTML, botões] */
function tgbot_message(array $c): array
{
    $type = $c['type'] ?? 'movie';
    $head = ['movie' => '🎬 Filme novo no ', 'series' => '📺 Série nova no ', 'anime' => '🍥 Anime novo no '][$type] ?? '🎬 Novo no ';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $title = $c['title'] . ($c['year'] ? ' (' . (int)$c['year'] . ')' : '');
    $info = [];
    if ((float)($c['rating'] ?? 0) > 0) $info[] = '⭐ ' . number_format((float)$c['rating'], 1, ',', '');
    $genres = array_slice(array_filter(array_map('trim', explode(',', (string)($c['genres'] ?? '')))), 0, 3);
    if ($genres) $info[] = implode(', ', $genres);
    if ($type === 'movie' && ($rt = tgbot_runtime((int)($c['runtime'] ?? 0)))) $info[] = $rt;
    if ($type !== 'movie') {
        $seasons = (int)q_val('SELECT COUNT(*) FROM seasons WHERE content_id = ? AND season_number > 0', [$c['id']]);
        if ($seasons) $info[] = $seasons . ($seasons === 1 ? ' temporada' : ' temporadas');
    }
    $cap = $head . $h(site_name()) . "\n\n<b>" . $h($title) . '</b>';
    if ($info) $cap .= "\n" . $h(implode(' • ', $info));
    $requested = false;
    try {
        $requested = (bool)q_val("SELECT 1 FROM requests WHERE content_id = ? AND status = 'added'", [$c['id']]);
    } catch (Throwable $e) {
    }
    if ($requested) $cap .= "\n\n🙋 <b>Pedido atendido!</b> Quem pediu já foi avisado no site.";
    $tags = array_filter(array_merge([tgbot_hashtag(type_label($type))], array_map('tgbot_hashtag', $genres)));
    $tail = "\n\n" . implode(' ', $tags);
    $ov = trim((string)($c['overview'] ?? ''));
    if ($ov !== '') {
        $room = 1000 - mb_strlen(strip_tags($cap)) - mb_strlen($tail) - 10;
        if ($room > 80) {
            if (mb_strlen($ov) > min($room, 420)) $ov = rtrim(mb_substr($ov, 0, min($room, 420) - 1), " ,.;:") . '…';
            $cap .= "\n\n" . $h($ov);
        }
    }
    $cap .= $h($tail);
    $link = site_url(content_url($c));
    // Cron pela linha de comando não sabe o domínio: usa o endereço salvo quando o robô foi configurado
    if (PHP_SAPI === 'cli' && ($base = (string)setting('tgbot_base')) !== '') $link = rtrim($base, '/') . content_url($c);
    $btns = [[['text' => '▶️ ' . (setting('tgbot_btn', '') ?: 'Assistir agora'), 'url' => $link]]];
    if (function_exists('tg_url') && tg_url() !== '' && setting('tgbot_btn_group', '1') === '1') {
        $btns[] = [['text' => '💬 Entrar no grupo', 'url' => tg_url()]];
    }
    $img = $c['backdrop'] ?: $c['poster'];
    return [$img ? img($img, $c['backdrop'] ? 'w780' : 'w500') : '', $cap, $btns];
}

/** Manda um título agora. Devolve o id da mensagem no Telegram. */
function tgbot_send_content(int $cid): int
{
    $c = q_one("SELECT * FROM contents WHERE id = ? AND status = 'published'", [$cid]);
    if (!$c) throw new RuntimeException('Título não encontrado ou não publicado.');
    [$photo, $cap, $btns] = tgbot_message($c);
    $base = ['chat_id' => tgbot_chat(), 'parse_mode' => 'HTML', 'reply_markup' => ['inline_keyboard' => $btns]];
    if (($th = tgbot_thread()) > 1) $base['message_thread_id'] = $th; // posta dentro do tópico escolhido
    if ($photo !== '' && preg_match('~^https?://~', $photo)) {
        try {
            $r = tgbot_call('sendPhoto', $base + ['photo' => $photo, 'caption' => $cap]);
            return (int)($r['result']['message_id'] ?? 0);
        } catch (RuntimeException $e) {
            // Imagem recusada: manda só o texto (com prévia do link)
            if (stripos($e->getMessage(), 'photo') === false && stripos($e->getMessage(), 'image') === false) throw $e;
        }
    }
    $r = tgbot_call('sendMessage', $base + ['text' => $cap]);
    return (int)($r['result']['message_id'] ?? 0);
}

/** Coloca na fila os títulos novos (publicados depois de ligar o robô) */
function tgbot_scan(): int
{
    tgbot_table();
    $since = (string)setting('tgbot_since', '');
    if ($since === '') return 0;
    $types = tgbot_types();
    $in = "'" . implode("','", $types) . "'";
    $rows = q_all("SELECT c.id FROM contents c LEFT JOIN telegram_posts t ON t.content_id = c.id
        WHERE c.status = 'published' AND c.type IN ($in) AND c.created_at >= ? AND t.id IS NULL ORDER BY c.created_at ASC LIMIT 100", [$since]);
    foreach ($rows as $r) {
        q('INSERT INTO telegram_posts (content_id, status, tries, created_at) VALUES (?, ?, 0, ?)', [(int)$r['id'], 'queued', date('Y-m-d H:i:s')]);
    }
    return count($rows);
}

function tgbot_sent_today(): int
{
    return (int)q_val("SELECT COUNT(*) FROM telegram_posts WHERE status = 'sent' AND sent_at >= ?", [date('Y-m-d 00:00:00')]);
}

/** Manda o próximo da fila, se já deu o intervalo. $force ignora intervalo e limite do dia. */
function tgbot_run(bool $force = false, int $max = 1): array
{
    $out = ['sent' => 0, 'errors' => 0, 'queued' => 0, 'msg' => ''];
    if (!tgbot_ready()) { $out['msg'] = 'Robô desligado ou sem token/canal.'; return $out; }
    tgbot_scan();
    $out['queued'] = (int)q_val("SELECT COUNT(*) FROM telegram_posts WHERE status = 'queued'");
    $gap = max(1, (int)setting('tgbot_gap', '15')) * 60;
    $daily = max(1, (int)setting('tgbot_daily', '20'));
    for ($i = 0; $i < $max; $i++) {
        if (!$force) {
            if ((int)setting('tgbot_last_send', '0') > time() - $gap) { $out['msg'] = 'Esperando o intervalo entre posts.'; break; }
            if (tgbot_sent_today() >= $daily) { $out['msg'] = 'Limite de posts de hoje atingido.'; break; }
        }
        $p = q_one("SELECT * FROM telegram_posts WHERE status = 'queued' ORDER BY id ASC LIMIT 1");
        if (!$p) break;
        set_setting('tgbot_last_send', (string)time());
        try {
            $mid = tgbot_send_content((int)$p['content_id']);
            q('UPDATE telegram_posts SET status = ?, message_id = ?, error = NULL, sent_at = ?, tries = tries + 1 WHERE id = ?', ['sent', $mid, date('Y-m-d H:i:s'), $p['id']]);
            $out['sent']++;
        } catch (Throwable $e) {
            $tries = (int)$p['tries'] + 1;
            $msg = mb_substr($e->getMessage(), 0, 250);
            // Título sumiu/despublicado: pula. Outros erros: tenta de novo até 3 vezes.
            $status = stripos($msg, 'não encontrado') !== false ? 'skipped' : ($tries >= 3 ? 'error' : 'queued');
            q('UPDATE telegram_posts SET status = ?, error = ?, tries = ? WHERE id = ?', [$status, $msg, $tries, $p['id']]);
            $out['errors']++;
            $out['msg'] = $msg;
            if (stripos($msg, 'token') !== false || stripos($msg, 'chat not found') !== false || stripos($msg, 'administrador') !== false) break; // erro de configuração: para
        }
    }
    $out['queued'] = (int)q_val("SELECT COUNT(*) FROM telegram_posts WHERE status = 'queued'");
    return $out;
}

/** Posta um título específico agora (botão no painel) */
function tgbot_post_now(int $cid): void
{
    tgbot_table();
    if (!tgbot_token() || !tgbot_chat()) throw new RuntimeException('Configure o token e o canal do robô primeiro (Painel › Telegram).');
    $mid = tgbot_send_content($cid);
    $has = q_val('SELECT id FROM telegram_posts WHERE content_id = ?', [$cid]);
    if ($has) q('UPDATE telegram_posts SET status = ?, message_id = ?, error = NULL, sent_at = ? WHERE id = ?', ['sent', $mid, date('Y-m-d H:i:s'), $has]);
    else q('INSERT INTO telegram_posts (content_id, status, tries, message_id, created_at, sent_at) VALUES (?, ?, 1, ?, ?, ?)', [$cid, 'sent', $mid, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
}

/** Nas visitas: depois de entregar a página, manda o próximo da fila se já deu o intervalo */
function tgbot_maybe_on_visit(): void
{
    if (PHP_SAPI === 'cli' || !function_exists('setting') || !tgbot_ready() || setting('maintenance') === '1') return;
    $gap = max(1, (int)setting('tgbot_gap', '15')) * 60;
    if ((int)setting('tgbot_last_send', '0') > time() - $gap) return;
    if ((int)setting('tgbot_last_try', '0') > time() - 60) return;
    if (!function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request')) return;
    set_setting('tgbot_last_try', (string)time());
    register_shutdown_function(function () {
        if (function_exists('litespeed_finish_request')) litespeed_finish_request(); else fastcgi_finish_request();
        ignore_user_abort(true);
        try { tgbot_run(); } catch (Throwable $e) {}
        try { tgbot_process_deletes(); } catch (Throwable $e) {}
    });
}

// Confere a fila no fim de cada visita (as configurações já foram carregadas até lá)
if (PHP_SAPI !== 'cli') {
    register_shutdown_function(function () {
        try { tgbot_maybe_on_visit(); } catch (Throwable $e) {}
    });
}

/* ======================================================================
 * Busca pelo robô: /buscar no grupo, qualquer texto no privado e @robô nome em qualquer conversa.
 * O Telegram avisa o site (tgwebhook.php) e a resposta vai na própria resposta do aviso (rápido, sem chamada extra).
 * ==================================================================== */

function tgbot_search(string $term, int $limit = 6): array
{
    $term = trim(mb_substr(preg_replace('/\s+/u', ' ', $term), 0, 60));
    if (mb_strlen($term) < 2) return [];
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
    return q_all(
        "SELECT id, type, title, slug, poster, backdrop, year, rating, genres FROM contents
         WHERE status = 'published' AND (title LIKE ? OR original_title LIKE ?)
         ORDER BY (title LIKE ?) DESC, views DESC LIMIT " . max(1, min(20, $limit)),
        [$like, $like, str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%']
    );
}

/** Link do título para o Telegram (funciona também no cron) */
function tgbot_link(array $c): string
{
    $base = (string)setting('tgbot_base');
    return $base !== '' ? rtrim($base, '/') . content_url($c) : site_url(content_url($c));
}

function tgbot_site_link(string $path = ''): string
{
    $base = (string)setting('tgbot_base');
    return $base !== '' ? rtrim($base, '/') . url($path) : site_url(url($path));
}

function tgbot_emoji(string $type): string
{
    return ['movie' => '🎬', 'series' => '📺', 'anime' => '🍥'][$type] ?? '🎬';
}

/** Monta a resposta para uma mensagem recebida (ou null para ignorar) */
function tgbot_handle_message(array $m): ?array
{
    $text = trim((string)($m['text'] ?? ''));
    if ($text === '') return null;
    // Ignora outros robôs, mas não o admin anônimo (quem escreve "como o grupo" aparece como GroupAnonymousBot)
    $anon = !empty($m['sender_chat']) || (int)($m['from']['id'] ?? 0) === 1087968824;
    if (!empty($m['from']['is_bot']) && !$anon) return null;
    $chat = $m['chat'] ?? [];
    $private = ($chat['type'] ?? '') === 'private';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

    // Comando (/buscar@Robo termo → buscar, termo)
    $cmd = '';
    $arg = $text;
    if ($text[0] === '/') {
        $parts = preg_split('/\s+/u', $text, 2);
        $cmd = strtolower(preg_replace('/@.*$/', '', substr($parts[0], 1)));
        $arg = trim($parts[1] ?? '');
    } elseif (!$private) {
        return null; // no grupo só responde a comandos
    }

    $out = ['method' => 'sendMessage', 'chat_id' => $chat['id'], 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];
    if (!$private) {
        if (!empty($m['is_topic_message']) && !empty($m['message_thread_id'])) $out['message_thread_id'] = $m['message_thread_id'];
        $out['reply_parameters'] = ['message_id' => $m['message_id'], 'allow_sending_without_reply' => true];
    }
    $site = site_name();

    if ($cmd === 'start' && $arg === 'avisos') {
        $mine = [];
        try {
            $mine = q_all("SELECT r.title, r.year FROM request_tg_votes v JOIN requests r ON r.id = v.request_id
                WHERE v.tg_user = ? AND r.status = 'pending' ORDER BY v.created_at DESC LIMIT 10", [(int)($m['from']['id'] ?? 0)]);
        } catch (Throwable $e) {
        }
        $list = $mine ? "\n\nSeus pedidos na fila:\n" . implode("\n", array_map(fn($r) => '• ' . $h($r['title']) . ($r['year'] ? ' (' . (int)$r['year'] . ')' : ''), $mine)) : '';
        $out['text'] = "✅ Pronto! Quando um título que você pediu chegar no site, eu te aviso aqui." . $list . "\n\nPara pedir outro, use <code>/pedir nome do filme</code>.";
        return $out;
    }
    if (in_array($cmd, ['pedir', 'pedido', 'pedidos'], true)) return tgbot_cmd_pedir($out, $arg, $m);
    if (in_array($cmd, ['start', 'ajuda', 'help'], true)) {
        $out['text'] = '🍿 Oi! Eu sou o robô do <b>' . $h($site) . "</b>.\n\n"
            . "🔎 Para procurar um filme, série ou anime, " . ($private ? 'é só me mandar o nome.' : 'use <code>/buscar nome</code>.') . "\n"
            . "Exemplo: <code>/buscar moana</code>\n\n"
            . (setting('tgbot_pedir_on', '1') === '1' ? "🙋 Não achou? Peça com <code>/pedir nome</code> e eu te aviso quando chegar.\n\n" : '')
            . "💡 Em qualquer conversa, digite <code>@" . $h((string)setting('tgbot_username', 'robo')) . " nome</code> para mandar um filme para um amigo.";
        $btns = [[['text' => '🍿 Abrir o site', 'url' => tgbot_site_link()]]];
        if (function_exists('tg_url') && tg_url() !== '') $btns[] = [['text' => '💬 Entrar no grupo', 'url' => tg_url()]];
        $out['reply_markup'] = ['inline_keyboard' => $btns];
        return $out;
    }
    if ($cmd !== '' && !in_array($cmd, ['buscar', 'b', 'procurar', 'filme', 'serie', 'anime'], true)) return null;
    if ($arg === '') {
        $out['text'] = '🔎 Me diga o nome. Exemplo: <code>/buscar moana</code>';
        return $out;
    }
    if (mb_strlen($arg) < 2) {
        $out['text'] = '🔎 Digite pelo menos 2 letras.';
        return $out;
    }
    $rows = tgbot_search($arg, 6);
    if (!$rows) {
        $out['text'] = '😕 Não achei <b>' . $h(mb_substr($arg, 0, 60)) . "</b> no site.\nConfira o nome ou peça para adicionarmos:";
        $out['reply_markup'] = ['inline_keyboard' => [[['text' => '🙋 Pedir esse título', 'url' => tgbot_site_link('pedidos.php?q=' . rawurlencode($arg))]]]];
        return $out;
    }
    $lines = [];
    $btns = [];
    foreach ($rows as $c) {
        $name = $c['title'] . ($c['year'] ? ' (' . (int)$c['year'] . ')' : '');
        $lines[] = tgbot_emoji($c['type']) . ' <b>' . $h($name) . '</b>' . ((float)$c['rating'] > 0 ? ' • ⭐ ' . number_format((float)$c['rating'], 1, ',', '') : '');
        $btns[] = [['text' => '▶️ ' . mb_substr($name, 0, 40), 'url' => tgbot_link($c)]];
    }
    $btns[] = [['text' => '🔎 Ver tudo no site', 'url' => tgbot_site_link('busca.php?q=' . rawurlencode($arg))]];
    $out['text'] = '🔎 Resultados para <b>' . $h(mb_substr($arg, 0, 60)) . "</b>:\n\n" . implode("\n", $lines) . "\n\nToque para assistir 👇";
    $out['reply_markup'] = ['inline_keyboard' => $btns];
    return $out;
}

/** Busca em qualquer conversa: @robô nome */
function tgbot_handle_inline(array $iq): array
{
    $term = trim((string)($iq['query'] ?? ''));
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $rows = mb_strlen($term) >= 2 ? tgbot_search($term, 15)
        : q_all("SELECT id, type, title, slug, poster, backdrop, year, rating, genres FROM contents WHERE status = 'published' ORDER BY created_at DESC LIMIT 15");
    $res = [];
    foreach ($rows as $c) {
        $name = $c['title'] . ($c['year'] ? ' (' . (int)$c['year'] . ')' : '');
        $info = type_label($c['type']) . ((float)$c['rating'] > 0 ? ' • ⭐ ' . number_format((float)$c['rating'], 1, ',', '') : '');
        $genres = implode(', ', array_slice(array_filter(array_map('trim', explode(',', (string)$c['genres']))), 0, 3));
        $thumb = $c['poster'] ? img($c['poster'], 'w185') : '';
        $item = [
            'type' => 'article',
            'id' => (string)$c['id'],
            'title' => tgbot_emoji($c['type']) . ' ' . $name,
            'description' => $info . ($genres ? ' • ' . $genres : ''),
            'input_message_content' => [
                'message_text' => tgbot_emoji($c['type']) . ' <b>' . $h($name) . "</b>\n" . $h($info . ($genres ? ' • ' . $genres : '')) . "\n\n▶️ Assista no <b>" . $h(site_name()) . '</b>',
                'parse_mode' => 'HTML',
            ],
            'reply_markup' => ['inline_keyboard' => [[['text' => '▶️ Assistir agora', 'url' => tgbot_link($c)]]]],
        ];
        if (preg_match('~^https?://~', $thumb)) $item['thumbnail_url'] = $thumb;
        $res[] = $item;
    }
    $out = ['method' => 'answerInlineQuery', 'inline_query_id' => $iq['id'], 'results' => $res, 'cache_time' => 300, 'is_personal' => false];
    if (!$res && mb_strlen($term) >= 2) {
        $out['button'] = ['text' => '😕 Não achei. Abrir o site', 'start_parameter' => 'buscar'];
    }
    return $out;
}

/** Recebe um aviso do Telegram e devolve a resposta (ou null) */
function tgbot_handle_update(array $u): ?array
{
    if (!empty($u['inline_query'])) return tgbot_handle_inline($u['inline_query']);
    if (!empty($u['callback_query'])) { tgbot_handle_callback($u['callback_query']); return null; }
    if (!empty($u['message']['new_chat_members'])) { tgbot_welcome($u['message']); return null; }
    if (!empty($u['message'])) return tgbot_handle_message($u['message']);
    return null;
}

/** Liga a busca: registra o endereço do site no Telegram e os comandos do robô */
function tgbot_search_enable(): void
{
    $hook = site_url(url('tgwebhook.php'));
    if (!str_starts_with($hook, 'https://')) throw new RuntimeException('O Telegram só conversa com sites em HTTPS. Ative o SSL do site primeiro.');
    $secret = bin2hex(random_bytes(24));
    tgbot_call('setWebhook', ['url' => $hook, 'secret_token' => $secret, 'allowed_updates' => ['message', 'inline_query', 'callback_query'], 'drop_pending_updates' => true, 'max_connections' => 20]);
    set_setting('tgbot_hook_v', '2');
    set_setting('tgbot_hook_secret', $secret);
    set_setting('tgbot_search', '1');
    try {
        $me = tgbot_call('getMe', []);
        if (!empty($me['result']['username'])) set_setting('tgbot_username', $me['result']['username']);
        tgbot_call('setMyCommands', ['commands' => [
            ['command' => 'buscar', 'description' => 'Buscar filme, série ou anime'],
            ['command' => 'pedir', 'description' => 'Pedir um filme, série ou anime que não tem no site'],
            ['command' => 'start', 'description' => 'Como usar o robô'],
        ]]);
    } catch (Throwable $e) {
        // comandos são só um enfeite: a busca já funciona
    }
}

function tgbot_search_disable(): void
{
    try { tgbot_call('deleteWebhook', ['drop_pending_updates' => true]); } catch (Throwable $e) {}
    set_setting('tgbot_search', '0');
    set_setting('tgbot_hook_secret', '');
}

/** Situação do endereço registrado no Telegram (para o painel) */
function tgbot_search_status(): array
{
    try {
        $r = tgbot_call('getWebhookInfo', [])['result'] ?? [];
        return [
            'ok' => !empty($r['url']),
            'url' => (string)($r['url'] ?? ''),
            'pending' => (int)($r['pending_update_count'] ?? 0),
            'error' => !empty($r['last_error_date']) && $r['last_error_date'] > time() - 3600 ? (string)($r['last_error_message'] ?? '') : '',
        ];
    } catch (Throwable $e) {
        return ['ok' => false, 'url' => '', 'pending' => 0, 'error' => $e->getMessage()];
    }
}


/* ======================================================================
 * Pedidos pelo Telegram (/pedir) e boas-vindas no grupo
 * ==================================================================== */

/** Tabela dos pedidos feitos pelo Telegram (criada no primeiro uso) */
function tgbot_tables_v2(): void
{
    static $done = false;
    if ($done || setting('tgbot_table2') === '1') { $done = true; return; }
    q("CREATE TABLE IF NOT EXISTS request_tg_votes (
        request_id INT UNSIGNED NOT NULL,
        tg_user BIGINT NOT NULL,
        tg_name VARCHAR(100) NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (request_id, tg_user),
        KEY idx_tg_user (tg_user, created_at),
        CONSTRAINT fk_rtv_req FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    set_setting('tgbot_table2', '1');
    $done = true;
}

function tgbot_user_name(array $from): string
{
    $n = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
    return mb_substr($n !== '' ? $n : ('@' . ($from['username'] ?? 'alguém')), 0, 60);
}

/** /pedir nome → mostra as opções do TMDB com botão para pedir */
function tgbot_cmd_pedir(array $out, string $arg, array $m): array
{
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    if (setting('tgbot_pedir_on', '1') !== '1') {
        $out['text'] = '🙋 Os pedidos são feitos no site:';
        $out['reply_markup'] = ['inline_keyboard' => [[['text' => '🙋 Fazer um pedido', 'url' => tgbot_site_link('pedidos.php')]]]];
        return $out;
    }
    if (mb_strlen($arg) < 2) {
        $out['text'] = '🙋 Me diga o que você quer. Exemplo: <code>/pedir moana 2</code>';
        return $out;
    }
    $res = [];
    try { $res = req_search($arg, null); } catch (Throwable $e) {}
    if (!$res) {
        $out['text'] = '😕 Não encontrei <b>' . $h(mb_substr($arg, 0, 60)) . '</b>. Confira o nome (ou tente o nome em inglês).';
        return $out;
    }
    $btns = [];
    foreach (array_slice($res, 0, 6) as $r) {
        $name = mb_substr($r['title'], 0, 38) . ($r['year'] ? ' (' . $r['year'] . ')' : '');
        if ($r['url']) {
            $btns[] = [['text' => '✅ ' . $name . ' — já tem no site', 'url' => (($b = (string)setting('tgbot_base')) !== '' ? rtrim($b, '/') . $r['url'] : site_url($r['url']))]];
        } elseif ($r['status'] === 'rejected') {
            continue;
        } else {
            $btns[] = [['text' => '🙋 ' . $name . ' · ' . $r['type_name'] . ($r['votes'] ? ' (' . $r['votes'] . ')' : ''),
                'callback_data' => 'rq:' . ($r['media'] === 'tv' ? 't' : 'm') . ':' . (int)$r['tmdb_id']]];
        }
    }
    if (!$btns) {
        $out['text'] = '😕 Não encontrei <b>' . $h(mb_substr($arg, 0, 60)) . '</b> disponível para pedir.';
        return $out;
    }
    $out['text'] = '🙋 Qual destes você quer pedir? Toque no certo 👇';
    $out['reply_markup'] = ['inline_keyboard' => $btns];
    return $out;
}

/** Toque no botão de um pedido */
function tgbot_handle_callback(array $cb): void
{
    $data = (string)($cb['data'] ?? '');
    $answer = fn(string $t, bool $alert = false) => tgbot_call('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => mb_substr($t, 0, 190), 'show_alert' => $alert]);
    if (!preg_match('/^rq:([mt]):(\d{1,10})$/', $data, $mm)) { $answer(''); return; }
    $from = $cb['from'] ?? [];
    $tgUser = (int)($from['id'] ?? 0);
    if ($tgUser <= 0 || !empty($from['is_bot'])) { $answer(''); return; }
    tgbot_tables_v2();
    try {
        $used = (int)q_val('SELECT COUNT(*) FROM request_tg_votes WHERE tg_user = ? AND created_at > ?', [$tgUser, date('Y-m-d H:i:s', time() - 86400)]);
        $req = req_ensure((int)$mm[2], $mm[1] === 't' ? 'tv' : 'movie', null, fn() => $used >= REQ_DAILY_LIMIT);
    } catch (RuntimeException $e) {
        $answer($e->getMessage(), true);
        return;
    }
    if (!empty($req['already'])) { $answer('✅ Esse já está no site! Use /buscar para achar.', true); return; }
    $rid = (int)$req['id'];
    $had = (bool)q_val('SELECT 1 FROM request_tg_votes WHERE request_id = ? AND tg_user = ?', [$rid, $tgUser]);
    if (!$had) {
        if ($used >= REQ_DAILY_LIMIT) { $answer('Você já fez ' . REQ_DAILY_LIMIT . ' pedidos hoje. Volte amanhã!', true); return; }
        q('INSERT INTO request_tg_votes (request_id, tg_user, tg_name, created_at) VALUES (?, ?, ?, ?)', [$rid, $tgUser, tgbot_user_name($from), date('Y-m-d H:i:s')]);
    }
    $votes = req_recount($rid);
    $bot = (string)setting('tgbot_username');
    // Manda a confirmação no privado da pessoa (e é lá que chega o aviso quando o título entrar no site)
    $dm = false;
    if (!$had) {
        $hh = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $type = $req['type'] ?? 'movie';
        try {
            tgbot_call('sendMessage', ['chat_id' => $tgUser, 'parse_mode' => 'HTML',
                'text' => "✅ <b>Pedido recebido!</b>\n\n" . tgbot_emoji($type) . ' <b>' . $hh($req['title']) . '</b>' . ($req['year'] ? ' (' . (int)$req['year'] . ')' : '')
                    . "\n🙋 " . $votes . ($votes === 1 ? ' pessoa pediu' : ' pessoas pediram') . "\n\n🔔 Assim que chegar no site, eu te aviso aqui.",
                'reply_markup' => ['inline_keyboard' => [[['text' => '🙋 Ver os mais pedidos', 'url' => tgbot_site_link('pedidos.php')]]]]]);
            $dm = true;
        } catch (Throwable $e) {
            // a pessoa nunca abriu o robô: o Telegram não deixa o robô começar a conversa
        }
    }
    if ($had) $answer('👍 Você já tinha pedido esse. Agora são ' . $votes . ' pedido(s).', false);
    elseif ($dm) $answer('✅ Pedido feito! Te mandei a confirmação no privado. Quando chegar, te aviso lá.', true);
    else $answer('✅ Pedido feito! Agora são ' . $votes . ' pedido(s).' . ($bot ? "\n\nPara eu te avisar quando chegar, abra @" . $bot . ' e toque em Iniciar (o Telegram não deixa robô chamar primeiro).' : ''), true);
    // Mostra no grupo quem pediu (edita a própria mensagem do robô, sem mandar outra)
    if (!$had && !empty($cb['message']['message_id'])) {
        $msg = $cb['message'];
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $text = (string)($msg['text'] ?? '');
        $lines = array_slice(array_filter(explode("\n", $text)), 0, 12);
        $base = $h(array_shift($lines) ?? '🙋 Qual destes você quer pedir?');
        $done = array_map($h, array_filter($lines, fn($l) => str_starts_with($l, '✅')));
        $done[] = '✅ ' . $h(tgbot_user_name($from)) . ' pediu <b>' . $h($req['title']) . '</b>' . ($req['year'] ? ' (' . (int)$req['year'] . ')' : '') . ' — ' . $votes . ' pedido(s)';
        $edit = ['chat_id' => $msg['chat']['id'], 'message_id' => $msg['message_id'], 'parse_mode' => 'HTML',
            'text' => $base . "\n\n" . implode("\n", array_slice($done, -8))];
        if (!empty($msg['reply_markup'])) $edit['reply_markup'] = $msg['reply_markup'];
        $kb = $bot ? [[['text' => '🔔 Quero ser avisado', 'url' => 'https://t.me/' . $bot . '?start=avisos']]] : [];
        if ($kb) $edit['reply_markup'] = ['inline_keyboard' => array_merge($msg['reply_markup']['inline_keyboard'] ?? [], $kb)];
        if (!empty($msg['reply_markup']['inline_keyboard']) && $kb) {
            // não repete o botão de aviso se ele já estiver lá
            foreach ($msg['reply_markup']['inline_keyboard'] as $row) foreach ($row as $b) if (($b['text'] ?? '') === '🔔 Quero ser avisado') { $edit['reply_markup'] = $msg['reply_markup']; break 2; }
        }
        try { tgbot_call('editMessageText', $edit); } catch (Throwable $e) {}
    }
}

/** Pedido atendido: avisa no privado quem pediu pelo Telegram */
function tgbot_notify_request_done(int $rid, array $c): void
{
    if (!tgbot_token()) return;
    try { $rows = q_all('SELECT tg_user FROM request_tg_votes WHERE request_id = ? LIMIT 200', [$rid]); } catch (Throwable $e) { return; }
    if (!$rows) return;
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $text = '🍿 <b>Seu pedido chegou!</b>' . "\n\n" . tgbot_emoji($c['type']) . ' <b>' . $h($c['title']) . '</b> já está no ' . $h(site_name()) . '.';
    foreach ($rows as $r) {
        try {
            tgbot_call('sendMessage', ['chat_id' => (int)$r['tg_user'], 'parse_mode' => 'HTML', 'text' => $text,
                'reply_markup' => ['inline_keyboard' => [[['text' => '▶️ Assistir agora', 'url' => tgbot_link($c)]]]]]);
        } catch (Throwable $e) {
            // a pessoa nunca abriu o robô no privado: o Telegram não deixa mandar
        }
    }
}

function tgbot_welcome_default(): string
{
    return "🍿 Bem-vindo(a), {nome}!\n\nAqui você recebe os lançamentos do {site}.\n🔎 Para achar um filme: /buscar nome\n🙋 Não tem no site? /pedir nome";
}

/** Boas-vindas para quem entra no grupo */
function tgbot_welcome(array $m): void
{
    if (setting('tgbot_welcome_on', '0') !== '1') return;
    $people = array_filter($m['new_chat_members'] ?? [], fn($p) => empty($p['is_bot']));
    if (!$people) return;
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $names = array_map(fn($p) => '<a href="tg://user?id=' . (int)$p['id'] . '">' . $h(tgbot_user_name($p)) . '</a>', array_slice($people, 0, 5));
    $tpl = trim((string)setting('tgbot_welcome_text', '')) ?: tgbot_welcome_default();
    $text = strtr($h($tpl), ['{nome}' => implode(', ', $names), '{site}' => $h(site_name()), '{grupo}' => $h($m['chat']['title'] ?? '')]);
    $btns = [[['text' => '🍿 Abrir o site', 'url' => tgbot_site_link()]]];
    $chat = $m['chat']['id'];
    // Apaga as boas-vindas anteriores (o grupo não fica cheio delas quando entra muita gente)
    $lastKey = 'tgbot_welcome_last_' . preg_replace('/\D/', '', (string)$chat);
    if ($last = (int)setting($lastKey, '0')) {
        try { tgbot_call('deleteMessage', ['chat_id' => $chat, 'message_id' => $last]); } catch (Throwable $e) {}
    }
    $msg = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML',
        'link_preview_options' => ['is_disabled' => true], 'reply_markup' => ['inline_keyboard' => $btns]];
    if (($th = (int)setting('tgbot_welcome_thread', '0')) > 1) $msg['message_thread_id'] = $th; // tópico escolhido no painel
    try {
        $r = tgbot_call('sendMessage', $msg);
    } catch (RuntimeException $e) {
        if (!isset($msg['message_thread_id'])) throw $e;
        unset($msg['message_thread_id']); // tópico não existe mais: manda no General
        $r = tgbot_call('sendMessage', $msg);
    }
    $mid = (int)($r['result']['message_id'] ?? 0);
    set_setting($lastKey, (string)$mid);
    $mins = (int)setting('tgbot_welcome_del', '0');
    if ($mid && $mins > 0) {
        $q = json_decode((string)setting('tgbot_del_queue', '[]'), true) ?: [];
        $q[] = [$chat, $mid, time() + $mins * 60];
        set_setting('tgbot_del_queue', json_encode(array_slice($q, -50)));
    }
}

/** Apaga as mensagens de boas-vindas que já passaram do tempo */
function tgbot_process_deletes(): void
{
    $q = json_decode((string)setting('tgbot_del_queue', '[]'), true) ?: [];
    if (!$q) return;
    $keep = [];
    foreach ($q as $it) {
        if ((int)$it[2] > time()) { $keep[] = $it; continue; }
        try { tgbot_call('deleteMessage', ['chat_id' => $it[0], 'message_id' => (int)$it[1]]); } catch (Throwable $e) {}
    }
    if (count($keep) !== count($q)) set_setting('tgbot_del_queue', json_encode($keep));
}
