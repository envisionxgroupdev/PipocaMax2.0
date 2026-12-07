<?php
/**
 * Domínio principal (Painel › Domínio): endereço oficial do site, HTTPS,
 * redirecionamento 301/302 de domínios antigos, diagnóstico DNS/SSL/HTTP,
 * troca automática de links no banco, sincronização do Telegram e histórico.
 *
 * Segurança contra ficar trancado fora: o redirecionamento só liga quando você
 * abre o painel PELO domínio novo e confirma; e pode ser desligado criando o
 * arquivo includes/dominio-desligado.txt pelo Gerenciador de Arquivos da Hostinger.
 */

const DOMAIN_KILL_FILE = __DIR__ . '/dominio-desligado.txt';

function domain_clean(string $d): string
{
    $d = strtolower(trim($d));
    $d = preg_replace('~^[a-z]+://~', '', $d);
    $d = preg_replace('~[/?#:].*$~', '', $d);
    $d = rtrim($d, '.');
    return preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z0-9\-]{2,63}$/', $d) ? $d : '';
}

function domain_current_host(): string
{
    return strtolower(preg_replace('/[^a-zA-Z0-9.\-]/', '', explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]));
}

function domain_request_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || strtolower((string)($_SERVER['HTTP_CF_VISITOR'] ?? '')) === '{"scheme":"https"}'
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
}

/** Domínio oficial ativo (ou '' se ainda não ativado) */
function domain_main(): string
{
    if (is_file(DOMAIN_KILL_FILE)) return '';
    return setting('domain_active') === '1' ? domain_clean((string)setting('domain_main')) : '';
}

function domain_scheme(): string
{
    if (domain_main() !== '') return setting('domain_https', '1') === '1' ? 'https' : 'http';
    return domain_request_https() ? 'https' : 'http';
}

function domain_redirect_code(): int
{
    return setting('domain_redirect_code', '301') === '302' ? 302 : 301;
}

/** Domínios antigos (um por linha) */
function domain_old_list(): array
{
    return array_values(array_unique(array_filter(array_map('domain_clean', preg_split('/\R/', (string)setting('domain_old'))))));
}

/** Redireciona (301/302) para o domínio oficial e para HTTPS. Chamado no início de cada página. */
function domain_enforce(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    $main = domain_main();
    if ($main === '') return;
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'GET' && $method !== 'HEAD') return;          // nunca interrompe um formulário
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    if (preg_match('~/cron\.php~', $uri)) return;                 // tarefas agendadas seguem funcionando
    $host = domain_current_host();
    $wantHttps = setting('domain_https', '1') === '1';
    $wrongHost = $host !== '' && $host !== $main;
    $wrongScheme = $wantHttps && !domain_request_https();
    if (!$wrongHost && !$wrongScheme) return;
    if (!str_starts_with($uri, '/')) $uri = '/' . $uri;
    $code = domain_redirect_code();
    header('Location: ' . ($wantHttps ? 'https' : 'http') . '://' . $main . $uri, true, $code);
    header($code === 301 ? 'Cache-Control: max-age=3600' : 'Cache-Control: no-store');
    exit;
}

/** Código único deste site (para testar se o domínio novo abre este mesmo site) */
function domain_token(): string
{
    $t = (string)setting('domain_token');
    if ($t === '') { $t = bin2hex(random_bytes(12)); set_setting('domain_token', $t); }
    return $t;
}

/** Onde procurar links com o domínio antigo: [tabela, coluna, descrição] */
function domain_link_columns(): array
{
    return [
        ['settings', 'value', 'Configurações (imagens, players, API, anúncios...)'],
        ['players', 'url', 'Players de filmes e episódios'],
        ['contents', 'poster', 'Pôsteres'],
        ['contents', 'backdrop', 'Imagens de fundo'],
        ['contents', 'logo', 'Logos dos títulos'],
        ['contents', 'overview', 'Sinopses'],
        ['channels', 'url', 'Canais de TV (links)'],
        ['channels', 'logo', 'Canais de TV (logos)'],
        ['notifications', 'link', 'Notificações (links)'],
        ['notifications', 'image', 'Notificações (imagens)'],
        ['announcements', 'btn_url', 'Avisos (botões)'],
        ['announcements', 'image', 'Avisos (imagens)'],
    ];
}

