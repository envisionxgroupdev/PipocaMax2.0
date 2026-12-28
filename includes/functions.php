<?php
/**
 * Funções utilitárias do Pipoca Max.
 */

$GLOBALS['PM_SETTINGS'] = [];

function load_settings(): void
{
    $rows = q_all('SELECT `key`, `value` FROM settings');
    foreach ($rows as $r) {
        $GLOBALS['PM_SETTINGS'][$r['key']] = $r['value'];
    }
}

function setting(string $key, $default = '')
{
    return $GLOBALS['PM_SETTINGS'][$key] ?? $default;
}

function set_setting(string $key, $value): void
{
    q('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [$key, (string)$value]);
    $GLOBALS['PM_SETTINGS'][$key] = (string)$value;
}

function site_name(): string
{
    return setting('site_name', 'Pipoca Max') ?: 'Pipoca Max';
}

/** Escapa HTML */
function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

/** CSS do site direto na página: a tela aparece sem esperar outro arquivo */
function inline_css(string $path): string
{
    $file = PM_ROOT . '/assets/' . ltrim($path, '/');
    $css = is_file($file) ? (string)@file_get_contents($file) : '';
    if ($css === '' || strlen($css) > 80000) return '';
    $css = preg_replace('~/\*.*?\*/~s', '', $css);          // tira comentários
    $css = preg_replace('~\s*\n\s*~', "\n", $css);           // tira espaços extras
    return str_replace('</', '<\/', trim($css));
}

function asset(string $path): string
{
    $file = PM_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? filemtime($file) : PM_VERSION;
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function redirect(string $to): void
{
    if (!preg_match('#^https?://#', $to) && strpos($to, BASE_URL . '/') !== 0) {
        $to = url($to);
    }
    header('Location: ' . $to);
    exit;
}

/** Imagem: aceita caminho do TMDB (/abc.jpg) ou URL completa */
function img(?string $path, string $size = 'w342'): string
{
    if (!$path) {
        return asset('img/placeholder.svg');
    }
    if (preg_match('#^https?://#', $path)) {
        return $path;
    }
    if ($path[0] === '/') {
        return 'https://image.tmdb.org/t/p/' . $size . $path;
    }
    return url($path);
}

/** Aceita só links http(s). Com $allowPath, aceita também caminhos do TMDB (/abc.jpg) e locais. */
function clean_url(string $u, bool $allowPath = false): string
{
    $u = trim($u);
    if ($u === '') return '';
    if (preg_match('#^https?://[^\s<>"\']+$#i', $u)) return $u;
    if ($allowPath && preg_match('#^/?[A-Za-z0-9_\-./]+$#', $u) && strpos($u, '..') === false && !str_starts_with($u, '//')) return $u;
    return '';
}

/** Estilo de fundo responsivo: w780 no celular, w1280 no PC (em vez do tamanho original, que pesa megabytes) */
function bg_vars(?string $path): string
{
    if (!$path) return '';
    return "--bg-d:url('" . e(img($path, 'w1280')) . "');--bg-m:url('" . e(img($path, 'w780')) . "')";
}

/** srcset de pôster: o navegador escolhe o tamanho certo para a tela */
function poster_srcset(?string $path): string
{
    if (!$path || !str_starts_with($path, '/')) return '';
    return e(img($path, 'w185')) . ' 185w, ' . e(img($path, 'w342')) . ' 342w';
}

/* ---------- Cache de consultas (arquivos), renovado quando algo muda no painel ---------- */
function cache_dir(): string
{
    $d = PM_ROOT . '/includes/cache';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    return $d;
}

function cache_remember(string $key, int $ttl, callable $fn)
{
    $ver = setting('cache_ver', '1');
    $file = cache_dir() . '/' . md5($key . '|' . $ver) . '.cache';
    if (is_file($file) && filemtime($file) > time() - $ttl) {
        $data = @unserialize((string)file_get_contents($file), ['allowed_classes' => false]);
        if ($data !== false) return $data;
    }
    $data = $fn();
    @file_put_contents($file, serialize($data), LOCK_EX);
    return $data;
}

/** Invalida o cache (chamado ao salvar qualquer coisa no painel e nas importações) */
function cache_bump(): void
{
    set_setting('cache_ver', (string)time());
    // limpa arquivos velhos de vez em quando
    if (mt_rand(1, 20) === 1) {
        foreach (glob(cache_dir() . '/*.cache') ?: [] as $f) if (filemtime($f) < time() - 3600) @unlink($f);
    }
}

/** Imagem com endereço completo (para redes sociais e Google) */
function abs_img(?string $path, string $size = 'w780'): ?string
{
    if (!$path) return null;
    $u = img($path, $size);
    return preg_match('#^https?://#', $u) ? $u : site_url($u);
}

function type_label(string $type, bool $plural = false): string
{
    $map = [
        'movie' => ['Filme', 'Filmes'],
        'series' => ['Série', 'Séries'],
        'anime' => ['Anime', 'Animes'],
    ];
    return $map[$type][$plural ? 1 : 0] ?? $type;
}

function type_page(string $type): string
{
    return ['movie' => 'filmes.php', 'series' => 'series.php', 'anime' => 'animes.php'][$type] ?? 'index.php';
}

/** URLs amigáveis (/filme/123-nome) — exige mod_rewrite (Apache/LiteSpeed) */
function pretty_urls(): bool
{
    return setting('pretty_urls', '1') === '1';
}

/** Endereço único por tipo: "coringa"; se já existir, "coringa-2019"; depois "coringa-2019-2"… */
function unique_slug(string $title, string $type, $year = null, int $excludeId = 0): string
{
    $base = slugify($title);
    $tries = [$base];
    if ($year) $tries[] = $base . '-' . (int)$year;
    foreach ($tries as $t) {
        if (!q_val('SELECT 1 FROM contents WHERE slug = ? AND type = ? AND id <> ?', [$t, $type, $excludeId])) return $t;
    }
    $root = end($tries);
    for ($i = 2; $i < 500; $i++) {
        if (!q_val('SELECT 1 FROM contents WHERE slug = ? AND type = ? AND id <> ?', [$root . '-' . $i, $type, $excludeId])) return $root . '-' . $i;
    }
    return $root . '-' . substr(md5(uniqid('', true)), 0, 5);
}

function unique_channel_slug(string $name, int $excludeId = 0): string
{
    $base = slugify($name);
    if (!q_val('SELECT 1 FROM channels WHERE slug = ? AND id <> ?', [$base, $excludeId])) return $base;
    for ($i = 2; $i < 1000; $i++) {
        if (!q_val('SELECT 1 FROM channels WHERE slug = ? AND id <> ?', [$base . '-' . $i, $excludeId])) return $base . '-' . $i;
    }
    return $base . '-' . substr(md5(uniqid('', true)), 0, 5);
}

/** Endereço completo do site (https://seusite.com) */
function site_url(string $path = ''): string
{
    if (function_exists('domain_main') && ($main = domain_main()) !== '') {
        return domain_scheme() . '://' . $main . ($path === '' ? BASE_URL . '/' : $path);
    }
    $https = function_exists('domain_request_https')
        ? domain_request_https()
        : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (($_SERVER['SERVER_PORT'] ?? '') == 443));
    $rawHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    if (preg_match('/^([a-z0-9.-]+)(:\d{1,5})?$/', $rawHost, $hm) && !str_contains($hm[1], '..')) {
        $host = $hm[1] . ($hm[2] ?? '');
    } else {
        $host = 'localhost';
    }
    return ($https ? 'https' : 'http') . '://' . $host . ($path === '' ? BASE_URL . '/' : $path);
}

function content_url(array $c): string
{
    $slug = preg_replace('/[^a-z0-9-]/', '', (string)($c['slug'] ?? ''));
    if (pretty_urls() && $slug !== '') {
        $prefix = ['movie' => 'filme', 'series' => 'serie', 'anime' => 'anime'][$c['type'] ?? 'movie'] ?? 'filme';
        return url($prefix . '/' . $slug);
    }
    return url('titulo.php?id=' . (int)$c['id'] . ($slug !== '' ? '&t=' . $slug : ''));
}

function channel_url(array $ch): string
{
    if (pretty_urls() && !empty($ch['slug'])) {
        return url('canal/' . $ch['slug']);
    }
    return url('canal.php?id=' . (int)$ch['id']);
}

/** Páginas principais: page_url('filmes') -> /filmes ou /filmes.php */
function page_url(string $name, string $query = ''): string
{
    $u = pretty_urls() ? url($name) : url($name . '.php');
    return $u . ($query !== '' ? '?' . $query : '');
}

function slugify(string $text): string
{
    $text = trim($text);
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    if ($t === false || $t === '') {
        $t = $text;
    }
    $t = strtolower($t);
    $t = preg_replace('/[^a-z0-9]+/', '-', $t);
    $t = trim($t, '-');
    return $t !== '' ? $t : 'titulo';
}

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(bool $json = false, bool $log = true): void
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        if ($log) {
            pm_log_error('Token de segurança inválido (sessão expirada ou cookie bloqueado)');
        }
        http_response_code(419);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            exit(json_encode(['error' => 'Sessão expirada. Atualize a página.', 'csrf_expired' => true], JSON_UNESCAPED_UNICODE));
        }
        exit('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="background:#0b0b0b;color:#eee;font-family:sans-serif;padding:40px;text-align:center"><h2 style="color:#e50914">Sessão expirada</h2><p>Volte, atualize a página e tente salvar de novo.</p><p><a style="color:#e50914" href="javascript:history.back()">Voltar</a></p></body>');
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/* ---------- Mensagens flash ---------- */
function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function flashes(): string
{
    $out = '';
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $out .= '<div class="alert alert-' . e($f['type']) . '">' . e($f['msg']) . '</div>';
    }
    unset($_SESSION['flash']);
    return $out;
}

