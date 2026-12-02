<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/Checker.php';
require __DIR__ . '/lib/Images.php';

$u = require_login();
$img = q1('SELECT i.*, c.title AS case_title, us.username FROM images i LEFT JOIN cases c ON c.id = i.case_id LEFT JOIN users us ON us.id = i.user_id WHERE i.id = ?', [(int)get('id')]);
if (!$img || !Images::canView($img)) {
    http_response_code(404);
    layout_header('Imagem', 'images');
    echo '<div class="flash flash-err">Imagem não encontrada.</div>';
    layout_footer();
    exit;
}
$id = (int)$img['id'];
$canManage = Images::canManage($img);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$canManage) { flash('Só o autor ou um admin pode alterar esta imagem.', 'err'); redirect('image.php?id=' . $id); }
    switch (post('action')) {
        case 'share':
            $min = max(5, min(1440, (int)setting('image_share_minutes')));
            Images::share($id, $min);
            flash("Link público temporário criado por $min minutos. Já pode usar os botões de pesquisa inversa.");
            break;
        case 'unshare':
            Images::unshare($id);
            flash('Link público revogado.');
            break;
        case 'tineye':
            try {
                $r = Images::tineye($img);
                flash('TinEye: ' . number_format($r['total'], 0, ',', ' ') . ' resultado(s).');
            } catch (RuntimeException $e) {
                flash($e->getMessage(), 'err');
            }
            break;
        case 'save':
            $cid = (int)post('case_id') ?: null;
            if ($cid && !q1('SELECT id FROM cases WHERE id = ?', [$cid])) $cid = null;
            q('UPDATE images SET case_id = ?, notes = ? WHERE id = ?', [$cid, post('notes'), $id]);
            audit('image.edit', "#$id caso " . ($cid ?? '—'));
            flash('Guardado.');
            break;
        case 'delete':
            q('DELETE FROM images WHERE id = ?', [$id]);
            if (!q1('SELECT id FROM images WHERE file = ?', [$img['file']])) @unlink(Images::abs($img['file']));
            audit('image.delete', "#$id sha256={$img['sha256']}");
            flash('Imagem apagada.');
            redirect('images.php');
    }
    redirect('image.php?id=' . $id);
}

$meta = jdec($img['meta']);
$flags = jdec($img['flags']);
$pub = Images::publicUrl($img);
$engines = Images::engines($pub);
$sharing = !empty($img['share_token']) && strtotime((string)$img['share_expires']) > time();
$tin = jdec($img['tineye']);
$cases = q('SELECT id, title FROM cases WHERE archived = 0 ORDER BY id DESC')->fetchAll();

