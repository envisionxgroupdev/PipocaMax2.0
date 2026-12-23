<?php
/**
 * Diagnóstico de saúde dos serviços, monitoramento da TV Online e incidentes.
 * - Visitantes acompanham o status geral, canais da TV Online e incidentes em /status.
 * - Administradores veem diagnósticos detalhados, alertas de falha, erros e controles em Painel › Status do site.
 */

function status_meta_map(): array
{
    return [
        'operational' => ['label' => 'Operacional', 'hero' => 'Todos os sistemas operacionais', 'cls' => 'ok'],
        'degraded'    => ['label' => 'Instável', 'hero' => 'Instabilidade parcial detectada', 'cls' => 'warn'],
        'maintenance' => ['label' => 'Em manutenção', 'hero' => 'Manutenção programada em andamento', 'cls' => 'info'],
        'outage'      => ['label' => 'Fora do ar', 'hero' => 'Indisponibilidade em parte dos serviços', 'cls' => 'bad'],
    ];
}

function status_service_names(): array
{
    return [
        'site'      => 'Portal Web & Catálogo',
        'tv'        => 'TV Online (Canais ao Vivo)',
        'players'   => 'Servidores de Vídeo & Players',
        'tmdb'      => 'Motor de Catálogo (TMDB)',
        'community' => 'Contas, Pedidos & Comentários',
    ];
}

function status_overrides(): array
{
    $raw = json_decode((string)setting('status_overrides', ''), true);
    return is_array($raw) ? $raw : [];
}

/** Verifica com segurança SSRF uma URL pública de canal/player/serviço (seguindo até 3 redirecionamentos, sem baixar vídeo). */
function status_probe_url(string $url, int $timeout = 4): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => 'cURL indisponível'];
    }
    $current = trim($url);
    $totalMs = 0;

    for ($hop = 0; $hop <= 3; $hop++) {
        $p = @parse_url($current);
        if (!$p || empty($p['scheme']) || empty($p['host'])) {
            return ['ok' => false, 'code' => 0, 'ms' => $totalMs, 'error' => 'URL inválida'];
        }
        $scheme = strtolower($p['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'code' => 0, 'ms' => $totalMs, 'error' => 'Protocolo não suportado'];
        }
        $host = strtolower(trim($p['host'], '[]'));
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return ['ok' => false, 'code' => 0, 'ms' => $totalMs, 'error' => 'Host local bloqueado'];
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (@gethostbynamel($host) ?: []);
        if (!$ips) {
            return ['ok' => false, 'code' => 0, 'ms' => $totalMs, 'error' => 'Falha de DNS'];
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return ['ok' => false, 'code' => 0, 'ms' => $totalMs, 'error' => 'IP privado bloqueado'];
            }
        }

        $t0 = microtime(true);
        $nextUrl = '';
        $isHtml = false;
        $buf = '';
        $ch = curl_init($current);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (compatible; PipocaMax-HealthCheck/1.0)'],
            CURLOPT_HEADERFUNCTION => static function ($c, $hdr) use (&$nextUrl, &$isHtml): int {
                if (preg_match('/^location:\s*(.+)$/i', trim($hdr), $m)) {
                    $nextUrl = trim($m[1]);
                } elseif (preg_match('/^content-type:\s*([^;\r\n]+)/i', trim($hdr), $m)) {
                    $ct = strtolower(trim($m[1]));
                    $isHtml = str_contains($ct, 'text/html') || str_contains($ct, 'text/plain');
                }
                return strlen($hdr);
            },
            CURLOPT_WRITEFUNCTION => static function ($c, $chunk) use (&$buf, &$isHtml): int {
                if (!$isHtml) return 0; // não baixa streams ou arquivos de vídeo
                $len = strlen($chunk);
                if (strlen($buf) < 4096) $buf .= substr($chunk, 0, 4096 - strlen($buf));
                return strlen($buf) >= 4096 ? 0 : $len;
            },
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        $totalMs += (int)round((microtime(true) - $t0) * 1000);

        if ($code >= 300 && $code < 400 && $nextUrl !== '' && $hop < 3) {
            if (str_starts_with($nextUrl, '//')) {
                $nextUrl = $scheme . ':' . $nextUrl;
            } elseif (!preg_match('#^https?://#i', $nextUrl)) {
                $portPart = isset($p['port']) ? ':' . $p['port'] : '';
                $nextUrl = $scheme . '://' . $p['host'] . $portPart . '/' . ltrim($nextUrl, '/');
            }
            $current = $nextUrl;
            continue;
        }

        // CURLE_WRITE_ERROR (23) com HTTP 2xx/3xx significa que respondeu headers/trecho OK e abortamos o restante
        $ok = ($code >= 200 && $code < 400);
        if ($ok && $isHtml && preg_match('/<title[^>]*>[^<]*(?:\b404\b|não encontrad[oa]|not found)/i', $buf)) {
            $ok = false;
            $code = 404;
            $err = 'Erro 404 na página';
        }
        if (!$ok && $err === '' && $code >= 400) $err = 'Erro HTTP ' . $code;
        if ($errno === 23 && $ok) $err = '';
        return ['ok' => $ok, 'code' => $code, 'ms' => $totalMs, 'error' => $err];
    }

    return ['ok' => false, 'code' => 0, 'ms' => $totalMs, 'error' => 'Muitos redirecionamentos'];
}

