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
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE),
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
    });
}

// Confere a fila no fim de cada visita (as configurações já foram carregadas até lá)
if (PHP_SAPI !== 'cli') {
    register_shutdown_function(function () {
        try { tgbot_maybe_on_visit(); } catch (Throwable $e) {}
    });
}
