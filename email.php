<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/EmailScan.php';

$u = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    switch (post('action')) {
        case 'refresh':
            $msgs = [];
            EmailScan::refreshModules(static function (string $m) use (&$msgs) { $msgs[] = $m; });
            audit('email.refresh', implode(' | ', $msgs));
            flash(implode(' ', $msgs) ?: 'Lista atualizada.');
            break;
        case 'autotest':
            if (q1("SELECT id FROM jobs WHERE type = 'autotest' AND status IN ('queued','running') AND payload LIKE '%\"email\":true%'")) {
                flash('Já há um autoteste de email em fila ou a correr.', 'warn');
                break;
            }
            job_add('autotest', ['email' => true], (int)$u['id']);
            audit('email.autotest');
            $busy = q1("SELECT id FROM jobs WHERE type IN ('autotest','sync') AND status = 'running'");
            flash('Autoteste dos módulos de email colocado na fila (1–2 min)' . ($busy ? ' — começa quando terminar o trabalho de manutenção em curso.' : '.'));
            break;
        case 'bulk':
            $sel = array_values(array_filter(array_map('strval', (array)($_POST['sel'] ?? []))));
            if ($sel) {
                $in = implode(',', array_map(static fn($n) => db()->quote($n), $sel));
                if (post('bulk') === 'enable') q("UPDATE email_modules SET enabled = 1, auto_disabled = 0, fail_streak = 0 WHERE name IN ($in)");
                if (post('bulk') === 'disable') q("UPDATE email_modules SET enabled = 0 WHERE name IN ($in)");
                audit('email.bulk', post('bulk') . ' ' . implode(',', $sel));
                flash(count($sel) . ' módulos atualizados.');
            }
            break;
    }
    redirect('email.php');
}

$filter = get('f');
$where = 'removed = 0';
if ($filter === 'fail') $where .= " AND health = 'fail'";
if ($filter === 'off') $where .= ' AND (enabled = 0 OR auto_disabled = 1)';
$mods = q("SELECT * FROM email_modules WHERE $where ORDER BY source DESC, category, name")->fetchAll();
$sum = q1("SELECT COUNT(*) total, SUM(health = 'ok') ok, SUM(health = 'fail') fail, SUM(enabled = 0 OR auto_disabled = 1) off FROM email_modules WHERE removed = 0") ?? [];
// estatística das pesquisas: quantas vezes cada módulo deu erro nos últimos 30 dias
$errs = [];
foreach (q("SELECT r.name, SUM(r.status = 'error') e, COUNT(*) n FROM results r JOIN scans s ON s.id = r.scan_id WHERE s.type = 'email' AND r.created_at >= ? GROUP BY r.name",
    [date('Y-m-d H:i:s', time() - 30 * 86400)])->fetchAll() as $r) $errs[$r['name']] = $r;

$hhVersion = '';
if (EmailScan::holeheAvailable()) {
    $hhVersion = trim((string)shell_exec(escapeshellarg(EmailScan::pythonBin()) . ' -c ' . escapeshellarg('import importlib.metadata as m; print(m.version("holehe"))') . ' 2>/dev/null'));
}

layout_header('Módulos de email', 'email');
?>
<div class="pagehead">
    <div><h1>Módulos de email</h1><div class="sub">Holehe <?= $hhVersion ? 'v' . h($hhVersion) : '<b>não instalado</b>' ?> (<?= h(EmailScan::pythonBin()) ?>) + verificações nativas. Último autoteste: <?= fmt_dt(setting_raw('email_autotest_last_at') ?: null) ?></div></div>
    <div class="actions">
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="refresh"><button class="btn">Atualizar lista</button></form>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="autotest"><button class="btn btn-primary">Autotestar módulos</button></form>
    </div>
