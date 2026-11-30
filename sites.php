<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_admin();

// filtros
$where = ['1=1'];
$p = [];
if (($qq = get('q')) !== '') { $where[] = '(s.name LIKE ? OR s.host LIKE ?)'; $p[] = "%$qq%"; $p[] = "%$qq%"; }
if (($t = (int)get('tier')) > 0) { $where[] = 's.tier = ?'; $p[] = $t; }
if (($hl = get('health')) !== '') { $where[] = 's.health = ?'; $p[] = $hl; }
if (($src = get('source')) !== '') { $where[] = 'EXISTS (SELECT 1 FROM rules r WHERE r.site_id = s.id AND r.source = ? AND r.removed = 0)'; $p[] = $src; }
switch (get('state')) {
    case 'on':   $where[] = 's.enabled = 1 AND s.auto_disabled = 0 AND s.active_rule_id IS NOT NULL'; break;
    case 'off':  $where[] = 's.enabled = 0'; break;
    case 'auto': $where[] = 's.auto_disabled = 1'; break;
    case 'norule': $where[] = 's.active_rule_id IS NULL'; break;
}
if (($tag = get('tag')) !== '') { $where[] = 's.tags LIKE ?'; $p[] = '%"' . $tag . '"%'; }
$w = implode(' AND ', $where);
$filterParams = array_filter(['q' => get('q'), 'tier' => get('tier'), 'health' => get('health'), 'source' => get('source'), 'state' => get('state'), 'tag' => get('tag')]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $back = 'sites.php' . ($filterParams ? '?' . http_build_query($filterParams) : '');
    switch (post('action')) {
        case 'sync':
            if (job_running('sync')) flash('Já há uma sincronização em fila ou a correr.', 'warn');
            else { job_add('sync', [], (int)$u['id']); audit('sync.queue'); flash('Sincronização colocada na fila. Acompanhe em Trabalhos.'); }
            break;
        case 'autotest_all':
            if (job_running('autotest')) flash('Já há um autoteste em fila ou a correr.', 'warn');
            else { job_add('autotest', [], (int)$u['id']); audit('autotest.queue', 'todos'); flash('Autoteste completo colocado na fila. Pode demorar bastante tempo.'); }
            break;
        case 'autotest_filtered':
            $ids = q("SELECT s.id FROM sites s WHERE $w LIMIT 5000", $p)->fetchAll(PDO::FETCH_COLUMN);
            if ($ids) { job_add('autotest', ['site_ids' => array_map('intval', $ids)], (int)$u['id']); audit('autotest.queue', count($ids) . ' sites (filtro)'); flash('Autoteste de ' . count($ids) . ' sites colocado na fila.'); }
            break;
        case 'bulk':
            $sel = array_map('intval', (array)($_POST['sel'] ?? []));
            if ($sel) {
                $in = implode(',', $sel);
                switch (post('bulk')) {
                    case 'enable':  q("UPDATE sites SET enabled = 1, auto_disabled = 0, fail_streak = 0 WHERE id IN ($in)"); break;
                    case 'disable': q("UPDATE sites SET enabled = 0 WHERE id IN ($in)"); break;
                    case 'test':    job_add('autotest', ['site_ids' => $sel], (int)$u['id']); break;
                }
                audit('sites.bulk', post('bulk') . ' ' . count($sel) . ' sites');
                flash(count($sel) . ' sites atualizados.');
            }
            break;
    }
    redirect($back);
}

