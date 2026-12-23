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

/** Verifica com segurança SSRF uma URL pública de canal/serviço (sem baixar mídia). */
function status_probe_url(string $url, int $timeout = 4): array
{
    $url = trim($url);
    $p = @parse_url($url);
    if (!$p || empty($p['scheme']) || empty($p['host'])) {
        return ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => 'URL inválida'];
    }
    $scheme = strtolower($p['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => 'Protocolo não suportado'];
    }
    $host = strtolower(trim($p['host'], '[]'));
    if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => 'Host local bloqueado'];
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (@gethostbynamel($host) ?: []);
    if (!$ips) {
        return ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => 'Falha de DNS'];
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => 'IP privado bloqueado'];
        }
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0, 'ms' => 0, 'error' => 'cURL indisponível'];
    }

    $t0 = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
        CURLOPT_HTTPHEADER => ['User-Agent: PipocaMax-HealthCheck/1.0'],
        CURLOPT_WRITEFUNCTION => static fn($c, $chunk): int => 0,
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    $ms = (int)round((microtime(true) - $t0) * 1000);

    // CURLE_WRITE_ERROR (23) com HTTP 2xx/3xx significa que respondeu headers OK e abortamos o stream de vídeo de propósito
    $ok = ($code >= 200 && $code < 400);
    if (!$ok && $err === '' && $code >= 400) $err = 'HTTP ' . $code;
    if ($errno === 23 && $ok) $err = '';
    return ['ok' => $ok, 'code' => $code, 'ms' => $ms, 'error' => $err];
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
        $state = $res['ok'] ? 'online' : ($res['code'] === 403 || $res['code'] === 429 ? 'degraded' : 'offline');
        if ($state === 'online') {
            $online++;
            if ($res['ms'] > 0) { $latSum += $res['ms']; $latCount++; }
        } elseif ($state === 'degraded') {
            $degraded++;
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

/** Diagnóstico completo disparado pelo administrador (TV + Banco + Xtream + TMDB). */
function status_run_deep_check(): array
{
    $tv = status_probe_tv_channels(true, 48);

    $xtreamStatus = null;
    if (setting('xtream_on', '0') === '1' && trim((string)setting('xtream_server')) !== '' && function_exists('xtream_test_connection')) {
        $t0 = microtime(true);
        try {
            $info = xtream_test_connection();
            $xtreamStatus = ['ok' => true, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'msg' => 'Conectado (' . ($info['status'] ?? 'Active') . ')'];
        } catch (Throwable $e) {
            $xtreamStatus = ['ok' => false, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'msg' => $e->getMessage()];
        }
    }

    $tmdbStatus = null;
    if (tmdb_configured() && function_exists('tmdb_request')) {
        $t0 = microtime(true);
        try {
            tmdb_request('configuration');
            $tmdbStatus = ['ok' => true, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'msg' => 'API TMDB respondendo'];
        } catch (Throwable $e) {
            $tmdbStatus = ['ok' => false, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'msg' => $e->getMessage()];
        }
    }

    $deep = [
        'checked_at' => time(),
        'xtream' => $xtreamStatus,
        'tmdb' => $tmdbStatus,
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
            $state = $p['state'] ?? 'online';
            if ($state === 'online' && $reps >= 2) $state = 'degraded';
            if ($state === 'online') {
                $tvOnline++;
                if (!empty($p['ms'])) { $latSum += (int)$p['ms']; $latN++; }
            } elseif ($state === 'degraded') {
                $tvDegraded++;
            } else {
                $tvOffline++;
            }
        } else {
            // Ainda não testado via cURL: considera online salvo se tiver múltiplos reportes abertos
            $state = $reps >= 2 ? 'degraded' : 'online';
            if ($state === 'online') $tvOnline++; else $tvDegraded++;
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

    // Determina estado automático de cada componente
    $siteAuto = !$dbOk ? 'outage' : ($maintOn ? 'maintenance' : ($logHealth['count_1h'] >= 10 ? 'degraded' : 'operational'));
    if ($tvActive === 0) {
        $tvAuto = 'operational';
    } elseif ($tvChecked > 0 && $tvOffline === $tvActive) {
        $tvAuto = 'outage';
    } elseif ($tvOffline > 0 || $tvDegraded > 0 || !empty($tvSourceErrors) || array_sum($chReports) >= 3) {
        $tvAuto = 'degraded';
    } else {
        $tvAuto = 'operational';
    }

    $xtreamOn = setting('xtream_on', '0') === '1';
    $xtreamCount = function_exists('xtream_mapping') ? count(xtream_mapping()) : 0;
    $apiPlayersOn = (function_exists('api_has_movie_players') && api_has_movie_players()) || (function_exists('api_has_episode_players') && api_has_episode_players());
    $maintPlayers = function_exists('player_maint_map') ? player_maint_map() : [];
    $maintPlayersCount = count($maintPlayers['movie'] ?? []) + count($maintPlayers['episode'] ?? []);
    $xtreamProbeFailed = isset($deep['xtream']['ok']) && $deep['xtream']['ok'] === false;
    $playersAuto = ($xtreamProbeFailed && !$apiPlayersOn) ? 'outage'
        : (($xtreamProbeFailed || $openPlayerReports24h >= 5 || $maintPlayersCount > 0) ? 'degraded' : 'operational');

    $tmdbOk = tmdb_configured();
    $tmdbProbeFailed = isset($deep['tmdb']['ok']) && $deep['tmdb']['ok'] === false;
    $tmdbAuto = $tmdbProbeFailed ? 'degraded' : 'operational';

    $commAuto = $dbOk ? 'operational' : 'outage';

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
            'summary' => $maintOn ? 'Site em manutenção programada' : number_format((int)($counts['movies'] ?? 0) + (int)($counts['series'] ?? 0) + (int)($counts['animes'] ?? 0), 0, ',', '.') . ' títulos disponíveis no catálogo',
            'latency_ms' => $dbMs,
        ],
        [
            'key' => 'tv',
            'name' => 'TV Online (Canais ao Vivo)',
            'group' => 'Player & Mídia',
            'status' => $pickStatus('tv', $tvAuto),
            'override' => $overrides['tv'] ?? 'auto',
            'summary' => $tvActive === 0 ? 'Nenhum canal ativo no momento' : "$tvOnline/$tvActive canais online" . ($tvOffline > 0 ? " • $tvOffline offline" : ''),
            'latency_ms' => $latN > 0 ? (int)round($latSum / $latN) : $dbMs,
        ],
        [
            'key' => 'players',
            'name' => 'Servidores de Vídeo & Players',
            'group' => 'Player & Mídia',
            'status' => $pickStatus('players', $playersAuto),
            'override' => $overrides['players'] ?? 'auto',
            'summary' => ($xtreamOn ? "Player Próprio ($xtreamCount vinculados)" : 'Player Padrão') . ($apiPlayersOn ? ' • APIs externas ativas' : '') . ($maintPlayersCount ? " • $maintPlayersCount em manutenção" : ''),
            'latency_ms' => (int)($deep['xtream']['ms'] ?? $dbMs),
        ],
        [
            'key' => 'tmdb',
            'name' => 'Motor de Catálogo (TMDB)',
            'group' => 'API & Catálogo',
            'status' => $pickStatus('tmdb', $tmdbAuto),
            'override' => $overrides['tmdb'] ?? 'auto',
            'summary' => $tmdbOk ? ($tmdbProbeFailed ? 'Falha na consulta ao TMDB' : 'Capas e sinopses sincronizadas') : 'Integração TMDB opcional',
            'latency_ms' => (int)($deep['tmdb']['ms'] ?? $dbMs),
        ],
        [
            'key' => 'community',
            'name' => 'Contas, Pedidos & Comentários',
            'group' => 'Aplicação Web',
            'status' => $pickStatus('community', $commAuto),
            'override' => $overrides['community'] ?? 'auto',
            'summary' => 'Login, Minha Lista' . (function_exists('comments_enabled') && comments_enabled() ? ', Comentários' : '') . ' e Notificações',
            'latency_ms' => $dbMs,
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
    if ($tvOffline > 0) $alerts[] = ['lvl' => 'bad', 'msg' => "$tvOffline canal(is) da TV Online falharam na verificação automática.", 'href' => 'admin/canais.php'];
    if ($tvDegraded > 0) $alerts[] = ['lvl' => 'warn', 'msg' => "$tvDegraded canal(is) da TV Online estão instáveis ou com múltiplos reportes.", 'href' => 'admin/canais.php'];
    if ($tvSourceErrors) $alerts[] = ['lvl' => 'bad', 'msg' => count($tvSourceErrors) . ' lista(s) M3U/IPTV apresentaram erro na última importação.', 'href' => 'admin/canais.php#listas'];
    if ($xtreamProbeFailed) $alerts[] = ['lvl' => 'bad', 'msg' => 'Falha no servidor Xtream: ' . ($deep['xtream']['msg'] ?? 'erro de conexão'), 'href' => 'admin/videojs.php'];
    if ($openPlayerReports24h >= 3) $alerts[] = ['lvl' => 'warn', 'msg' => "$openPlayerReports24h reporte(s) de player aberto(s) nas últimas 24h.", 'href' => 'admin/reportes.php'];
    if ($logHealth['count_1h'] >= 3) $alerts[] = ['lvl' => 'warn', 'msg' => $logHealth['count_1h'] . ' erro(s) registrado(s) no log PHP na última hora.', 'href' => 'admin/status.php#logs'];

    $okHist = count(array_filter($history, fn($h) => ($h['s'] ?? '') === 'operational'));
    $uptimePct = $history ? round(($okHist / count($history)) * 100, 1) : 100.0;

    return [
        'overall' => $overall,
        'meta' => status_meta_map()[$overall],
        'note' => trim((string)setting('status_note', '')),
        'uptime_pct' => $uptimePct,
        'online_services' => $onlineServices,
        'total_services' => count($services),
        'checked_at' => (int)($tvProbe['checked_at'] ?? time()),
        'checked_time' => date('H:i:s'),
        'checked_ago' => status_time_ago((int)($tvProbe['checked_at'] ?? time())),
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
