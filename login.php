<?php
require __DIR__ . '/includes/bootstrap.php';
// Sem check_maintenance: administradores precisam conseguir entrar.

$back = safe_back(in_str('voltar'));
if (current_user()) {
    redirect($back);
}
$error = '';
$email = '';
if (is_post()) {
    csrf_check();
    $email = mb_strtolower(in_str('email'));
    $pass = (string)($_POST['senha'] ?? '');
    if (sec_ip_blocked()) {
        $error = 'Não é possível entrar a partir desta rede.';
    } elseif (login_throttled()) {
        $error = 'Muitas tentativas. Aguarde alguns minutos e tente de novo.';
    } elseif ($cp = captcha_check('login')) {
        $error = $cp;
    } else {
        $u = q_one('SELECT * FROM users WHERE email = ?', [$email]);
        if (!$u || !password_verify($pass, $u['password'])) {
            login_failed();
            $error = 'E-mail ou senha incorretos.';
        } elseif ($u['status'] !== 'active') {
            login_failed();
            $error = 'E-mail ou senha incorretos.';
        } else {
            if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
            }
            login_reset();
            login_user($u);
            if (isset($_POST['lembrar'])) remember_issue((int)$u['id']);
            if (setting('maintenance') === '1' && $u['role'] !== 'admin') {
                logout_user();
                session_start();
                $error = 'O site está em manutenção. Tente mais tarde.';
            } else {
                redirect($back);
            }
        }
    }
}
$pageTitle = 'Entrar';
$noindex = true;
$bodyClass = 'auth-page';
require __DIR__ . '/includes/header.php';
?>
<div class="auth">
  <form class="auth-box" method="post" data-login-form>
    <?= csrf_field() ?>
    <input type="hidden" name="voltar" value="<?= e($back) ?>">
    <h1>Entrar</h1>
    <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
    <label class="field"><span>E-mail</span><input type="email" name="email" id="login-email" value="<?= e($email) ?>" required autocomplete="username" autofocus></label>
    <label class="field"><span>Senha</span>
      <span class="pw-wrap"><input type="password" name="senha" id="login-senha" required autocomplete="current-password">
        <button type="button" class="pw-eye" data-pw-eye aria-label="Mostrar senha" title="Mostrar senha"><?= icon('eye') ?></button></span>
    </label>
    <label class="check-row"><input type="checkbox" name="lembrar" value="1" <?= !is_post() || isset($_POST['lembrar']) ? 'checked' : '' ?> data-remember>
      <span><b>Lembrar de mim</b><small>Continua conectado neste aparelho por 30 dias e guarda seu e-mail. Não marque em computador dos outros.</small></span></label>
    <?= captcha_widget('login') ?>
    <button class="btn btn-red btn-block">Entrar</button>
    <?php if (setting('allow_register') === '1'): ?>
      <p class="auth-alt">Novo por aqui? <a href="<?= e(page_url('cadastro')) ?>">Crie sua conta</a>.</p>
    <?php endif; ?>
  </form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