/* ---------- Entrada ---------- */
function in_str(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function in_int(string $key, int $default = 0): int
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_numeric($v) ? (int)$v : $default;
}

/* ---------- Paginação ---------- */
function paginate(int $total, int $perPage, int $page, string $baseUrl): string
{
    $pages = (int)ceil($total / max(1, $perPage));
    if ($pages <= 1) {
        return '';
    }
    $sep = strpos($baseUrl, '?') === false ? '?' : '&';
    $html = '<nav class="pagination">';
    $start = max(1, $page - 2);
    $end = min($pages, $page + 2);
    if ($page > 1) {
        $html .= '<a href="' . e($baseUrl . $sep . 'p=' . ($page - 1)) . '">‹</a>';
    }
    if ($start > 1) {
        $html .= '<a href="' . e($baseUrl . $sep . 'p=1') . '">1</a>' . ($start > 2 ? '<span>…</span>' : '');
    }
    for ($i = $start; $i <= $end; $i++) {
        $html .= $i === $page
            ? '<span class="current">' . $i . '</span>'
            : '<a href="' . e($baseUrl . $sep . 'p=' . $i) . '">' . $i . '</a>';
    }
    if ($end < $pages) {
        $html .= ($end < $pages - 1 ? '<span>…</span>' : '') . '<a href="' . e($baseUrl . $sep . 'p=' . $pages) . '">' . $pages . '</a>';
    }
    if ($page < $pages) {
        $html .= '<a href="' . e($baseUrl . $sep . 'p=' . ($page + 1)) . '">›</a>';
    }
    return $html . '</nav>';
}

