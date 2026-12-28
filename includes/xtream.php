<?php
/**
 * Integração Xtream Codes (compatível com RedeMuvi Portal/TMDB API e Xtream clássico) com o player próprio Video.js.
 */

function xtream_crypto_key(): string
{
    $cfg = $GLOBALS['CONFIG'] ?? [];
    $db = is_array($cfg['db'] ?? null) ? $cfg['db'] : [];
    return hash('sha256', (string)($db['pass'] ?? '') . '|' . (string)($db['name'] ?? '') . '|' . BASE_URL . '|pipocamax-xtream-v1', true);
}

function xtream_encrypt_password(string $password): string
{
    if ($password === '') return '';
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('A extensão OpenSSL é necessária para guardar a senha com segurança.');
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($password, 'aes-256-gcm', xtream_crypto_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new RuntimeException('Não foi possível proteger a senha Xtream.');
    return base64_encode($iv . $tag . $cipher);
}

function xtream_password(): string
{
    $raw = base64_decode((string)setting('xtream_password_enc'), true);
    if ($raw === false || strlen($raw) < 29 || !function_exists('openssl_decrypt')) return '';
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', xtream_crypto_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

function xtream_server(): string
{
    return trim((string)setting('xtream_server'));
}

function xtream_validate_server(string $server): string
{
    $server = trim($server);
    $p = @parse_url($server);
    if (!$p || empty($p['scheme']) || empty($p['host'])) {
        throw new RuntimeException('Informe o endereço base do servidor Xtream, por exemplo https://api.redemuvi.lat.');
    }
    $scheme = strtolower($p['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new RuntimeException('Use http:// ou https:// no servidor Xtream.');
    }
    $host = strtolower(trim($p['host'], '[]'));
    if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        throw new RuntimeException('Endereço de servidor inválido.');
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (@gethostbynamel($host) ?: []);
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new RuntimeException('Endereço de rede privada não permitido.');
        }
    }
    $port = isset($p['port']) ? ':' . (int)$p['port'] : '';
    $path = isset($p['path']) ? $p['path'] : '';
    $path = preg_replace('~/(player_api|get|xmltv|panel_api)\.php$~i', '', $path);
    $path = rtrim((string)$path, '/');
    return $scheme . '://' . $p['host'] . $port . $path;
}

/** Faz requisição GET JSON autenticada para endpoints Xtream ou /api/catalog/*. */
function xtream_http_get_json(string $path, array $params = [], int $timeout = 45, int $maxBytes = 52428800, ?int &$httpCode = null): array
{
    $httpCode = 0;
    if (!function_exists('curl_init')) throw new RuntimeException('Extensão cURL indisponível no servidor.');
    $server = xtream_validate_server(xtream_server());
    $user = trim((string)setting('xtream_username'));
    $pass = xtream_password();
    if ($user === '' || $pass === '') throw new RuntimeException('Configure o usuário e a senha Xtream no painel.');

    $query = http_build_query(['username' => $user, 'password' => $pass] + $params);
    $url = $server . '/' . ltrim($path, '/') . '?' . $query;

    for ($hop = 0; $hop < 3; $hop++) {
        $ch = curl_init($url);
        $body = '';
        $redir = '';
        $aborted = false;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: PipocaMax-Xtream/1.1'],
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$redir): int {
                if (preg_match('/^location:\s*(\S+)/i', trim($line), $m)) {
                    $redir = $m[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body, &$aborted, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $aborted = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($redir === '') $redir = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $error = curl_error($ch);
        curl_close($ch);
        $httpCode = $status;

        if ($aborted) {
            throw new RuntimeException('A resposta do catálogo ultrapassou o limite de segurança. Sincronize usando um servidor compatível.');
        }
        if ($status >= 300 && $status < 400 && $redir !== '') {
            xtream_validate_server($redir);
            $url = $redir;
            continue;
        }
        if ($ok !== true) {
            throw new RuntimeException('Falha ao conectar ao servidor Xtream: ' . $error);
        }
        if ($status === 401 || $status === 403) {
            throw new RuntimeException('Usuário, senha ou domínio não autorizados no servidor Xtream (HTTP ' . $status . ').');
        }
        if ($status === 429) {
            throw new RuntimeException('Limite temporário de requisições no servidor Xtream (HTTP 429). Aguarde alguns instantes e tente novamente.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('O servidor Xtream respondeu HTTP ' . $status . '.');
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('O servidor Xtream retornou uma resposta inválida.');
        }
        return $data;
    }

    throw new RuntimeException('Excesso de redirecionamentos no servidor Xtream.');
}

function xtream_api_request(array $params = []): array
{
    $code = 0;
    return xtream_http_get_json('player_api.php', $params, 45, 52428800, $code);
}

function xtream_test_connection(): array
{
    $data = xtream_api_request();
    $u = $data['user_info'] ?? null;
    if (!is_array($u) || (string)($u['auth'] ?? '0') !== '1') {
        throw new RuntimeException('Usuário ou senha Xtream inválidos.');
    }
    $status = (string)($u['status'] ?? 'Active');
    if (in_array(strtolower($status), ['expired', 'disabled', 'banned'], true)) {
        throw new RuntimeException('Conta Xtream inativa no provedor (status: ' . $status . ').');
    }
    return [
        'username' => (string)($u['username'] ?? setting('xtream_username')),
        'status' => $status,
        'exp_date' => !empty($u['exp_date']) ? date('d/m/Y', (int)$u['exp_date']) : 'Ilimitado',
        'max_connections' => (string)($u['max_connections'] ?? '1'),
        'server_url' => (string)($data['server_info']['url'] ?? xtream_server()),
    ];
}

function xtream_stream_url(string $type, int $streamId, string $extension = 'mp4'): string
{
    if (!in_array($type, ['movie', 'series', 'live'], true) || $streamId <= 0) return '';
    $ext = preg_replace('/[^a-z0-9]/i', '', $extension) ?: 'mp4';
    $server = xtream_validate_server(xtream_server());
    $user = rawurlencode((string)setting('xtream_username'));
    $pass = rawurlencode(xtream_password());
    return $server . '/' . $type . '/' . $user . '/' . $pass . '/' . $streamId . '.' . $ext;
}

function xtream_mapping(): array
{
    if (isset($GLOBALS['PM_XTREAM_MAP']) && is_array($GLOBALS['PM_XTREAM_MAP'])) {
        return $GLOBALS['PM_XTREAM_MAP'];
    }
    $map = json_decode((string)setting('xtream_mapping', ''), true);
    return $GLOBALS['PM_XTREAM_MAP'] = is_array($map) ? $map : [];
}

function xtream_cache_dir(): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'pipocamax_xtream_' . substr(md5(BASE_URL . '|' . xtream_crypto_key()), 0, 12);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

function xtream_cache_get(string $key, int $ttl): ?array
{
    $file = xtream_cache_dir() . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.json';
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data) || (int)($data['exp'] ?? 0) < time()) {
        @unlink($file);
        return null;
    }
    return isset($data['val']) && is_array($data['val']) ? $data['val'] : null;
}

function xtream_cache_set(string $key, array $val, int $ttl): void
{
    $file = xtream_cache_dir() . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.json';
    @file_put_contents($file, json_encode(['exp' => time() + max(30, $ttl), 'val' => $val], JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function xtream_ep_cache_clear(): void
{
    $dir = xtream_cache_dir();
    foreach (@glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
        @unlink($file);
    }
}

/** Normaliza título para fallback quando um servidor Xtream clássico não envia tmdb_id na listagem. */
function xtream_normalize_title(string $title): array
{
    $year = '';
    if (preg_match('/\(\s*((?:19|20)\d{2})\s*\)/', $title, $m)) {
        $year = $m[1];
    } elseif (preg_match('/\b((?:19|20)\d{2})\s*$/', trim($title), $m)) {
        $year = $m[1];
    }
    $clean = preg_replace('/\[[^\]]*\]|\((?:19|20)\d{2}\)|\((?:dub|leg|dublado|legendado|hd|4k|fhd|full\s*hd|cam|national)[^)]*\)/iu', ' ', $title);
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string)$clean);
        if (is_string($t) && $t !== '') $clean = $t;
    }
    $norm = trim((string)preg_replace('/[^a-z0-9]+/', ' ', strtolower((string)$clean)));
    $norm = preg_replace('/\b(?:dublado|legendado|dub|leg|4k|fhd|1080p|720p|hd)\b/', '', $norm);
    $norm = trim((string)preg_replace('/\s+/', ' ', (string)$norm));
    return ['norm' => $norm, 'year' => $year];
}

/** Extrai tmdb_id de itens RedeMuvi/Xtream em diferentes formatos de campo. */
function xtream_extract_tmdb_id(array $item): int
{
    foreach (['tmdb_id', 'tmdb', 'tmdbId'] as $k) {
        if (!empty($item[$k])) {
            $id = (int)preg_replace('/\D+/', '', (string)$item[$k]);
            if ($id > 0) return $id;
        }
    }
    if (!empty($item['info']['tmdb_id'])) {
        $id = (int)preg_replace('/\D+/', '', (string)$item['info']['tmdb_id']);
        if ($id > 0) return $id;
    }
    return 0;
}

/** Associa o catálogo já existente do PipocaMax usando /api/catalog/tmdb-ids (RedeMuvi) ou fallback Xtream padrão. */
function xtream_sync_catalog(): array
{
    @set_time_limit(180);
    xtream_ep_cache_clear();

    $contents = q_all("SELECT id, type, tmdb_id, title, original_title, year FROM contents WHERE status = 'published'");
    $localMoviesByTmdb = [];
    $localSeriesByTmdb = [];
    $localMoviesByTitle = [];
    $localSeriesByTitle = [];

    foreach ($contents as $c) {
        $cid = (int)$c['id'];
        $tid = (int)($c['tmdb_id'] ?? 0);
        $isMovie = $c['type'] === 'movie';
        if ($tid > 0) {
            if ($isMovie) $localMoviesByTmdb[$tid][] = $cid;
            else $localSeriesByTmdb[$tid][] = $cid;
        }
        foreach ([$c['title'] ?? '', $c['original_title'] ?? ''] as $rawName) {
            $rawName = trim((string)$rawName);
            if ($rawName === '') continue;
            $n = xtream_normalize_title($rawName)['norm'];
            if ($n === '') continue;
            $yr = trim((string)($c['year'] ?? ''));
            if ($isMovie) {
                if ($yr !== '') $localMoviesByTitle[$n . '|' . $yr][] = $cid;
                $localMoviesByTitle[$n][] = $cid;
            } else {
                if ($yr !== '') $localSeriesByTitle[$n . '|' . $yr][] = $cid;
                $localSeriesByTitle[$n][] = $cid;
            }
        }
    }

    $map = [];
    $movies = 0;
    $shows = 0;
    $matchedSeriesIds = [];
    $providerMovies = 0;
    $providerSeries = 0;
    $mode = 'xtream';

    // 1) Tenta primeiro o endpoint leve oficial RedeMuvi (/api/catalog/tmdb-ids)
    $tmdbCatalog = null;
    $tmdbCode = 0;
    try {
        $probe = xtream_http_get_json('api/catalog/tmdb-ids', ['type' => 'all', 'format' => 'full'], 60, 52428800, $tmdbCode);
        if (isset($probe['movies']) || isset($probe['series'])) {
            $tmdbCatalog = $probe;
            $mode = 'redemuvi_tmdb';
        }
    } catch (RuntimeException $e) {
        if (in_array($tmdbCode, [401, 403, 429], true)) {
            throw $e;
        }
    }

    if (is_array($tmdbCatalog)) {
        $defaultMovieExt = 'mp4';
        if (!empty($tmdbCatalog['playback_templates']['movie']) && preg_match('/\.([a-z0-9]+)$/i', (string)$tmdbCatalog['playback_templates']['movie'], $em)) {
            $defaultMovieExt = strtolower($em[1]);
        }
        $vodList = is_array($tmdbCatalog['movies'] ?? null) ? $tmdbCatalog['movies'] : [];
        $seriesList = is_array($tmdbCatalog['series'] ?? null) ? $tmdbCatalog['series'] : [];
        $providerMovies = (int)($tmdbCatalog['total_movies'] ?? count($vodList));
        $providerSeries = (int)($tmdbCatalog['total_series'] ?? count($seriesList));

        $vodByTmdb = [];
        foreach ($vodList as $item) {
            if (!is_array($item)) continue;
            $tid = (int)($item['tmdb_id'] ?? 0);
            $sid = (int)($item['id'] ?? $item['stream_id'] ?? 0);
            if ($tid <= 0 || $sid <= 0) continue;
            $ext = preg_replace('/[^a-z0-9]/i', '', (string)($item['ext'] ?? $item['container_extension'] ?? $defaultMovieExt)) ?: $defaultMovieExt;
            $isSub = !empty($item['is_legendado']);
            // Prefere áudio dublado (is_legendado = 0) quando existir mais de uma versão
            if (!isset($vodByTmdb[$tid]) || (!$isSub && !empty($vodByTmdb[$tid]['sub']))) {
                $vodByTmdb[$tid] = ['id' => $sid, 'ext' => $ext, 'sub' => $isSub];
            }
        }
        foreach ($vodByTmdb as $tid => $entry) {
            foreach ($localMoviesByTmdb[$tid] ?? [] as $cid) {
                $map['m:' . $cid] = ['id' => $entry['id'], 'ext' => $entry['ext']];
                $movies++;
            }
        }

        $seriesByTmdb = [];
        foreach ($seriesList as $item) {
            if (!is_array($item)) continue;
            $tid = (int)($item['tmdb_id'] ?? 0);
            $sid = (int)($item['id'] ?? $item['series_id'] ?? 0);
            if ($tid > 0 && $sid > 0 && !isset($seriesByTmdb[$tid])) {
                $seriesByTmdb[$tid] = $sid;
            }
        }
        foreach ($seriesByTmdb as $tid => $sid) {
            foreach ($localSeriesByTmdb[$tid] ?? [] as $cid) {
                $map['s:' . $cid] = ['id' => $sid, 'tmdb' => $tid];
                $matchedSeriesIds[$cid] = true;
                $shows++;
            }
        }
    } else {
        // 2) Fallback para Xtream Codes clássico (player_api.php)
        $vod = xtream_api_request(['action' => 'get_vod_streams']);
        $series = xtream_api_request(['action' => 'get_series']);
        if (isset($vod['data']) && is_array($vod['data'])) $vod = $vod['data'];
        if (isset($series['data']) && is_array($series['data'])) $series = $series['data'];
        if (!is_array($vod) || !is_array($series)) {
            throw new RuntimeException('O provedor não retornou o catálogo VOD/séries no formato esperado.');
        }

        $providerMovies = count($vod);
        $providerSeries = count($series);
        $vodByTmdb = [];
        $vodByTitle = [];
        foreach ($vod as $item) {
            if (!is_array($item)) continue;
            $sid = (int)($item['stream_id'] ?? $item['id'] ?? 0);
            if ($sid <= 0) continue;
            $ext = preg_replace('/[^a-z0-9]/i', '', (string)($item['container_extension'] ?? 'mp4')) ?: 'mp4';
            $tmdb = xtream_extract_tmdb_id($item);
            if ($tmdb > 0 && !isset($vodByTmdb[$tmdb])) {
                $vodByTmdb[$tmdb] = ['id' => $sid, 'ext' => $ext];
            }
            $nt = xtream_normalize_title((string)($item['name'] ?? ''));
            if ($nt['norm'] !== '') {
                if ($nt['year'] !== '' && !isset($vodByTitle[$nt['norm'] . '|' . $nt['year']])) {
                    $vodByTitle[$nt['norm'] . '|' . $nt['year']] = ['id' => $sid, 'ext' => $ext];
                }
                if (!isset($vodByTitle[$nt['norm']])) {
                    $vodByTitle[$nt['norm']] = ['id' => $sid, 'ext' => $ext];
                }
            }
        }

        $seriesByTmdb = [];
        $seriesByTitle = [];
        foreach ($series as $item) {
            if (!is_array($item)) continue;
            $sid = (int)($item['series_id'] ?? $item['id'] ?? 0);
            if ($sid <= 0) continue;
            $tmdb = xtream_extract_tmdb_id($item);
            if ($tmdb > 0 && !isset($seriesByTmdb[$tmdb])) {
                $seriesByTmdb[$tmdb] = ['id' => $sid, 'tmdb' => $tmdb];
            }
            $yr = '';
            if (!empty($item['releaseDate']) && preg_match('/^((?:19|20)\d{2})/', (string)$item['releaseDate'], $ym)) {
                $yr = $ym[1];
            }
            $nt = xtream_normalize_title((string)($item['name'] ?? ''));
            if ($yr === '') $yr = $nt['year'];
            if ($nt['norm'] !== '') {
                if ($yr !== '' && !isset($seriesByTitle[$nt['norm'] . '|' . $yr])) {
                    $seriesByTitle[$nt['norm'] . '|' . $yr] = ['id' => $sid, 'tmdb' => $tmdb];
                }
                if (!isset($seriesByTitle[$nt['norm']])) {
                    $seriesByTitle[$nt['norm']] = ['id' => $sid, 'tmdb' => $tmdb];
                }
            }
        }

        foreach ($contents as $c) {
            $cid = (int)$c['id'];
            $tid = (int)($c['tmdb_id'] ?? 0);
            $yr = trim((string)($c['year'] ?? ''));
            if ($c['type'] === 'movie') {
                $hit = $tid > 0 ? ($vodByTmdb[$tid] ?? null) : null;
                if (!$hit) {
                    foreach ([$c['title'] ?? '', $c['original_title'] ?? ''] as $rawName) {
                        $n = xtream_normalize_title((string)$rawName)['norm'];
                        if ($n === '') continue;
                        if ($yr !== '' && isset($vodByTitle[$n . '|' . $yr])) { $hit = $vodByTitle[$n . '|' . $yr]; break; }
                        if (isset($vodByTitle[$n])) { $hit = $vodByTitle[$n]; break; }
                    }
                }
                if ($hit) {
                    $map['m:' . $cid] = $hit;
                    $movies++;
                }
            } else {
                $hit = $tid > 0 ? ($seriesByTmdb[$tid] ?? null) : null;
                if (!$hit) {
                    foreach ([$c['title'] ?? '', $c['original_title'] ?? ''] as $rawName) {
                        $n = xtream_normalize_title((string)$rawName)['norm'];
                        if ($n === '') continue;
                        if ($yr !== '' && isset($seriesByTitle[$n . '|' . $yr])) { $hit = $seriesByTitle[$n . '|' . $yr]; break; }
                        if (isset($seriesByTitle[$n])) { $hit = $seriesByTitle[$n]; break; }
                    }
                }
                if ($hit) {
                    $map['s:' . $cid] = ['id' => (int)$hit['id'], 'tmdb' => $tid ?: (int)$hit['tmdb']];
                    $matchedSeriesIds[$cid] = true;
                    $shows++;
                }
            }
        }
    }

    $episodes = 0;
    if ($matchedSeriesIds) {
        $ids = implode(',', array_map('intval', array_keys($matchedSeriesIds)));
        $episodes = (int)q_val("SELECT COUNT(*) FROM episodes WHERE content_id IN ($ids)");
    }

    set_setting('xtream_mapping', json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $GLOBALS['PM_XTREAM_MAP'] = $map;
    set_setting('xtream_last_sync', date('Y-m-d H:i:s'));
    set_setting('xtream_sync_meta', json_encode([
        'mode' => $mode,
        'provider_movies' => $providerMovies,
        'provider_series' => $providerSeries,
        'local_contents' => count($contents),
        'movies' => $movies,
        'series' => $shows,
        'episodes' => $episodes,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    return [
        'mode' => $mode,
        'movies' => $movies,
        'series' => $shows,
        'episodes' => $episodes,
        'total' => count($map),
        'provider_movies' => $providerMovies,
        'provider_series' => $providerSeries,
        'local_contents' => count($contents),
    ];
}

function xtream_sync_meta(): array
{
    $meta = json_decode((string)setting('xtream_sync_meta', ''), true);
    return is_array($meta) ? $meta : [];
}

/** Busca sob demanda os episódios de uma série via /api/catalog/series-episodes ou get_series_info (com cache de 6h). */
function xtream_series_episodes_map(int $contentId, int $seriesId = 0, int $tmdbId = 0): array
{
    $cacheKey = 'ep_' . $contentId;
    $cached = xtream_cache_get($cacheKey, 21600);
    if (is_array($cached)) return $cached;

    $result = [];

    // 1) Tenta endpoint leve RedeMuvi por TMDB ID ou series_id
    if ($tmdbId > 0 || $seriesId > 0) {
        $code = 0;
        try {
            $params = $tmdbId > 0 ? ['tmdb_id' => $tmdbId] : ['series_id' => $seriesId];
            $resp = xtream_http_get_json('api/catalog/series-episodes', $params, 20, 10485760, $code);
            if (!empty($resp['seasons']) && is_array($resp['seasons'])) {
                foreach ($resp['seasons'] as $sKey => $list) {
                    if (!is_array($list)) continue;
                    foreach ($list as $ep) {
                        if (!is_array($ep)) continue;
                        $epId = (int)($ep['episode_id'] ?? $ep['id'] ?? 0);
                        $sNum = (int)($ep['season_num'] ?? $ep['season'] ?? $sKey);
                        $eNum = (int)($ep['episode_num'] ?? $ep['episode'] ?? 0);
                        $ext = preg_replace('/[^a-z0-9]/i', '', (string)($ep['ext'] ?? $ep['container_extension'] ?? 'mp4')) ?: 'mp4';
                        if ($epId > 0 && $eNum > 0) {
                            $result[$sNum . ':' . $eNum] = ['id' => $epId, 'ext' => $ext];
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // fallback para get_series_info logo abaixo
        }
    }

    // 2) Fallback Xtream clássico: get_series_info
    if (!$result && $seriesId > 0) {
        try {
            $info = xtream_api_request(['action' => 'get_series_info', 'series_id' => $seriesId]);
            $providerEpisodes = $info['episodes'] ?? [];
            if (is_array($providerEpisodes)) {
                foreach ($providerEpisodes as $sKey => $list) {
                    if (!is_array($list)) continue;
                    foreach ($list as $ep) {
                        if (!is_array($ep)) continue;
                        $epId = (int)($ep['id'] ?? $ep['episode_id'] ?? 0);
                        $sNum = (int)($ep['season'] ?? $ep['season_num'] ?? $sKey);
                        $eNum = (int)($ep['episode_num'] ?? $ep['episode'] ?? 0);
                        $ext = preg_replace('/[^a-z0-9]/i', '', (string)($ep['container_extension'] ?? $ep['ext'] ?? 'mp4')) ?: 'mp4';
                        if ($epId > 0 && $eNum > 0) {
                            $result[$sNum . ':' . $eNum] = ['id' => $epId, 'ext' => $ext];
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            return [];
        }
    }

    if ($result) {
        xtream_cache_set($cacheKey, $result, 21600);
    }
    return $result;
}

/**
 * Resolve o redirect 302 da API RedeMuvi/Xtream para a URL assinada da CDN no servidor,
 * evitando expor usuário/senha ao navegador e respeitando o cache de 30min (rate limit).
 */
function xtream_resolve_signed_url(string $rawUrl, string $type, int $streamId, string $ext): string
{
    if ($rawUrl === '' || !function_exists('curl_init')) return $rawUrl;
    $cacheKey = 'play_' . $type . '_' . $streamId . '_' . $ext;
    $cached = xtream_cache_get($cacheKey, 1800);
    if (is_array($cached) && !empty($cached['url']) && filter_var($cached['url'], FILTER_VALIDATE_URL)) {
        return (string)$cached['url'];
    }

    $siteOrigin = rtrim(site_url('/'), '/');
    $ch = curl_init($rawUrl);
    $loc = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => [
            'User-Agent: PipocaMax-Player/1.1',
            'Origin: ' . $siteOrigin,
            'Referer: ' . $siteOrigin . '/',
        ],
        CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$loc): int {
            if (preg_match('/^location:\s*(\S+)/i', trim($line), $m)) {
                $loc = $m[1];
            }
            return strlen($line);
        },
        // Para imediatamente se o provedor responder 200 (stream direto) sem baixar vídeo no PHP
        CURLOPT_WRITEFUNCTION => static fn($ch, $chunk): int => 0,
    ]);
    curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($loc === '') $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);

    if ($status >= 300 && $status < 400 && $loc !== '' && preg_match('~^https?://~i', $loc)) {
        $ttl = 1800;
        $q = @parse_url($loc, PHP_URL_QUERY);
        if (is_string($q)) {
            parse_str($q, $qp);
            if (!empty($qp['exp']) && is_numeric($qp['exp'])) {
                $ttl = min(1800, max(60, (int)$qp['exp'] - time() - 600));
            }
        }
        xtream_cache_set($cacheKey, ['url' => $loc], $ttl);
        return $loc;
    }

    return $rawUrl;
}

function xtream_player(array $content, ?int $episodeId = null): ?array
{
    if (setting('xtream_on', '0') !== '1') return null;
    $cid = (int)($content['content_id'] ?? ($content['id'] ?? 0));
    if ($cid <= 0) return null;

    $map = xtream_mapping();
    $hasMatch = $episodeId
        ? (!empty($map['e:' . $episodeId]['id']) || !empty($map['s:' . $cid]['id']))
        : !empty($map['m:' . $cid]['id']);
    if (!$hasMatch) return null;

    return [
        'id' => -200,
        'name' => setting('xtream_player_name') ?: 'Player PipocaMax',
        'kind' => 'videojs',
        'audio' => (string)setting('xtream_player_audio', ''),
        'quality' => (string)setting('xtream_player_quality', ''),
        'url' => site_url(url('api.php')) . '?action=xtream_src&c=' . $cid . ($episodeId ? '&e=' . $episodeId : ''),
        'resolve' => 1,
        'test' => false,
    ];
}

function xtream_resolve_stream(int $contentId, int $episodeId = 0): string
{
    if (setting('xtream_on', '0') !== '1') return '';
    $map = xtream_mapping();

    if ($episodeId <= 0) {
        $entry = $map['m:' . $contentId] ?? null;
        if (!is_array($entry) || empty($entry['id'])) return '';
        $sid = (int)$entry['id'];
        $ext = (string)($entry['ext'] ?? 'mp4');
        $raw = xtream_stream_url('movie', $sid, $ext);
        return xtream_resolve_signed_url($raw, 'movie', $sid, $ext);
    }

    $entry = $map['e:' . $episodeId] ?? null;
    if (is_array($entry) && !empty($entry['id'])) {
        $sid = (int)$entry['id'];
        $ext = (string)($entry['ext'] ?? 'mp4');
        $raw = xtream_stream_url('series', $sid, $ext);
        return xtream_resolve_signed_url($raw, 'series', $sid, $ext);
    }

    $seriesEntry = $map['s:' . $contentId] ?? null;
    if (!is_array($seriesEntry) || empty($seriesEntry['id'])) return '';

    $ep = q_one(
        'SELECT e.episode_number, s.season_number, c.tmdb_id
         FROM episodes e
         JOIN seasons s ON s.id = e.season_id
         JOIN contents c ON c.id = e.content_id
         WHERE e.id = ? AND e.content_id = ?',
        [$episodeId, $contentId]
    );
    if (!$ep) return '';

    $tmdbId = (int)($seriesEntry['tmdb'] ?? $ep['tmdb_id'] ?? 0);
    $epMap = xtream_series_episodes_map($contentId, (int)$seriesEntry['id'], $tmdbId);
    $hit = $epMap[(int)$ep['season_number'] . ':' . (int)$ep['episode_number']] ?? null;
    if (!is_array($hit) || empty($hit['id'])) return '';

    $epStreamId = (int)$hit['id'];
    $ext = (string)($hit['ext'] ?? 'mp4');
    $raw = xtream_stream_url('series', $epStreamId, $ext);
    return xtream_resolve_signed_url($raw, 'series', $epStreamId, $ext);
}
