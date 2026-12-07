<?php
/**
 * Verificador de links e players quebrados (filmes, séries, animes e TV).
 */

/**
 * Testa uma URL de player ou canal de TV sem baixar arquivos grandes.
 * Retorna ['status' => 'ok'|'warn'|'broken', 'code' => int, 'msg' => string, 'ms' => int].
 */
function linkcheck_probe(string $url, string $kind = 'embed'): array
{
    $url = trim($url);
    $host = parse_url($url, PHP_URL_HOST);
    if (!preg_match('#^https?://#i', $url) || !$host) {
        return ['status' => 'broken', 'code' => 0, 'msg' => 'URL inválida', 'ms' => 0];
    }

    if (!function_exists('curl_init')) {
        return linkcheck_probe_fallback($url);
    }

    $t0 = microtime(true);
    // Para MP4/Video.js tenta HEAD leve primeiro; para embed/HLS faz GET parcial para inspecionar o início da resposta
    $useHead = in_array($kind, ['video', 'videojs'], true);
    $r = linkcheck_curl($url, $useHead);

    if ($useHead && in_array($r['code'], [0, 403, 405, 501], true)) {
        $r = linkcheck_curl($url, false);
    }

    $ms = (int)round((microtime(true) - $t0) * 1000);
    $code = $r['code'];

    if ($code === 0) {
        $err = $r['error'] !== '' ? $r['error'] : 'Sem resposta do servidor';
        if (stripos($err, 'timed out') !== false || stripos($err, 'timeout') !== false) {
            $err = 'Tempo esgotado ao conectar';
        } elseif (stripos($err, 'Could not resolve') !== false) {
            $err = 'Domínio não encontrado (DNS)';
        }
        return ['status' => 'broken', 'code' => 0, 'msg' => mb_strimwidth($err, 0, 150, '…'), 'ms' => $ms];
    }

    if ($code >= 200 && $code < 300) {
        $body = $r['body'];
        $ct = strtolower($r['content_type']);
        if ($kind === 'hls' && $body !== '') {
            $trim = ltrim($body);
            if (stripos($trim, '#EXTM3U') === false && str_contains($ct, 'text/html')) {
                return ['status' => 'broken', 'code' => $code, 'msg' => 'Retornou HTML em vez de playlist .m3u8', 'ms' => $ms];
            }
        }
        if ($kind === 'embed') {
            $xfo = strtolower((string)($r['xfo'] ?? ''));
            if ($xfo === 'deny' || $xfo === 'sameorigin') {
                return ['status' => 'broken', 'code' => $code, 'msg' => "Bloqueado em iframe (X-Frame-Options: {$r['xfo']})", 'ms' => $ms];
            }
            $csp = strtolower((string)($r['csp'] ?? ''));
            if ($csp !== '' && preg_match('/frame-ancestors\s+([^;]+)/i', $csp, $cm)) {
                $fa = trim($cm[1]);
                if ($fa === "'none'" || $fa === "'self'") {
                    return ['status' => 'broken', 'code' => $code, 'msg' => "Bloqueado em iframe (CSP frame-ancestors {$fa})", 'ms' => $ms];
                }
            }
            if ($body !== '' && preg_match('/<(title|h1)[^>]*>[^<]*(404|not found|removed|deleted|unavailable)[^<]*<\/(title|h1)>/i', $body)) {
                return ['status' => 'broken', 'code' => $code, 'msg' => 'Página indica vídeo removido/indisponível', 'ms' => $ms];
            }
            if ($body !== '' && preg_match('/(Just a moment\.\.\.|Valida[çc][ãa]o segura|challenges\.cloudflare\.com|cf-turnstile)/i', $body)) {
                return ['status' => 'warn', 'code' => $code, 'msg' => 'Desafio Cloudflare no embed (pode pedir verificação/falhar em iframe)', 'ms' => $ms];
            }
        }
        return ['status' => 'ok', 'code' => $code, 'msg' => "Online (HTTP {$code} • {$ms} ms)", 'ms' => $ms];
    }

    if ($code >= 300 && $code < 400) {
        return ['status' => 'warn', 'code' => $code, 'msg' => "Redirecionamento sem destino final (HTTP {$code})", 'ms' => $ms];
    }

    if (in_array($code, [401, 403, 405, 429], true)) {
        return ['status' => 'warn', 'code' => $code, 'msg' => "Protegido/bloqueado por anti-bot (HTTP {$code})", 'ms' => $ms];
    }

    return ['status' => 'broken', 'code' => $code, 'msg' => "Offline (HTTP {$code})", 'ms' => $ms];
}

