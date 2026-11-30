<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete') {
    csrf_check();
    require_admin();
    $id = (int)post('id');
    if (q("DELETE FROM scans WHERE id = ? AND status NOT IN ('queued','running')", [$id])->rowCount()) {
        audit('scan.delete', "#$id");
        flash('Pesquisa apagada.');
    } else {
        flash('Não é possível apagar uma pesquisa em fila ou a correr — cancele-a primeiro.', 'err');
    }
    redirect('scans.php');
}

$where = ['1=1'];
$p = [];
if ($u['role'] !== 'admin') { $where[] = '(s.user_id = ? OR s.case_id IS NOT NULL)'; $p[] = (int)$u['id']; }
if (($qq = get('q')) !== '') { $where[] = 's.query LIKE ?'; $p[] = '%' . $qq . '%'; }
if (($st = get('status')) !== '') { $where[] = 's.status = ?'; $p[] = $st; }
if (($cid = (int)get('case')) > 0) { $where[] = 's.case_id = ?'; $p[] = $cid; }
$w = implode(' AND ', $where);

$per = 50;
$total = (int)qv("SELECT COUNT(*) FROM scans s WHERE $w", $p);
$pages = max(1, (int)ceil($total / $per));
$page = max(1, min($pages, (int)get('p', '1')));
$rows = q("SELECT s.*, c.title AS case_title, us.username FROM scans s LEFT JOIN cases c ON c.id = s.case_id LEFT JOIN users us ON us.id = s.user_id
           WHERE $w ORDER BY s.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p)->fetchAll();
$cases = q('SELECT id, title FROM cases ORDER BY title')->fetchAll();

layout_header('Histórico', 'scans');
?>
<div class="pagehead">
    <div><h1>Histórico de pesquisas</h1><div class="sub"><?= number_format($total, 0, ',', ' ') ?> pesquisas</div></div>
    <div class="actions"><a class="btn btn-primary" href="index.php">Nova pesquisa</a></div>
</div>
<div class="panel">
    <form class="filters" method="get">
        <input type="search" name="q" value="<?= h(get('q')) ?>" placeholder="Username ou email…">
        <select name="status">
            <option value="">Todos os estados</option>
            <?php foreach (['queued', 'running', 'done', 'cancelled', 'error'] as $s): ?>
                <option value="<?= $s ?>" <?= get('status') === $s ? 'selected' : '' ?>><?= h(status_label($s)) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="case">
            <option value="">Todos os casos</option>
            <?php foreach ($cases as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)get('case') === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['title']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn">Filtrar</button>
    </form>
</div>
<div class="panel panel-flush">
    <?php if (!$rows): ?><div class="empty">Sem pesquisas.</div><?php else: ?>
    <div class="tablewrap"><table class="list">
        <tr><th>#</th><th>Pesquisado</th><th>Âmbito</th><th>Caso</th><th>Estado</th><th class="num">Encontrados</th><th class="num">Sites</th><th>Utilizador</th><th>Data</th><?php if (is_admin()): ?><th></th><?php endif; ?></tr>
        <?php foreach ($rows as $s): ?>
        <tr>
            <td class="muted"><?= (int)$s['id'] ?></td>
            <td><a href="scan.php?id=<?= (int)$s['id'] ?>"><b><?= h($s['query']) ?></b></a></td>
            <td><?= $s['type'] === 'email' ? '<span class="badge b-running">Email</span>' : h(profile_label($s['profile'])) ?></td>
            <td><?= $s['case_title'] ? '<a href="case.php?id=' . (int)$s['case_id'] . '">' . h($s['case_title']) . '</a>' : '<span class="muted">—</span>' ?></td>
            <td><?= badge($s['status']) ?></td>
            <td class="num"><b><?= (int)$s['found_count'] ?></b></td>
            <td class="num"><?= (int)$s['done_count'] ?> / <?= (int)$s['total'] ?></td>
            <td class="muted"><?= h($s['username'] ?? '—') ?></td>
            <td class="nowrap muted"><?= fmt_dt($s['created_at']) ?></td>
            <?php if (is_admin()): ?>
            <td class="num"><?php if (!in_array($s['status'], ['queued', 'running'], true)): ?><form method="post" class="inline" data-confirm="Apagar esta pesquisa e os resultados?"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><button class="btn btn-sm btn-danger">Apagar</button></form><?php endif; ?></td>
            <?php endif; ?>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?= pager($page, $pages, array_filter(['q' => get('q'), 'status' => get('status'), 'case' => get('case')])) ?>
    <?php endif; ?>
</div>
<?php layout_footer();
