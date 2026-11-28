<?php
/**
 * Conexão MySQL via PDO.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    global $CONFIG;
    $db = $CONFIG['db'];
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $db['host'],
        (int)($db['port'] ?? 3306),
        $db['name']
    );
    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET NAMES utf8mb4");
    return $pdo;
}

/** Executa uma consulta preparada e retorna o statement. */
function q(string $sql, array $params = []): PDOStatement
{
    if (defined('PM_STAGING_SHARED') && PM_STAGING_SHARED) staging_write_guard($sql);
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function q_one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function q_val(string $sql, array $params = [])
{
    $r = q($sql, $params)->fetchColumn();
    return $r === false ? null : $r;
}

/**
 * Ambiente de teste usando o banco do site principal: só deixa gravar o que não afeta o público.
 * Configurações vão para staging_settings; login e segurança funcionam; títulos, players, usuários etc. ficam bloqueados.
 */
class StagingReadOnly extends RuntimeException {}

function staging_write_guard(string $sql): void
{
    if (!empty($GLOBALS['PM_ALLOW_WRITE'])) return; // atualização do banco (migração) roda normalmente
    if (!preg_match('~^\s*(INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)\s+`?(\w+)`?~i', $sql, $m)) return; // leitura ou CREATE/ALTER
    $table = strtolower($m[2]);
    $free = ['staging_settings', 'login_attempts', 'security_events', 'remember_tokens', 'watch_history'];
    if (in_array($table, $free, true)) return;
    if ($table === 'users' && preg_match('~^\s*UPDATE\s+users\s+SET\s+(last_login|notif_seen)\s*=~i', $sql)) return;
    throw new StagingReadOnly('Bloqueado no ambiente de teste: isso mudaria dados do site principal (' . $table . '). '
        . 'Aqui você testa visual, configurações e atualizações; títulos, players e usuários se mexem no painel do site principal.');
}
