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
            $runs = 1 + count(EmailScan::knownEmails());
            flash("Autoteste dos módulos de email colocado na fila ($runs passagem(ns), ~" . (2 * $runs) . ' min)' . ($busy ? ' — começa quando terminar o trabalho de manutenção em curso.' : '.'));
            break;
        case 'bulk':
            $sel = array_values(array_filter(array_map('strval', (array)($_POST['sel'] ?? []))));
            if ($sel) {
                $in = implode(',', array_map(static fn($n) => db()->quote($n), $sel));
                switch (post('bulk')) {
                    case 'enable':   q("UPDATE email_modules SET enabled = 1, auto_disabled = 0, fail_streak = 0 WHERE name IN ($in)"); break;
                    case 'disable':  q("UPDATE email_modules SET enabled = 0 WHERE name IN ($in)"); break;
                    case 'expect':   q("UPDATE email_modules SET expected = 1 WHERE name IN ($in)"); break;
                    case 'unexpect': q("UPDATE email_modules SET expected = 0 WHERE name IN ($in)"); break;
                }
                audit('email.bulk', post('bulk') . ' ' . implode(',', $sel));
                flash(count($sel) . ' módulos atualizados.');
            }
            break;
    }
    redirect('email.php' . (get('f') !== '' || get('src') !== '' ? '?' . http_build_query(['f' => get('f'), 'src' => get('src')]) : ''));
}

$filter = get('f');
$srcF = get('src');
$where = 'removed = 0';
$args = [];
if ($filter === 'fail') $where .= " AND health = 'fail'";
if ($filter === 'unconfirmed') $where .= " AND health = 'unconfirmed'";
if ($filter === 'ok') $where .= " AND health = 'ok'";
if ($filter === 'expected') $where .= ' AND expected = 1';
if ($filter === 'off') $where .= ' AND (enabled = 0 OR auto_disabled = 1)';
if ($srcF !== '' && ($srcF === 'native' || isset(EmailScan::ENGINES[$srcF]))) { $where .= ' AND source = ?'; $args[] = $srcF; }
$mods = q("SELECT * FROM email_modules WHERE $where ORDER BY CASE source WHEN 'native' THEN 0 WHEN 'user-scanner' THEN 1 ELSE 2 END, category, COALESCE(label, name)", $args)->fetchAll();
$sum = q1("SELECT COUNT(*) total, SUM(health = 'ok') ok, SUM(health = 'unconfirmed') unc, SUM(health = 'fail') fail, SUM(enabled = 0 OR auto_disabled = 1) off FROM email_modules WHERE removed = 0") ?? [];
// estatística das pesquisas: quantas vezes cada módulo deu erro nos últimos 30 dias
$errs = [];
foreach (q("SELECT r.name, SUM(r.status = 'error') e, COUNT(*) n FROM results r JOIN scans s ON s.id = r.scan_id WHERE s.type = 'email' AND r.created_at >= ? GROUP BY r.name",
    [date('Y-m-d H:i:s', time() - 30 * 86400)])->fetchAll() as $r) $errs[$r['name']] = $r;

$versions = EmailScan::engineVersions();
$known = count(EmailScan::knownEmails());
$qs = static function (array $p) use ($filter, $srcF): string {
    $q = http_build_query(array_filter(array_merge(['f' => $filter, 'src' => $srcF], $p), static fn($v) => $v !== ''));
    return $q === '' ? '' : '?' . $q;
};

layout_header('Módulos de email', 'email');
?>
<div class="pagehead">
    <div><h1>Módulos de email</h1><div class="sub">
        <?php foreach (EmailScan::ENGINES as $k => $e): ?>
            <?= h($e[0]) ?> <?= $versions[$k] ? 'v' . h($versions[$k]) . (EmailScan::engineActive($k) ? '' : ' (desligado)') : '<b>não instalado</b>' ?> ·
        <?php endforeach; ?>
        verificações nativas (<?= h(EmailScan::pythonBin()) ?>). Último autoteste: <?= fmt_dt(setting_raw('email_autotest_last_at') ?: null) ?> · <?= $known ?> conta(s) de teste
    </div></div>
    <div class="actions">
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="refresh"><button class="btn">Atualizar lista</button></form>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="autotest"><button class="btn btn-primary">Autotestar módulos</button></form>
    </div>
</div>
<?php $missing = array_keys(array_filter($versions, static fn($v) => $v === null)); if ($missing): ?>
<div class="flash flash-warn"><?= h(implode(' e ', array_map(static fn($k) => EmailScan::ENGINES[$k][0], $missing))) ?> não instalado. No servidor (altera o sistema): <code><?= h(dirname(EmailScan::pythonBin())) ?>/pip install <?= h(implode(' ', array_map(static fn($k) => EmailScan::ENGINES[$k][2], $missing))) ?></code> — ou volte a correr o <code>install.sh</code> da v<?= h(APP_VERSION) ?>.</div>
<?php endif; ?>
<?php if (!$known): ?>
<div class="flash flash-warn">Sem contas de teste: o autoteste só deteta módulos que dizem «existe» para tudo, não os que dizem sempre «não existe». Indique até 5 emails seus em <a href="settings.php">Definições → Email</a>.</div>
<?php endif; ?>
<?php if (setting('hibp_api_key') === ''): ?>
<div class="flash flash-warn">Have I Been Pwned desligado: indique a chave API em <a href="settings.php">Definições</a> (subscrição em haveibeenpwned.com/API/Key).</div>
<?php endif; ?>