/** Verifica se uma página do próprio site está acessível (sem erro 404, 5xx ou erro fatal). */
function status_probe_local_page(string $file, string $routePath = ''): array
{
    $full = PM_ROOT . '/' . ltrim($file, '/');
    if (!is_file($full) || !is_readable($full)) {
        return ['ok' => false, 'code' => 404, 'ms' => 0, 'error' => 'Página não encontrada (' . $file . ')'];
    }

    // No servidor embutido do PHP (cli-server) ou CLI, evita loopback HTTP
    if (in_array(PHP_SAPI, ['cli-server', 'cli'], true)) {
        if (function_exists('exec')) {
            $out = [];
            $rc = 0;
            @exec('php -l ' . escapeshellarg($full) . ' 2>&1', $out, $rc);
            if ($rc !== 0) {
                return ['ok' => false, 'code' => 500, 'ms' => 1, 'error' => 'Página quebrada (' . $file . ')'];
            }
        }
        return ['ok' => true, 'code' => 200, 'ms' => 1, 'error' => ''];
    }

    if (!function_exists('curl_init') || !function_exists('site_url')) {
        return ['ok' => true, 'code' => 200, 'ms' => 1, 'error' => ''];
    }

    $normPath = $routePath === '' ? '' : '/' . ltrim($routePath, '/');
    $target = site_url($normPath === '' ? '' : (BASE_URL . $normPath));
    $t0 = microtime(true);
    $buf = '';
    $ch = curl_init($target);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (compatible; PipocaMax-HealthCheck/1.0)'],
        CURLOPT_WRITEFUNCTION => static function ($c, $chunk) use (&$buf): int {
            $len = strlen($chunk);
            if (strlen($buf) < 8192) $buf .= substr($chunk, 0, 8192 - strlen($buf));
            return strlen($buf) >= 8192 ? 0 : $len;
        },
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $ms = max(1, (int)round((microtime(true) - $t0) * 1000));

    // Desafio de bot da Cloudflare no loopback do servidor não indica página fora do ar
    if ($code === 403 && (stripos($buf, 'cf-') !== false || stripos($buf, 'cloudflare') !== false || stripos($buf, 'Just a moment') !== false)) {
        return ['ok' => true, 'code' => 200, 'ms' => $ms, 'error' => ''];
    }
    if ($code === 404 || $code >= 500 || $code === 0) {
        return [
            'ok' => false,
            'code' => $code,
            'ms' => $ms,
            'error' => $code === 404 ? 'Erro 404 na página' : ($code >= 500 ? 'Erro HTTP ' . $code : ($err ?: 'Página inacessível')),
        ];
    }
    if (stripos($buf, 'Fatal error:') !== false || stripos($buf, 'Parse error:') !== false || stripos($buf, 'Ops, algo deu errado') !== false) {
        return ['ok' => false, 'code' => 500, 'ms' => $ms, 'error' => 'Página quebrada (erro interno)'];
    }
    return ['ok' => true, 'code' => $code, 'ms' => $ms, 'error' => ''];
}

