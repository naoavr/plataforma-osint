<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

$u = require_login();
$fmt = in_array(get('fmt'), ['csv', 'json', 'html'], true) ? get('fmt') : 'csv';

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
<?php endforeach; ?>
<div class="foot">
    Os resultados indicam que existe uma conta com este username (ou que o email está registado) em cada site; não confirmam que pertencem à mesma pessoa.
    «Confirmar» = a regra do site falhou no último autoteste e o resultado deve ser verificado manualmente.<br>
    Uses data from the WhatsMyName project (CC BY-SA 4.0), Sherlock (MIT) and Maigret (MIT).
</div>
</body>
</html>