</div>
<?php if (!EmailScan::holeheAvailable()): ?>
<div class="flash flash-warn">O Holehe não está instalado. No servidor (altera o sistema): <code>apt install python3-venv &amp;&amp; python3 -m venv /opt/iddrecon-venv &amp;&amp; /opt/iddrecon-venv/bin/pip install holehe</code> — ou volte a correr o <code>install.sh</code> da v<?= h(APP_VERSION) ?>.</div>
<?php endif; ?>
<?php if (setting('hibp_api_key') === ''): ?>
<div class="flash flash-warn">Have I Been Pwned desligado: indique a chave API em <a href="settings.php">Definições</a> (subscrição em haveibeenpwned.com/API/Key).</div>
<?php endif; ?>

<div class="stats">
    <div class="stat"><span class="v"><?= (int)($sum['total'] ?? 0) ?></span><span class="l">Módulos</span></div>
    <div class="stat s-found"><span class="v"><?= (int)($sum['ok'] ?? 0) ?></span><span class="l">Sem falsos positivos</span></div>
    <div class="stat s-warn"><span class="v"><?= (int)($sum['fail'] ?? 0) ?></span><span class="l">Falsos positivos</span></div>
    <div class="stat s-err"><span class="v"><?= (int)($sum['off'] ?? 0) ?></span><span class="l">Desativados</span></div>
</div>

<form method="post" class="panel panel-flush">
    <?= csrf_field() ?><input type="hidden" name="action" value="bulk">
    <div class="filters" style="padding:14px 20px">
        <a class="btn btn-sm <?= $filter === '' ? 'btn-primary' : '' ?>" href="email.php">Todos</a>
        <a class="btn btn-sm <?= $filter === 'fail' ? 'btn-primary' : '' ?>" href="?f=fail">Falsos positivos</a>
        <a class="btn btn-sm <?= $filter === 'off' ? 'btn-primary' : '' ?>" href="?f=off">Desativados</a>
        <span style="flex:1"></span>
        <select name="bulk" style="min-width:200px"><option value="disable">Desativar selecionados</option><option value="enable">Ativar selecionados</option></select>
        <button class="btn">Aplicar</button>
    </div>
    <?php if (!$mods): ?><div class="empty">Sem módulos. Clique em «Atualizar lista».</div><?php else: ?>
    <div class="tablewrap"><table class="list">
        <tr><th><input type="checkbox" onclick="document.querySelectorAll('input[name=\'sel[]\']').forEach(c=>c.checked=this.checked)"></th>
            <th>Módulo</th><th>Domínio</th><th>Origem</th><th>Categoria</th><th>Método</th><th>Autoteste</th><th>Detalhe</th><th class="num">Erros (30 dias)</th><th>Estado</th></tr>
        <?php foreach ($mods as $m): $e = $errs[$m['name']] ?? null; ?>
        <tr id="m-<?= h($m['name']) ?>">
            <td><input type="checkbox" name="sel[]" value="<?= h($m['name']) ?>"></td>
            <td><b><?= h(EmailScan::NATIVE[$m['name']][0] ?? $m['name']) ?></b></td>
            <td class="mono muted"><?= h($m['domain'] ?? '—') ?></td>
            <td><span class="src <?= $m['source'] === 'native' ? 'src-custom' : 'src-maigret' ?>"><?= $m['source'] === 'native' ? 'Nativo' : 'Holehe' ?></span></td>
            <td><span class="tag"><?= h($m['category']) ?></span></td>
            <td class="muted"><?= h($m['method'] ?? '—') ?></td>
            <td class="nowrap"><?= badge($m['health']) ?><div class="muted"><?= fmt_dt($m['last_test_at']) ?></div></td>
            <td class="muted" style="max-width:320px"><?= h($m['detail'] ?? '') ?></td>
            <td class="num"><?= $e ? (int)$e['e'] . ' / ' . (int)$e['n'] : '—' ?></td>
            <td class="nowrap"><?= !$m['enabled'] ? '<span class="badge b-cancelled">Desativado</span>' : ($m['auto_disabled'] ? '<span class="badge b-error">Desativado autom.</span>' : '<span class="badge b-ok">Ativo</span>') ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</form>
<p class="hint">O autoteste usa um email inventado: um módulo que diga que esse email existe tem a lógica partida (falso positivo). Erros e bloqueios não contam como falha.
Holehe © megadose, GPL-3.0 — usado como processo separado, sem alterações.</p>
<?php layout_footer();
