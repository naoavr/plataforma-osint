<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_login();
$case = q1('SELECT c.*, us.username FROM cases c LEFT JOIN users us ON us.id = c.created_by WHERE c.id = ?', [(int)get('id')]);
if (!$case) {
    http_response_code(404);
    layout_header('Caso');
    echo '<div class="flash flash-err">Caso não encontrado.</div>';
    layout_footer();
    exit;
}
$canEdit = $u['role'] === 'admin' || (int)$case['created_by'] === (int)$u['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$canEdit) { flash('Sem permissão para alterar este caso.', 'err'); redirect('case.php?id=' . $case['id']); }
    switch (post('action')) {
        case 'save':
            $title = post('title');
            if ($title !== '') {
                q('UPDATE cases SET title = ?, description = ? WHERE id = ?', [$title, post('description'), $case['id']]);
                audit('case.edit', "#{$case['id']}");
                flash('Caso guardado.');
            }
            break;
        case 'archive':
            q('UPDATE cases SET archived = 1 - archived WHERE id = ?', [$case['id']]);
            audit('case.archive', "#{$case['id']}");
            flash($case['archived'] ? 'Caso reativado.' : 'Caso arquivado.');
            break;
        case 'delete':
            q('DELETE FROM cases WHERE id = ?', [$case['id']]);
            audit('case.delete', "#{$case['id']} {$case['title']}");
            flash('Caso apagado. As pesquisas ficaram no histórico, sem caso.');
            redirect('cases.php');
    }
    redirect('case.php?id=' . $case['id']);
}