/** Conta (ou troca) links //antigo → //novo nas colunas acima */
function domain_replace_links(string $old, string $new, bool $apply): array
{
    $out = [];
    foreach (domain_link_columns() as [$t, $col, $label]) {
        try {
            $n = (int)q_val("SELECT COUNT(*) FROM `$t` WHERE `$col` LIKE ? OR `$col` LIKE ? OR `$col` LIKE ? OR `$col` LIKE ?",
                ['%//' . $old . '/%', '%//' . $old, '%//www.' . $old . '/%', '%//www.' . $old]);
        } catch (Throwable $e) {
            continue; // tabela não existe nesta instalação
        }
        if ($n && $apply) {
            if ($t === 'settings') {
                // não mexe no próprio cadastro/histórico de domínios
                q("UPDATE settings SET value = REPLACE(REPLACE(value, ?, ?), ?, ?) WHERE `key` NOT IN ('domain_main', 'domain_old', 'domain_pending', 'domain_history')",
                    ['//www.' . $old, '//' . $new, '//' . $old, '//' . $new]);
            } else {
                q("UPDATE `$t` SET `$col` = REPLACE(REPLACE(`$col`, ?, ?), ?, ?)", ['//www.' . $old, '//' . $new, '//' . $old, '//' . $new]);
            }
        }
        if ($n) $out[] = ['label' => $label, 'n' => $n];
    }
    if ($apply) cache_bump();
    return $out;
}

/** Histórico das últimas trocas de domínio */
function domain_history(): array
{
    $list = json_decode((string)setting('domain_history', '[]'), true);
    return is_array($list) ? $list : [];
}

