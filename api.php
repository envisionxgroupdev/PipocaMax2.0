<?php
/**
 * Endpoints AJAX do site público.
 */
require __DIR__ . '/includes/bootstrap.php';

$action = in_str('action');

if (setting('maintenance') === '1' && !is_admin()) {
    json_out(['error' => 'Site em manutenção.'], 503);
}

switch ($action) {
    case 'episode':
        if (setting('require_login') === '1' && !current_user()) {
            json_out(['error' => 'Entre na sua conta para assistir.', 'login' => true], 401);
        }
        $epId = in_int('id');
        $ep = q_one(
            "SELECT e.id, e.episode_number, e.name, s.season_number, c.id AS content_id, c.tmdb_id, c.imdb_id, c.slug
             FROM episodes e JOIN seasons s ON s.id = e.season_id JOIN contents c ON c.id = e.content_id
             WHERE e.id = ? AND (c.status = 'published' OR ? = 1)",
            [$epId, is_admin() ? 1 : 0]
        );
        if (!$ep) {
            json_out(['error' => 'Episódio não encontrado.'], 404);
        }
        $players = players_in_order('episode',
            vjs_api_player($ep, (int)$ep['season_number'], (int)$ep['episode_number'], (int)$ep['id']),
            api_players_episode($ep, (int)$ep['season_number'], (int)$ep['episode_number']),
            q_all('SELECT * FROM players WHERE episode_id = ? ORDER BY sort, id', [$epId])
        );
        json_out([
            'id' => (int)$ep['id'],
            'season' => (int)$ep['season_number'],
            'episode' => (int)$ep['episode_number'],
            'name' => $ep['name'],
            'players' => players_for_front($players),
        ]);

    case 'xtream_src':
        if (setting('require_login') === '1' && !current_user()) json_out(['error' => 'Entre na sua conta para assistir.'], 401);
        $cid = in_int('c'); $eid = in_int('e');
        $content = q_one("SELECT id, type FROM contents WHERE id = ? AND (status = 'published' OR ? = 1)", [$cid, is_admin() ? 1 : 0]);
        if (!$content) json_out(['error' => 'Título não encontrado.'], 404);
        if ($eid && !q_val('SELECT 1 FROM episodes WHERE id = ? AND content_id = ?', [$eid, $cid])) json_out(['error' => 'Episódio não encontrado.'], 404);
        $streamUrl = xtream_resolve_stream($cid, $eid);
        if ($streamUrl === '') json_out(['error' => 'Este conteúdo ainda não foi associado ao catálogo Xtream.'], 404);
        json_out(['url' => $streamUrl]);

    case 'ann_hit':
        // conta visualização/clique de um aviso (anônimo)
        $aid = (int)preg_replace('/-.*/', '', in_str('a'));
        $col = in_str('t') === 'click' ? 'clicks' : 'views';
        if ($aid > 0 && is_post()) { try { q("UPDATE announcements SET $col = $col + 1 WHERE id = ?", [$aid]); } catch (Throwable $e) {} }
        json_out(['ok' => true]);

    case 'domain_ping':
        // Usado pelo Painel › Domínio para provar que o domínio novo abre ESTE site
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-store');
        header('Access-Control-Allow-Origin: *');
        echo 'window.__pmDomainPing&&window.__pmDomainPing(' . json_encode(domain_token()) . ',' . json_encode(domain_request_https()) . ');';
        exit;

    case 'app_update':
        // Endpoint público consultado pelo aplicativo Android ao abrir
        header('Cache-Control: no-store');
        header('Access-Control-Allow-Origin: *');
        $on = setting('app_update_on', '0') === '1';
        $apkUrl = clean_url((string)setting('app_apk_url'));
        $vCode = max(1, (int)setting('app_version_code', '1'));
        $vName = trim((string)setting('app_version_name', '1.0.0')) ?: '1.0.0';
        $notes = trim((string)setting('app_release_notes'));
        $force = setting('app_force_update', '0') === '1';
        $site = rtrim(site_url(), '/') . '/';
        json_out([
            'ok' => true,
            'enabled' => $on && $apkUrl !== '',
            'versionCode' => $vCode,
            'versionName' => $vName,
            'apkUrl' => $apkUrl,
            'notes' => $notes,
            'mandatory' => $force,
            'siteUrl' => $site,
        ]);

    case 'vjs_src':
        // Busca na sua API o link do vídeo (.mp4/.m3u8) do player próprio
        if (setting('require_login') === '1' && !current_user()) json_out(['error' => 'Entre na sua conta para assistir.'], 401);
        $cid = in_int('c'); $eid = in_int('e');
        $c = q_one("SELECT id, tmdb_id, imdb_id, slug FROM contents WHERE id = ? AND (status = 'published' OR ? = 1)", [$cid, is_admin() ? 1 : 0]);
        if (!$c) json_out(['error' => 'Título não encontrado.'], 404);
        $season = $episode = null;
        if ($eid) {
            $e = q_one('SELECT e.episode_number, s.season_number FROM episodes e JOIN seasons s ON s.id = e.season_id WHERE e.id = ? AND e.content_id = ?', [$eid, $cid]);
            if (!$e) json_out(['error' => 'Episódio não encontrado.'], 404);
            $season = (int)$e['season_number']; $episode = (int)$e['episode_number'];
        }
        $apiUrl = vjs_api_url($c, $season, $episode);
        if (!$apiUrl) json_out(['error' => 'Vídeo indisponível neste player.'], 404);
        $src = cache_remember('vjs_' . md5($apiUrl), 300, function () use ($apiUrl) {
            try { return vjs_api_extract(tv_http_get($apiUrl), trim((string)setting('vjs_api_field'))) ?? ''; }
            catch (Throwable $e) { return ''; }
        });
        if ($src === '') json_out(['error' => 'Vídeo indisponível neste player. Tente outro.'], 404);
        json_out(['url' => $src]);

    case 'notif_seen':
        if (!is_post()) json_out(['error' => 'Método inválido'], 405);
        csrf_check(true, false);
        if ($u = current_user()) {
            $nid = in_int('id');
            q('UPDATE users SET notif_seen = ? WHERE id = ? AND notif_seen < ?', [$nid, $u['id'], $nid]);
        }
        json_out(['ok' => true]);

    case 'cw_save':
        // Continuar assistindo (só conta; visitante guarda no próprio navegador)
        if (!is_post()) json_out(['error' => 'Método inválido'], 405);
        csrf_check(true, false);
        if ($u = current_user()) {
            $eid = in_int('e');
            cw_save((int)$u['id'], in_int('c'), $eid > 0 ? $eid : null, in_int('t'), in_int('d'));
        }
        json_out(['ok' => true]);

    case 'cw_remove':
        if (!is_post()) json_out(['error' => 'Método inválido'], 405);
        csrf_check(true, false);
        if ($u = current_user()) cw_remove((int)$u['id'], in_int('c'));
        json_out(['ok' => true]);

    case 'req_search':
        // Pedidos: busca no TMDB (limite por pessoa para não gastar a cota da chave)
        $hits = array_filter($_SESSION['req_hits'] ?? [], fn($t) => $t > time() - 60);
        if (count($hits) >= 20 || sec_count('req_search', 60) >= 30) json_out(['error' => 'Muitas buscas seguidas. Espere um minuto.'], 429);
        $hits[] = time();
        $_SESSION['req_hits'] = $hits;
        sec_hit('req_search');
        $u = current_user();
        json_out(['results' => req_search(in_str('q'), $u ? (int)$u['id'] : null)]);

    case 'req_add':
    case 'req_vote':
        if (!is_post()) json_out(['error' => 'Método inválido'], 405);
        csrf_check(true);
        $u = current_user();
        if (!$u) json_out(['error' => 'Entre na sua conta para pedir.', 'login' => true], 401);
        try {
            if ($action === 'req_add') json_out(['ok' => true] + req_add((int)$u['id'], in_int('tmdb_id'), in_str('media')));
            json_out(['ok' => true] + req_vote((int)$u['id'], in_int('id'), in_int('on') === 1));
        } catch (Throwable $e) {
            json_out(['error' => $e instanceof RuntimeException ? $e->getMessage() : 'Não deu certo agora. Tente de novo.'], 422);
        }

    case 'comments_list':
        if (!comments_enabled()) json_out(['total' => 0, 'has_more' => false, 'items' => []]);
        json_out(comments_fetch(in_int('c'), current_user(), in_str('sort', 'recent'), in_int('offset', 0), 10));

    case 'comment_add':
    case 'comment_like':
    case 'comment_delete':
    case 'comment_report':
        if (!is_post()) json_out(['error' => 'Método inválido'], 405);
        csrf_check(true);
        $u = current_user();
        if (!$u) json_out(['error' => 'Entre na sua conta para participar dos comentários.', 'login' => true], 401);
        try {
            if ($action === 'comment_add') {
                $item = comment_add($u, in_int('c'), in_str('body'), in_int('parent_id') ?: null, in_int('episode_id') ?: null, in_int('spoiler') === 1);
                json_out(['ok' => true, 'item' => $item]);
            } elseif ($action === 'comment_like') {
                json_out(['ok' => true] + comment_toggle_like((int)$u['id'], in_int('id')));
            } elseif ($action === 'comment_delete') {
                comment_delete($u, in_int('id'));
                json_out(['ok' => true]);
            } else {
                comment_report((int)$u['id'], in_int('id'), in_str('reason'));
                json_out(['ok' => true]);
            }
        } catch (Throwable $e) {
            json_out(['error' => $e instanceof RuntimeException ? $e->getMessage() : 'Não deu certo agora. Tente de novo.'], 422);
        }

    case 'favorite':
        if (!is_post()) json_out(['error' => 'Método inválido'], 405);
        csrf_check(true);
        $u = current_user();
        if (!$u) {
            json_out(['error' => 'Entre na sua conta para usar a Minha Lista.', 'login' => true], 401);
        }
        $cid = in_int('id');
        if (!q_val('SELECT 1 FROM contents WHERE id = ?', [$cid])) {
            json_out(['error' => 'Título não encontrado.'], 404);
        }
        if (q_val('SELECT 1 FROM favorites WHERE user_id = ? AND content_id = ?', [$u['id'], $cid])) {
            q('DELETE FROM favorites WHERE user_id = ? AND content_id = ?', [$u['id'], $cid]);
            json_out(['on' => false]);
        }
        q('INSERT INTO favorites (user_id, content_id) VALUES (?, ?)', [$u['id'], $cid]);
        json_out(['on' => true]);

    case 'report':
        if (!is_post()) json_out(['error' => 'Método inválido'], 405);
        csrf_check(true);
        $last = $_SESSION['last_report'] ?? 0;
        if (time() - $last < 30 || sec_count('report', 3600) >= 10) {
            json_out(['error' => 'Aguarde alguns segundos antes de enviar outro aviso.'], 429);
        }
        if ($cp = captcha_check('report')) json_out(['error' => $cp, 'captcha' => true], 422);
        $msg = mb_substr(trim(in_str('message') . (in_str('details') !== '' ? ' — ' . in_str('details') : '')), 0, 500);
        if ($msg === '') json_out(['error' => 'Descreva o problema.'], 422);
        $cid = in_int('content_id') ?: null;
        $eid = in_int('episode_id') ?: null;
        $chid = in_int('channel_id') ?: null;
        q('INSERT INTO reports (content_id, episode_id, channel_id, user_id, message) VALUES (?, ?, ?, ?, ?)',
            [$cid, $eid, $chid, current_user()['id'] ?? null, $msg]);
        $_SESSION['last_report'] = time();
        sec_hit('report');
        json_out(['ok' => true]);

    case 'status':
        if (in_int('probe') === 1) status_probe_tv_channels(false, 24);
        json_out(status_collect(false));

    case 'ping':
        json_out(['ok' => true, 'method' => $_SERVER['REQUEST_METHOD'] ?? '']);

    case 'suggest':
        $term = in_str('q');
        if (mb_strlen($term) < 2) json_out(['results' => []]);
        $rows = q_all(
            "SELECT id, type, title, slug, poster, year FROM contents WHERE status = 'published' AND (title LIKE ? OR original_title LIKE ?) ORDER BY views DESC LIMIT 8",
            ['%' . $term . '%', '%' . $term . '%']
        );
        json_out(['results' => array_map(fn($r) => [
            'title' => $r['title'],
            'type' => type_label($r['type']),
            'year' => $r['year'],
            'poster' => img($r['poster'], 'w92'),
            'url' => content_url($r),
        ], $rows)]);

    default:
        json_out(['error' => 'Ação inválida'], 400);
}
