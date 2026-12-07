<?php
/**
 * Autenticação de usuários.
 */

$GLOBALS['PM_USER'] = null;

function refresh_current_user(): void
{
    if (empty($_SESSION['uid'])) {
        remember_try(); // "Lembrar de mim": entra sozinho com o cookie do aparelho
        if (empty($_SESSION['uid'])) return;
    }
    $u = q_one('SELECT id, name, email, role, status, avatar_color, notif_seen, password FROM users WHERE id = ?', [(int)$_SESSION['uid']]);
    if (!$u || $u['status'] !== 'active') {
        unset($_SESSION['uid'], $_SESSION['pwh']);
        return;
    }
    // Senha trocada (por você ou pelo admin): as outras sessões abertas dessa conta caem
    $pwh = pw_fingerprint((string)$u['password']);
    if (!isset($_SESSION['pwh'])) {
        $_SESSION['pwh'] = $pwh; // sessão aberta antes desta proteção existir
    } elseif (!hash_equals($_SESSION['pwh'], $pwh)) {
        unset($_SESSION['uid'], $_SESSION['pwh']);
        return;
    }
    unset($u['password']);
    $GLOBALS['PM_USER'] = $u;
}

function pw_fingerprint(string $hash): string
{
    return substr(hash('sha256', 'pm-session|' . $hash), 0, 24);
}

function current_user(): ?array
{
    return $GLOBALS['PM_USER'];
}

function is_admin(): bool
{
    $u = current_user();
    return $u && $u['role'] === 'admin';
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
    $_SESSION['pwh'] = pw_fingerprint((string)q_val('SELECT password FROM users WHERE id = ?', [(int)$user['id']]));
    q('UPDATE users SET last_login = NOW() WHERE id = ?', [(int)$user['id']]);
    refresh_current_user();
}

/* ---------- "Lembrar de mim" (fica conectado neste aparelho) ----------
 * O cookie guarda só um código aleatório (nunca a senha). No banco fica apenas o hash desse código.
 * A cada uso o código é trocado; se a senha da conta mudar, todos os aparelhos lembrados saem.
 */
const REMEMBER_COOKIE = 'pm_rem';
const REMEMBER_DAYS = 30;