function domain_history_add(string $from, string $to, int $links, int $code, string $note = ''): void
{
    $list = domain_history();
    $u = function_exists('current_user') ? current_user() : null;
    array_unshift($list, [
        'from' => $from,
        'to' => $to,
        'links' => $links,
        'code' => $code,
        'note' => mb_substr($note, 0, 120),
        'by' => $u['name'] ?? 'Admin',
        'at' => date('Y-m-d H:i:s'),
    ]);
    set_setting('domain_history', json_encode(array_slice($list, 0, 30), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Atualiza tgbot_base e re-registra o webhook do Telegram se a busca estiver ativa */
function domain_sync_telegram(string $scheme, string $main): array
{
    $base = $scheme . '://' . $main;
    set_setting('tgbot_base', $base);
    if (setting('tgbot_search') !== '1' || !function_exists('tgbot_token') || tgbot_token() === '') {
        return ['webhook' => 'none', 'msg' => 'Base do robô atualizada para ' . $base];
    }
    if ($scheme !== 'https') {
        return ['webhook' => 'skipped', 'msg' => 'Webhook do Telegram não atualizado (requer HTTPS).'];
    }
    try {
        $hook = $base . BASE_URL . '/tgwebhook.php';
        $secret = bin2hex(random_bytes(24));
        tgbot_call('setWebhook', ['url' => $hook, 'secret_token' => $secret, 'allowed_updates' => ['message', 'inline_query', 'callback_query'], 'drop_pending_updates' => true, 'max_connections' => 20]);
        set_setting('tgbot_hook_v', '2');
        set_setting('tgbot_hook_secret', $secret);
        return ['webhook' => 'updated', 'msg' => 'Webhook do Telegram atualizado para ' . $hook];
    } catch (Throwable $e) {
        return ['webhook' => 'error', 'msg' => 'Aviso no webhook do Telegram: ' . $e->getMessage()];
    }
}

/** Diagnóstico completo (DNS + SSL + Ping do site) para validar um domínio antes da troca */
function domain_diagnose(string $domain, bool $wantHttps = true): array
{
    $domain = domain_clean($domain);
    if ($domain === '') {
        return ['ok' => false, 'error' => 'Domínio inválido.'];
    }

    // 1. DNS
    $ips = [];
    $cnames = [];
    $dns = @dns_get_record($domain, DNS_A + DNS_CNAME);
    if (is_array($dns)) {
        foreach ($dns as $r) {
            if (!empty($r['ip'])) $ips[] = $r['ip'];
            if (!empty($r['target'])) $cnames[] = $r['target'];
        }
    }
    if (!$ips) {
        $resolved = @gethostbyname($domain);
        if ($resolved && $resolved !== $domain && filter_var($resolved, FILTER_VALIDATE_IP)) {
            $ips[] = $resolved;
        }
    }
    $dnsOk = !empty($ips) || !empty($cnames);
    $dnsText = $dnsOk
        ? ($ips ? implode(', ', array_slice(array_unique($ips), 0, 3)) : '') . ($cnames ? ($ips ? ' · CNAME: ' : 'CNAME: ') . $cnames[0] : '')
        : 'Domínio ainda não aponta para nenhum servidor (DNS sem registro A/CNAME)';

    // 2. SSL (porta 443)
    $sslOk = false;
    $sslText = 'Não testado';
    $ctx = stream_context_create(['ssl' => [
        'capture_peer_cert' => true,
        'verify_peer' => true,
        'verify_peer_name' => true,
        'SNI_enabled' => true,
        'peer_name' => $domain,
    ]]);
    $errno = 0; $errstr = '';
    $sock = @stream_socket_client("ssl://{$domain}:443", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
    if ($sock) {
        $params = stream_context_get_params($sock);
        fclose($sock);
        $cert = !empty($params['options']['ssl']['peer_certificate']) ? @openssl_x509_parse($params['options']['ssl']['peer_certificate']) : null;
        if (is_array($cert) && !empty($cert['validTo_time_t'])) {
            $days = (int)floor(($cert['validTo_time_t'] - time()) / 86400);
            $issuer = (string)($cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? 'Autoridade SSL');
            $sslOk = $days >= 0;
            $sslText = ($sslOk ? "Válido ({$issuer} · vence em {$days} dias)" : 'Certificado expirado');
        } else {
            $sslOk = true;
            $sslText = 'Conexão HTTPS estabelecida';
        }
    } else {
        $sslText = $wantHttps ? 'SSL ainda não ativo na porta 443 (' . ($errstr ?: 'sem resposta') . ')' : 'HTTPS desativado';
    }

    // 3. Resposta do site (token)
    $pingOk = false;
    $pingText = 'Não foi possível testar pelo servidor';
    $scheme = $wantHttps ? 'https' : 'http';
    $url = $scheme . '://' . $domain . BASE_URL . '/api.php?action=domain_ping&t=' . time();
    if (function_exists('curl_init')) {
        $t0 = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_SSL_VERIFYPEER => $wantHttps,
        ]);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ms = (int)round((microtime(true) - $t0) * 1000);

        $tok = domain_token();
        if ($code === 200 && str_contains($body, $tok)) {
            $pingOk = true;
            $pingText = "Confirmado: abre este mesmo site ({$ms} ms)";
        } elseif ($code >= 300 && $code < 400) {
            $pingText = "Respondeu com redirecionamento HTTP {$code} (verifique se já aponta para esta hospedagem)";
        } elseif ($code > 0) {
            $pingText = "Respondeu HTTP {$code}, mas não confirmou o código deste site";
        } else {
            $pingText = 'Sem resposta (' . ($err ?: 'conexão recusada/tempo esgotado') . ')';
        }
    }

    return [
        'ok' => true,
        'domain' => $domain,
        'dns' => ['ok' => $dnsOk, 'text' => $dnsText],
        'ssl' => ['ok' => $sslOk, 'text' => $sslText],
        'ping' => ['ok' => $pingOk, 'text' => $pingText],
        'ready' => $dnsOk && (!$wantHttps || $sslOk) && $pingOk,
    ];
}