/* ---------- Manutenção ---------- */
function check_maintenance(): void
{
    if (!function_exists('pm_is_crawler') || !pm_is_crawler()) {
        auto_maybe_run_on_visit();
    }
    if (setting('maintenance') === '1' && !is_admin()) {
        http_response_code(503);
        header('Retry-After: 3600');
        require PM_ROOT . '/manutencao.php';
        exit;
    }
}

/** Páginas públicas que exigem login quando a opção "exigir login" está ativa */
function check_require_login(): void
{
    if (setting('require_login') === '1' && !current_user()) {
        flash('info', 'Entre na sua conta para assistir.');
        redirect(page_url('login', 'voltar=' . urlencode($_SERVER['REQUEST_URI'] ?? '')));
    }
}

/* ---------- Players ---------- */
function player_kind_from_url(string $url): string
{
    $path = strtolower(parse_url($url, PHP_URL_PATH) ?? '');
    if (str_ends_with($path, '.m3u8')) {
        return 'hls';
    }
    if (preg_match('/\.(mp4|webm|ogg|mkv|mov)$/', $path)) {
        return 'video';
    }
    return 'embed';
}

/** Substitui variáveis de modelo de player */
function fill_player_template(string $tpl, array $vars): string
{
    $repl = [];
    foreach ($vars as $k => $v) {
        $repl['{' . $k . '}'] = (string)$v;
    }
    return strtr($tpl, $repl);
}