function remember_cookie_set(string $value, int $expires): void
{
    if (headers_sent()) return;
    $secure = function_exists('domain_request_https') ? domain_request_https() : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    setcookie(REMEMBER_COOKIE, $value, [
        'expires' => $expires,
        'path' => BASE_URL === '' ? '/' : BASE_URL . '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function remember_issue(int $uid): void
{
    try {
        $sel = bin2hex(random_bytes(9));
        $val = bin2hex(random_bytes(32));
        $exp = time() + REMEMBER_DAYS * 86400;
        $pw = (string)q_val('SELECT password FROM users WHERE id = ?', [$uid]);
        q('INSERT INTO remember_tokens (user_id, selector, token_hash, pwh, ua, expires_at, created_at, last_used) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            $uid, $sel, hash('sha256', $val), pw_fingerprint($pw), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190),
            date('Y-m-d H:i:s', $exp), date('Y-m-d H:i:s'), date('Y-m-d H:i:s'),
        ]);
        // No máximo 10 aparelhos lembrados por conta
        $old = q_all('SELECT id FROM remember_tokens WHERE user_id = ? ORDER BY last_used DESC LIMIT 100 OFFSET 10', [$uid]);
        foreach ($old as $o) q('DELETE FROM remember_tokens WHERE id = ?', [$o['id']]);
        remember_cookie_set($sel . ':' . $val, $exp);
    } catch (Throwable $e) {
        // tabela ainda não existe: só não lembra
    }
}

function remember_try(): void
{
    $raw = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if ($raw === '') return;
    if (!preg_match('/^([a-f0-9]{18}):([a-f0-9]{64})$/', $raw, $m)) { remember_cookie_set('', time() - 3600); return; }
    try {
        $row = q_one('SELECT t.*, u.password, u.status FROM remember_tokens t JOIN users u ON u.id = t.user_id WHERE t.selector = ?', [$m[1]]);
        $ok = $row && strtotime($row['expires_at']) > time() && $row['status'] === 'active'
            && hash_equals($row['token_hash'], hash('sha256', $m[2]))
            && hash_equals($row['pwh'], pw_fingerprint((string)$row['password']));
        if (!$ok) {
            if ($row) q('DELETE FROM remember_tokens WHERE id = ?', [$row['id']]);
            remember_cookie_set('', time() - 3600);
            return;
        }
        // Entra e troca o código (o antigo não serve mais)
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$row['user_id'];
        $_SESSION['pwh'] = $row['pwh'];
        $val = bin2hex(random_bytes(32));
        $exp = time() + REMEMBER_DAYS * 86400;
        q('UPDATE remember_tokens SET token_hash = ?, expires_at = ?, last_used = ? WHERE id = ?', [hash('sha256', $val), date('Y-m-d H:i:s', $exp), date('Y-m-d H:i:s'), $row['id']]);
        q('UPDATE users SET last_login = NOW() WHERE id = ?', [(int)$row['user_id']]);
        remember_cookie_set($m[1] . ':' . $val, $exp);
        if (mt_rand(1, 30) === 1) q('DELETE FROM remember_tokens WHERE expires_at < ?', [date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
    }
}

function remember_forget(?int $uidAll = null): void
{
    try {
        if ($uidAll) {
            q('DELETE FROM remember_tokens WHERE user_id = ?', [$uidAll]);
        } elseif (preg_match('/^([a-f0-9]{18}):/', (string)($_COOKIE[REMEMBER_COOKIE] ?? ''), $m)) {
            q('DELETE FROM remember_tokens WHERE selector = ?', [$m[1]]);
        }
    } catch (Throwable $e) {
    }
    if (isset($_COOKIE[REMEMBER_COOKIE])) remember_cookie_set('', time() - 3600);
}

function logout_user(): void
{
    remember_forget();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function client_ip(): string
{
    static $ip = null;
    if ($ip !== null) return $ip;
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (function_exists('sec') && sec('cloudflare') && !empty($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    return $ip = substr($ip, 0, 45);
}

/** Bloqueia o IP por alguns minutos depois de várias senhas erradas (Painel › Segurança) */
function login_throttled(): bool
{
    $r = q_one('SELECT attempts, last_attempt FROM login_attempts WHERE ip = ?', [client_ip()]);
    if (!$r) return false;
    $mins = function_exists('sec') ? max(1, (int)sec('login_minutes')) : 15;
    if (strtotime($r['last_attempt']) < time() - $mins * 60) {
        q('DELETE FROM login_attempts WHERE ip = ?', [client_ip()]);
        return false;
    }
    return (int)$r['attempts'] >= (function_exists('sec') ? max(3, (int)sec('login_max')) : 8);
}

function login_failed(): void
{
    q('INSERT INTO login_attempts (ip, attempts, last_attempt) VALUES (?, 1, NOW())
       ON DUPLICATE KEY UPDATE attempts = attempts + 1, last_attempt = NOW()', [client_ip()]);
    usleep(400000); // atrasa um pouco cada erro
}

function login_reset(): void
{
    q('DELETE FROM login_attempts WHERE ip = ?', [client_ip()]);
}

function require_admin(): void
{
    if (!current_user()) {
        redirect(page_url('login', 'voltar=' . urlencode($_SERVER['REQUEST_URI'] ?? '')));
    }
    if (!is_admin()) {
        http_response_code(403);
        exit('Acesso restrito aos administradores.');
    }
}

function require_user(): void
{
    if (!current_user()) {
        redirect(page_url('login', 'voltar=' . urlencode($_SERVER['REQUEST_URI'] ?? '')));
    }
}

/** Só permite voltar para caminhos internos */
function safe_back(string $back): string
{
    // Só caminhos do próprio site. "/\\outro.com" e caracteres de controle viram "//outro.com" no navegador.
    if ($back === '' || !str_starts_with($back, '/') || str_starts_with($back, '//')
        || strpbrk($back, "\\\r\n\t\0") !== false || preg_match('~^/[^/?#]*%(2f|5c)~i', $back)) {
        return url('index.php');
    }
    return $back;
}