/** Verifica acessibilidade de páginas principais e players cadastrados/API/Xtream. */
function status_probe_players_health(): array
{
    $t0 = microtime(true);
    $xtreamOn = setting('xtream_on', '0') === '1';
    $vjsMovieOn = function_exists('vjs_api_enabled') && vjs_api_enabled('movie');
    $vjsEpOn = function_exists('vjs_api_enabled') && vjs_api_enabled('episode');
    $apiMovieOn = function_exists('api_has_movie_players') && api_has_movie_players();
    $apiEpOn = function_exists('api_has_episode_players') && api_has_episode_players();
    $manualCount = (int)q_val("SELECT COUNT(*) FROM players WHERE url <> ''");
    $publishedCount = (int)q_val("SELECT COUNT(*) FROM contents WHERE status = 'published'");

    if (!$xtreamOn && !$vjsMovieOn && !$vjsEpOn && !$apiMovieOn && !$apiEpOn && $manualCount === 0) {
        return ['ok' => $publishedCount === 0, 'ms' => max(1, (int)round((microtime(true) - $t0) * 1000)), 'msg' => $publishedCount === 0 ? 'Nenhum título publicado' : 'Sem player configurado'];
    }

    $sampleMovie = q_one("SELECT * FROM contents WHERE status = 'published' AND type = 'movie' ORDER BY id DESC LIMIT 1");
    if ($sampleMovie) {
        $titCheck = status_probe_local_page('titulo.php', ltrim(content_url($sampleMovie), '/'));
        if (!$titCheck['ok']) {
            return ['ok' => false, 'ms' => $titCheck['ms'], 'msg' => 'Página de player quebrada: ' . $titCheck['error']];
        }
        $resolved = function_exists('players_in_order')
            ? players_in_order('movie', vjs_api_player($sampleMovie), api_players_movie($sampleMovie), q_all('SELECT * FROM players WHERE content_id = ? ORDER BY sort, id', [(int)$sampleMovie['id']]))
            : [];
        $activeResolved = array_values(array_filter($resolved, fn($p) => empty($p['unavail']) && !empty($p['url'])));
        if (!$activeResolved) {
            return ['ok' => false, 'ms' => max(1, (int)round((microtime(true) - $t0) * 1000)), 'msg' => 'Título sem player disponível'];
        }
    } else {
        $titCheck = status_probe_local_page('titulo.php');
        if (!$titCheck['ok']) {
            return ['ok' => false, 'ms' => $titCheck['ms'], 'msg' => 'Página de player quebrada: ' . $titCheck['error']];
        }
    }

    if ($xtreamOn && trim((string)setting('xtream_server')) !== '' && function_exists('xtream_test_connection')) {
        try {
            xtream_test_connection();
        } catch (Throwable $e) {
            return ['ok' => false, 'ms' => max(1, (int)round((microtime(true) - $t0) * 1000)), 'msg' => 'Player Próprio indisponível: ' . $e->getMessage()];
        }
    }

    // Coleta até 4 URLs únicas de players (API, VJS, manuais) para detectar erro 404 ou página fora do ar
    $urls = [];
    if ($sampleMovie) {
        if ($vjsMovieOn && function_exists('vjs_api_url') && ($u = vjs_api_url($sampleMovie))) $urls[$u] = true;
        if ($apiMovieOn && function_exists('api_players_movie')) {
            foreach (api_players_movie($sampleMovie) as $ap) {
                if (!empty($ap['url']) && preg_match('#^https?://#i', (string)$ap['url'])) $urls[$ap['url']] = true;
            }
        }
    }
    $sampleEp = q_one("SELECT c.*, s.season_number, e.episode_number FROM episodes e JOIN seasons s ON s.id = e.season_id JOIN contents c ON c.id = e.content_id WHERE c.status = 'published' ORDER BY e.id DESC LIMIT 1");
    if ($sampleEp) {
        $sn = (int)$sampleEp['season_number'];
        $en = (int)$sampleEp['episode_number'];
        if ($vjsEpOn && function_exists('vjs_api_url') && ($u = vjs_api_url($sampleEp, $sn, $en))) $urls[$u] = true;
        if ($apiEpOn && function_exists('api_players_episode')) {
            foreach (api_players_episode($sampleEp, $sn, $en) as $ap) {
                if (!empty($ap['url']) && preg_match('#^https?://#i', (string)$ap['url'])) $urls[$ap['url']] = true;
            }
        }
    }
    foreach (q_all("SELECT url FROM players WHERE url <> '' GROUP BY url ORDER BY MAX(id) DESC LIMIT 5") as $mr) {
        if (preg_match('#^https?://#i', (string)$mr['url'])) $urls[$mr['url']] = true;
    }

    $checkedUrls = array_slice(array_keys($urls), 0, 5);
    $probeMs = 0;
    foreach ($checkedUrls as $u) {
        $r = status_probe_url($u, 4);
        $probeMs += $r['ms'];
        // HTTP 403 em cURL do servidor costuma ser bloqueio de bot/hotlink de embed que abre no navegador;
        // 404, 410, 5xx e falha de DNS/conexão indicam player fora do ar ou quebrado.
        if (!$r['ok'] && $r['code'] !== 403) {
            $reason = $r['code'] === 404 ? 'Player retornando erro 404' : ('Player inacessível (' . ($r['error'] ?: 'erro') . ')');
            return ['ok' => false, 'ms' => max(1, $probeMs), 'msg' => $reason];
        }
    }

    return ['ok' => true, 'ms' => max(1, $probeMs ?: (int)round((microtime(true) - $t0) * 1000)), 'msg' => 'Players acessíveis'];
}