/** Lê modelos de player (uma linha por player: Nome|URL|Áudio|Qualidade) */
function parse_player_templates(string $text): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) === 1 && preg_match('#^https?://#i', $parts[0])) {
            $parts = ['Player ' . (count($out) + 1), $parts[0]]; // só o link: nome automático
        }
        if (count($parts) < 2 || $parts[1] === '') {
            continue;
        }
        $out[] = [
            'name' => $parts[0] ?: 'Player',
            'url' => $parts[1],
            'audio' => $parts[2] ?? '',
            'quality' => $parts[3] ?? '',
        ];
    }
    return $out;
}

/**
 * Players da API (gerados na hora a partir dos modelos de Configurações > API de players).
 * Não ficam gravados no banco: se a API mudar de endereço, basta trocar o modelo.
 */
function api_players(string $setting, array $vars): array
{
    $out = [];
    foreach (parse_player_templates((string)setting($setting)) as $i => $t) {
        // Pula o modelo se ele precisar de uma variável que o título não tem (ex.: sem IMDb)
        preg_match_all('/\{(\w+)\}/', $t['url'], $m);
        foreach ($m[1] as $var) {
            if (array_key_exists($var, $vars) && ($vars[$var] === null || $vars[$var] === '')) {
                continue 2;
            }
        }
        $u = fill_player_template($t['url'], $vars);
        $out[] = [
            'id' => -($i + 1),
            'name' => $t['name'],
            'url' => $u,
            'kind' => player_kind_from_url($u),
            'audio' => $t['audio'],
            'quality' => $t['quality'],
        ];
    }
    return $out;
}

/** Chave de um player da API na ordem (pelo nome; nomes repetidos ganham #2, #3...) */
function player_order_api_keys(string $kind): array
{
    $seen = []; $out = [];
    foreach (parse_player_templates((string)setting($kind === 'movie' ? 'movie_player_templates' : 'episode_player_templates')) as $t) {
        $base = 'api:' . mb_strtolower(trim($t['name']));
        $seen[$base] = ($seen[$base] ?? 0) + 1;
        $out[] = ['key' => $seen[$base] > 1 ? $base . '#' . $seen[$base] : $base, 'name' => $t['name']];
    }
    return $out;
}

/** Itens da ordem (para o painel): [key, nome, descrição], já na ordem salva */
function player_order_items(string $kind): array
{
    $items = [];
    $xtreamEnabled = setting('xtream_on', '0') === '1';
    $xtreamConfigured = $xtreamEnabled || trim((string)setting('xtream_server')) !== '';
    $vjsLabel = setting('xtream_player_name') ?: setting('vjs_api_name') ?: 'Player PipocaMax';
    $vjsDesc = $xtreamEnabled
        ? 'Player próprio (Xtream Code ativo • Video.js)'
        : ($xtreamConfigured ? 'Player próprio (Xtream Code desativado)' : 'Player próprio (configure em Player próprio)');
    $items['vjs'] = ['vjs', $vjsLabel, $vjsDesc];
    foreach (player_order_api_keys($kind) as $a) $items[$a['key']] = [$a['key'], $a['name'], 'API de players'];
    $items['manual'] = ['manual', 'Players cadastrados no título', 'Os que você adiciona em cada filme/episódio'];
    $saved = json_decode((string)setting('player_order_' . $kind, ''), true);
    $out = [];
    foreach (is_array($saved) ? $saved : [] as $k) if (isset($items[$k])) { $out[] = $items[$k]; unset($items[$k]); }
    return array_merge($out, array_values($items)); // novos entram no fim
}

/** Manutenção dos players gerados (player próprio e API): [kind][key] => ['on' => 0/1, 'msg' => ''] */
function player_maint_map(): array
{
    $m = json_decode((string)setting('player_maint', ''), true);
    return is_array($m) ? $m : [];
}

function player_maint_default_msg(): string
{
    return setting('player_maint_msg') ?: 'Este player está em manutenção. Escolha outro player ou volte mais tarde.';
}

