<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)post('id');
    switch (post('action')) {
        case 'add':
            $un = post('username');
            $pw = (string)($_POST['password'] ?? '');
            if (!preg_match('/^[a-z0-9._-]{3,40}$/i', $un)) { flash('Username inválido (3–40 caracteres: letras, números, . _ -).', 'err'); break; }
            if (strlen($pw) < 10) { flash('A password tem de ter pelo menos 10 caracteres.', 'err'); break; }
            if (q1('SELECT id FROM users WHERE username = ?', [$un])) { flash('Já existe um utilizador com esse nome.', 'err'); break; }
            $role = post('role') === 'admin' ? 'admin' : 'user';
            q('INSERT INTO users (username, name, pass_hash, role, created_at) VALUES (?, ?, ?, ?, ?)', [$un, post('name'), password_hash($pw, PASSWORD_DEFAULT), $role, now()]);
            audit('user.add', "$un ($role)");
            flash("Utilizador $un criado.");
            break;
        case 'save':
            $t = q1('SELECT * FROM users WHERE id = ?', [$id]);
            if (!$t) break;
            $role = post('role') === 'admin' ? 'admin' : 'user';
            $active = post('active') === '1' ? 1 : 0;
            if ((int)$t['id'] === (int)$me['id'] && ($role !== 'admin' || !$active)) { flash('Não pode retirar a sua própria administração nem desativar-se.', 'err'); break; }
            q('UPDATE users SET name = ?, role = ?, active = ? WHERE id = ?', [post('name'), $role, $active, $id]);
            $pw = (string)($_POST['password'] ?? '');
            if ($pw !== '') {
                if (strlen($pw) < 10) { flash('Password não alterada: mínimo 10 caracteres.', 'err'); break; }
                q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
            }
            audit('user.edit', $t['username'] . ($pw !== '' ? ' (password alterada)' : ''));
            flash('Utilizador guardado.');
            break;
        case 'delete':
            if ($id === (int)$me['id']) { flash('Não se pode apagar a si próprio.', 'err'); break; }
            $t = q1('SELECT username FROM users WHERE id = ?', [$id]);
            q('DELETE FROM users WHERE id = ?', [$id]);
            audit('user.delete', $t['username'] ?? "#$id");
            flash('Utilizador apagado. As pesquisas dele ficam no histórico.');
            break;
    }
    redirect('users.php');
}

$users = q('SELECT u.*, (SELECT COUNT(*) FROM scans s WHERE s.user_id = u.id) AS n_scans FROM users u ORDER BY u.username')->fetchAll();

layout_header('Utilizadores', 'users');
?>
<div class="pagehead"><div><h1>Utilizadores</h1><div class="sub">«Admin» gere sites, trabalhos, definições e vê todas as pesquisas.</div></div></div>
<div class="grid g-main">
    <div class="panel panel-flush">
        <div class="tablewrap"><table class="list">
            <tr><th>Utilizador</th><th>Nome</th><th>Perfil</th><th>Ativo</th><th>Nova password</th><th class="num">Pesquisas</th><th>Último login</th><th></th></tr>
            <?php foreach ($users as $x): ?>
            <tr>
                <?php $f = 'uf' . (int)$x['id']; ?>
                <td><b><?= h($x['username']) ?></b></td>
                <td><input type="text" name="name" form="<?= $f ?>" value="<?= h($x['name']) ?>"></td>
                <td><select name="role" form="<?= $f ?>"><option value="user">Utilizador</option><option value="admin" <?= $x['role'] === 'admin' ? 'selected' : '' ?>>Admin</option></select></td>
                <td><select name="active" form="<?= $f ?>"><option value="1">Sim</option><option value="0" <?= !$x['active'] ? 'selected' : '' ?>>Não</option></select></td>
                <td><input type="password" name="password" form="<?= $f ?>" placeholder="(manter)" autocomplete="new-password"></td>
                <td class="num"><?= (int)$x['n_scans'] ?></td>
                <td class="nowrap muted"><?= fmt_dt($x['last_login']) ?></td>
                <td class="nowrap">
                    <form method="post" id="<?= $f ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button class="btn btn-sm">Guardar</button></form>
                    <?php if ((int)$x['id'] !== (int)$me['id']): ?>
                    <form method="post" class="inline" data-confirm="Apagar o utilizador <?= h($x['username']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button class="btn btn-sm btn-danger">Apagar</button></form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table></div>
    </div>
    <form method="post" class="panel">
        <h2>Novo utilizador</h2>
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <div class="field"><label>Username</label><input type="text" name="username" required pattern="[A-Za-z0-9._\-]{3,40}"></div>
        <div class="field"><label>Nome</label><input type="text" name="name"></div>
        <div class="field"><label>Password</label><input type="password" name="password" required minlength="10" autocomplete="new-password"><small>Mínimo 10 caracteres.</small></div>
        <div class="field"><label>Perfil</label><select name="role"><option value="user">Utilizador</option><option value="admin">Admin</option></select></div>
        <button class="btn btn-primary">Criar</button>
    </form>
</div>
<?php layout_footer();