<div class="stats">
    <div class="stat"><span class="v"><?= (int)($sum['total'] ?? 0) ?></span><span class="l">Módulos</span></div>
    <div class="stat s-found"><span class="v"><?= (int)($sum['ok'] ?? 0) ?></span><span class="l">Confirmados</span></div>
    <div class="stat s-warn"><span class="v"><?= (int)($sum['unc'] ?? 0) ?></span><span class="l">Sem confirmação</span></div>
    <div class="stat s-err"><span class="v"><?= (int)($sum['fail'] ?? 0) ?></span><span class="l">Em falha</span></div>
    <div class="stat"><span class="v"><?= (int)($sum['off'] ?? 0) ?></span><span class="l">Desativados</span></div>
</div>

<form method="post" class="panel panel-flush" action="email.php<?= h($qs([])) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="bulk">
    <div class="filters" style="padding:14px 20px">
        <?php foreach (['' => 'Todos', 'ok' => 'Confirmados', 'unconfirmed' => 'Sem confirmação', 'fail' => 'Em falha', 'expected' => 'Esperados', 'off' => 'Desativados'] as $fk => $fl): ?>
            <a class="btn btn-sm <?= $filter === $fk ? 'btn-primary' : '' ?>" href="email.php<?= h($qs(['f' => $fk])) ?>"><?= h($fl) ?></a>
        <?php endforeach; ?>
        <select onchange="location.href='email.php'+this.value" style="min-width:160px">
            <?php foreach (['' => 'Todos os motores', 'native' => 'Nativos'] + array_map(static fn($e) => $e[0], EmailScan::ENGINES) as $sk => $sl): ?>
                <option value="<?= h($qs(['src' => $sk])) ?>" <?= $srcF === $sk ? 'selected' : '' ?>><?= h($sl) ?></option>
            <?php endforeach; ?>
        </select>
        <span style="flex:1"></span>
        <select name="bulk" style="min-width:220px">
            <option value="disable">Desativar selecionados</option>
            <option value="enable">Ativar selecionados</option>
            <option value="expect">Marcar como «esperado»</option>
            <option value="unexpect">Tirar «esperado»</option>
        </select>
        <button class="btn">Aplicar</button>
    </div>
    <?php if (!$mods): ?><div class="empty">Sem módulos. Clique em «Atualizar lista».</div><?php else: ?>
    <div class="tablewrap"><table class="list">
        <tr><th><input type="checkbox" onclick="document.querySelectorAll('input[name=\'sel[]\']').forEach(c=>c.checked=this.checked)"></th>
            <th>Módulo</th><th>Domínio</th><th>Motor</th><th>Categoria</th><th>Autoteste</th><th>Conta de teste</th><th>Detalhe</th><th class="num">Erros (30 dias)</th><th>Estado</th></tr>
        <?php foreach ($mods as $m): $e = $errs[$m['name']] ?? null; ?>
        <tr id="m-<?= h($m['name']) ?>">
            <td><input type="checkbox" name="sel[]" value="<?= h($m['name']) ?>"></td>
            <td><b><?= h(EmailScan::NATIVE[$m['name']][0] ?? ($m['label'] ?: $m['name'])) ?></b><?= (int)$m['expected'] ? ' <span class="star" title="Esperado: uma das contas de teste tem conta neste serviço">★</span>' : '' ?>
                <?php if ($m['label'] && $m['source'] !== 'native'): ?><div class="muted mono"><?= h($m['name']) ?></div><?php endif; ?></td>
            <td class="mono muted"><?= h($m['domain'] ?? '—') ?></td>
            <td><span class="src <?= ['native' => 'src-custom', 'holehe' => 'src-maigret', 'user-scanner' => 'src-us'][$m['source']] ?? 'src-wmn' ?>"><?= h(EmailScan::engineLabel($m['source'])) ?></span></td>
            <td><span class="tag"><?= h($m['category']) ?></span></td>
            <td class="nowrap"><?= badge($m['health']) ?><div class="muted"><?= fmt_dt($m['last_test_at']) ?></div></td>
            <td class="nowrap"><?= $m['last_positive_at'] ? '<span class="badge b-found">Encontrou</span><div class="muted">' . fmt_dt($m['last_positive_at']) . '</div>' : '<span class="muted">—</span>' ?></td>
            <td class="muted" style="max-width:340px"><?= h($m['detail'] ?? '') ?><?= $m['positive_detail'] && $m['source'] !== 'native' ? '<div>' . h($m['positive_detail']) . '</div>' : '' ?></td>
            <td class="num"><?= $e ? (int)$e['e'] . ' / ' . (int)$e['n'] : '—' ?></td>
            <td class="nowrap"><?= !$m['enabled'] ? '<span class="badge b-cancelled">Desativado</span>' : ($m['auto_disabled'] ? '<span class="badge b-error">Desativado autom.</span>' : '<span class="badge b-ok">Ativo</span>') ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</form>
<p class="hint">O autoteste faz duas verificações. <b>Negativa</b>: um email inventado — um módulo que diga que existe tem a lógica partida (falso positivo; pode ser desativado automaticamente).
<b>Positiva</b>: as suas contas de teste — um módulo que nunca encontra nenhuma fica «Sem confirmação» (os resultados «não encontrado» dele valem pouco);
um módulo que encontrava uma conta e deixou de encontrar fica «Em falha» (regressão); um módulo marcado como «esperado» (★) que não encontra fica «Em falha».
Erros e bloqueios não contam. Holehe © megadose (GPL-3.0) e user-scanner © kaifcodec (MIT) — usados como processos separados, sem alterações.</p>
<?php layout_footer();
