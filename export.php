<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

$u = require_login();
$fmt = in_array(get('fmt'), ['csv', 'json', 'html'], true) ? get('fmt') : 'csv';
require_once __DIR__ . '/lib/Checker.php';
require_once __DIR__ . '/lib/Images.php';
require_once __DIR__ . '/lib/Avatars.php';

/* ---------------------------------------------------- uma imagem analisada */
if (($imgId = (int)get('image')) > 0) {
    $img = q1('SELECT i.*, us.username, c.title AS case_title FROM images i LEFT JOIN users us ON us.id = i.user_id LEFT JOIN cases c ON c.id = i.case_id WHERE i.id = ?', [$imgId]);
    if (!$img || !Images::canView($img)) { http_response_code(404); exit('Não encontrada.'); }
    audit('export', "Imagem #$imgId ($fmt)");
    $data = [
        'id' => (int)$img['id'], 'filename' => $img['filename'], 'source_url' => $img['source_url'], 'sha256' => $img['sha256'],
        'mime' => $img['mime'], 'size' => (int)$img['size'], 'width' => (int)$img['width'], 'height' => (int)$img['height'],
        'phash' => $img['phash'], 'dhash' => $img['dhash'], 'gps' => $img['gps_lat'] !== null ? ['lat' => (float)$img['gps_lat'], 'lon' => (float)$img['gps_lon']] : null,
        'metadata' => jdec($img['meta']), 'signals' => array_map(static fn($f) => ['level' => $f[0], 'text' => $f[1]], jdec($img['flags'])),
        'tineye' => jdec($img['tineye']) ?: null, 'case' => $img['case_title'], 'notes' => $img['notes'],
        'analysed_by' => $img['username'], 'created_at' => $img['created_at'],
    ];
    if ($fmt !== 'html') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="iddrecon-imagem-' . $imgId . '.json"');
        echo json_encode(['generator' => APP_NAME . ' ' . APP_VERSION, 'generated' => date('c'), 'image' => $data], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $mimeB64 = 'data:' . $img['mime'] . ';base64,' . base64_encode((string)@file_get_contents(Images::abs($img['file'])));
    ?><!DOCTYPE html><html lang="pt-PT"><head><meta charset="utf-8"><title>Imagem #<?= $imgId ?></title>
    <style>body{font:12px/1.45 system-ui,Arial,sans-serif;color:#17202c;margin:32px}h1{font-size:20px;margin:0 0 4px}h2{font-size:15px;margin:24px 0 8px;border-bottom:2px solid #0e7c66;padding-bottom:4px}
    table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:5px 8px;border-bottom:1px solid #dfe4ea;vertical-align:top}th{width:200px;color:#64707f;font-weight:600}.mono{font-family:monospace;font-size:11px;word-break:break-all}
    .noprint{margin-bottom:16px}@media print{.noprint{display:none}body{margin:0}}</style></head><body>
    <div class="noprint"><button onclick="window.print()">Imprimir / guardar PDF</button></div>
    <h1>Análise de imagem #<?= $imgId ?> — <?= h($img['filename'] ?: '') ?></h1>
    <div style="color:#64707f">Gerado em <?= date('d/m/Y H:i') ?> por <?= h($u['name'] ?: $u['username']) ?> · <?= h(APP_NAME) ?> v<?= h(APP_VERSION) ?></div>
    <p><img src="<?= h($mimeB64) ?>" alt="" style="max-width:420px;max-height:420px;border:1px solid #dfe4ea"></p>
    <h2>Ficheiro</h2><table>
        <tr><th>SHA-256</th><td class="mono"><?= h($img['sha256']) ?></td></tr>
        <tr><th>Formato / dimensões</th><td><?= h($img['mime']) ?> · <?= (int)$img['width'] ?>×<?= (int)$img['height'] ?> · <?= number_format((int)$img['size'] / 1024, 0, ',', ' ') ?> KB</td></tr>
        <?php if ($img['source_url']): ?><tr><th>Origem</th><td class="mono"><?= h($img['source_url']) ?></td></tr><?php endif; ?>
        <tr><th>Analisada</th><td><?= fmt_dt($img['created_at']) ?> por <?= h($img['username'] ?? '—') ?></td></tr>
    </table>
    <h2>Sinais</h2><?php if (!$data['signals']): ?><p>Nada de assinalável.</p><?php else: ?><ul><?php foreach ($data['signals'] as $sg): ?><li><?= h($sg['text']) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <h2>Metadados</h2><?php if (!$data['metadata']): ?><p>Sem metadados legíveis.</p><?php else: ?><table><?php foreach ($data['metadata'] as $k => $v): ?><tr><th><?= h($k) ?></th><td><?= nl2br(h((string)$v)) ?></td></tr><?php endforeach; ?></table><?php endif; ?>
    <?php if ($data['tineye']): ?><h2>TinEye — <?= (int)$data['tineye']['total'] ?> resultado(s)</h2><table>
        <?php foreach ($data['tineye']['matches'] as $m): ?><tr><th><?= h($m['domain']) ?> (<?= h($m['score']) ?>)</th><td class="mono"><?= implode('<br>', array_map(static fn($b) => h($b['page']) . ' (' . h($b['date']) . ')', $m['backlinks'])) ?></td></tr><?php endforeach; ?>
    </table><?php endif; ?>
    <?php if ($img['notes']): ?><h2>Notas</h2><p><?= nl2br(h($img['notes'])) ?></p><?php endif; ?>
    <p style="margin-top:30px;color:#64707f;font-size:10.5px">Os metadados podem ser apagados ou falsificados; a ausência de sinais não prova que a imagem é original.</p>
    </body></html><?php
    exit;
}

$title = '';
$scans = [];
if (($sid = (int)get('id')) > 0) {
    $scan = q1('SELECT * FROM scans WHERE id = ?', [$sid]);
    if (!$scan || !can_view_scan($scan)) { http_response_code(404); exit('Não encontrada.'); }
    $scans = [$scan];
    $title = 'Pesquisa #' . $scan['id'] . ' — ' . $scan['query'];
    $fname = 'iddrecon-pesquisa-' . $scan['id'] . '-' . preg_replace('/[^a-z0-9._-]+/i', '_', $scan['query']);
} elseif (($cid = (int)get('case')) > 0) {
    $case = q1('SELECT * FROM cases WHERE id = ?', [$cid]);
    if (!$case) { http_response_code(404); exit('Não encontrado.'); }
    $scans = q('SELECT * FROM scans WHERE case_id = ? ORDER BY id', [$cid])->fetchAll();
    $title = 'Caso #' . $case['id'] . ' — ' . $case['title'];
    $fname = 'iddrecon-caso-' . $case['id'];
} else {
    http_response_code(400);
    exit('Indique a pesquisa ou o caso.');
}

$ids = array_map(static fn($s) => (int)$s['id'], $scans) ?: [0];
$in = implode(',', $ids);
// relatório só com encontrados/incertos; CSV/JSON com tudo (ou ?all=0 para só encontrados)
$statuses = ($fmt === 'html' || get('all') === '0') ? "('found','uncertain')" : "('found','uncertain','not_found','error','invalid')";
$rows = q("SELECT sc.id AS scan_id, sc.type, sc.query, r.status, COALESCE(si.name, em.domain, r.name) AS site, r.name AS module, COALESCE(si.host, em.domain) AS host,
                  r.url, r.http_code, r.detail, r.ms, COALESCE(si.tags, CASE WHEN r.category IS NOT NULL THEN json_array(r.category) END) AS tags,
                  COALESCE(si.health, em.health) AS health, r.extra, r.created_at
           FROM results r JOIN scans sc ON sc.id = r.scan_id LEFT JOIN sites si ON si.id = r.site_id LEFT JOIN email_modules em ON em.name = r.name AND r.site_id IS NULL
           WHERE r.scan_id IN ($in) AND r.status IN $statuses
           ORDER BY sc.id, CASE r.status WHEN 'found' THEN 0 WHEN 'uncertain' THEN 1 WHEN 'error' THEN 2 ELSE 3 END, site")->fetchAll();
require_once __DIR__ . '/lib/EmailScan.php';
foreach ($rows as &$r) {
    if (isset(EmailScan::NATIVE[$r['module'] ?? ''])) $r['site'] = EmailScan::NATIVE[$r['module']][0];
    $r['host'] = site_host($r['host']);
    $r['extra'] = jdec($r['extra']);
}
unset($r);
$flat = static function (array $x): string {
    $o = [];
    foreach ($x as $k => $v) $o[] = $k . ': ' . (is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE));
    return implode(' | ', $o);
};
audit('export', "$title ($fmt)");

if ($fmt === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['pesquisa', 'tipo', 'pesquisado', 'estado', 'site', 'dominio', 'url', 'http', 'detalhe', 'info', 'ms', 'categorias', 'regra_validada', 'data'], ';');
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_safe', [$r['scan_id'], $r['type'], $r['query'], status_label($r['status']), $r['site'], $r['host'], $r['url'], $r['http_code'], $r['detail'], $flat($r['extra']), $r['ms'],
            implode(',', jdec($r['tags'])), $r['health'] === 'ok' ? 'sim' : ($r['health'] === 'fail' ? 'falhou' : 'por testar'), $r['created_at']]), ';');
    }
    exit;
}

