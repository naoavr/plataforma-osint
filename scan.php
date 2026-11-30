<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_login();
$scan = q1('SELECT s.*, c.title AS case_title, us.username FROM scans s LEFT JOIN cases c ON c.id = s.case_id LEFT JOIN users us ON us.id = s.user_id WHERE s.id = ?', [(int)get('id')]);
if (!$scan || !can_view_scan($scan)) {
    http_response_code(404);
    layout_header('Pesquisa');
    echo '<div class="flash flash-err">Pesquisa não encontrada.</div>';
    layout_footer();
    exit;
}

// mover para um caso
$canManage = $u['role'] === 'admin' || (int)$scan['user_id'] === (int)$u['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'case') {
    csrf_check();
    if (!$canManage) { flash('Só o autor da pesquisa ou um admin a pode mudar de caso.', 'err'); redirect('scan.php?id=' . $scan['id']); }
    $cid = (int)post('case_id') ?: null;
    if ($cid && !q1('SELECT id FROM cases WHERE id = ?', [$cid])) $cid = null;
    q('UPDATE scans SET case_id = ? WHERE id = ?', [$cid, $scan['id']]);
    audit('scan.case', "#{$scan['id']} → caso " . ($cid ?? '—'));
    flash('Pesquisa associada ao caso.');
    redirect('scan.php?id=' . $scan['id']);
}

$opt = jdec($scan['options']);
$isEmail = $scan['type'] === 'email';
$cases = q('SELECT id, title FROM cases WHERE archived = 0 ORDER BY id DESC')->fetchAll();
layout_header('Pesquisa: ' . $scan['query'], 'scans');
?>
<div class="pagehead">
    <div>
        <h1><span class="muted" style="font-weight:400"><?= $isEmail ? 'Email' : 'Username' ?></span> <?= h($scan['query']) ?></h1>
        <div class="sub">
            Pesquisa #<?= (int)$scan['id'] ?> · <?= h(profile_label($scan['profile'])) ?><?= !empty($opt['nopr']) ? ' · sem recuperação de password' : '' ?>
            <?= !empty($opt['tags']) ? ' · categorias: ' . h(implode(', ', $opt['tags'])) : '' ?>
            <?= !empty($opt['strict']) ? ' · só validados' : '' ?>
            <?= !empty($opt['nsfw']) ? ' · inclui adultos' : '' ?>
            · <?= fmt_dt($scan['created_at']) ?> por <?= h($scan['username'] ?? '—') ?>
            <?= $scan['case_title'] ? ' · caso <a href="case.php?id=' . (int)$scan['case_id'] . '">' . h($scan['case_title']) . '</a>' : '' ?>
        </div>
    </div>
    <div class="actions">
        <?php if ($canManage): ?><button class="btn btn-danger" id="cancelbtn" style="display:none">Cancelar</button><?php endif; ?>
        <span class="when-done actions" style="display:none">
            <a class="btn" href="export.php?id=<?= (int)$scan['id'] ?>&amp;fmt=csv">CSV</a>
            <a class="btn" href="export.php?id=<?= (int)$scan['id'] ?>&amp;fmt=json">JSON</a>
            <a class="btn" href="export.php?id=<?= (int)$scan['id'] ?>&amp;fmt=html" target="_blank">Relatório</a>
        </span>
        <?php if ($isEmail): $local = preg_replace('/\+.*$/', '', strstr($scan['query'], '@', true)); ?>
        <form method="post" action="index.php" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="username" value="<?= h($local) ?>">
            <input type="hidden" name="profile" value="normal">
            <input type="hidden" name="case_id" value="<?= (int)$scan['case_id'] ?>">
            <button class="btn" title="Pesquisar a parte antes do @ como username">Pesquisar username «<?= h($local) ?>»</button>
        </form>
        <?php endif; ?>
        <form method="post" action="index.php" class="inline">
            <?= csrf_field() ?>
            <?php if (!empty($opt['nopr'])): ?><input type="hidden" name="nopr" value="1"><?php endif; ?>
            <input type="hidden" name="username" value="<?= h($scan['query']) ?>">
            <input type="hidden" name="profile" value="<?= h($scan['profile']) ?>">
            <?php if (!empty($opt['nsfw'])): ?><input type="hidden" name="nsfw" value="1"><?php endif; ?>
            <?php if (!empty($opt['strict'])): ?><input type="hidden" name="strict" value="1"><?php endif; ?>
            <?php foreach (($opt['tags'] ?? []) as $t): ?><input type="hidden" name="tags[]" value="<?= h($t) ?>"><?php endforeach; ?>
            <input type="hidden" name="case_id" value="<?= (int)$scan['case_id'] ?>">
            <input type="hidden" name="nocache" value="1">
            <button class="btn">Repetir</button>
        </form>
    </div>
</div>

<div class="grid g-main">
    <div class="panel">
        <div class="progress"><div id="pbar"></div></div>
        <div class="progress-label"><span id="pstatus">A carregar…</span><span id="plabel"></span></div>
    </div>
    <div class="stat s-found" style="margin-bottom:20px"><span class="v" id="foundcount"><?= (int)$scan['found_count'] ?></span><span class="l"><?= $isEmail ? 'Serviços com este email' : 'Perfis encontrados' ?></span></div>
</div>

<div class="panel" id="scanview" data-id="<?= (int)$scan['id'] ?>" data-admin="<?= is_admin() ? '1' : '0' ?>">
    <div class="tabs">
        <button class="on" data-tab="found">Encontrados<span class="n">0</span></button>
        <button data-tab="uncertain">Incertos<span class="n">0</span></button>
        <button data-tab="error">Erros<span class="n">0</span></button>
        <button data-tab="not_found">Não encontrados<span class="n">0</span></button>
        <?php if (!$isEmail): ?><button data-tab="invalid">Formato inválido<span class="n">0</span></button><?php endif; ?>
    </div>
    <div class="field" style="max-width:420px"><input type="search" id="rfilter" placeholder="Filtrar por <?= $isEmail ? 'serviço' : 'site' ?> ou categoria…"></div>
    <div id="rlist"><div class="empty">A aguardar resultados…</div></div>
</div>

<?php if ($canManage): ?>
<div class="panel no-print">
    <h2>Caso</h2>
    <form method="post" class="row">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="case">
        <div class="field">
            <select name="case_id">
                <option value="">— sem caso —</option>
                <?php foreach ($cases as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= (int)$scan['case_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['title']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn">Guardar</button>
        <a class="btn" href="cases.php">Novo caso</a>
    </form>
    <?php if ($isEmail): ?>
    <p class="hint">«Validado» = o módulo passou no último autoteste (não deu falso positivo com um email inventado). «Confirmar» = o módulo deu falso positivo no último autoteste. Os resultados por email indicam que o endereço está registado no serviço; o link aponta para o site, não para um perfil.</p>
    <?php else: ?>
    <p class="hint">«Validado» = a regra deste site passou no último autoteste. «Confirmar» = a regra falhou no último autoteste; abra o link e confirme manualmente.</p>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="panel no-print"><p class="hint" style="margin:0"><?= $isEmail ? '«Validado» = o módulo passou no último autoteste.' : '«Validado» = a regra deste site passou no último autoteste.' ?> «Confirmar» = falhou no último autoteste; verificar manualmente.</p></div>
<?php endif; ?>
<?php layout_footer();