/** Junta os players na ordem escolhida em Configurações › Ordem dos players */
function players_in_order(string $kind, ?array $vjs, array $api, array $manual): array
{
    $mm = player_maint_map()[$kind] ?? [];
    $tag = function (array $p, string $key) use ($mm) {
        if (!empty($mm[$key]['on'])) { $p['maint'] = 1; $p['maint_msg'] = (string)($mm[$key]['msg'] ?? ''); }
        return $p;
    };
    $groups = ['vjs' => $vjs ? [$tag($vjs, 'vjs')] : [], 'manual' => $manual];
    $keys = player_order_api_keys($kind);
    $byName = [];
    foreach ($keys as $k) $byName[mb_strtolower(trim($k['name']))][] = $k['key'];
    foreach ($api as $p) {
        $n = mb_strtolower(trim($p['name']));
        $key = !empty($byName[$n]) ? array_shift($byName[$n]) : 'api:' . $n . '#x' . count($groups);
        $groups[$key] = [$tag($p, $key)];
    }
    $saved = json_decode((string)setting('player_order_' . $kind, ''), true);
    $out = [];
    foreach (is_array($saved) ? $saved : [] as $k) if (isset($groups[$k])) { array_push($out, ...$groups[$k]); unset($groups[$k]); }
    // o que não está na ordem salva: padrão (próprio, API, cadastrados)
    if (isset($groups['vjs'])) { array_push($out, ...$groups['vjs']); unset($groups['vjs']); }
    $man = $groups['manual'] ?? []; unset($groups['manual']);
    foreach ($groups as $g) array_push($out, ...$g);
    array_push($out, ...$man);
    return $out;
}

function api_players_movie(array $c): array
{
    return api_players('movie_player_templates', [
        'tmdb_id' => $c['tmdb_id'] ?? '', 'imdb_id' => $c['imdb_id'] ?? '', 'id' => $c['id'] ?? '', 'slug' => $c['slug'] ?? '',
    ]);
}

function api_players_episode(array $c, int $season, int $episode): array
{
    return api_players('episode_player_templates', [
        'tmdb_id' => $c['tmdb_id'] ?? '', 'imdb_id' => $c['imdb_id'] ?? '', 'slug' => $c['slug'] ?? '',
        'temporada' => $season, 'episodio' => $episode,
        'temporada2' => str_pad((string)$season, 2, '0', STR_PAD_LEFT),
        'episodio2' => str_pad((string)$episode, 2, '0', STR_PAD_LEFT),
    ]);
}

function api_has_movie_players(): bool
{
    return (bool)parse_player_templates((string)setting('movie_player_templates'));
}

function api_has_episode_players(): bool
{
    return (bool)parse_player_templates((string)setting('episode_player_templates'));
}

/**
 * Player próprio ligado a uma API de vídeo (Painel › Player próprio).
 * Aparece em primeiro em todos os filmes/episódios quando ativado e com o link preenchido.
 */
function vjs_api_enabled(string $which): bool
{
    return setting('vjs_api_on', '1') === '1' && trim((string)setting($which === 'movie' ? 'vjs_api_movie' : 'vjs_api_episode')) !== '';
}

function vjs_api_vars(array $c, ?int $season = null, ?int $episode = null): array
{
    $v = ['tmdb_id' => $c['tmdb_id'] ?? '', 'imdb_id' => $c['imdb_id'] ?? '', 'id' => $c['content_id'] ?? ($c['id'] ?? ''), 'slug' => $c['slug'] ?? ''];
    if ($season !== null) {
        $v += ['temporada' => $season, 'episodio' => $episode, 'temporada2' => str_pad((string)$season, 2, '0', STR_PAD_LEFT), 'episodio2' => str_pad((string)$episode, 2, '0', STR_PAD_LEFT)];
    }
    return $v;
}

/** Monta o link da API para um filme/episódio (null se faltar algum dado, ex.: sem IMDb) */
function vjs_api_url(array $c, ?int $season = null, ?int $episode = null): ?string
{
    $tpl = trim((string)setting($season === null ? 'vjs_api_movie' : 'vjs_api_episode'));
    if ($tpl === '') return null;
    $vars = vjs_api_vars($c, $season, $episode);
    preg_match_all('/\{(\w+)\}/', $tpl, $m);
    foreach ($m[1] as $var) {
        if (array_key_exists($var, $vars) && ($vars[$var] === null || $vars[$var] === '')) return null;
    }
    $u = fill_player_template($tpl, $vars);
    return preg_match('~^https?://~i', $u) ? $u : null;
}

