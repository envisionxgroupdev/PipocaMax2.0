<?php
/**
 * Ambiente de teste: cópia do código numa pasta (pipocamax.im/teste), usando o MESMO banco do site principal.
 * Liga colocando 'staging' => true no config.php DA CÓPIA. O site principal nunca liga isso.
 *  - Mesmo banco: só lê os dados. Configurações mudadas no teste ficam na tabela staging_settings (o principal não vê).
 *    Títulos, players, usuários etc. ficam bloqueados no teste (mexa no painel do principal).
 *  - 'staging' => 'banco-proprio' (cópia com banco separado) libera tudo.
 *  - Só administradores entram (o público vê "Área restrita").
 *  - Google não indexa (noindex + robots.txt bloqueando tudo).
 *  - Sem anúncios, sem códigos de terceiros (Analytics etc.) e sem redirecionar para o domínio principal.
 *  - Erros aparecem com detalhes na tela, para o admin ver o que quebrou.
 */

function is_staging(): bool
{
    return defined('PM_STAGING') && PM_STAGING;
}

/** Endereço do site principal (para o botão "Abrir site principal") */
function staging_live_url(): string
{
    $d = trim((string)setting('domain_main'));
    return $d !== '' ? 'https://' . preg_replace('~^https?://~', '', rtrim($d, '/')) . '/' : '';
}

/** Bloqueia quem não é admin (chamado depois de carregar o usuário) */
function staging_gate(): void
{
    if (!is_staging() || PHP_SAPI === 'cli') return;
    if (!headers_sent()) header('X-Robots-Tag: noindex, nofollow');
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($script, ['login.php', 'logout.php', 'robots.php', 'cron.php'], true)) return;
    if (is_admin()) return;
    http_response_code(403);
    header('Cache-Control: no-store');
    $login = e(page_url('login', 'voltar=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? '/'))));
    $live = staging_live_url();
    echo '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>Área restrita</title><body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0b0b0b;color:#eee;font-family:system-ui,sans-serif;text-align:center;padding:24px">'
        . '<div style="max-width:420px"><div style="display:inline-block;background:#f5a524;color:#111;font-weight:800;font-size:12px;letter-spacing:.08em;padding:5px 10px;border-radius:4px">AMBIENTE DE TESTE</div>'
        . '<h1 style="font-size:24px;margin:18px 0 8px">Área restrita</h1><p style="color:#9a9a9a;line-height:1.5;margin:0 0 22px">Esta é uma versão de testes, só para administradores.</p>'
        . '<a href="' . $login . '" style="display:inline-block;background:#e50914;color:#fff;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:6px">Entrar como administrador</a>'
        . ($live ? '<p style="margin-top:22px"><a href="' . e($live) . '" style="color:#bbb">Ir para o site</a></p>' : '')
        . '</div></body></html>';
    exit;
}

/** Faixa laranja no topo (site e painel), só no ambiente de teste */
function staging_bar(): string
{
    if (!is_staging()) return '';
    $live = staging_live_url();
    return '<div class="staging-bar"><b>AMBIENTE DE TESTE</b><span>O público não vê esta versão. Pode testar à vontade.</span>'
        . ($live ? '<a href="' . e($live) . '" target="_blank" rel="noopener">Abrir site principal ›</a>' : '') . '</div>'
        . '<style>.staging-bar{position:sticky;top:0;z-index:9999;display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap;padding:7px 12px;background:#f5a524;color:#111;font:600 13px/1.3 system-ui,sans-serif;text-align:center}'
        . '.staging-bar b{letter-spacing:.06em}.staging-bar a{color:#111;text-decoration:underline}.staging-bar~.topbar,.staging-bar~#topbar{top:32px}.staging-bar~.side{top:32px}.staging-bar~.main .top,.staging-bar~* .top{top:32px}@media(max-width:600px){.staging-bar span{display:none}}</style>';
}

/** Quando o código deste ambiente foi atualizado pela última vez */
function staging_code_time(): int
{
    $t = 0;
    foreach (['includes/bootstrap.php', 'includes/functions.php', 'index.php', 'titulo.php', 'assets/js/app.js', 'assets/css/style.css'] as $f) {
        $m = @filemtime(PM_ROOT . '/' . $f);
        if ($m > $t) $t = $m;
    }
    return $t;
}
