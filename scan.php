<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/Avatars.php';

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
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'avatars') {
    csrf_check();
    if ($scan['type'] === 'username' && $scan['status'] === 'done' && !in_array($scan['avatars_status'], ['queued', 'running'], true)) {
        Avatars::queue((int)$scan['id'], (int)$u['id']);
        audit('avatars.queue', '#' . $scan['id']);
        flash('Comparação de avatares na fila.');
    }
    redirect('scan.php?id=' . $scan['id'] . '#avatares');
}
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


<?php if ($scan['type'] === 'username'): $av = Avatars::groups((int)$scan['id']); $avBusy = in_array($scan['avatars_status'], ['queued', 'running'], true); ?>
<div class="panel" id="avatares" <?= $avBusy ? 'data-autorefresh="5"' : '' ?>>
    <h2>Avatares — contas com a mesma foto de perfil
        <?php if ($scan['status'] === 'done' && (int)$scan['found_count'] > 0 && !$avBusy): ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="avatars"><button class="btn btn-sm"><?= $scan['avatars_status'] ? 'Comparar de novo' : 'Comparar avatares' ?></button></form>
        <?php endif; ?>
    </h2>
    <?php if ($avBusy): ?>
        <p class="muted" style="margin:0"><span class="badge b-running"><?= $scan['avatars_status'] === 'queued' ? 'Em fila' : 'A analisar' ?></span> A abrir os perfis encontrados e a descarregar as fotos de perfil… (a página atualiza sozinha)</p>
    <?php elseif (!$scan['avatars_status']): ?>
        <p class="muted" style="margin:0"><?= $scan['status'] === 'done' ? 'Ainda não se compararam os avatares desta pesquisa.' : 'Disponível quando a pesquisa terminar.' ?></p>
    <?php elseif ($scan['avatars_status'] === 'error'): ?>
        <div class="flash flash-err">A comparação de avatares falhou (ver Trabalhos).</div>
    <?php else: $st = $av['stats']; ?>
        <p class="muted" style="margin-top:0"><?= (int)$st['ok'] ?> fotos obtidas · <?= count($av['groups']) ?> grupo(s) com a mesma foto · <?= (int)$st['single'] ?> únicas · <?= (int)$st['generic'] ?> genéricas do site · <?= (int)$st['none'] ?> sem foto · <?= (int)$st['error'] ?> com erro · <?= fmt_dt($scan['avatars_at']) ?></p>
        <?php if (!$av['groups']): ?>
            <div class="empty" style="padding:16px">Nenhuma foto de perfil se repete entre as contas encontradas.</div>
        <?php else: ?>
        <div class="cards">
            <?php $gn = 0; foreach ($av['groups'] as $members): $gn++; ?>
            <div class="rcard rel-ok">
                <div class="top"><span class="name">Grupo <?= $gn ?> — <?= count($members) ?> contas</span><span class="badge b-found">mesma foto</span></div>
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <?php foreach (array_slice($members, 0, 8) as $m): ?><img src="img.php?a=<?= (int)$m['id'] ?>" alt="" title="<?= h($m['name'] ?? '') ?>" loading="lazy" style="width:52px;height:52px;object-fit:cover;border-radius:6px;border:1px solid var(--line)"><?php endforeach; ?>
                </div>
                <div class="meta" style="flex-direction:column;align-items:flex-start;gap:2px">
                    <?php foreach ($members as $m): ?>
                        <span><b><?= h($m['name'] ?? '—') ?></b> <?php if (safe_url($m['profile_url'])): ?><a class="mono" href="<?= h(safe_url($m['profile_url'])) ?>" target="_blank" rel="noopener noreferrer"><?= h(mb_strimwidth((string)$m['profile_url'], 0, 60, '…')) ?></a><?php endif; ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <details style="margin-top:12px"><summary class="muted" style="cursor:pointer">Ver todas as fotos obtidas (<?= count($av['rows']) ?>)</summary>
            <div class="tablewrap" style="margin-top:8px"><table class="list">
                <tr><th></th><th>Site</th><th>Estado</th><th>Detalhe</th></tr>
                <?php foreach ($av['rows'] as $r): ?>
                <tr>
                    <td style="width:52px"><?php if ($r['file']): ?><img src="img.php?a=<?= (int)$r['id'] ?>" alt="" loading="lazy" style="width:40px;height:40px;object-fit:cover;border-radius:6px"><?php endif; ?></td>
                    <td><?= h($r['name'] ?? '—') ?></td>
                    <td><?= $r['status'] === 'ok' ? ($r['generic'] ? '<span class="badge b-cancelled">genérica</span>' : ($r['cluster'] ? '<span class="badge b-found">grupo</span>' : '<span class="badge b-ok">única</span>')) : '<span class="badge b-' . ($r['status'] === 'none' ? 'not_found' : 'error') . '">' . ($r['status'] === 'none' ? 'sem foto' : 'erro') . '</span>' ?></td>
                    <td class="muted"><?= h($r['detail'] ?? '') ?></td>
                </tr>
                <?php endforeach; ?>
            </table></div>
        </details>
    <?php endif; ?>
    <p class="hint">Compara as imagens (a mesma foto, mesmo que redimensionada), não rostos. Contas com a mesma foto são muito provavelmente da mesma pessoa; fotos «genéricas» (logótipos, avatares por omissão) são ignoradas.</p>
</div>
<?php endif; ?>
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