/** O player (primeiro da lista) — ou null */
function vjs_api_player(array $c, ?int $season = null, ?int $episode = null, ?int $episodeId = null): ?array
{
    if (function_exists('xtream_player') && ($xtreamPlayer = xtream_player($c, $episodeId))) return $xtreamPlayer;
    if (setting('vjs_api_on', '1') !== '1') return null;
    $hasCustomApi = trim((string)setting('vjs_api_movie')) !== '' || trim((string)setting('vjs_api_episode')) !== '';
    if (!$hasCustomApi) return null;
    $direct = vjs_api_enabled($season === null ? 'movie' : 'episode') ? vjs_api_url($c, $season, $episode) : null;
    if ($direct === null) {
        // ativado, mas sem vídeo para este título: aparece com uma mensagem em vez de sumir
        return ['id' => -100, 'name' => setting('vjs_api_name') ?: 'Player Pipoca', 'kind' => 'videojs', 'audio' => setting('vjs_api_audio') ?: '', 'quality' => '',
            'url' => '', 'unavail' => 1,
            'unavail_title' => setting('vjs_empty_title') ?: 'Em breve no ' . (setting('vjs_api_name') ?: 'Player Pipoca'),
            'unavail_msg' => setting('vjs_empty_msg') ?: 'Este título ainda não tem vídeo aqui. Escolha um dos outros players acima para assistir agora.'];
    }
    $json = setting('vjs_api_mode', 'direct') === 'json';
    $cid = (int)($c['content_id'] ?? ($c['id'] ?? 0));
    return [
        'id' => -100, 'name' => setting('vjs_api_name') ?: 'Player Pipoca', 'kind' => 'videojs', 'audio' => setting('vjs_api_audio') ?: '', 'quality' => '',
        'url' => $json ? site_url(url('api.php')) . '?action=vjs_src&c=' . $cid . ($episodeId ? '&e=' . $episodeId : '') : $direct,
        'resolve' => $json,
    ];
}

/** Pega o link do vídeo dentro da resposta JSON da API (ex.: "url", "data.file", "sources.0.file") */
function vjs_api_extract(string $body, string $field): ?string
{
    $body = trim($body);
    if (preg_match('~^https?://\S+$~i', $body)) return $body; // a API devolveu o link puro
    $j = json_decode($body, true);
    if (!is_array($j)) return null;
    $paths = $field !== '' ? [$field] : ['url', 'file', 'src', 'link', 'mp4', 'video', 'data.url', 'data.file', 'data.link', 'sources.0.file', 'sources.0.src', 'sources.0.url', 'result.url'];
    foreach ($paths as $path) {
        $v = $j;
        foreach (explode('.', $path) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) { $v = null; break; }
            $v = $v[$k];
        }
        if (is_string($v) && preg_match('~^https?://~i', trim($v))) return trim($v);
    }
    return null;
}

/** Players públicos (sem expor o que não precisa) para o front */
/** Opções do player próprio (Video.js) — Painel › Player próprio */
function vjs_defaults(): array
{
    return ['color' => '#e50914', 'skip' => 10, 'rates' => 1, 'resume' => 1, 'next' => 1, 'next_seconds' => 8, 'doubletap' => 1,
        'pip' => 1, 'autoplay' => 1, 'poster' => 1, 'wm_text' => '', 'wm_img' => '', 'wm_pos' => 'tr', 'wm_opacity' => 60, 'error_msg' => ''];
}
function vjs_config(): array
{
    $saved = json_decode((string)setting('vjs_config', ''), true);
    $c = array_merge(vjs_defaults(), is_array($saved) ? array_intersect_key($saved, vjs_defaults()) : []);
    $c['v'] = substr(md5(json_encode($c) . @filemtime(PM_ROOT . '/assets/js/pmplayer.js') . @filemtime(PM_ROOT . '/assets/css/pmplayer.css')), 0, 8);
    return $c;
}

