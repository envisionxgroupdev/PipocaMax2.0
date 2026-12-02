<?php
/**
 * Recebe as mensagens do robô do Telegram (busca). O Telegram chama este endereço;
 * só aceita quem manda o código secreto combinado ao ligar a busca no painel.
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
$reply = null;
try {
    if (is_array($u)) $reply = tgbot_handle_update($u);
} catch (Throwable $e) {
    pm_log_error('Robô do Telegram: ' . $e->getMessage());
}
echo $reply ? json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '{}';
