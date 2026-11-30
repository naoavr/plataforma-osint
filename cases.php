<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'create') {
    csrf_check();
    $title = post('title');
    if ($title === '' || mb_strlen($title) > 200) {
        flash('Indique um título (máx. 200 caracteres).', 'err');
        redirect('cases.php');
    }
    q('INSERT INTO cases (title, description, created_by, created_at) VALUES (?, ?, ?, ?)', [$title, post('description'), $u['id'], now()]);
    $id = (int)db()->lastInsertId();
    audit('case.create', "#$id $title");
    redirect('case.php?id=' . $id);
}

$archived = get('archived') === '1';
$rows = q('SELECT c.*, us.username,
            (SELECT COUNT(*) FROM scans s WHERE s.case_id = c.id) AS n_scans,
            (SELECT COALESCE(SUM(found_count), 0) FROM scans s WHERE s.case_id = c.id) AS n_found,
            (SELECT MAX(created_at) FROM scans s WHERE s.case_id = c.id) AS last_scan
           FROM cases c LEFT JOIN users us ON us.id = c.created_by WHERE c.archived = ? ORDER BY c.id DESC', [$archived ? 1 : 0])->fetchAll();

layout_header('Casos', 'cases');
?>
<div class="pagehead">
    <div><h1>Casos</h1><div class="sub">Agrupe várias pesquisas da mesma investigação.</div></div>
    <div class="actions"><a class="btn" href="?archived=<?= $archived ? '0' : '1' ?>"><?= $archived ? 'Ver ativos' : 'Ver arquivados' ?></a></div>
</div>
<div class="grid g-main">
    <div class="panel panel-flush">
        <?php if (!$rows): ?><div class="empty">Sem casos<?= $archived ? ' arquivados' : '' ?>.</div><?php else: ?>
        <div class="tablewrap"><table class="list">
            <tr><th>#</th><th>Título</th><th class="num">Pesquisas</th><th class="num">Perfis encontrados</th><th>Última pesquisa</th><th>Criado por</th><th>Criado</th></tr>
            <?php foreach ($rows as $c): ?>
            <tr>
                <td class="muted"><?= (int)$c['id'] ?></td>
                <td><a href="case.php?id=<?= (int)$c['id'] ?>"><b><?= h($c['title']) ?></b></a><?php if ($c['description']): ?><div class="muted"><?= h(mb_strimwidth($c['description'], 0, 120, '…')) ?></div><?php endif; ?></td>
                <td class="num"><?= (int)$c['n_scans'] ?></td>
                <td class="num"><b><?= (int)$c['n_found'] ?></b></td>
                <td class="nowrap muted"><?= fmt_dt($c['last_scan']) ?></td>
                <td class="muted"><?= h($c['username'] ?? '—') ?></td>
                <td class="nowrap muted"><?= fmt_dt($c['created_at']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>
    </div>
    <form method="post" class="panel">
        <h2>Novo caso</h2>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div class="field"><label for="t">Título</label><input type="text" id="t" name="title" required maxlength="200"></div>
        <div class="field"><label for="d">Descrição</label><textarea id="d" name="description" style="font-family:inherit;font-size:14px"></textarea></div>
        <button class="btn btn-primary">Criar caso</button>
    </form>
</div>
<?php layout_footer();
