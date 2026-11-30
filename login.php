<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

if (current_user()) redirect('index.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // travão simples a tentativas por IP (10 falhas / 15 min)
    $ip = client_ip();
    $fails = (int)qv("SELECT COUNT(*) FROM audit WHERE action = 'login.fail' AND ip = ? AND created_at >= ?", [$ip, date('Y-m-d H:i:s', time() - 900)]);
    $user = post('username');
    if ($fails >= 10) {
        $error = 'Demasiadas tentativas falhadas. Tente daqui a 15 minutos.';
    } else {
        $u = q1('SELECT * FROM users WHERE username = ? AND active = 1', [$user]);
        if ($u && password_verify((string)($_POST['password'] ?? ''), $u['pass_hash'])) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash((string)$_POST['password'], PASSWORD_DEFAULT), $u['id']]);
            }
            q('UPDATE users SET last_login = ? WHERE id = ?', [now(), $u['id']]);
            audit('login', $u['username'], (int)$u['id']);
            redirect('index.php');
        }
        audit('login.fail', mb_substr($user, 0, 60));
        $error = 'Utilizador ou password incorretos.';
    }
}
$hasUsers = (int)qv('SELECT COUNT(*) FROM users') > 0;
?><!DOCTYPE html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Entrar · <?= h(APP_NAME) ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= h(APP_VERSION) ?>">
</head>
<body>
<div class="login-wrap">
    <div class="login">
        <div class="brand"><span class="brand-mark">◎</span> <?= h(APP_NAME) ?></div>
        <div class="panel">
            <?php if ($error): ?><div class="flash flash-err"><?= h($error) ?></div><?php endif; ?>
            <?php if (!$hasUsers): ?>
                <div class="flash flash-warn">Ainda não existe nenhum utilizador. Crie o primeiro no servidor (altera dados):<br><code>runuser -u iddrecon -- php <?= h(APP_ROOT) ?>/cli/user.php add admin</code></div>
            <?php endif; ?>
            <form method="post" autocomplete="on">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="u">Utilizador</label>
                    <input type="text" id="u" name="username" required autofocus value="<?= h(post('username')) ?>">
                </div>
                <div class="field">
                    <label for="p">Password</label>
                    <input type="password" id="p" name="password" required>
                </div>
                <button class="btn btn-primary" style="width:100%">Entrar</button>
            </form>
        </div>
    </div>
</div>
</body>
</html>
