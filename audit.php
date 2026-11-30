<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

require_admin();

$where = ['1=1'];
$p = [];
if (($qq = get('q')) !== '') { $where[] = '(a.action LIKE ? OR a.detail LIKE ?)'; $p[] = "%$qq%"; $p[] = "%$qq%"; }
if (($uid = (int)get('user')) > 0) { $where[] = 'a.user_id = ?'; $p[] = $uid; }
$w = implode(' AND ', $where);
$per = 100;
$total = (int)qv("SELECT COUNT(*) FROM audit a WHERE $w", $p);
$pages = max(1, (int)ceil($total / $per));
$page = max(1, min($pages, (int)get('p', '1')));
$rows = q("SELECT a.*, us.username FROM audit a LEFT JOIN users us ON us.id = a.user_id WHERE $w ORDER BY a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p)->fetchAll();
$users = q('SELECT id, username FROM users ORDER BY username')->fetchAll();

layout_header('Auditoria', 'audit');
?>
<div class="pagehead"><div><h1>Auditoria</h1><div class="sub">Quem fez o quê: logins, pesquisas, exportações e alterações.</div></div></div>
<div class="panel">
    <form class="filters" method="get">
        <input type="search" name="q" value="<?= h(get('q')) ?>" placeholder="Ação ou detalhe (ex.: scan.create, username)…">
        <select name="user"><option value="">Todos os utilizadores</option><?php foreach ($users as $x): ?><option value="<?= (int)$x['id'] ?>" <?= (int)get('user') === (int)$x['id'] ? 'selected' : '' ?>><?= h($x['username']) ?></option><?php endforeach; ?></select>
        <button class="btn">Filtrar</button>
    </form>
</div>
<div class="panel panel-flush">
    <?php if (!$rows): ?><div class="empty">Sem registos.</div><?php else: ?>
    <div class="tablewrap"><table class="list">
        <tr><th>Data</th><th>Utilizador</th><th>Ação</th><th>Detalhe</th><th>IP</th></tr>
        <?php foreach ($rows as $a): ?>
        <tr>
            <td class="nowrap muted"><?= fmt_dt($a['created_at']) ?></td>
            <td><?= h($a['username'] ?? '—') ?></td>
            <td class="mono"><?= h($a['action']) ?></td>
            <td><?= h($a['detail']) ?></td>
            <td class="mono muted"><?= h($a['ip']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?= pager($page, $pages, array_filter(['q' => get('q'), 'user' => get('user')])) ?>
    <?php endif; ?>
</div>
<?php layout_footer();
