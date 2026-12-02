<?php
/**
 * Recebe as mensagens do robô do Telegram (busca). O Telegram chama este endereço;
 * só aceita quem manda o código secreto combinado ao ligar a busca no painel.
 * A resposta é enviada pela API (e não no retorno do aviso) para o erro aparecer no painel se o Telegram recusar.
 */
require __DIR__ . '/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
$secret = (string)setting('tgbot_hook_secret');
$given = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if ($secret === '' || setting('tgbot_search') !== '1' || !hash_equals($secret, $given)) {
    http_response_code(403);
    exit('{}');
}
$raw = file_get_contents('php://input', false, null, 0, 100000);
$u = json_decode((string)$raw, true);
if (!is_array($u)) exit('{}');
// Responde "ok" ao Telegram na hora e continua o trabalho
echo '{}';
if (function_exists('litespeed_finish_request')) litespeed_finish_request();
elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
$reply = null;
$result = 'respondida';
try {
    $reply = tgbot_handle_update($u);
    if ($reply) {
        $method = $reply['method'];
        unset($reply['method']);
        try {
            tgbot_call($method, $reply);
        } catch (RuntimeException $e) {
            // Tópico/resposta recusados: tenta de novo sem responder à mensagem e sem tópico
            if (isset($reply['reply_parameters']) || isset($reply['message_thread_id'])) {
                $first = $e->getMessage();
                unset($reply['reply_parameters']);
                try { tgbot_call($method, $reply); $result = 'respondida (sem citar a mensagem)'; }
                catch (RuntimeException $e2) { $result = 'ERRO: ' . $first; }
            } else {
                $result = 'ERRO: ' . $e->getMessage();
            }
        }
    }
} catch (Throwable $e) {
    $result = 'ERRO: ' . $e->getMessage();
    pm_log_error('Robô do Telegram: ' . $e->getMessage());
}
try { tgbot_log($u, $reply, $result); } catch (Throwable $e) {}