function linkcheck_curl(string $url, bool $headOnly): array
{
    $body = '';
    $xfo = '';
    $csp = '';
    $maxBytes = 16384;
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
        CURLOPT_NOBODY => $headOnly,
        CURLOPT_HEADER => false,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$xfo, &$csp): int {
            $len = strlen($line);
            if (stripos($line, 'x-frame-options:') === 0) {
                $xfo = trim(substr($line, 16));
            } elseif (stripos($line, 'content-security-policy:') === 0) {
                $csp = trim(substr($line, 24));
            }
            return $len;
        },
    ];
    if (!$headOnly) {
        $opts[CURLOPT_HTTPHEADER] = ['Range: bytes=0-8191'];
        $opts[CURLOPT_WRITEFUNCTION] = static function ($ch, $chunk) use (&$body, $maxBytes): int {
            $len = strlen($chunk);
            if (strlen($body) < $maxBytes) {
                $body .= substr($chunk, 0, $maxBytes - strlen($body));
            }
            // Retorna tamanho menor que o recebido para encerrar a leitura assim que bater o limite
            return strlen($body) >= $maxBytes ? 0 : $len;
        };
    }
    curl_setopt_array($ch, $opts);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err = curl_error($ch);
    curl_close($ch);

    // Se interrompemos o download propositalmente ao atingir 16 KB, o código HTTP já veio válido
    if ($code > 0 && str_contains($err, 'Failed writing body')) {
        $err = '';
    }
    return ['code' => $code, 'content_type' => $ct, 'body' => $body, 'xfo' => $xfo, 'csp' => $csp, 'error' => $err];
}

function linkcheck_probe_fallback(string $url): array
{
    $t0 = microtime(true);
    $ctx = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => 8, 'ignore_errors' => true, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
    $headers = @get_headers($url, false, $ctx);
    $ms = (int)round((microtime(true) - $t0) * 1000);
    if (!$headers || !isset($headers[0])) {
        return ['status' => 'broken', 'code' => 0, 'msg' => 'Sem resposta do servidor', 'ms' => $ms];
    }
    $code = 0;
    foreach ($headers as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$h, $m)) {
            $code = (int)$m[1];
        }
    }
    if ($code >= 200 && $code < 300) return ['status' => 'ok', 'code' => $code, 'msg' => "Online (HTTP {$code} • {$ms} ms)", 'ms' => $ms];
    if (in_array($code, [401, 403, 405, 429], true)) return ['status' => 'warn', 'code' => $code, 'msg' => "Protegido/bloqueado (HTTP {$code})", 'ms' => $ms];
    return ['status' => 'broken', 'code' => $code, 'msg' => $code ? "Offline (HTTP {$code})" : 'Sem resposta', 'ms' => $ms];
}

function linkcheck_save(string $target, int $id, array $res): void
{
    $tbl = $target === 'channel' ? 'channels' : 'players';
    $status = in_array($res['status'], ['ok', 'warn', 'broken'], true) ? $res['status'] : 'broken';
    q(
        "UPDATE {$tbl} SET check_status = ?, check_code = ?, check_msg = ?, checked_at = NOW() WHERE id = ?",
        [$status, (int)$res['code'], mb_substr((string)$res['msg'], 0, 160), $id]
    );
}

