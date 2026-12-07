<?php
/** Endpoints AJAX do painel (busca no TMDB e importação em fila) */
require __DIR__ . '/_init.php';
@set_time_limit(300);

$action = in_str('action');

try {
    switch ($action) {
        case 'ping':
            // Teste de diagnóstico: só confirma que o envio chegou
            json_out(['ok' => true, 'method' => $_SERVER['REQUEST_METHOD'] ?? '', 'bytes' => strlen((string)file_get_contents('php://input')), 'php' => PHP_VERSION]);

        case 'auto_step':
            // "Rodar agora": importa 1 título por pedido (não estoura o tempo da hospedagem)
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $GLOBALS['PM_AUTO_QUIET'] = true;
            $r = run_autoimport(1, 20, true, in_int('series', 0));
            json_out(['ok' => true] + $r);

        case 'season_queue':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $n = process_season_queue(5);
            json_out(['ok' => true, 'done' => $n, 'left' => season_queue_count()]);

        case 'tv_prepare':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $src = tv_find_source(in_str('sid'));
            if (!$src) json_out(['ok' => false, 'error' => 'Lista não encontrada.']);
            @ini_set('memory_limit', '512M');
            @set_time_limit(60);
            try {
                $rows = tv_normalize($src, tv_parse(tv_http_get($src['url'])));
            } catch (Throwable $e) {
                tv_update_source($src['id'], ['error' => $e->getMessage(), 'last' => time()]);
                json_out(['ok' => false, 'error' => $e->getMessage()]);
            }
            if (!$rows) {
                $msg = 'A lista foi baixada, mas nenhum canal válido foi encontrado (confira o formato e o filtro de categorias).';
                tv_update_source($src['id'], ['error' => $msg, 'last' => time()]);
                json_out(['ok' => false, 'error' => $msg]);
            }
            file_put_contents(tv_cache_file($src['id']), json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            json_out(['ok' => true, 'total' => count($rows)]);

        case 'tv_chunk':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $src = tv_find_source(in_str('sid'));
            $f = $src ? tv_cache_file($src['id']) : '';
            if (!$src || !is_file($f)) json_out(['ok' => false, 'error' => 'Importação expirada, tente de novo.']);
            $rows = json_decode((string)file_get_contents($f), true) ?: [];
            $off = max(0, in_int('offset'));
            $r = tv_upsert($src['id'], array_slice($rows, $off, 250), !empty($src['inactive']));
            json_out(['ok' => true, 'next' => min(count($rows), $off + 250), 'total' => count($rows)] + $r);

        case 'tv_finish':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $src = tv_find_source(in_str('sid'));
            $f = $src ? tv_cache_file($src['id']) : '';
            if (!$src || !is_file($f)) json_out(['ok' => false, 'error' => 'Importação expirada.']);
            $rows = json_decode((string)file_get_contents($f), true) ?: [];
            $removed = !empty($src['sync']) ? tv_sync($src['id'], array_column($rows, 'k')) : 0;
            @unlink($f);
            tv_update_source($src['id'], ['last' => time(), 'count' => count($rows), 'error' => '']);
            json_out(['ok' => true, 'removed' => $removed]);

        case 'vjs_test':
            $cid = in_int('c');
            $c = q_one('SELECT id, type, tmdb_id, imdb_id, slug FROM contents WHERE id = ?', [$cid]);
            if (!$c) json_out(['error' => 'Título não encontrado.']);
            $season = $episode = null;
            if ($c['type'] !== 'movie') {
                $e = q_one('SELECT e.episode_number, s.season_number FROM episodes e JOIN seasons s ON s.id = e.season_id WHERE e.content_id = ? ORDER BY s.season_number, e.episode_number LIMIT 1', [$cid]);
                [$season, $episode] = $e ? [(int)$e['season_number'], (int)$e['episode_number']] : [1, 1];
            }
            $apiUrl = vjs_api_url($c, $season, $episode);
            if (!$apiUrl) json_out(['error' => 'Preencha (e salve) o link da API' . ($season ? ' para episódios' : ' para filmes') . ' — ou este título não tem o dado que o link usa (ex.: IMDb).']);
            if (setting('vjs_api_mode', 'direct') !== 'json') json_out(['api' => $apiUrl, 'url' => $apiUrl, 'ep' => $season ? "T{$season}E{$episode}" : '']);
            try { $body = tv_http_get($apiUrl); } catch (Throwable $e) { json_out(['api' => $apiUrl, 'error' => 'A API não respondeu: ' . $e->getMessage()]); }
            $src = vjs_api_extract($body, trim((string)setting('vjs_api_field')));
            json_out($src ? ['api' => $apiUrl, 'url' => $src, 'ep' => $season ? "T{$season}E{$episode}" : ''] : ['api' => $apiUrl, 'error' => 'Não achei o link do vídeo na resposta. Início da resposta: ' . mb_substr(trim($body), 0, 160)]);

        case 'auto_log':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $msg = mb_substr(in_str('msg'), 0, 900);
            if ($msg !== '') auto_log($msg, in_str('type') === 'error' ? 'error' : 'ok');
            json_out(['ok' => true]);

        case 'search':
            $q = in_str('q');
            $kind = in_str('kind') === 'tv' ? 'tv' : 'movie';
            if ($q === '') json_out(['results' => []]);
            if (preg_match('~themoviedb\.org/(movie|tv)/(\d+)~', $q, $m) || preg_match('~^(\d+)$~', $q, $m)) {
                $tid = (int)end($m);
                $d = tmdb_request($kind . '/' . $tid);
                $date = $d['release_date'] ?? $d['first_air_date'] ?? '';
                $res = [['tmdb_id' => $tid, 'title' => $d['title'] ?? $d['name'] ?? '', 'year' => substr($date, 0, 4), 'poster' => $d['poster_path'] ?? null, 'rating' => round((float)($d['vote_average'] ?? 0), 1)]];
            } else {
                $res = tmdb_search($kind, $q)['results'];
            }
            $ids = array_column($res, 'tmdb_id');
            $have = [];
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $typeCond = $kind === 'movie' ? "type = 'movie'" : "type <> 'movie'";
                foreach (q_all("SELECT id, tmdb_id FROM contents WHERE $typeCond AND tmdb_id IN ($in)", $ids) as $r) $have[$r['tmdb_id']] = (int)$r['id'];
            }
            json_out(['results' => array_map(fn($r) => $r + ['poster_url' => img($r['poster'], 'w185'), 'local_id' => $have[$r['tmdb_id']] ?? null], array_slice($res, 0, 18))]);

        case 'find_new':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $type = in_str('type');
            if (!in_array($type, ['movie', 'series', 'anime'], true)) $type = 'movie';
            $src = in_str('src', 'all_years');
            $ck = 'imp_cursor_' . $type . '_' . preg_replace('/\W/', '', $src);
            $year = in_int('year', 0);
            $page = in_int('page', 0);
            if (in_str('resume') === '1' && $src !== 'one_year') {
                $cur = json_decode((string)setting($ck, ''), true);
                if (is_array($cur)) { $year = (int)($cur['year'] ?? $year); $page = (int)($cur['page'] ?? 1); }
            }
            $r = import_find_new($type, $src, max(1, min(50, in_int('want', 20))), $year, max(1, $page));
            if ($src !== 'one_year') set_setting($ck, json_encode(['year' => $r['year'], 'page' => $r['page'], 'done' => $r['done']]));
            json_out($r);

        case 'list':
            // IDs de uma página de lista do TMDB (para importação em massa)
            $ln = in_str('list');
            if (in_array($ln, ['year_movie', 'year_tv', 'year_anime'], true)) {
                $r = tmdb_discover_year(['year_movie' => 'movie', 'year_tv' => 'tv', 'year_anime' => 'anime'][$ln], in_int('year', (int)date('Y')), max(1, in_int('page', 1)));
            } else {
                $r = tmdb_list($ln, max(1, in_int('page', 1)));
            }
            json_out(['results' => $r['results'], 'total_pages' => $r['total_pages']]);

        case 'import_one':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $type = in_str('type');
            if (!in_array($type, ['movie', 'series', 'anime'], true)) $type = 'movie';
            $kind = $type === 'movie' ? 'movie' : 'tv';
            $item = in_str('item');
            $skip = in_str('skip_existing', '1') === '1';

            // Aceita: ID do TMDB, link do TMDB, ou nome (com ano opcional: "Duna 2021")
            $tid = 0;
            if (preg_match('~themoviedb\.org/(movie|tv)/(\d+)~', $item, $m)) {
                $tid = (int)$m[2];
                $kind = $m[1];
                if ($kind === 'movie') $type = 'movie';
                elseif ($type === 'movie') $type = 'series';
            } elseif (preg_match('~^\d+$~', $item)) {
                $tid = (int)$item;
            } else {
                $name = $item;
                $year = '';
                if (preg_match('~^(.*?)[\s(]+((?:19|20)\d{2})\)?$~', $item, $m)) {
                    $name = trim($m[1]);
                    $year = $m[2];
                }
                $res = tmdb_search($kind, $name)['results'];
                if ($year) {
                    $match = array_values(array_filter($res, fn($r) => $r['year'] === $year));
                    if ($match) $res = $match;
                }
                if (!$res) json_out(['ok' => false, 'item' => $item, 'error' => 'Não encontrado no TMDB']);
                $tid = $res[0]['tmdb_id'];
            }

            $existing = q_one('SELECT id, title FROM contents WHERE tmdb_id = ? AND type = ?', [$tid, $type]);
            if ($existing && $skip) {
                json_out(['ok' => true, 'skipped' => true, 'item' => $item, 'id' => (int)$existing['id'], 'title' => $existing['title']]);
            }
            $id = tmdb_import($tid, $type, true, [
                'season_limit' => 5,
                'is_release' => in_str('is_release') === '1',
                'featured' => in_str('featured') === '1',
                'status' => in_str('draft') === '1' ? 'draft' : 'published',
            ]);
            $c = q_one('SELECT id, title, year, poster FROM contents WHERE id = ?', [$id]);
            $eps = $type === 'movie' ? 0 : (int)q_val('SELECT COUNT(*) FROM episodes WHERE content_id = ?', [$id]);
            json_out(['ok' => true, 'item' => $item, 'id' => $id, 'title' => $c['title'], 'year' => $c['year'], 'poster' => img($c['poster'], 'w92'), 'episodes' => $eps, 'updated' => (bool)$existing]);

        case 'link_queue':
            $scope = in_str('scope', 'all');
            if (!in_array($scope, ['all', 'players', 'channels', 'pending'], true)) $scope = 'all';
            $limit = max(1, min(1000, in_int('limit', 500)));
            json_out(['ok' => true, 'items' => linkcheck_queue_items($scope, $limit)]);

        case 'link_check_one':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $target = in_str('target') === 'channel' ? 'channel' : 'player';
            $id = in_int('id');
            $row = $target === 'channel'
                ? q_one('SELECT id, name, url, kind FROM channels WHERE id = ?', [$id])
                : q_one('SELECT id, name, url, kind FROM players WHERE id = ?', [$id]);
            if (!$row) json_out(['ok' => false, 'error' => 'Item não encontrado.']);
            $res = linkcheck_probe((string)$row['url'], (string)$row['kind']);
            linkcheck_save($target, $id, $res);
            json_out([
                'ok' => true,
                'target' => $target,
                'id' => $id,
                'result' => $res,
                'pill' => linkcheck_pill($res['status'], $res['code'], $res['msg']),
            ]);

        case 'link_toggle_maint':
            if (!is_post()) json_out(['error' => 'Método inválido'], 405);
            csrf_check();
            $target = in_str('target') === 'channel' ? 'channel' : 'player';
            $id = in_int('id');
            if ($target === 'channel') {
                $cur = q_val('SELECT status FROM channels WHERE id = ?', [$id]);
                if (!$cur) json_out(['ok' => false, 'error' => 'Canal não encontrado.']);
                $next = $cur === 'active' ? 'inactive' : 'active';
                q('UPDATE channels SET status = ? WHERE id = ?', [$next, $id]);
                json_out(['ok' => true, 'hidden' => $next === 'inactive', 'label' => $next === 'inactive' ? 'Reativar' : 'Desativar']);
            }
            $cur = q_val('SELECT maint FROM players WHERE id = ?', [$id]);
            if ($cur === null) json_out(['ok' => false, 'error' => 'Player não encontrado.']);
            $next = (int)$cur ? 0 : 1;
            q('UPDATE players SET maint = ? WHERE id = ?', [$next, $id]);
            json_out(['ok' => true, 'hidden' => (bool)$next, 'label' => $next ? 'Tirar manutenção' : 'Em manutenção']);

        case 'domain_diagnose':
            $dom = domain_clean(in_str('domain'));
            if ($dom === '') json_out(['ok' => false, 'error' => 'Digite um domínio válido (ex.: pipocamax.com).']);
            $https = in_str('https', '1') === '1';
            json_out(domain_diagnose($dom, $https));

        default:
            json_out(['error' => 'Ação inválida'], 400);
    }
} catch (Throwable $e) {
    json_out(['ok' => false, 'item' => $_POST['item'] ?? '', 'error' => $e->getMessage()]);
}
