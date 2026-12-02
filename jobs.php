<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)post('id');
    if (post('action') === 'cancel') {
        $j = q1('SELECT * FROM jobs WHERE id = ?', [$id]);
        if ($j && ($j['status'] === 'queued' || ($j['status'] === 'running' && in_array($j['type'], ['scan', 'autotest'], true)))) {
            q("UPDATE jobs SET status = 'cancelled', finished_at = ? WHERE id = ?", [now(), $id]);
            if ($j['type'] === 'scan') {
                q("UPDATE scans SET status = 'cancelled', finished_at = ? WHERE id = ? AND status IN ('queued','running')", [now(), (int)(jdec($j['payload'])['scan_id'] ?? 0)]);
            }
            audit('job.cancel', "#$id {$j['type']}");
            flash('Trabalho cancelado.');
        }
    } elseif (post('action') === 'purge') {
        $n = q("DELETE FROM jobs WHERE status IN ('done','error','cancelled') AND created_at < ?", [date('Y-m-d H:i:s', time() - 7 * 86400)])->rowCount();
        audit('job.purge', "$n");
        flash("$n trabalhos antigos apagados.");
    }
    redirect('jobs.php');
}

$rows = q('SELECT j.*, us.username FROM jobs j LEFT JOIN users us ON us.id = j.created_by ORDER BY j.id DESC LIMIT 100')->fetchAll();
$live = (bool)array_filter($rows, static fn($j) => in_array($j['status'], ['queued', 'running'], true));
$types = ['scan' => 'Pesquisa', 'avatars' => 'Avatares', 'sync' => 'Sincronização', 'autotest' => 'Autoteste'];

layout_header('Trabalhos', 'jobs');
?>
<div class="pagehead" <?= $live ? 'data-autorefresh="5"' : '' ?>>
    <div><h1>Trabalhos</h1><div class="sub">Fila do worker: pesquisas, sincronizações e autotestes.<?= $live ? ' A página atualiza sozinha.' : '' ?></div></div>
    <div class="actions">
        <span class="badge <?= worker_alive('scan') ? 'b-ok' : 'b-error' ?>">Worker pesquisas: <?= worker_alive('scan') ? 'ativo' : 'parado' ?></span>
        <span class="badge <?= worker_alive('sync_autotest') ? 'b-ok' : 'b-error' ?>">Worker manutenção: <?= worker_alive('sync_autotest') ? 'ativo' : 'parado' ?></span>
        <form method="post" class="inline" data-confirm="Apagar trabalhos terminados com mais de 7 dias?"><?= csrf_field() ?><input type="hidden" name="action" value="purge"><button class="btn">Limpar antigos</button></form>
    </div>
</div>
<?php if (!worker_alive('scan') || !worker_alive('sync_autotest')): ?>
<div class="flash flash-warn">Há workers parados. No servidor: <code>systemctl status 'iddrecon-worker@*'</code> e <code>journalctl -u iddrecon-worker@scan -n 50</code></div>
<?php endif; ?>
<div class="panel panel-flush">
    <?php if (!$rows): ?><div class="empty">Sem trabalhos.</div><?php else: ?>
    <div class="tablewrap"><table class="list">
        <tr><th>#</th><th>Tipo</th><th>Worker</th><th>Estado</th><th>Progresso</th><th style="width:40%">Registo</th><th>Pedido por</th><th>Criado</th><th>Terminado</th><th></th></tr>
        <?php foreach ($rows as $j): $pl = jdec($j['payload']); ?>
        <tr>
            <td class="muted"><?= (int)$j['id'] ?></td>
            <td class="nowrap"><?= h($types[$j['type']] ?? $j['type']) ?><?= $j['type'] === 'autotest' && !empty($pl['email']) ? ' (email)' : '' ?>
                <?php if (in_array($j['type'], ['scan', 'avatars'], true) && !empty($pl['scan_id'])): ?> <a href="scan.php?id=<?= (int)$pl['scan_id'] ?>">#<?= (int)$pl['scan_id'] ?></a><?php endif; ?>
                <?php if ($j['type'] === 'autotest' && !empty($pl['site_ids'])): ?><div class="muted"><?= count($pl['site_ids']) ?> sites</div><?php endif; ?></td>
            <td class="muted nowrap"><?= h($j['worker'] ?? '—') ?></td>
            <td><?= badge($j['status']) ?></td>
            <td class="nowrap"><?= h($j['progress'] ?? '') ?></td>
            <td><?php if ($j['message']): ?><pre class="log"><?= h($j['message']) ?></pre><?php endif; ?></td>
            <td class="muted"><?= h($j['username'] ?? 'sistema') ?></td>
            <td class="nowrap muted"><?= fmt_dt($j['created_at']) ?></td>
            <td class="nowrap muted"><?= fmt_dt($j['finished_at']) ?></td>
            <td><?php if ($j['status'] === 'queued' || ($j['status'] === 'running' && $j['type'] !== 'sync')): ?><form method="post" class="inline" data-confirm="Cancelar este trabalho?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$j['id'] ?>"><button class="btn btn-sm btn-danger">Cancelar</button></form><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</div>
<?php layout_footer();