function linkcheck_counts(): array
{
    $p = q_one("SELECT
        COUNT(*) AS total,
        SUM(check_status IS NULL) AS unchecked,
        SUM(check_status = 'ok') AS ok_cnt,
        SUM(check_status = 'warn') AS warn_cnt,
        SUM(check_status = 'broken') AS broken_cnt
        FROM players") ?: [];
    $c = q_one("SELECT
        COUNT(*) AS total,
        SUM(check_status IS NULL) AS unchecked,
        SUM(check_status = 'ok') AS ok_cnt,
        SUM(check_status = 'warn') AS warn_cnt,
        SUM(check_status = 'broken') AS broken_cnt
        FROM channels") ?: [];

    return [
        'total' => (int)($p['total'] ?? 0) + (int)($c['total'] ?? 0),
        'unchecked' => (int)($p['unchecked'] ?? 0) + (int)($c['unchecked'] ?? 0),
        'ok' => (int)($p['ok_cnt'] ?? 0) + (int)($c['ok_cnt'] ?? 0),
        'warn' => (int)($p['warn_cnt'] ?? 0) + (int)($c['warn_cnt'] ?? 0),
        'broken' => (int)($p['broken_cnt'] ?? 0) + (int)($c['broken_cnt'] ?? 0),
        'players_total' => (int)($p['total'] ?? 0),
        'channels_total' => (int)($c['total'] ?? 0),
    ];
}

function linkcheck_broken_count(): int
{
    try {
        return (int)q_val("SELECT (SELECT COUNT(*) FROM players WHERE check_status = 'broken') + (SELECT COUNT(*) FROM channels WHERE check_status = 'broken')");
    } catch (Throwable $e) {
        return 0;
    }
}

function linkcheck_queue_items(string $scope = 'all', int $limit = 500): array
{
    $limit = max(1, min(1000, $limit));
    $items = [];
    $onlyPending = $scope === 'pending';

    if ($scope !== 'channels') {
        $where = $onlyPending ? "WHERE (p.check_status IS NULL OR p.check_status IN ('broken', 'warn'))" : '';
        $rows = q_all(
            "SELECT p.id, p.name, p.url, p.kind, p.content_id, p.episode_id,
                    COALESCE(c1.title, c2.title) AS title,
                    s.season_number, e.episode_number
             FROM players p
             LEFT JOIN contents c1 ON c1.id = p.content_id
             LEFT JOIN episodes e ON e.id = p.episode_id
             LEFT JOIN seasons s ON s.id = e.season_id
             LEFT JOIN contents c2 ON c2.id = e.content_id
             {$where}
             ORDER BY p.checked_at IS NOT NULL, p.checked_at ASC, p.id DESC
             LIMIT {$limit}"
        );
        foreach ($rows as $r) {
            $ep = $r['episode_number'] ? ' T' . (int)$r['season_number'] . ':E' . (int)$r['episode_number'] : '';
            $items[] = [
                'target' => 'player',
                'id' => (int)$r['id'],
                'label' => ($r['title'] ?: 'Título') . $ep . ' — ' . $r['name'],
                'url' => $r['url'],
                'kind' => $r['kind'],
            ];
        }
    }

    if ($scope !== 'players' && count($items) < $limit) {
        $rem = $limit - count($items);
        $where = $onlyPending ? "WHERE (check_status IS NULL OR check_status IN ('broken', 'warn'))" : '';
        $rows = q_all(
            "SELECT id, name, url, kind FROM channels {$where} ORDER BY checked_at IS NOT NULL, checked_at ASC, id DESC LIMIT {$rem}"
        );
        foreach ($rows as $r) {
            $items[] = [
                'target' => 'channel',
                'id' => (int)$r['id'],
                'label' => 'TV: ' . $r['name'],
                'url' => $r['url'],
                'kind' => $r['kind'],
            ];
        }
    }

    return $items;
}

function linkcheck_api_templates_sample(): array
{
    $out = [];
    $mSample = q_one("SELECT id, slug, tmdb_id, imdb_id, title FROM contents WHERE status = 'published' AND type = 'movie' AND (tmdb_id IS NOT NULL OR imdb_id IS NOT NULL) ORDER BY updated_at DESC LIMIT 1")
        ?: ['id' => 1, 'slug' => 'clube-da-luta', 'tmdb_id' => 550, 'imdb_id' => 'tt0137523', 'title' => 'Exemplo (TMDB 550)'];
    foreach (api_players_movie($mSample) as $p) {
        $out[] = ['scope' => 'Filme (' . $mSample['title'] . ')', 'name' => $p['name'], 'url' => $p['url'], 'kind' => $p['kind']];
    }
    $eSample = q_one("SELECT c.id, c.slug, c.tmdb_id, c.imdb_id, c.title, s.season_number, e.episode_number
        FROM episodes e JOIN seasons s ON s.id = e.season_id JOIN contents c ON c.id = e.content_id
        WHERE c.status = 'published' AND (c.tmdb_id IS NOT NULL OR c.imdb_id IS NOT NULL)
        ORDER BY c.updated_at DESC, s.season_number ASC, e.episode_number ASC LIMIT 1")
        ?: ['id' => 1, 'slug' => 'breaking-bad', 'tmdb_id' => 1396, 'imdb_id' => 'tt0903747', 'title' => 'Exemplo (TMDB 1396)', 'season_number' => 1, 'episode_number' => 1];
    foreach (api_players_episode($eSample, (int)$eSample['season_number'], (int)$eSample['episode_number']) as $p) {
        $out[] = ['scope' => 'Série (' . $eSample['title'] . ' T' . (int)$eSample['season_number'] . ':E' . (int)$eSample['episode_number'] . ')', 'name' => $p['name'], 'url' => $p['url'], 'kind' => $p['kind']];
    }
    return $out;
}

function linkcheck_pill(?string $status, ?int $code = null, ?string $msg = null): string
{
    $titleAttr = $msg ? ' title="' . e($msg) . '"' : '';
    switch ($status) {
        case 'ok':
            return '<span class="pill pill-ok"' . $titleAttr . '>Online' . ($code ? ' (' . (int)$code . ')' : '') . '</span>';
        case 'warn':
            return '<span class="pill pill-warn"' . $titleAttr . '>Atenção' . ($code ? ' (' . (int)$code . ')' : '') . '</span>';
        case 'broken':
            return '<span class="pill pill-red"' . $titleAttr . '>Quebrado' . ($code ? ' (' . (int)$code . ')' : '') . '</span>';
        default:
            return '<span class="pill"' . $titleAttr . '>Não testado</span>';
    }
}