function players_for_front(array $players): array
{
    $admin = is_admin();
    $players = array_filter($players, fn($p) => !empty($p['unavail']) || clean_url((string)$p['url']) !== '');
    return array_values(array_map(function ($p) use ($admin) {
        $out = [
            'id' => (int)$p['id'],
            'name' => $p['name'],
            'url' => $p['url'],
            'kind' => $p['kind'],
            'audio' => $p['audio'],
            'quality' => $p['quality'],
        ] + (!empty($p['resolve']) ? ['resolve' => 1] : []) + (!empty($p['test']) ? ['test' => 1] : []);
        if (!empty($p['unavail']) && empty($p['maint'])) {
            $out['url'] = ''; $out['maint'] = 1; $out['soon'] = 1; $out['msg'] = (string)$p['unavail_msg']; $out['title'] = (string)($p['unavail_title'] ?? '');
            return $out;
        }
        if (!empty($p['maint'])) {
            if ($admin && empty($p['unavail'])) {
                $out['maint'] = 'admin'; // o admin continua vendo e testando
            } else {
                // visitante: não recebe o link, só a mensagem
                $out = ['id' => (int)$p['id'], 'name' => $p['name'], 'url' => '', 'kind' => $p['kind'], 'audio' => $p['audio'], 'quality' => $p['quality'],
                    'maint' => 1, 'msg' => trim((string)($p['maint_msg'] ?? '')) ?: player_maint_default_msg()];
            }
        }
        return $out;
    }, $players));
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function time_ago(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $diff = time() - strtotime($dt);
    if ($diff < 60) return 'agora';
    if ($diff < 3600) return floor($diff / 60) . ' min atrás';
    if ($diff < 86400) return floor($diff / 3600) . ' h atrás';
    if ($diff < 2592000) return floor($diff / 86400) . ' dias atrás';
    return date('d/m/Y', strtotime($dt));
}

function format_runtime(?int $min): string
{
    if (!$min) return '';
    $h = intdiv($min, 60);
    $m = $min % 60;
    return $h ? ($h . 'h ' . ($m ? $m . 'min' : '')) : $m . 'min';
}

/** Card de título usado nas fileiras e grades */
function render_card(array $c, bool $defer = false): string
{
    $badge = '';
    if (!empty($c['is_release'])) {
        $badge = '<span class="card-badge">Lançamento</span>';
    }
    $rating = $c['rating'] ? '<span class="card-rating">★ ' . e(number_format((float)$c['rating'], 1)) . '</span>' : '';
    return '<a class="card" href="' . e(content_url($c)) . '" title="' . e($c['title']) . '">'
        . '<div class="card-img">' . card_img($c, $defer) . $badge
        . '<div class="card-hover"><span class="play-ico"></span></div></div>'
        . '<div class="card-info"><h3>' . e($c['title']) . '</h3><p>' . e(type_label($c['type'])) . ($c['year'] ? ' • ' . (int)$c['year'] : '') . $rating . '</p></div>'
        . '</a>';
}

/** Imagem do cartão. $defer = só carrega quando a pessoa rolar a fileira */
function card_img(array $c, bool $defer = false): string
{
    $src = e(img($c['poster'], 'w342'));
    $ss = poster_srcset($c['poster']);
    $sizes = '(max-width: 900px) 100px, 210px';
    $alt = e($c['title']);
    if ($defer) {
        return '<img class="lz" decoding="async" src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" data-src="' . $src . '"'
            . ($ss ? ' data-srcset="' . $ss . '" sizes="' . $sizes . '"' : '') . ' alt="' . $alt . '">';
    }
    return '<img loading="lazy" decoding="async" src="' . $src . '"' . ($ss ? ' srcset="' . $ss . '" sizes="' . $sizes . '"' : '') . ' alt="' . $alt . '">';
}

function render_row(string $title, array $items, ?string $more = null, string $id = ''): string
{
    if (!$items) {
        return '';
    }
    $html = '<section class="row"' . ($id ? ' id="' . e($id) . '"' : '') . '><div class="row-head"><h2>' . e($title) . '</h2>';
    if ($more) {
        $html .= '<a class="row-more" href="' . e($more) . '">Ver tudo ›</a>';
    }
    $html .= '</div><div class="row-wrap"><button class="row-nav prev" aria-label="Anterior">‹</button><div class="row-track">';
    foreach (array_values($items) as $i => $c) {
        $html .= render_card($c, $i >= 6);
    }
    $html .= '</div><button class="row-nav next" aria-label="Próximo">›</button></div></section>';
    return $html;
}

function render_channel_card(array $ch): string
{
    $logo = $ch['logo'] ? '<img loading="lazy" src="' . e(img($ch['logo'])) . '" alt="' . e($ch['name']) . '" onerror="this.outerHTML=\'<span class=ch-initial>' . e(mb_substr($ch['name'], 0, 2)) . '</span>\'">' : '<span class="ch-initial">' . e(mb_substr($ch['name'], 0, 2)) . '</span>';
    return '<a class="channel" href="' . e(channel_url($ch)) . '"><div class="channel-logo">' . $logo
        . '<span class="live-dot">AO VIVO</span></div><h3>' . e($ch['name']) . '</h3>'
        . ($ch['category'] ? '<p>' . e($ch['category']) . '</p>' : '') . '</a>';
}

/** Banner exclusivo Pipoca Max em formato de slide exibido abaixo dos players. */
function player_notice_slider(): string
{
    $icoShield = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4.8-3 8.2-7 9.5C8 19.2 5 15.8 5 11V6z"/><path d="M12 9v4"/><circle cx="12" cy="16" r=".6" fill="currentColor"/></svg>';
    $icoBolt = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="13 2 4 14 11 14 10 22 20 10 13 10 13 2"/></svg>';
    $icoHeart = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20.5s-7-4.4-9.2-8.4A5.4 5.4 0 0 1 12 6.4a5.4 5.4 0 0 1 9.2 5.7C19 16.1 12 20.5 12 20.5z"/></svg>';

    return '<div class="pm-notice-slider" data-notice-slider role="region" aria-label="Avisos importantes">'
        . '<div class="pm-notice-viewport">'
        . '<div class="pm-notice-track" data-notice-track>'
        . '<div class="pm-notice-slide is-crimson">'
        . '<span class="pm-notice-ico">' . $icoShield . '</span>'
        . '<div class="pm-notice-copy">'
        . '<strong>AVISO SOBRE ANÚNCIOS DE TERCEIROS</strong>'
        . '<p>Os players usam servidores externos e podem abrir propagandas ao clicar. Caso abra outra aba, basta fechá-la e seguir assistindo no <b>Pipoca Max</b>.</p>'
        . '</div>'
        . '</div>'
        . '<div class="pm-notice-slide is-cyan">'
        . '<span class="pm-notice-ico">' . $icoBolt . '</span>'
        . '<div class="pm-notice-copy">'
        . '<strong>PLAYER TRAVANDO OU BLOQUEADO?</strong>'
        . '<p>Algumas operadoras bloqueiam servidores de vídeo. Ative o DNS gratuito <b>1.1.1.1 (WARP)</b> para liberar na hora: <a href="https://one.one.one.one/" target="_blank" rel="noopener noreferrer">Baixar 1.1.1.1 ›</a></p>'
        . '</div>'
        . '</div>'
        . '<div class="pm-notice-slide is-gold">'
        . '<span class="pm-notice-ico">' . $icoHeart . '</span>'
        . '<div class="pm-notice-copy">'
        . '<strong>CURTIU O PIPOCA MAX?</strong>'
        . '<p>Todo o catálogo é gratuito e sem mensalidade. <b>Compartilhe com seus amigos</b> e ajude a nossa comunidade a crescer!</p>'
        . '</div>'
        . '</div>'
        . '</div>'
        . '</div>'
        . '<div class="pm-notice-dots" role="tablist" aria-label="Alternar aviso">'
        . '<button type="button" class="is-active" data-notice-dot="0" aria-label="Aviso 1: Sobre anúncios externos" aria-selected="true"></button>'
        . '<button type="button" data-notice-dot="1" aria-label="Aviso 2: Acesso rápido sem bloqueios" aria-selected="false"></button>'
        . '<button type="button" data-notice-dot="2" aria-label="Aviso 3: Compartilhe o Pipoca Max" aria-selected="false"></button>'
        . '</div>'
        . '</div>';
}
