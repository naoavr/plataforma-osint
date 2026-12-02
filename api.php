<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/Scan.php';

$u = require_login();
$a = get('a');
if ($_SERVER['REQUEST_METHOD'] === 'POST') csrf_check();

switch ($a) {
    case 'count_sites':
        json_out(['count' => Scan::countSites([
            'profile' => get('profile', 'quick'),
            'nsfw'    => get('nsfw') === '1',
            'strict'  => get('strict') === '1',
            'tags'    => array_filter(explode(',', get('tags'))),
        ])]);

    case 'scan_poll':
        $scan = q1('SELECT * FROM scans WHERE id = ?', [(int)get('id')]);
        if (!$scan || !can_view_scan($scan)) json_out(['error' => 'Não encontrada'], 404);
        $rows = q('SELECT r.id, r.site_id, r.status, r.http_code, r.url, r.detail, r.ms, r.extra, r.category, r.name AS module,
                          s.name, s.host, s.tags, s.rank, COALESCE(s.health, em.health) AS health, em.domain AS em_domain, em.label AS em_label, em.source AS em_source
                   FROM results r LEFT JOIN sites s ON s.id = r.site_id LEFT JOIN email_modules em ON em.name = r.name
                   WHERE r.scan_id = ? AND r.id > ? ORDER BY r.id LIMIT 2000', [(int)$scan['id'], (int)get('since')])->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['label'] = status_label($r['status']);
            $r['extra'] = jdec($r['extra']);
            if ($r['site_id']) {
                $r['tags'] = jdec($r['tags']);
                $r['name'] = $r['name'] ?? '(site removido)';
                $r['host'] = site_host($r['host']);
            } else {
                $r['name'] = EmailScan::NATIVE[$r['module']][0] ?? ($r['em_label'] ?: ($r['em_domain'] ?: $r['module']));
                $r['host'] = $r['em_domain'];
                $r['tags'] = array_values(array_filter([$r['category'], $r['em_source'] && $r['em_source'] !== 'native' ? EmailScan::engineLabel($r['em_source']) : null]));
            }
            $r['health'] = $r['health'] ?? 'untested';
            unset($r['em_domain'], $r['em_label'], $r['em_source']);
        }
        unset($r);
        json_out([
            'scan' => [
                'status'       => $scan['status'],
                'status_label' => status_label($scan['status']) . ($scan['status'] === 'queued' && !worker_alive('scan') ? ' — worker parado' : ''),
                'total'        => (int)$scan['total'],
                'done_count'   => (int)$scan['done_count'],
                'found_count'  => (int)$scan['found_count'],
                'error'        => $scan['error'],
            ],
            'results' => $rows,
            'more'    => count($rows) >= 2000,
        ]);

    case 'scan_cancel':
        $scan = q1('SELECT * FROM scans WHERE id = ?', [(int)post('id')]);
        if (!$scan || !($u['role'] === 'admin' || (int)$scan['user_id'] === (int)$u['id'])) json_out(['error' => 'Sem permissão'], 403);
        q("UPDATE scans SET status = 'cancelled', finished_at = COALESCE(finished_at, ?) WHERE id = ? AND status IN ('queued','running')", [now(), $scan['id']]);
        q("UPDATE jobs SET status = 'cancelled', finished_at = ? WHERE type = 'scan' AND status = 'queued' AND payload = ?", [now(), json_encode(['scan_id' => (int)$scan['id']])]);
        audit('scan.cancel', '#' . $scan['id']);
        json_out(['ok' => true]);

    case 'rule_test':
        require_admin();
        $rule = q1('SELECT * FROM rules WHERE id = ?', [(int)post('rule_id')]);
        $name = post('username');
        // aqui aceitam-se espaços (há usernames conhecidos como «Travis Branham»)
        if (!$rule || $name === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F\x7F]/', $name)) json_out(['error' => 'Dados inválidos'], 400);
        $res = (new Checker(['concurrency' => 1]))->checkOne($rule, $name);
        $res['label'] = status_label($res['status']);
        json_out($res);
}
json_out(['error' => 'Ação desconhecida'], 400);
