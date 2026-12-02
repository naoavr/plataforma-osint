<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/Scan.php';

$u = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $query = post('username');
    $isEmail = EmailScan::valid($query);
    if (!$isEmail) $query = ltrim($query, '@');
    if (!$isEmail && !valid_username_query($query)) {
        flash('Username inválido (sem espaços, barras ou aspas; máx. 100 caracteres).', 'err');
        redirect('index.php');
    }
    $limit = (int)setting('scan_limit_hour');
    if ($limit > 0 && $u['role'] !== 'admin' && Scan::userHourCount((int)$u['id']) >= $limit) {
        flash("Atingiu o limite de $limit pesquisas por hora.", 'err');
        redirect('index.php');
    }
    $caseId = (int)post('case_id') ?: null;
    if ($caseId && !q1('SELECT id FROM cases WHERE id = ?', [$caseId])) $caseId = null;
    if ($isEmail) {
        $id = Scan::createEmail(strtolower($query), ['nopr' => post('nopr') !== '', 'nsfw' => post('email_nsfw') !== ''], $caseId, (int)$u['id']);
        redirect('scan.php?id=' . $id);
    }
    $id = Scan::create($query, [
        'profile' => post('profile', 'quick'),
        'nsfw'    => post('nsfw') !== '',
        'strict'  => post('strict') !== '',
        'nocache' => post('nocache') !== '',
        'tags'    => array_map('strval', (array)($_POST['tags'] ?? [])),
    ], $caseId, (int)$u['id']);
    redirect('scan.php?id=' . $id);
}