$scans = q('SELECT s.*, us.username FROM scans s LEFT JOIN users us ON us.id = s.user_id WHERE s.case_id = ? ORDER BY s.id DESC', [$case['id']])->fetchAll();
// perfis encontrados em todas as pesquisas do caso (o mais recente de cada username+site)
$found = q("SELECT sc.query, sc.type, r.url, r.created_at, r.name AS module, COALESCE(si.name, em.domain, r.name) AS name,
                   COALESCE(si.tags, CASE WHEN r.category IS NOT NULL THEN json_array(r.category) END) AS tags, COALESCE(si.health, em.health) AS health
            FROM results r JOIN scans sc ON sc.id = r.scan_id LEFT JOIN sites si ON si.id = r.site_id LEFT JOIN email_modules em ON em.name = r.name AND r.site_id IS NULL
            WHERE sc.case_id = ? AND r.status = 'found'
              AND r.id = (SELECT MAX(r2.id) FROM results r2 JOIN scans s2 ON s2.id = r2.scan_id
                          WHERE s2.case_id = sc.case_id AND s2.query = sc.query AND r2.status = 'found'
                            AND COALESCE(r2.site_id, -1) = COALESCE(r.site_id, -1) AND COALESCE(r2.name, '') = COALESCE(r.name, ''))
            ORDER BY sc.query, name", [$case['id']])->fetchAll();
require_once __DIR__ . '/lib/EmailScan.php';
foreach ($found as &$f) if (isset(EmailScan::NATIVE[$f['module'] ?? ''])) $f['name'] = EmailScan::NATIVE[$f['module']][0];
unset($f);

layout_header('Caso: ' . $case['title'], 'cases');
?>
<div class="pagehead">
    <div>
        <h1><?= h($case['title']) ?> <?= $case['archived'] ? '<span class="badge b-cancelled">Arquivado</span>' : '' ?></h1>
        <div class="sub">Caso #<?= (int)$case['id'] ?> · criado em <?= fmt_dt($case['created_at']) ?> por <?= h($case['username'] ?? '—') ?></div>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="index.php?case=<?= (int)$case['id'] ?>">Nova pesquisa neste caso</a>
        <a class="btn" href="images.php?case=<?= (int)$case['id'] ?>">Analisar imagem</a>
        <a class="btn" href="export.php?case=<?= (int)$case['id'] ?>&amp;fmt=csv">CSV</a>
        <a class="btn" href="export.php?case=<?= (int)$case['id'] ?>&amp;fmt=html" target="_blank">Relatório</a>
    </div>
</div>

<div class="grid g-main">
    <div>
        <div class="panel panel-flush">
            <h2>Perfis encontrados (<?= count($found) ?>)</h2>
            <?php if (!$found): ?><div class="empty">Ainda sem perfis encontrados.</div><?php else: ?>
            <div class="tablewrap"><table class="list">
                <tr><th>Pesquisado</th><th>Site / serviço</th><th>Link</th><th>Categorias</th><th>Regra</th><th>Data</th></tr>
                <?php foreach ($found as $f): ?>
                <tr>
                    <td><b><?= h($f['query']) ?></b><?= $f['type'] === 'email' ? ' <span class="badge b-running">email</span>' : '' ?></td>
                    <td><?= h($f['name'] ?? '—') ?></td>
                    <td class="mono"><?php if (safe_url($f['url'])): ?><a href="<?= h(safe_url($f['url'])) ?>" target="_blank" rel="noopener noreferrer"><?= h(mb_strimwidth((string)$f['url'], 0, 70, '…')) ?></a><?php else: ?><?= h($f['url'] ?? '—') ?><?php endif; ?></td>
                    <td><?= tags_html($f['tags'], 3) ?></td>
                    <td><?= badge($f['health'] ?? 'untested') ?></td>
                    <td class="nowrap muted"><?= fmt_dt($f['created_at']) ?></td>
                </tr>
                <?php endforeach; ?>
            </table></div>
            <?php endif; ?>
        </div>
        <?php $caseImgs = q('SELECT * FROM images WHERE case_id = ? ORDER BY id DESC', [$case['id']])->fetchAll(); ?>
        <div class="panel">
            <h2>Imagens (<?= count($caseImgs) ?>) <a class="btn btn-sm" href="images.php?case=<?= (int)$case['id'] ?>">Analisar imagem</a></h2>
            <?php if (!$caseImgs): ?><div class="empty" style="padding:12px">Sem imagens neste caso.</div><?php else: ?>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
                <?php foreach ($caseImgs as $ci): ?>
                <a href="image.php?id=<?= (int)$ci['id'] ?>" title="<?= h($ci['filename'] ?: 'Imagem #' . $ci['id']) ?>" style="display:block;width:110px;text-align:center;color:inherit;text-decoration:none">
                    <img src="img.php?id=<?= (int)$ci['id'] ?>" alt="" loading="lazy" style="width:110px;height:110px;object-fit:cover;border-radius:6px;border:1px solid var(--line)">
                    <div class="muted" style="font-size:11.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($ci['filename'] ?: '#' . $ci['id']) ?><?= $ci['gps_lat'] !== null ? ' · GPS' : '' ?></div>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="panel panel-flush">
            <h2>Pesquisas (<?= count($scans) ?>)</h2>
            <?php if (!$scans): ?><div class="empty">Sem pesquisas neste caso.</div><?php else: ?>
            <div class="tablewrap"><table class="list">
                <tr><th>#</th><th>Pesquisado</th><th>Âmbito</th><th>Estado</th><th class="num">Encontrados</th><th>Utilizador</th><th>Data</th></tr>
                <?php foreach ($scans as $s): ?>
                <tr>
                    <td class="muted"><?= (int)$s['id'] ?></td>
                    <td><a href="scan.php?id=<?= (int)$s['id'] ?>"><b><?= h($s['query']) ?></b></a></td>
                    <td><?= h(profile_label($s['profile'])) ?></td>
                    <td><?= badge($s['status']) ?></td>
                    <td class="num"><b><?= (int)$s['found_count'] ?></b></td>
                    <td class="muted"><?= h($s['username'] ?? '—') ?></td>
                    <td class="nowrap muted"><?= fmt_dt($s['created_at']) ?></td>
                </tr>
                <?php endforeach; ?>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
    <div>
        <?php if ($canEdit): ?>
        <form method="post" class="panel">
            <h2>Detalhes</h2>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <div class="field"><label for="t">Título</label><input type="text" id="t" name="title" value="<?= h($case['title']) ?>" required maxlength="200"></div>
            <div class="field"><label for="d">Descrição / notas</label><textarea id="d" name="description" style="font-family:inherit;font-size:14px;min-height:140px"><?= h($case['description']) ?></textarea></div>
            <button class="btn btn-primary">Guardar</button>
        </form>
        <div class="panel">
            <div class="actions">
                <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="archive"><button class="btn"><?= $case['archived'] ? 'Reativar' : 'Arquivar' ?></button></form>
                <form method="post" class="inline" data-confirm="Apagar o caso? As pesquisas ficam no histórico, sem caso."><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-danger">Apagar caso</button></form>
            </div>
        </div>
        <?php else: ?>
        <div class="panel"><h2>Descrição</h2><p><?= nl2br(h($case['description'] ?: '—')) ?></p></div>
        <?php endif; ?>
    </div>
</div>
<?php layout_footer();
