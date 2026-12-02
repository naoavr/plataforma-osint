<?php
/**
 * IDD Recon — criação e execução de pesquisas de username.
 */
declare(strict_types=1);

require_once __DIR__ . '/Checker.php';
require_once __DIR__ . '/EmailScan.php';

final class Scan
{
    public const TIERS = ['quick' => 1, 'normal' => 2, 'full' => 3];

    /** SQL base para escolher os sites de uma pesquisa. */
    private static function siteQuery(array $opt): array
    {
        $tier = self::TIERS[$opt['profile'] ?? 'quick'] ?? 1;
        $where = ['s.enabled = 1', 's.auto_disabled = 0', 's.active_rule_id IS NOT NULL', 's.tier <= ?'];
        $p = [$tier];
        if (empty($opt['nsfw'])) $where[] = 's.nsfw = 0';
        if (!empty($opt['strict'])) $where[] = "s.health = 'ok'";
        $tags = array_values(array_filter((array)($opt['tags'] ?? [])));
        if ($tags) {
            $or = [];
            foreach ($tags as $t) { $or[] = 's.tags LIKE ?'; $p[] = '%"' . str_replace(['%', '_'], '', $t) . '"%'; }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        return [implode(' AND ', $where), $p];
    }

    public static function countSites(array $opt): int
    {
        [$w, $p] = self::siteQuery($opt);
        return (int)qv("SELECT COUNT(*) FROM sites s WHERE $w", $p);
    }

    /** Cria uma pesquisa por email. */
    public static function createEmail(string $email, array $opt, ?int $caseId, int $uid): int
    {
        $opt = ['nopr' => !empty($opt['nopr']) ? 1 : 0, 'nsfw' => !empty($opt['nsfw']) ? 1 : 0];
        $total = EmailScan::countModules((bool)$opt['nopr'], (bool)$opt['nsfw']);
        q('INSERT INTO scans (case_id, user_id, query, type, profile, options, status, total, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $caseId, $uid, $email, 'email', 'email', jenc($opt), 'queued', $total, now(),
        ]);
        $id = (int)db()->lastInsertId();
        job_add('scan', ['scan_id' => $id], $uid);
        audit('scan.create', "#$id email=$email módulos=$total");
        return $id;
    }

