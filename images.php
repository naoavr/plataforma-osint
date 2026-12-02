<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/Checker.php';
require __DIR__ . '/lib/Images.php';

$u = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $caseId = (int)post('case_id') ?: null;
    if ($caseId && !q1('SELECT id FROM cases WHERE id = ?', [$caseId])) $caseId = null;
    try {
        $url = post('url');
        if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
            if ((int)$_FILES['image']['error'] !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Falha no carregamento do ficheiro.');
            $bytes = (string)file_get_contents($_FILES['image']['tmp_name']);
            $id = Images::store($bytes, (string)$_FILES['image']['name'], null, $caseId, (int)$u['id']);
        } elseif ($url !== '') {
            if (!preg_match('~^https?://~i', $url)) throw new InvalidArgumentException('O link tem de começar por http:// ou https://.');
            $r = Images::fetch($url, max(1, (int)setting('image_max_mb')) * 1024 * 1024);
            if (!$r['ok']) throw new InvalidArgumentException('Não consegui descarregar a imagem: ' . $r['error']);
            $name = basename((string)parse_url($url, PHP_URL_PATH)) ?: 'imagem';
            $id = Images::store((string)$r['body'], $name, $url, $caseId, (int)$u['id']);
        } else {
            throw new InvalidArgumentException('Escolha um ficheiro ou indique o link da imagem.');
        }
        redirect('image.php?id=' . $id);
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'err');
        redirect('images.php' . ($caseId ? '?case=' . $caseId : ''));
    }
}

$where = ['1=1'];
$p = [];
if ($u['role'] !== 'admin') { $where[] = '(i.user_id = ? OR i.case_id IS NOT NULL)'; $p[] = (int)$u['id']; }
if (($cid = (int)get('case')) > 0) { $where[] = 'i.case_id = ?'; $p[] = $cid; }
$w = implode(' AND ', $where);
$per = 48;
$total = (int)qv("SELECT COUNT(*) FROM images i WHERE $w", $p);
$pages = max(1, (int)ceil($total / $per));
$page = max(1, min($pages, (int)get('p', '1')));
$rows = q("SELECT i.*, c.title AS case_title, us.username FROM images i LEFT JOIN cases c ON c.id = i.case_id LEFT JOIN users us ON us.id = i.user_id
           WHERE $w ORDER BY i.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p)->fetchAll();
$cases = q('SELECT id, title FROM cases WHERE archived = 0 ORDER BY id DESC')->fetchAll();
$maxMb = max(1, (int)setting('image_max_mb'));

layout_header('Imagens', 'images');
?>
<div class="pagehead">
    <div><h1>Imagens</h1><div class="sub">Pesquisa inversa (onde a imagem aparece publicada), metadados e comparação com os avatares das contas encontradas. Não faz reconhecimento facial.</div></div>
</div>

<form method="post" enctype="multipart/form-data" class="panel">
    <?= csrf_field() ?>
    <div class="row">
        <div class="field"><label>Ficheiro</label><input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/gif"><small>JPEG, PNG, WebP ou GIF, até <?= $maxMb ?> MB. Os metadados são lidos do ficheiro original, por isso use o ficheiro e não uma captura de ecrã.</small></div>
        <div class="field"><label>ou link da imagem</label><input type="text" name="url" placeholder="https://…/foto.jpg"><small>Com o link original, os motores de pesquisa inversa usam-no diretamente.</small></div>
        <div class="field" style="max-width:280px"><label>Caso</label>
            <select name="case_id"><option value="">— sem caso —</option>
                <?php foreach ($cases as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)get('case') === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['title']) ?></option><?php endforeach; ?>
            </select></div>
        <button class="btn btn-primary" style="margin-top:26px">Analisar</button>
    </div>
</form>

<div class="panel">
    <h2><?= number_format($total, 0, ',', ' ') ?> imagens<?= get('case') ? ' neste caso' : '' ?></h2>
    <?php if (!$rows): ?><div class="empty">Ainda não há imagens analisadas.</div><?php else: ?>
    <div class="cards">
        <?php foreach ($rows as $i): $fl = jdec($i['flags']); ?>
        <a class="rcard" href="image.php?id=<?= (int)$i['id'] ?>" style="text-decoration:none;color:inherit">
            <div style="height:160px;display:flex;align-items:center;justify-content:center;background:#f3f5f8;border-radius:6px;overflow:hidden">
                <img src="img.php?id=<?= (int)$i['id'] ?>" alt="" loading="lazy" style="max-width:100%;max-height:160px;object-fit:contain">
            </div>
            <div class="top"><span class="name"><?= h($i['filename'] ?: 'imagem #' . $i['id']) ?></span><span class="muted">#<?= (int)$i['id'] ?></span></div>
            <div class="meta">
                <span><?= (int)$i['width'] ?>×<?= (int)$i['height'] ?></span>
                <?php if ($i['gps_lat'] !== null): ?><span class="tag">GPS</span><?php endif; ?>
                <?php if ($i['tineye']): ?><span class="tag">TinEye</span><?php endif; ?>
                <?php foreach ($fl as [$lvl]) if ($lvl === 'err') { echo '<span class="badge b-error">IA?</span>'; break; } ?>
                <?= $i['case_title'] ? '<span>' . h($i['case_title']) . '</span>' : '' ?>
                <span><?= fmt_dt($i['created_at']) ?> · <?= h($i['username'] ?? '—') ?></span>
            </div>
        </a>
        <?php endforeach; ?>
    </div>
    <?= pager($page, $pages, array_filter(['case' => get('case')])) ?>
    <?php endif; ?>
</div>
<?php layout_footer();