if ($fmt === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '.json"');
    foreach ($rows as &$r) { $r['tags'] = jdec($r['tags']); unset($r['module']); }
    unset($r);
    echo json_encode([
        'title'     => $title,
        'generated' => date('c'),
        'generator' => APP_NAME . ' ' . APP_VERSION,
        'scans'     => array_map(static fn($s) => ['id' => (int)$s['id'], 'type' => $s['type'], 'query' => $s['query'], 'profile' => $s['profile'], 'status' => $s['status'], 'created_at' => $s['created_at']], $scans),
        'results'   => $rows,
        'avatar_groups' => (static function () use ($scans) {
            $o = [];
            foreach ($scans as $s) {
                if ($s['type'] !== 'username') continue;
                foreach (Avatars::groups((int)$s['id'])['groups'] as $members) {
                    $o[] = ['scan_id' => (int)$s['id'], 'username' => $s['query'], 'accounts' => array_map(static fn($m) => ['site' => $m['name'], 'profile' => $m['profile_url'], 'image_url' => $m['image_url'], 'sha256' => $m['sha256']], $members)];
                }
            }
            return $o;
        })(),
        'images' => isset($case) ? array_map(static fn($i) => ['id' => (int)$i['id'], 'filename' => $i['filename'], 'sha256' => $i['sha256'], 'gps' => $i['gps_lat'] !== null ? [(float)$i['gps_lat'], (float)$i['gps_lon']] : null, 'signals' => array_column(jdec($i['flags']), 1)],
            q('SELECT * FROM images WHERE case_id = ? ORDER BY id', [(int)$case['id']])->fetchAll()) : [],
        'attribution' => 'Uses data from the WhatsMyName project (CC BY-SA 4.0), Sherlock (MIT) and Maigret (MIT).',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// HTML para imprimir / guardar como PDF
$byScan = [];
foreach ($rows as $r) $byScan[$r['scan_id']][] = $r;
?><!DOCTYPE html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<title><?= h($title) ?></title>
<style>
    body { font: 12px/1.45 system-ui, Arial, sans-serif; color: #17202c; margin: 32px; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 15px; margin: 28px 0 8px; border-bottom: 2px solid #0e7c66; padding-bottom: 4px; }
    .meta { color: #64707f; margin-bottom: 18px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #dfe4ea; vertical-align: top; }
    th { background: #f3f5f8; font-size: 11px; text-transform: uppercase; }
    td.url { font-family: monospace; font-size: 11px; word-break: break-all; }
    .u { color: #a3620a; }
    .foot { margin-top: 30px; color: #64707f; font-size: 10.5px; }
    .noprint { margin-bottom: 20px; }
    @media print { .noprint { display: none; } body { margin: 0; } }
</style>
</head>
<body>
<div class="noprint"><button onclick="window.print()">Imprimir / guardar PDF</button></div>
<h1><?= h($title) ?></h1>
<div class="meta">Gerado em <?= date('d/m/Y H:i') ?> por <?= h($u['name'] ?: $u['username']) ?> · <?= h(APP_NAME) ?> v<?= h(APP_VERSION) ?></div>
<?php foreach ($scans as $s): $list = $byScan[$s['id']] ?? []; ?>
    <h2><?= $s['type'] === 'email' ? 'Email' : 'Username' ?> «<?= h($s['query']) ?>» — pesquisa #<?= (int)$s['id'] ?> (<?= h(profile_label($s['profile'])) ?>, <?= fmt_dt($s['created_at']) ?>)</h2>
    <p><?= (int)$s['found_count'] ?> <?= $s['type'] === 'email' ? 'serviços onde o email está registado, em' : 'perfis encontrados em' ?> <?= (int)$s['done_count'] ?> <?= $s['type'] === 'email' ? 'módulos' : 'sites' ?> verificados.</p>
    <?php if ($list): ?>
    <table>
        <tr><th>Site</th><th>URL</th><th>Estado</th><th>Regra</th><th>Categorias</th></tr>
        <?php foreach ($list as $r): ?>
        <tr>
            <td><?= h($r['site'] ?? '—') ?></td>
            <td class="url"><?= h($r['url']) ?></td>
            <td class="<?= $r['status'] === 'uncertain' ? 'u' : '' ?>"><?= h(status_label($r['status'])) ?><?= $r['detail'] ? ' — ' . h($r['detail']) : '' ?><?= $r['extra'] ? '<br><small>' . nl2br(h($flat($r['extra']))) . '</small>' : '' ?></td>
            <td><?= $r['health'] === 'ok' ? 'validada' : ($r['health'] === 'fail' ? 'confirmar' : 'por testar') ?></td>
            <td><?= h(implode(', ', jdec($r['tags']))) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php else: ?><p>Sem perfis encontrados.</p><?php endif; ?>
    <?php if ($s['type'] === 'username' && ($avg = Avatars::groups((int)$s['id'])['groups'])): ?>
    <h3 style="font-size:13px;margin:16px 0 6px">Contas com a mesma foto de perfil</h3>
    <table>
        <?php $gn = 0; foreach ($avg as $members): $gn++; ?>
        <tr><td style="width:90px"><b>Grupo <?= $gn ?></b></td><td><?= implode(' · ', array_map(static fn($m) => h($m['name'] ?? '—') . ' <span class="url">' . h((string)$m['profile_url']) . '</span>', $members)) ?></td></tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
<?php endforeach; ?>
<?php if (isset($case) && ($caseImgs = q('SELECT * FROM images WHERE case_id = ? ORDER BY id', [(int)$case['id']])->fetchAll())): ?>
    <h2>Imagens analisadas (<?= count($caseImgs) ?>)</h2>
    <table>
        <tr><th>#</th><th>Ficheiro</th><th>Dimensões</th><th>GPS</th><th>Sinais</th></tr>
        <?php foreach ($caseImgs as $ci): ?>
        <tr><td><?= (int)$ci['id'] ?></td><td><?= h($ci['filename'] ?: '—') ?><br><span class="url"><?= h(substr($ci['sha256'], 0, 16)) ?>…</span></td>
            <td><?= (int)$ci['width'] ?>×<?= (int)$ci['height'] ?></td>
            <td><?= $ci['gps_lat'] !== null ? h(sprintf('%.5f, %.5f', $ci['gps_lat'], $ci['gps_lon'])) : '—' ?></td>
            <td><?= h(implode(' / ', array_column(jdec($ci['flags']), 1))) ?></td></tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>
<div class="foot">
    Os resultados indicam que existe uma conta com este username (ou que o email está registado) em cada site; não confirmam que pertencem à mesma pessoa.
    «Confirmar» = a regra do site falhou no último autoteste e o resultado deve ser verificado manualmente.<br>
    Uses data from the WhatsMyName project (CC BY-SA 4.0), Sherlock (MIT) and Maigret (MIT).
</div>
</body>
</html>