    /** Cria a pesquisa e coloca-a na fila do worker. */
    public static function create(string $query, array $opt, ?int $caseId, int $uid): int
    {
        $opt = [
            'profile' => isset(self::TIERS[$opt['profile'] ?? '']) ? $opt['profile'] : 'quick',
            'nsfw'    => !empty($opt['nsfw']) ? 1 : 0,
            'strict'  => !empty($opt['strict']) ? 1 : 0,
            'nocache' => !empty($opt['nocache']) ? 1 : 0,
            'tags'    => array_values(array_filter((array)($opt['tags'] ?? []))),
        ];
        $total = self::countSites($opt);
        q('INSERT INTO scans (case_id, user_id, query, type, profile, options, status, total, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $caseId, $uid, $query, 'username', $opt['profile'], jenc($opt), 'queued', $total, now(),
        ]);
        $id = (int)db()->lastInsertId();
        job_add('scan', ['scan_id' => $id], $uid);
        audit('scan.create', "#$id username=$query perfil={$opt['profile']} sites=$total");
        return $id;
    }

    /** Executado pelo worker. */
    public static function execute(int $scanId, callable $log): void
    {
        $scan = q1('SELECT * FROM scans WHERE id = ?', [$scanId]);
        if (!$scan || $scan['status'] === 'cancelled') return;
        if ($scan['type'] === 'email') {
            EmailScan::execute($scan, $log);
            return;
        }
        $opt = jdec($scan['options']);
        [$w, $p] = self::siteQuery($opt);
        $rows = q("SELECT s.id AS site_id, r.* FROM sites s JOIN rules r ON r.id = s.active_rule_id WHERE $w ORDER BY COALESCE(s.rank, 999999), s.id", $p)->fetchAll();

        // só arranca se ainda estiver em fila (pode ter sido cancelada entretanto)
        if (q("UPDATE scans SET status = 'running', started_at = ?, total = ? WHERE id = ? AND status = 'queued'", [now(), count($rows), $scanId])->rowCount() !== 1) return;
        $log("Pesquisa #$scanId: {$scan['query']} em " . count($rows) . ' sites');

        // cache: resultados conclusivos recentes do mesmo username
        $cached = [];
        $hours = (int)setting('cache_hours');
        if (empty($opt['nocache']) && $hours > 0) {
            $since = date('Y-m-d H:i:s', time() - $hours * 3600);
            $cr = q("SELECT r.site_id, r.rule_id, r.status, r.http_code, r.url, r.detail, r.ms FROM results r JOIN scans s ON s.id = r.scan_id
                     WHERE s.query = ? COLLATE NOCASE AND s.id <> ? AND r.created_at >= ? AND r.status IN ('found','not_found')
                     ORDER BY r.id", [$scan['query'], $scanId, $since])->fetchAll();
            foreach ($cr as $c) $cached[(int)$c['site_id'] . ':' . (int)$c['rule_id']] = $c;
        }

        $buffer = [];
        $done = 0;
        $found = 0;
        $lastFlush = microtime(true);
        $flush = static function () use (&$buffer, &$done, &$found, $scanId): void {
            if (!$buffer) return;
            $pdo = db();
            $pdo->beginTransaction();
            $ins = $pdo->prepare('INSERT INTO results (scan_id, site_id, rule_id, status, http_code, url, detail, ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($buffer as $b) $ins->execute($b);
            $pdo->prepare('UPDATE scans SET done_count = ?, found_count = ? WHERE id = ?')->execute([$done, $found, $scanId]);
            $pdo->commit();
            $buffer = [];
        };

        $tasks = [];
        $ts = now();
        foreach ($rows as $r) {
            $k = (int)$r['site_id'] . ':' . (int)$r['id'];
            if (isset($cached[$k])) {
                $c = $cached[$k];
                $done++;
                if ($c['status'] === 'found') $found++;
                $buffer[] = [$scanId, $c['site_id'], $c['rule_id'], $c['status'], $c['http_code'], $c['url'], trim('Cache ' . $c['detail']), $c['ms'], $ts];
                continue;
            }
            $tasks[] = ['key' => [(int)$r['site_id'], (int)$r['id']], 'rule' => $r, 'username' => $scan['query']];
        }
        $flush();

        $checker = new Checker();
        $checker->run($tasks, function ($key, array $res) use (&$buffer, &$done, &$found, &$lastFlush, $flush, $scanId) {
            $done++;
            if ($res['status'] === 'found') $found++;
            $buffer[] = [$scanId, $key[0], $key[1], $res['status'], $res['http_code'], $res['url'], $res['detail'], $res['ms'], now()];
            if (count($buffer) >= 40 || microtime(true) - $lastFlush > 1) { $flush(); $lastFlush = microtime(true); }
        }, static function () use ($scanId): bool {
            setting_set('worker_heartbeat_scan', (string)time());
            return qv('SELECT status FROM scans WHERE id = ?', [$scanId]) === 'cancelled';
        });
        $flush();

        $status = qv('SELECT status FROM scans WHERE id = ?', [$scanId]) === 'cancelled' ? 'cancelled' : 'done';
        q('UPDATE scans SET status = ?, finished_at = ?, done_count = ?, found_count = ? WHERE id = ?', [$status, now(), $done, $found, $scanId]);
        $log("Pesquisa #$scanId terminada: $found encontrados em $done");
    }

    /** Pesquisas criadas por um utilizador na última hora. */
    public static function userHourCount(int $uid): int
    {
        return (int)qv('SELECT COUNT(*) FROM scans WHERE user_id = ? AND created_at >= ?', [$uid, date('Y-m-d H:i:s', time() - 3600)]);
    }
}