// mesma imagem noutras análises e em avatares das contas encontradas
$same = [];
foreach (q('SELECT id, filename, phash, dhash, case_id, user_id, created_at FROM images WHERE id <> ? AND phash IS NOT NULL', [$id])->fetchAll() as $o) {
    if (Images::similar($img['phash'], $o['phash'], $img['dhash'], $o['dhash']) && Images::canView($o)) $same[] = $o + ['dist' => Images::hamming($img['phash'], $o['phash'])];
}
$avs = [];
foreach (q("SELECT a.id, a.phash, a.dhash, a.page_url, a.scan_id, s.name, sc.query, sc.user_id, sc.case_id FROM avatars a
            LEFT JOIN sites s ON s.id = a.site_id JOIN scans sc ON sc.id = a.scan_id
            WHERE a.status = 'ok' AND a.generic = 0 AND a.phash IS NOT NULL")->fetchAll() as $a) {
    if (Images::similar($img['phash'], $a['phash'], $img['dhash'], $a['dhash']) && can_view_scan($a)) $avs[] = $a + ['dist' => Images::hamming($img['phash'], $a['phash'])];
}
usort($avs, static fn($a, $b) => $a['dist'] <=> $b['dist']);

$flagClass = ['err' => 'flash-err', 'warn' => 'flash-warn', 'info' => '', 'ok' => 'flash-ok'];
layout_header('Imagem #' . $id, 'images');
?>
<div class="pagehead">
    <div>
        <h1><?= h($img['filename'] ?: 'Imagem #' . $id) ?></h1>
        <div class="sub">#<?= $id ?> · <?= h($img['mime']) ?> · <?= (int)$img['width'] ?>×<?= (int)$img['height'] ?> · <?= number_format((int)$img['size'] / 1024, 0, ',', ' ') ?> KB · <?= fmt_dt($img['created_at']) ?> por <?= h($img['username'] ?? '—') ?>
            <?= $img['case_title'] ? ' · caso <a href="case.php?id=' . (int)$img['case_id'] . '">' . h($img['case_title']) . '</a>' : '' ?></div>
    </div>
    <div class="actions">
        <a class="btn" href="img.php?id=<?= $id ?>&amp;download=1">Descarregar</a>
        <a class="btn" href="export.php?image=<?= $id ?>&amp;fmt=json">JSON</a>
        <a class="btn" href="export.php?image=<?= $id ?>&amp;fmt=html" target="_blank">Relatório</a>
        <a class="btn" href="images.php">Voltar</a>
    </div>
</div>

<div class="grid g-main">
    <div>
        <div class="panel" style="display:flex;align-items:center;justify-content:center;background:#f3f5f8;min-height:320px">
            <img src="img.php?id=<?= $id ?>" alt="" style="max-width:100%;max-height:560px;object-fit:contain">
        </div>

        <div class="panel">
            <h2>Pesquisa inversa <span class="muted" style="font-weight:400;font-size:13px">onde esta imagem aparece publicada</span></h2>
            <?php if (!empty($img['source_url'])): ?>
                <p class="hint" style="margin-top:0">Usa o link original da imagem: <code><?= h(mb_strimwidth($img['source_url'], 0, 90, '…')) ?></code></p>
            <?php elseif ($sharing): ?>
                <p class="hint" style="margin-top:0">Link público temporário ativo até <b><?= fmt_dt($img['share_expires']) ?></b>: qualquer pessoa com o link vê a imagem durante esse tempo.
                    <?php if ($canManage): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="unshare"><button class="btn btn-sm btn-danger">Revogar já</button></form><?php endif; ?></p>
            <?php else: ?>
                <div class="flash" style="background:#f3f5f8;border-color:var(--line)">Os motores precisam de ir buscar a imagem a um link público. Pode
                    <?php if ($canManage): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="share"><button class="btn btn-sm btn-primary">criar um link temporário (<?= max(5, (int)setting('image_share_minutes')) ?> min)</button></form><?php else: ?>pedir ao autor que crie um link temporário<?php endif; ?>
                    ou descarregar a imagem e carregá-la à mão em cada motor (botões abaixo).
                    <br><small class="muted">O link temporário só funciona se a plataforma for acessível da Internet (ex.: Cloudflare Tunnel sem Cloudflare Access à frente de <code>/img.php</code>).</small></div>
            <?php endif; ?>
            <div class="actions">
                <?php foreach ($engines as $name => $link): ?>
                    <a class="btn <?= $pub ? 'btn-primary' : '' ?>" href="<?= h($link) ?>" target="_blank" rel="noopener noreferrer"><?= h($name) ?><?= $pub ? '' : ' (carregar à mão)' ?></a>
                <?php endforeach; ?>
                <?php if (setting('tineye_api_key') !== '' && $canManage): ?>
                    <form method="post" class="inline" data-confirm="Gastar 1 pesquisa da API paga do TinEye?"><?= csrf_field() ?><input type="hidden" name="action" value="tineye"><button class="btn">TinEye API (guardar resultados)</button></form>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($tin): ?>
        <div class="panel panel-flush">
            <h2>TinEye — <?= number_format((int)$tin['total'], 0, ',', ' ') ?> resultado(s) <span class="muted" style="font-weight:400;font-size:13px"><?= fmt_dt($img['tineye_at']) ?><?= !empty($tin['stock']) ? ' · ' . (int)$tin['stock'] . ' de banco de imagens' : '' ?></span></h2>
            <?php if (!$tin['matches']): ?><div class="empty">Sem ocorrências conhecidas pelo TinEye.</div><?php else: ?>
            <div class="tablewrap"><table class="list">
                <tr><th>Domínio</th><th class="num">Semelhança</th><th>Dimensões</th><th>Páginas onde aparece</th></tr>
                <?php foreach ($tin['matches'] as $m): ?>
                <tr>
                    <td><b><?= h($m['domain']) ?></b></td>
                    <td class="num"><?= h($m['score']) ?></td>
                    <td class="muted nowrap"><?= (int)$m['width'] ?>×<?= (int)$m['height'] ?></td>
                    <td><?php foreach ($m['backlinks'] as $b): ?>
                        <div class="mono"><?php if (safe_url($b['page'])): ?><a href="<?= h(safe_url($b['page'])) ?>" target="_blank" rel="noopener noreferrer"><?= h(mb_strimwidth($b['page'], 0, 90, '…')) ?></a><?php else: ?><?= h($b['page']) ?><?php endif; ?> <span class="muted"><?= h($b['date']) ?></span></div>
                    <?php endforeach; ?></td>
                </tr>
                <?php endforeach; ?>
            </table></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="panel panel-flush">
            <h2>A mesma imagem nas contas encontradas (<?= count($avs) ?>)</h2>
            <?php if (!$avs): ?><div class="empty">Nenhum avatar das pesquisas de username é esta imagem. (Só se compara com contas em que já se correu «Comparar avatares».)</div><?php else: ?>
            <div class="tablewrap"><table class="list">
                <tr><th></th><th>Site</th><th>Username pesquisado</th><th>Perfil</th><th class="num">Diferença</th></tr>
                <?php foreach (array_slice($avs, 0, 100) as $a): ?>
                <tr>
                    <td style="width:56px"><img src="img.php?a=<?= (int)$a['id'] ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:6px"></td>
                    <td><b><?= h($a['name'] ?? '—') ?></b></td>
                    <td><a href="scan.php?id=<?= (int)$a['scan_id'] ?>"><?= h($a['query']) ?></a></td>
                    <td class="mono"><?php if (safe_url($a['page_url'])): ?><a href="<?= h(safe_url($a['page_url'])) ?>" target="_blank" rel="noopener noreferrer"><?= h(mb_strimwidth((string)$a['page_url'], 0, 70, '…')) ?></a><?php endif; ?></td>
                    <td class="num"><?= (int)$a['dist'] ?>/64</td>
                </tr>
                <?php endforeach; ?>
            </table></div>
            <?php endif; ?>
        </div>

        <?php if ($same): ?>
        <div class="panel panel-flush">
            <h2>A mesma imagem noutras análises (<?= count($same) ?>)</h2>
            <div class="tablewrap"><table class="list">
                <?php foreach ($same as $o): ?>
                <tr><td style="width:56px"><img src="img.php?id=<?= (int)$o['id'] ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:6px"></td>
                    <td><a href="image.php?id=<?= (int)$o['id'] ?>"><?= h($o['filename'] ?: 'Imagem #' . $o['id']) ?></a></td>
                    <td class="muted"><?= fmt_dt($o['created_at']) ?></td><td class="num"><?= (int)$o['dist'] ?>/64</td></tr>
                <?php endforeach; ?>
            </table></div>
        </div>
        <?php endif; ?>
    </div>

    <div>
        <div class="panel">
            <h2>Sinais</h2>
            <?php if (!$flags): ?><p class="muted" style="margin:0">Nada de assinalável.</p><?php endif; ?>
            <?php foreach ($flags as [$lvl, $msg]): ?>
                <div class="flash <?= $flagClass[$lvl] ?? '' ?>" style="margin-bottom:8px;<?= $lvl === 'info' ? 'background:#f3f5f8;border-color:var(--line)' : '' ?>"><?= h($msg) ?></div>
            <?php endforeach; ?>
            <p class="hint">Os metadados podem ser apagados ou falsificados. A ausência de sinais não prova que a imagem é original.</p>
        </div>

        <div class="panel">
            <h2>Metadados</h2>
            <?php if ($img['gps_lat'] !== null): ?>
                <p style="margin-top:0"><a class="btn btn-sm btn-primary" href="https://www.openstreetmap.org/?mlat=<?= h($img['gps_lat']) ?>&amp;mlon=<?= h($img['gps_lon']) ?>#map=17/<?= h($img['gps_lat']) ?>/<?= h($img['gps_lon']) ?>" target="_blank" rel="noopener noreferrer">Ver no mapa (OpenStreetMap)</a>
                <a class="btn btn-sm" href="https://www.google.com/maps?q=<?= h($img['gps_lat']) ?>,<?= h($img['gps_lon']) ?>" target="_blank" rel="noopener noreferrer">Google Maps</a></p>
            <?php endif; ?>
            <?php if (!$meta): ?><p class="muted" style="margin:0">Sem metadados legíveis.</p><?php else: ?>
            <dl class="kv" style="grid-template-columns:150px minmax(0,1fr)">
                <?php foreach ($meta as $k => $v): ?><dt><?= h($k) ?></dt><dd><?= nl2br(h(mb_strimwidth((string)$v, 0, 500, '…'))) ?></dd><?php endforeach; ?>
            </dl>
            <?php endif; ?>
            <dl class="kv" style="grid-template-columns:150px minmax(0,1fr);margin-top:12px">
                <dt>SHA-256</dt><dd class="mono" style="font-size:11px"><?= h($img['sha256']) ?></dd>
                <dt>pHash / dHash</dt><dd class="mono"><?= h($img['phash'] ?? '—') ?> / <?= h($img['dhash'] ?? '—') ?></dd>
            </dl>
        </div>

        <?php if ($canManage): ?>
        <form method="post" class="panel">
            <h2>Caso e notas</h2>
            <?= csrf_field() ?><input type="hidden" name="action" value="save">
            <div class="field"><select name="case_id"><option value="">— sem caso —</option>
                <?php foreach ($cases as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$img['case_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['title']) ?></option><?php endforeach; ?>
            </select></div>
            <div class="field"><textarea name="notes" style="font-family:inherit;font-size:14px"><?= h($img['notes']) ?></textarea></div>
            <div class="actions">
                <button class="btn btn-primary">Guardar</button>
                <button class="btn btn-danger" name="action" value="delete" formnovalidate onclick="return confirm('Apagar esta imagem?')">Apagar imagem</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php layout_footer();
