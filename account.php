<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (post('action') === 'name') {
        $name = mb_substr(post('name'), 0, 100);
        q('UPDATE users SET name = ? WHERE id = ?', [$name, $u['id']]);
        audit('account.name', $u['username']);
        flash('Nome guardado.');
        redirect('account.php');
    }
    $cur = (string)($_POST['current'] ?? '');
    $new = (string)($_POST['new'] ?? '');
    if (!password_verify($cur, $u['pass_hash'])) {
        flash('A password atual está errada.', 'err');
    } elseif (strlen($new) < 10) {
        flash('A nova password tem de ter pelo menos 10 caracteres.', 'err');
    } elseif ($new !== (string)($_POST['new2'] ?? '')) {
        flash('As passwords novas não coincidem.', 'err');
    } else {
        q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
        audit('account.passwd', $u['username']);
        flash('Password alterada.');
    }
    redirect('account.php');
}

layout_header('A minha conta', 'account');
?>
<div class="pagehead"><div><h1>A minha conta</h1><div class="sub"><?= h($u['username']) ?> · <?= $u['role'] === 'admin' ? 'Admin' : 'Utilizador' ?></div></div></div>
<div class="grid g2">
    <form method="post" class="panel">
        <h2>Nome</h2>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="name">
        <div class="field"><label>Nome mostrado</label><input type="text" name="name" value="<?= h($u['name']) ?>" maxlength="100"></div>
        <button class="btn btn-primary">Guardar nome</button>
    </form>
    <form method="post" class="panel">
        <h2>Alterar password</h2>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="password">
        <div class="field"><label>Password atual</label><input type="password" name="current" required autocomplete="current-password"></div>
        <div class="field"><label>Nova password</label><input type="password" name="new" required minlength="10" autocomplete="new-password"></div>
        <div class="field"><label>Repetir nova password</label><input type="password" name="new2" required minlength="10" autocomplete="new-password"></div>
        <button class="btn btn-primary">Alterar password</button>
    </form>
</div>
<?php layout_footer();