$per = 100;
$total = (int)qv("SELECT COUNT(*) FROM sites s WHERE $w", $p);
$pages = max(1, (int)ceil($total / $per));
$page = max(1, min($pages, (int)get('p', '1')));
$rows = q("SELECT s.*, r.source AS active_source, r.mode AS active_mode, r.test_detail,
            (SELECT GROUP_CONCAT(source) FROM rules x WHERE x.site_id = s.id AND x.removed = 0) AS sources
           FROM sites s LEFT JOIN rules r ON r.id = s.active_rule_id WHERE $w
           ORDER BY COALESCE(s.rank, 999999), s.name LIMIT $per OFFSET " . (($page - 1) * $per), $p)->fetchAll();

$sum = q1("SELECT COUNT(*) total,
            SUM(enabled = 1 AND auto_disabled = 0 AND active_rule_id IS NOT NULL) active,
            SUM(health = 'ok') ok, SUM(health = 'fail') fail, SUM(auto_disabled = 1) auto, SUM(enabled = 0) off
           FROM sites") ?? [];
$sync = job_running('sync');
$at = job_running('autotest');

layout_header('Sites', 'sites');
?>
<div class="pagehead">
    <div><h1>Sites e regras</h1><div class="sub">Bases WhatsMyName, Sherlock e Maigret fundidas por domínio, mais as regras manuais.</div></div>
    <div class="actions">
        <a class="btn" href="site.php?new=1">Adicionar site</a>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="sync"><button class="btn" <?= $sync ? 'disabled' : '' ?>><?= $sync ? 'Sincronização em curso…' : 'Sincronizar agora' ?></button></form>
        <form method="post" class="inline" data-confirm="Testar todas as regras? Faz dezenas de milhares de pedidos e pode demorar mais de 30 minutos."><?= csrf_field() ?><input type="hidden" name="action" value="autotest_all"><button class="btn btn-primary" <?= $at ? 'disabled' : '' ?>><?= $at ? 'Autoteste em curso…' : 'Autoteste completo' ?></button></form>
    </div>
</div>

<div class="stats">
    <div class="stat"><span class="v"><?= number_format((int)($sum['total'] ?? 0), 0, ',', ' ') ?></span><span class="l">Sites</span></div>
    <div class="stat"><span class="v"><?= number_format((int)($sum['active'] ?? 0), 0, ',', ' ') ?></span><span class="l">Ativos</span></div>
    <div class="stat s-found"><span class="v"><?= number_format((int)($sum['ok'] ?? 0), 0, ',', ' ') ?></span><span class="l">Validados</span></div>
    <div class="stat s-warn"><span class="v"><?= number_format((int)($sum['fail'] ?? 0), 0, ',', ' ') ?></span><span class="l">Falharam no teste</span></div>
    <div class="stat s-err"><span class="v"><?= number_format((int)($sum['auto'] ?? 0), 0, ',', ' ') ?></span><span class="l">Desativados autom.</span></div>
    <div class="stat"><span class="v"><?= number_format((int)($sum['off'] ?? 0), 0, ',', ' ') ?></span><span class="l">Desativados manual.</span></div>
</div>

<div class="panel">
    <form class="filters" method="get">
        <input type="search" name="q" value="<?= h(get('q')) ?>" placeholder="Nome ou domínio…">
        <select name="tier">
            <option value="">Todos os âmbitos</option>
            <option value="1" <?= get('tier') === '1' ? 'selected' : '' ?>>1 — Rápido</option>
            <option value="2" <?= get('tier') === '2' ? 'selected' : '' ?>>2 — Normal</option>
            <option value="3" <?= get('tier') === '3' ? 'selected' : '' ?>>3 — Completo (fóruns)</option>
        </select>
        <select name="health">
            <option value="">Todos os testes</option>
            <?php foreach (['ok', 'fail', 'untested'] as $x): ?><option value="<?= $x ?>" <?= get('health') === $x ? 'selected' : '' ?>><?= h(status_label($x)) ?></option><?php endforeach; ?>
        </select>
        <select name="source">
            <option value="">Todas as origens</option>
            <?php foreach (['wmn', 'sherlock', 'maigret', 'custom'] as $x): ?><option value="<?= $x ?>" <?= get('source') === $x ? 'selected' : '' ?>><?= h(source_label($x)) ?></option><?php endforeach; ?>
        </select>
        <select name="state">
            <option value="">Todos os estados</option>
            <option value="on" <?= get('state') === 'on' ? 'selected' : '' ?>>Ativos</option>
            <option value="off" <?= get('state') === 'off' ? 'selected' : '' ?>>Desativados manualmente</option>
            <option value="auto" <?= get('state') === 'auto' ? 'selected' : '' ?>>Desativados automaticamente</option>
            <option value="norule" <?= get('state') === 'norule' ? 'selected' : '' ?>>Sem regra utilizável</option>
        </select>
        <input type="text" name="tag" value="<?= h(get('tag')) ?>" placeholder="Categoria" style="min-width:120px">
        <button class="btn">Filtrar</button>
        <?php if ($filterParams): ?><a class="btn" href="sites.php">Limpar</a><?php endif; ?>
    </form>
    <?php if ($filterParams && $total > 0): ?>
    <form method="post" style="margin-top:12px">
        <?= csrf_field() ?><input type="hidden" name="action" value="autotest_filtered">
        <button class="btn btn-sm">Autotestar os <?= number_format(min($total, 5000), 0, ',', ' ') ?> sites deste filtro</button>
    </form>
    <?php endif; ?>
</div>

<form method="post" class="panel panel-flush">
    <?= csrf_field() ?><input type="hidden" name="action" value="bulk">
    <div class="filters" style="padding:14px 20px">
        <b><?= number_format($total, 0, ',', ' ') ?> sites</b>
        <span style="flex:1"></span>
        <select name="bulk" style="min-width:200px">
            <option value="test">Autotestar selecionados</option>
            <option value="enable">Ativar selecionados</option>
            <option value="disable">Desativar selecionados</option>
        </select>
        <button class="btn">Aplicar</button>
    </div>
    <?php if (!$rows): ?><div class="empty">Sem sites. Clique em «Sincronizar agora».</div><?php else: ?>
    <div class="tablewrap"><table class="list">
        <tr><th><input type="checkbox" onclick="document.querySelectorAll('input[name=\'sel[]\']').forEach(c=>c.checked=this.checked)"></th>
            <th>Site</th><th>Domínio</th><th>Origens</th><th>Regra ativa</th><th>Teste</th><th>Âmbito</th><th class="num">Rank</th><th>Categorias</th><th>Estado</th></tr>
        <?php foreach ($rows as $s): ?>
        <tr>
            <td><input type="checkbox" name="sel[]" value="<?= (int)$s['id'] ?>"></td>
            <td><a href="site.php?id=<?= (int)$s['id'] ?>"><b><?= h($s['name']) ?></b></a></td>
            <td class="mono muted"><?= h(site_host($s['host'])) ?></td>
            <td class="nowrap"><?php foreach (array_unique(explode(',', (string)$s['sources'])) as $x) if ($x) echo '<span class="src src-' . h($x) . '">' . h(source_label($x)) . '</span>'; ?></td>
            <td class="nowrap"><?= $s['active_source'] ? h(source_label($s['active_source'])) . ' <span class="muted">· ' . h($s['active_mode']) . '</span>' : '<span class="muted">—</span>' ?></td>
            <td title="<?= h($s['test_detail']) ?>"><?= badge($s['health']) ?></td>
            <td class="num"><?= (int)$s['tier'] ?></td>
            <td class="num muted"><?= $s['rank'] ? number_format((int)$s['rank'], 0, ',', ' ') : '—' ?></td>
            <td><?= tags_html($s['tags'], 3) ?></td>
            <td class="nowrap"><?= !$s['enabled'] ? '<span class="badge b-cancelled">Desativado</span>' : ($s['auto_disabled'] ? '<span class="badge b-error">Desativado autom.</span>' : ($s['active_rule_id'] ? '<span class="badge b-ok">Ativo</span>' : '<span class="badge b-uncertain">Sem regra</span>')) ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?= pager($page, $pages, $filterParams) ?>
    <?php endif; ?>
</form>
<?php layout_footer();