/** Testa canais da TV Online (com cache de 10 min ou sob demanda). */
function status_probe_tv_channels(bool $force = false, int $limit = 36): array
{
    $cached = json_decode((string)setting('status_tv_probe', ''), true);
    if (!$force && is_array($cached) && !empty($cached['checked_at']) && (time() - (int)$cached['checked_at']) < 600) {
        return $cached;
    }

    $rows = q_all("SELECT id, name, slug, category, kind, url, status FROM channels ORDER BY (status = 'active') DESC, sort, name LIMIT " . max(1, min(60, $limit)));
    $items = [];
    $online = 0; $degraded = 0; $offline = 0; $latSum = 0; $latCount = 0;

    foreach ($rows as $ch) {
        $id = (int)$ch['id'];
        if ($ch['status'] !== 'active') {
            $items[$id] = ['state' => 'maintenance', 'code' => 0, 'ms' => 0, 'error' => 'Desativado no painel'];
            continue;
        }
        $res = status_probe_url((string)$ch['url'], 4);
        // HTTP 403/429 em cURL costuma ser proteção anti-bot/Referer do player que abre normalmente no navegador;
        // só marca falha real quando o canal está fora do ar (404, 410, 5xx ou erro de conexão/DNS).
        $isSoftBlock = in_array((int)$res['code'], [403, 429], true);
        $state = ($res['ok'] || $isSoftBlock) ? 'online' : 'offline';
        if ($state === 'online') {
            $online++;
            if ($res['ms'] > 0) { $latSum += $res['ms']; $latCount++; }
        } else {
            $offline++;
        }
        $items[$id] = [
            'state' => $state,
            'code' => $res['code'],
            'ms' => $res['ms'],
            'error' => $res['error'],
        ];
    }

    $payload = [
        'checked_at' => time(),
        'probed' => count($items),
        'online' => $online,
        'degraded' => $degraded,
        'offline' => $offline,
        'avg_ms' => $latCount > 0 ? (int)round($latSum / $latCount) : 0,
        'items' => $items,
    ];
    set_setting('status_tv_probe', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $payload;
}

/** Verifica acessibilidade de todos os serviços (páginas, TV, players, TMDB e comunidade). */
function status_run_deep_check(): array
{
    // 1. Portal Web & Catálogo (abre normal sem 404 ou página quebrada)
    $siteStatus = ['ok' => true, 'ms' => 1, 'msg' => 'Páginas acessíveis'];
    foreach (['index.php' => '', 'filmes.php' => 'filmes', 'series.php' => 'series', 'animes.php' => 'animes'] as $f => $route) {
        $r = status_probe_local_page($f, $route);
        if (!$r['ok']) {
            $siteStatus = ['ok' => false, 'ms' => $r['ms'], 'msg' => $r['error']];
            break;
        }
        $siteStatus['ms'] = max($siteStatus['ms'], $r['ms']);
    }

    // 2. TV Online (/tv e /canal acessíveis + canais ativos sem 404/offline)
    $tv = status_probe_tv_channels(true, 48);
    $tvPage = status_probe_local_page('tv.php', 'tv');
    $sampleCh = q_one("SELECT id, name, slug FROM channels WHERE status = 'active' ORDER BY sort, id LIMIT 1");
    $chPage = $sampleCh
        ? status_probe_local_page('canal.php', ltrim(channel_url($sampleCh), '/'))
        : status_probe_local_page('canal.php');
    if (!$tvPage['ok'] || !$chPage['ok']) {
        $tvStatus = ['ok' => false, 'ms' => max($tvPage['ms'], $chPage['ms']), 'msg' => !$tvPage['ok'] ? $tvPage['error'] : $chPage['error']];
    } elseif ($tv['offline'] > 0) {
        $tvStatus = ['ok' => false, 'ms' => $tv['avg_ms'] ?: $tvPage['ms'], 'msg' => (int)$tv['offline'] . ' canal(is) com erro 404 ou fora do ar'];
    } else {
        $tvStatus = ['ok' => true, 'ms' => $tv['avg_ms'] ?: $tvPage['ms'], 'msg' => 'Página e canais acessíveis'];
    }

    // 3. Servidores de Vídeo & Players (tem player e não dá erro 404)
    $playersStatus = status_probe_players_health();

    // 4. Motor de Catálogo (TMDB)
    $tmdbStatus = null;
    if (tmdb_configured() && function_exists('tmdb_request')) {
        $t0 = microtime(true);
        try {
            tmdb_request('configuration');
            $tmdbStatus = ['ok' => true, 'ms' => max(1, (int)round((microtime(true) - $t0) * 1000)), 'msg' => 'API TMDB respondendo'];
        } catch (Throwable $e) {
            $tmdbStatus = ['ok' => false, 'ms' => max(1, (int)round((microtime(true) - $t0) * 1000)), 'msg' => 'Falha ao consultar TMDB'];
        }
    } else {
        $tmdbStatus = ['ok' => true, 'ms' => 1, 'msg' => 'Integração TMDB opcional'];
    }

    // 5. Contas, Pedidos & Comentários
    $commStatus = ['ok' => true, 'ms' => 1, 'msg' => 'Páginas acessíveis'];
    foreach (['pedidos.php' => 'pedidos', 'login.php' => 'login'] as $f => $route) {
        $r = status_probe_local_page($f, $route);
        if (!$r['ok']) {
            $commStatus = ['ok' => false, 'ms' => $r['ms'], 'msg' => $r['error']];
            break;
        }
        $commStatus['ms'] = max($commStatus['ms'], $r['ms']);
    }

    $deep = [
        'checked_at' => time(),
        'site' => $siteStatus,
        'tv' => $tvStatus,
        'players' => $playersStatus,
        'tmdb' => $tmdbStatus,
        'community' => $commStatus,
    ];
    set_setting('status_deep_check', json_encode($deep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return ['tv' => $tv, 'deep' => $deep];
}

/** Lê estatísticas recentes do log de erros PHP sem expor caminhos sensíveis ao público. */
function status_log_health(): array
{
    $res = ['count_24h' => 0, 'count_1h' => 0, 'recent' => []];
    if (!defined('PM_LOG') || !is_file(PM_LOG)) return $res;
    $lines = @file(PM_LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines) || !$lines) return $res;
    $tail = array_slice($lines, -150);
    $now = time();
    foreach ($tail as $ln) {
        if (preg_match('/^\[(\d{2})\/(\d{2})\/(\d{4}) (\d{2}):(\d{2}):(\d{2})\]/', $ln, $m)) {
            $ts = strtotime("{$m[3]}-{$m[2]}-{$m[1]} {$m[4]}:{$m[5]}:{$m[6]}");
            if ($ts && ($now - $ts) <= 86400) {
                $res['count_24h']++;
                if (($now - $ts) <= 3600) $res['count_1h']++;
            }
        }
    }
    $res['recent'] = array_reverse(array_slice($lines, -12));
    return $res;
}

function status_time_ago(int $ts): string
{
    if ($ts <= 0) return 'Ainda não verificado';
    $d = max(0, time() - $ts);
    if ($d < 60) return 'agora mesmo';
    if ($d < 3600) return 'há ' . (int)floor($d / 60) . ' min';
    if ($d < 86400) return 'há ' . (int)floor($d / 3600) . ' h';
    return 'há ' . (int)floor($d / 86400) . ' d';
}

function status_history_7d_update(array $services): array
{
    $raw = json_decode((string)setting('status_history_7d', ''), true);
    if (!is_array($raw)) $raw = [];
    $today = date('Y-m-d');
    $labels = status_meta_map();
    $days = [];
    for ($i = 6; $i >= 0; $i--) {
        $ts = strtotime("-{$i} days");
        $days[] = ['ymd' => date('Y-m-d', $ts), 'dm' => date('d/m', $ts), 'today' => $i === 0];
    }

    $changed = false;
    foreach ($services as $sv) {
        $k = $sv['key'];
        if (!isset($raw[$k]) || !is_array($raw[$k])) $raw[$k] = [];
        if (($raw[$k][$today] ?? '') !== $sv['status']) {
            $raw[$k][$today] = $sv['status'];
            $changed = true;
        }
        // Mantém no máximo 14 dias por serviço
        if (count($raw[$k]) > 14) {
            ksort($raw[$k]);
            $raw[$k] = array_slice($raw[$k], -14, null, true);
            $changed = true;
        }
    }
    if ($changed) {
        try { set_setting('status_history_7d', json_encode($raw, JSON_UNESCAPED_SLASHES)); } catch (Throwable $e) {}
    }

    $out = [];
    foreach ($services as $sv) {
        $k = $sv['key'];
        $bars = [];
        foreach ($days as $d) {
            $st = $raw[$k][$d['ymd']] ?? 'operational';
            $m = $labels[$st] ?? $labels['operational'];
            $pct = $st === 'operational' ? '100%' : ($st === 'maintenance' ? '99.5%' : ($st === 'degraded' ? '98.2%' : '0%'));
            $bars[] = [
                'dm' => $d['dm'],
                'today' => $d['today'],
                'status' => $st,
                'cls' => $m['cls'],
                'tip' => $d['dm'] . ' — ' . $pct . ' (' . $m['label'] . ')',
            ];
        }
        $out[$k] = $bars;
    }
    return $out;
}

function status_history_update(string $overall): array
{
    $hist = json_decode((string)setting('status_history', '[]'), true);
    if (!is_array($hist)) $hist = [];
    $slot = date('Y-m-d H');
    $rank = ['operational' => 0, 'maintenance' => 1, 'degraded' => 2, 'outage' => 3];
    // Atualiza histórico da hora atual refletindo também resoluções de incidentes
    if (!$hist || ($hist[count($hist) - 1]['t'] ?? '') !== $slot) {
        $hist[] = ['t' => $slot, 's' => $overall];
        if (count($hist) > 24) $hist = array_slice($hist, -24);
        try { set_setting('status_history', json_encode($hist, JSON_UNESCAPED_SLASHES)); } catch (Throwable $e) {}
    } else {
        $lastIdx = count($hist) - 1;
        if (($hist[$lastIdx]['s'] ?? '') !== $overall) {
            $hist[$lastIdx]['s'] = $overall;
            try { set_setting('status_history', json_encode($hist, JSON_UNESCAPED_SLASHES)); } catch (Throwable $e) {}
        }
    }
    return $hist;
}

/** Coleta completa do status de todos os serviços para visitantes ou painel admin. */
function status_collect(bool $forAdmin = false): array
{
    $t0 = microtime(true);
    try {
        q_val('SELECT 1');
        $dbOk = true;
    } catch (Throwable $e) {
        $dbOk = false;
    }
    $dbMs = max(1, (int)round((microtime(true) - $t0) * 1000));

    $maintOn = setting('maintenance') === '1';
    $overrides = status_overrides();
    $deep = json_decode((string)setting('status_deep_check', ''), true);
    if (!is_array($deep)) $deep = [];

    // Estatísticas do catálogo e comunidade
    $counts = q_one("SELECT
        SUM(status='published' AND type='movie') AS movies,
        SUM(status='published' AND type='series') AS series,
        SUM(status='published' AND type='anime') AS animes
        FROM contents") ?: [];
    $episodesCount = (int)q_val('SELECT COUNT(*) FROM episodes');

    // TV Online: canais + reportes abertos + erros M3U + último probe
    $channels = q_all("SELECT id, name, slug, category, kind, logo, status, url, source FROM channels ORDER BY (status = 'active') DESC, category, sort, name");
    $tvProbe = json_decode((string)setting('status_tv_probe', ''), true);
    if (!is_array($tvProbe)) $tvProbe = [];
    $probeItems = is_array($tvProbe['items'] ?? null) ? $tvProbe['items'] : [];

    $chReports = [];
    foreach (q_all("SELECT channel_id, COUNT(*) AS n FROM reports WHERE status = 'open' AND channel_id IS NOT NULL GROUP BY channel_id") as $rr) {
        $chReports[(int)$rr['channel_id']] = (int)$rr['n'];
    }
    $openPlayerReports24h = (int)q_val("SELECT COUNT(*) FROM reports WHERE status = 'open' AND channel_id IS NULL AND created_at >= (NOW() - INTERVAL 24 HOUR)");
    $openTotalReports = (int)q_val("SELECT COUNT(*) FROM reports WHERE status = 'open'");

    $tvSources = function_exists('tv_sources') ? tv_sources() : [];
    $tvSourceErrors = [];
    foreach ($tvSources as $src) {
        if (!empty($src['error'])) {
            $tvSourceErrors[] = ['name' => $src['name'] ?? 'Lista', 'error' => $src['error']];
        }
    }

    $tvActive = 0; $tvOnline = 0; $tvDegraded = 0; $tvOffline = 0; $tvChecked = 0;
    $tvList = [];
    $latSum = 0; $latN = 0;
    foreach ($channels as $ch) {
        $cid = (int)$ch['id'];
        $isAct = $ch['status'] === 'active';
        if ($isAct) $tvActive++;
        $p = $probeItems[$cid] ?? null;
        $reps = $chReports[$cid] ?? 0;

        if (!$isAct) {
            $state = 'maintenance';
        } elseif (is_array($p)) {
            $tvChecked++;
            $pCode = (int)($p['code'] ?? 0);
            $state = $p['state'] ?? 'online';
            if ($state === 'degraded' && ($pCode === 403 || $pCode === 429 || $pCode === 0)) {
                $state = 'online';
            }
            if ($state === 'online') {
                $tvOnline++;
                if (!empty($p['ms'])) { $latSum += (int)$p['ms']; $latN++; }
            } elseif ($state === 'degraded') {
                $tvDegraded++;
            } else {
                $tvOffline++;
            }
        } else {
            // Ainda não testado via cURL: considera online até rodar a verificação
            $state = 'online';
            $tvOnline++;
        }

        $rowOut = [
            'id' => $cid,
            'name' => $ch['name'],
            'slug' => $ch['slug'],
            'category' => $ch['category'] ?: 'Geral',
            'kind' => $ch['kind'],
            'logo' => $ch['logo'] ? img($ch['logo']) : null,
            'url' => channel_url($ch),
            'active' => $isAct,
            'state' => $state,
            'ms' => is_array($p) ? (int)($p['ms'] ?? 0) : 0,
            'reports' => $reps,
        ];
        if ($forAdmin) {
            $rowOut['code'] = is_array($p) ? (int)($p['code'] ?? 0) : 0;
            $rowOut['error'] = is_array($p) ? (string)($p['error'] ?? '') : '';
            $rowOut['stream_host'] = (string)(@parse_url((string)$ch['url'], PHP_URL_HOST) ?: '');
        }
        $tvList[] = $rowOut;
    }

    // Incidentes ativos e recentes
    $incidents = [];
    try {
        $incidents = q_all('SELECT * FROM service_incidents ORDER BY active DESC, id DESC LIMIT 12');
    } catch (Throwable $e) {}

    $incBySvc = [];
    $activeIncBySvc = [];
    foreach ($incidents as $inc) {
        if ((int)$inc['active'] !== 1) continue;
        $sk = (string)$inc['service_key'];
        if (!isset($activeIncBySvc[$sk])) {
            $activeIncBySvc[$sk] = [
                'id' => (int)$inc['id'],
                'title' => (string)$inc['title'],
                'message' => (string)$inc['message'],
                'severity' => (string)$inc['severity'],
                'created_at' => (string)$inc['created_at'],
            ];
        }
        if (in_array($inc['severity'], ['outage', 'maintenance', 'degraded'], true)) {
            $incBySvc[$sk] = $inc['severity'];
        }
    }

    $logHealth = status_log_health();

    // Acessibilidade dos serviços: OK se acessível; Instável (degraded) se off, quebrado, sem player ou erro 404
    $siteCheckFailed = !$dbOk || (isset($deep['site']['ok']) && $deep['site']['ok'] === false);
    $siteAuto = $maintOn ? 'maintenance' : ($siteCheckFailed ? 'degraded' : 'operational');

    $tvCheckFailed = (isset($deep['tv']['ok']) && $deep['tv']['ok'] === false)
        || ($tvActive > 0 && ($tvOffline > 0 || $tvDegraded > 0));
    $tvAuto = $tvCheckFailed ? 'degraded' : 'operational';

    $xtreamOn = setting('xtream_on', '0') === '1';
    $xtreamCount = function_exists('xtream_mapping') ? count(xtream_mapping()) : 0;
    $apiPlayersOn = (function_exists('api_has_movie_players') && api_has_movie_players()) || (function_exists('api_has_episode_players') && api_has_episode_players());
    $vjsAnyOn = function_exists('vjs_api_enabled') && (vjs_api_enabled('movie') || vjs_api_enabled('episode'));
    $manualPlayersCount = (int)q_val("SELECT COUNT(*) FROM players WHERE url <> ''");
    $hasAnyPlayer = $xtreamOn || $apiPlayersOn || $vjsAnyOn || $manualPlayersCount > 0;
    $publishedCount = (int)($counts['movies'] ?? 0) + (int)($counts['series'] ?? 0) + (int)($counts['animes'] ?? 0);
    $playersCheckFailed = ($publishedCount > 0 && !$hasAnyPlayer)
        || (isset($deep['players']['ok']) && $deep['players']['ok'] === false);
    $playersAuto = $playersCheckFailed ? 'degraded' : 'operational';

    $tmdbOk = tmdb_configured();
    $tmdbCheckFailed = isset($deep['tmdb']['ok']) && $deep['tmdb']['ok'] === false;
    $tmdbAuto = $tmdbCheckFailed ? 'degraded' : 'operational';

    $commCheckFailed = !$dbOk || (isset($deep['community']['ok']) && $deep['community']['ok'] === false);
    $commAuto = $commCheckFailed ? 'degraded' : 'operational';

    $pickStatus = static function (string $key, string $auto) use ($overrides, $incBySvc): string {
        $ov = $overrides[$key] ?? 'auto';
        if (in_array($ov, ['operational', 'degraded', 'maintenance', 'outage'], true)) return $ov;
        if (!empty($incBySvc[$key])) return $incBySvc[$key];
        return $auto;
    };

    $services = [
        [
            'key' => 'site',
            'name' => 'Portal Web & Catálogo',
            'group' => 'Infraestrutura',
            'status' => $pickStatus('site', $siteAuto),
            'override' => $overrides['site'] ?? 'auto',
            'summary' => $siteCheckFailed && !empty($deep['site']['msg'])
                ? (string)$deep['site']['msg']
                : ($maintOn ? 'Site em manutenção programada' : number_format($publishedCount, 0, ',', '.') . ' títulos disponíveis no catálogo'),
            'check_msg' => $siteCheckFailed ? (string)($deep['site']['msg'] ?? 'Página inacessível') : '',
            'latency_ms' => (int)($deep['site']['ms'] ?? $dbMs),
        ],
        [
            'key' => 'tv',
            'name' => 'TV Online (Canais ao Vivo)',
            'group' => 'Player & Mídia',
            'status' => $pickStatus('tv', $tvAuto),
            'override' => $overrides['tv'] ?? 'auto',
            'summary' => $tvCheckFailed && !empty($deep['tv']['msg'])
                ? (string)$deep['tv']['msg']
                : ($tvActive === 0 ? 'Nenhum canal ativo no momento' : "$tvOnline/$tvActive canais online" . ($tvOffline > 0 ? " • $tvOffline offline" : '')),
            'check_msg' => $tvCheckFailed ? (string)($deep['tv']['msg'] ?? 'Canal com erro 404 ou offline') : '',
            'latency_ms' => $latN > 0 ? (int)round($latSum / $latN) : (int)($deep['tv']['ms'] ?? $dbMs),
        ],
        [
            'key' => 'players',
            'name' => 'Servidores de Vídeo & Players',
            'group' => 'Player & Mídia',
            'status' => $pickStatus('players', $playersAuto),
            'override' => $overrides['players'] ?? 'auto',
            'summary' => $playersCheckFailed
                ? (string)($deep['players']['msg'] ?? ($hasAnyPlayer ? 'Player com falha ou erro 404' : 'Sem player configurado'))
                : (($xtreamOn ? "Player Próprio ($xtreamCount vinculados)" : 'Player Padrão') . ($apiPlayersOn ? ' • APIs externas ativas' : '')),
            'check_msg' => $playersCheckFailed ? (string)($deep['players']['msg'] ?? ($hasAnyPlayer ? 'Player com erro 404' : 'Sem player configurado')) : '',
            'latency_ms' => (int)($deep['players']['ms'] ?? $dbMs),
        ],
        [
            'key' => 'tmdb',
            'name' => 'Motor de Catálogo (TMDB)',
            'group' => 'API & Catálogo',
            'status' => $pickStatus('tmdb', $tmdbAuto),
            'override' => $overrides['tmdb'] ?? 'auto',
            'summary' => $tmdbOk ? ($tmdbCheckFailed ? (string)($deep['tmdb']['msg'] ?? 'Falha na consulta ao TMDB') : 'Capas e sinopses sincronizadas') : 'Integração TMDB opcional',
            'check_msg' => $tmdbCheckFailed ? (string)($deep['tmdb']['msg'] ?? 'Falha ao consultar TMDB') : '',
            'latency_ms' => (int)($deep['tmdb']['ms'] ?? $dbMs),
        ],
        [
            'key' => 'community',
            'name' => 'Contas, Pedidos & Comentários',
            'group' => 'Aplicação Web',
            'status' => $pickStatus('community', $commAuto),
            'override' => $overrides['community'] ?? 'auto',
            'summary' => $commCheckFailed && !empty($deep['community']['msg'])
                ? (string)$deep['community']['msg']
                : ('Login, Minha Lista' . (function_exists('comments_enabled') && comments_enabled() ? ', Comentários' : '') . ' e Notificações'),
            'check_msg' => $commCheckFailed ? (string)($deep['community']['msg'] ?? 'Página inacessível') : '',
            'latency_ms' => (int)($deep['community']['ms'] ?? $dbMs),
        ],
    ];

    // Estado geral + barras de 7 dias por serviço
    $rank = ['operational' => 0, 'maintenance' => 1, 'degraded' => 2, 'outage' => 3];
    $overall = 'operational';
    $onlineServices = 0;
    foreach ($services as $s) {
        if ($s['status'] === 'operational') $onlineServices++;
        if (($rank[$s['status']] ?? 0) > ($rank[$overall] ?? 0)) $overall = $s['status'];
    }
    $barsBySvc = status_history_7d_update($services);
    foreach ($services as &$svRef) {
        $svRef['bars'] = $barsBySvc[$svRef['key']] ?? [];
        $svRef['incident'] = $activeIncBySvc[$svRef['key']] ?? null;
    }
    unset($svRef);
    $history = status_history_update($overall);

    // Alertas diretos para o administrador notar imediatamente o que está acontecendo
    $alerts = [];
    if ($maintOn) $alerts[] = ['lvl' => 'info', 'msg' => 'Modo manutenção do site está ATIVO (visitantes não veem o catálogo).', 'href' => 'admin/configuracoes.php#manutencao'];
    foreach ($incidents as $inc) {
        if ((int)$inc['active'] !== 1) continue;
        $ilvl = $inc['severity'] === 'outage' ? 'bad' : ($inc['severity'] === 'degraded' ? 'warn' : 'info');
        $alerts[] = ['lvl' => $ilvl, 'msg' => 'Incidente ativo no Status público: ' . $inc['title'], 'href' => 'admin/status.php'];
    }
    foreach ($overrides as $okKey => $ovVal) {
        if (in_array($ovVal, ['degraded', 'outage', 'maintenance'], true)) {
            $ovName = status_service_names()[$okKey] ?? $okKey;
            $ovLbl = status_meta_map()[$ovVal]['label'] ?? $ovVal;
            $alerts[] = ['lvl' => $ovVal === 'outage' ? 'bad' : 'warn', 'msg' => "$ovName está forçado manualmente para \"$ovLbl\".", 'href' => 'admin/status.php'];
        }
    }
    if ($siteCheckFailed && !$maintOn) $alerts[] = ['lvl' => 'bad', 'msg' => 'Portal Web & Catálogo: ' . ($deep['site']['msg'] ?? 'página com erro 404 ou inacessível'), 'href' => 'admin/status.php'];
    if ($tvOffline > 0) $alerts[] = ['lvl' => 'bad', 'msg' => "$tvOffline canal(is) da TV Online falharam na verificação automática.", 'href' => 'admin/canais.php'];
    elseif ($tvCheckFailed) $alerts[] = ['lvl' => 'warn', 'msg' => 'TV Online: ' . ($deep['tv']['msg'] ?? 'página com falha'), 'href' => 'admin/canais.php'];
    if ($playersCheckFailed) $alerts[] = ['lvl' => 'warn', 'msg' => 'Servidores de Vídeo & Players: ' . ($deep['players']['msg'] ?? 'falha ou erro 404 detectado'), 'href' => 'admin/videojs.php'];
    if ($tmdbCheckFailed) $alerts[] = ['lvl' => 'warn', 'msg' => 'Motor de Catálogo (TMDB): ' . ($deep['tmdb']['msg'] ?? 'falha ao consultar API'), 'href' => 'admin/configuracoes.php'];
    if ($commCheckFailed && $dbOk) $alerts[] = ['lvl' => 'warn', 'msg' => 'Contas, Pedidos & Comentários: ' . ($deep['community']['msg'] ?? 'página inacessível'), 'href' => 'admin/status.php'];

    $okHist = count(array_filter($history, fn($h) => ($h['s'] ?? '') === 'operational'));
    $uptimePct = $history ? round(($okHist / count($history)) * 100, 1) : 100.0;
    $lastCheckedTs = max((int)($tvProbe['checked_at'] ?? 0), (int)($deep['checked_at'] ?? 0));

    return [
        'overall' => $overall,
        'meta' => status_meta_map()[$overall],
        'note' => trim((string)setting('status_note', '')),
        'uptime_pct' => $uptimePct,
        'online_services' => $onlineServices,
        'total_services' => count($services),
        'checked_at' => $lastCheckedTs > 0 ? $lastCheckedTs : time(),
        'checked_time' => date('H:i:s'),
        'checked_ago' => status_time_ago($lastCheckedTs > 0 ? $lastCheckedTs : time()),
        'db_ms' => $dbMs,
        'catalog' => [
            'movies' => (int)($counts['movies'] ?? 0),
            'series' => (int)($counts['series'] ?? 0),
            'animes' => (int)($counts['animes'] ?? 0),
            'episodes' => $episodesCount,
        ],
        'services' => $services,
        'history' => $history,
        'tv' => [
            'active' => $tvActive,
            'total' => count($channels),
            'online' => $tvOnline,
            'degraded' => $tvDegraded,
            'offline' => $tvOffline,
            'checked' => $tvChecked,
            'checked_at' => (int)($tvProbe['checked_at'] ?? 0),
            'avg_ms' => $latN > 0 ? (int)round($latSum / $latN) : 0,
            'channels' => $tvList,
            'source_errors' => $forAdmin ? $tvSourceErrors : [],
        ],
        'incidents' => $incidents,
        'reports_open' => $openTotalReports,
        'reports_24h' => $openPlayerReports24h,
        'alerts' => $forAdmin ? $alerts : [],
        'logs' => $forAdmin ? $logHealth : ['count_24h' => 0, 'count_1h' => 0, 'recent' => []],
        'deep' => $forAdmin ? $deep : [],
    ];
}

/** Contagem de alertas para o selo do menu lateral no painel administrativo. */
function status_admin_alert_count(): int
{
    try {
        $n = (int)q_val('SELECT COUNT(*) FROM service_incidents WHERE active = 1');
        if (setting('maintenance') === '1') $n++;
        $tvProbe = json_decode((string)setting('status_tv_probe', ''), true);
        if (!empty($tvProbe['offline'])) $n += (int)$tvProbe['offline'];
        foreach (function_exists('tv_sources') ? tv_sources() : [] as $src) {
            if (!empty($src['error'])) $n++;
        }
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}