// tags mais comuns
$tagCount = [];
foreach (q('SELECT tags FROM sites WHERE enabled = 1 AND auto_disabled = 0 AND active_rule_id IS NOT NULL AND tags IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    foreach (jdec($t) as $x) if ($x !== 'nsfw') $tagCount[$x] = ($tagCount[$x] ?? 0) + 1;
}
arsort($tagCount);
$tagCount = array_slice($tagCount, 0, 40, true);
ksort($tagCount);

$profiles = [];
foreach (array_keys(Scan::TIERS) as $p) $profiles[$p] = Scan::countSites(['profile' => $p]);

$cases = q('SELECT id, title FROM cases WHERE archived = 0 ORDER BY id DESC')->fetchAll();
$emailMods = EmailScan::countModules();
$emailEngines = array_map([EmailScan::class, 'engineLabel'], EmailScan::activeEngines());
$preCase = (int)get('case');

$recent = q('SELECT s.*, c.title AS case_title, u.username FROM scans s LEFT JOIN cases c ON c.id = s.case_id LEFT JOIN users u ON u.id = s.user_id
             ' . ($u['role'] === 'admin' ? '' : 'WHERE s.user_id = ' . (int)$u['id']) . ' ORDER BY s.id DESC LIMIT 12')->fetchAll();

$st = [
    'sites'  => (int)qv('SELECT COUNT(*) FROM sites WHERE enabled = 1 AND auto_disabled = 0 AND active_rule_id IS NOT NULL'),
    'ok'     => (int)qv("SELECT COUNT(*) FROM sites WHERE enabled = 1 AND auto_disabled = 0 AND health = 'ok'"),
    'fail'   => (int)qv("SELECT COUNT(*) FROM sites WHERE health = 'fail' OR auto_disabled = 1"),
    'scans'  => (int)qv('SELECT COUNT(*) FROM scans'),
];
$lastSync = max(setting_raw('sync_wmn_at'), setting_raw('sync_sherlock_at'), setting_raw('sync_maigret_at'));

layout_header('Pesquisa', 'index');
?>
<div class="pagehead">
    <div>
        <h1>Pesquisa de username ou email</h1>
        <div class="sub">Username: em que sites existe um perfil com esse nome. Email: em que serviços o email está registado.</div>
    </div>
</div>

<?php if ($st['sites'] === 0): ?>
    <div class="flash flash-warn">A base de sites está vazia. <?= is_admin() ? 'Vá a <a href="sites.php">Sites</a> e clique em «Sincronizar agora».' : 'Peça a um administrador para sincronizar as bases.' ?></div>
<?php endif; ?>

<div class="stats">
    <div class="stat"><span class="v"><?= number_format($st['sites'], 0, ',', ' ') ?></span><span class="l">Sites ativos</span></div>
    <div class="stat s-found"><span class="v"><?= number_format($st['ok'], 0, ',', ' ') ?></span><span class="l">Validados no autoteste</span></div>
    <div class="stat s-warn"><span class="v"><?= number_format($st['fail'], 0, ',', ' ') ?></span><span class="l">Com falha / desativados</span></div>
    <div class="stat"><span class="v"><?= number_format($st['scans'], 0, ',', ' ') ?></span><span class="l">Pesquisas feitas</span></div>
    <div class="stat"><span class="v" style="font-size:16px"><?= fmt_dt($lastSync ?: null) ?></span><span class="l">Última sincronização</span></div>
    <div class="stat"><span class="v" style="font-size:16px"><?= fmt_dt(setting_raw('autotest_last_at') ?: null) ?></span><span class="l">Último autoteste</span></div>
</div>

<form method="post" id="scanform" class="panel">
    <?= csrf_field() ?>
    <div class="field">
        <div class="searchbox">
            <input type="text" name="username" id="q" placeholder="username (ex.: joaosilva) ou email (ex.: joao@exemplo.pt)" required autofocus autocomplete="off" spellcheck="false">
            <button class="btn btn-primary">Pesquisar</button>
        </div>
    </div>
    <div class="field"><span class="badge b-running" id="qmode">Username</span></div>
    <div class="grid g-main">
        <div>
            <div class="email-only" style="display:none">
                <div class="field">
                    <label>Pesquisa por email</label>
                    <p class="hint" style="margin-top:0"><?= $emailMods ?> módulos: <?= $emailEngines ? h(implode(' + ', $emailEngines)) : '<b>nenhum motor instalado</b>' ?> + domínio/MX + perfil Gravatar<?= setting('hibp_api_key') !== '' ? ' + Have I Been Pwned' : ' (Have I Been Pwned: indique a chave API nas Definições)' ?>.
                    Os módulos verificam formulários de registo, login e recuperação de password. Os do user-scanner que podem avisar o dono nunca correm; ainda assim, não há garantia absoluta de discrição.</p>
                </div>
                <div class="field"><label class="check"><input type="checkbox" name="nopr" value="1"> Excluir módulos de recuperação de password (Adobe, Mail.ru, OK.ru, Samsung)</label><small>Mais discreto; estes módulos devolvem às vezes parte do telefone ou do email de recuperação.</small></div>
                <div class="field"><label class="check"><input type="checkbox" name="email_nsfw" value="1"> Incluir sites adultos (user-scanner)</label></div>
            </div>
            <div class="user-only">
            <div class="field">
                <label>Âmbito</label>
                <div class="seg">
                    <?php foreach ($profiles as $p => $n): ?>
                    <label><input type="radio" name="profile" value="<?= $p ?>" <?= $p === 'quick' ? 'checked' : '' ?>>
                        <span><b><?= h(profile_label($p)) ?></b><small><?= number_format($n, 0, ',', ' ') ?> sites<?= $p === 'quick' ? ' · ~1 min' : ($p === 'normal' ? ' · ~3 min' : ' · fóruns incl.') ?></small></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="field">
                <label>Categorias <small style="display:inline">(nenhuma selecionada = todas)</small></label>
                <div class="chips">
                    <?php foreach ($tagCount as $t => $n): ?>
                        <label><input type="checkbox" name="tags[]" value="<?= h($t) ?>"><span><?= h($t) ?> <small class="muted"><?= $n ?></small></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
            </div>
        </div>
        <div>
            <div class="field">
                <label for="case">Caso</label>
                <select name="case_id" id="case">
                    <option value="">— sem caso —</option>
                    <?php foreach ($cases as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $preCase === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="user-only">
            <div class="field"><label class="check"><input type="checkbox" name="strict" value="1"> Só sites validados no autoteste</label><small>Menos sites, mas quase sem falsos positivos.</small></div>
            <div class="field"><label class="check"><input type="checkbox" name="nsfw" value="1"> Incluir sites para adultos</label></div>
            <div class="field"><label class="check"><input type="checkbox" name="nocache" value="1"> Ignorar cache (<?= (int)setting('cache_hours') ?> h)</label></div>
            <div class="field"><b id="sitecount">—</b> <span class="muted">a verificar</span></div>
            </div>
        </div>
    </div>
</form>

<div class="panel panel-flush">
    <h2>Pesquisas recentes <a class="btn btn-sm" href="scans.php">Ver todas</a></h2>
    <?php if (!$recent): ?>
        <div class="empty">Ainda não há pesquisas.</div>
    <?php else: ?>
    <div class="tablewrap"><table class="list">
        <tr><th>#</th><th>Pesquisado</th><th>Âmbito</th><th>Caso</th><th>Estado</th><th class="num">Encontrados</th><th class="num">Sites</th><?php if (is_admin()): ?><th>Utilizador</th><?php endif; ?><th>Data</th></tr>
        <?php foreach ($recent as $s): ?>
        <tr>
            <td class="muted"><?= (int)$s['id'] ?></td>
            <td><a href="scan.php?id=<?= (int)$s['id'] ?>"><b><?= h($s['query']) ?></b></a></td>
            <td><?= $s['type'] === 'email' ? '<span class="badge b-running">Email</span>' : h(profile_label($s['profile'])) ?></td>
            <td><?= $s['case_title'] ? '<a href="case.php?id=' . (int)$s['case_id'] . '">' . h($s['case_title']) . '</a>' : '<span class="muted">—</span>' ?></td>
            <td><?= badge($s['status']) ?></td>
            <td class="num"><b><?= (int)$s['found_count'] ?></b></td>
            <td class="num"><?= (int)$s['done_count'] ?> / <?= (int)$s['total'] ?></td>
            <?php if (is_admin()): ?><td class="muted"><?= h($s['username'] ?? '—') ?></td><?php endif; ?>
            <td class="nowrap muted"><?= fmt_dt($s['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</div>
<?php layout_footer();
