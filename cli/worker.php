<?php
/**
 * IDD Recon — worker (serviço systemd iddrecon-worker@<instância>).
 *
 * Uso:
 *   php cli/worker.php --types=scan  --name=scan     # pesquisas
 *   php cli/worker.php --types=scan2 --name=scan2    # 2.º worker de pesquisas (qualquer instância começada por "scan")
 *   php cli/worker.php --types=maint --name=maint    # manutenção (sync + autotest + limpeza)
 *   php cli/worker.php --once                        # processa a fila e sai
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/Importer.php';
require __DIR__ . '/../lib/Scan.php';
require __DIR__ . '/../lib/Autotest.php';
require __DIR__ . '/../lib/Updater.php';
require __DIR__ . '/../lib/Avatars.php';

set_time_limit(0);
$all = ['scan', 'avatars', 'sync', 'autotest'];
$types = $all;
$once = false;
$name = '';
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--types=')) {
        $want = [];
        foreach (explode(',', substr($a, 8)) as $t) {
            if ($t === 'maint') { $want[] = 'sync'; $want[] = 'autotest'; }
            elseif (preg_match('/^scan[\w-]*$/', $t)) { $want[] = 'scan'; $want[] = 'avatars'; }   // scan, scan2, scan-3…
            else $want[] = $t;
        }
        $types = array_values(array_unique(array_intersect($all, $want)));
    }
    if (str_starts_with($a, '--name=')) $name = preg_replace('/[^\w-]/', '', substr($a, 7));
    if ($a === '--once') $once = true;
}
if (!$types) { fwrite(STDERR, "Sem tipos válidos\n"); exit(1); }
$tag = implode(',', $types);
if ($name === '') $name = $types === ['scan', 'avatars'] ? 'scan' : ($types === ['sync', 'autotest'] ? 'maint' : str_replace(',', '-', $tag));
// chave do sinal de vida por grupo (a página Trabalhos lê "scan" e "sync_autotest")
$hbKey = 'worker_heartbeat_' . (in_array('scan', $types, true) ? 'scan' : str_replace(',', '_', $tag));
$logf = static function (string $m) use ($name) { echo '[' . date('H:i:s') . "] [$name] $m\n"; };

$stop = false;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $h = static function () use (&$stop, $logf) { $stop = true; $logf('A terminar…'); };
    pcntl_signal(SIGTERM, $h);
    pcntl_signal(SIGINT, $h);
}

// trabalhos DESTE worker interrompidos por um reinício anterior (os de outros workers não são tocados)
$in = "'" . implode("','", $types) . "'";
// (trabalhos sem dono vêm de versões anteriores à 1.1.1: ficam com os workers principais)
$legacy = in_array($name, ['scan', 'maint'], true) ? ' OR worker IS NULL' : '';
foreach (q("SELECT * FROM jobs WHERE status = 'running' AND type IN ($in) AND (worker = ?$legacy)", [$name])->fetchAll() as $j) {
    q("UPDATE jobs SET status = 'error', message = 'Interrompido (reinício do worker)', finished_at = ? WHERE id = ?", [now(), $j['id']]);
    if ($j['type'] === 'scan') {
        $sid = (int)(jdec($j['payload'])['scan_id'] ?? 0);
        q("UPDATE scans SET status = 'error', error = 'Interrompido (reinício do worker)', finished_at = ? WHERE id = ? AND status = 'running'", [now(), $sid]);
    }
}

$logf('Worker iniciado (' . $tag . ')');
while (!$stop) {
    setting_set('worker_heartbeat', (string)time());
    setting_set($hbKey, (string)time());

    $job = q1("SELECT * FROM jobs WHERE status = 'queued' AND type IN ($in) ORDER BY id LIMIT 1");
    if (!$job) {
        if ($once) break;
        sleep(1);
        continue;
    }
    // reservar o trabalho (evita dois workers no mesmo job)
    $st = q("UPDATE jobs SET status = 'running', started_at = ?, worker = ? WHERE id = ? AND status = 'queued'", [now(), $name, $job['id']]);
    if ($st->rowCount() !== 1) continue;

    $payload = jdec($job['payload']);
    $jid = (int)$job['id'];
    $jobLog = [];
    $log = static function (string $m) use (&$jobLog, $logf, $jid, $hbKey) {
        setting_set($hbKey, (string)time());          // sinal de vida também durante a sincronização
        $logf($m);
        $jobLog[] = $m;
        q('UPDATE jobs SET message = ? WHERE id = ?', [implode("\n", array_slice($jobLog, -30)), $jid]);
    };
    $cancelled = static function () use ($jid, $hbKey): bool {
        setting_set($hbKey, (string)time());          // chamado de 2 em 2 s nos trabalhos longos
        return qv('SELECT status FROM jobs WHERE id = ?', [$jid]) === 'cancelled';
    };

    try {
        switch ($job['type']) {
            case 'scan':
                Scan::execute((int)($payload['scan_id'] ?? 0), $log);
                // comparação de avatares automática no fim de uma pesquisa de username com resultados
                $sc = q1('SELECT * FROM scans WHERE id = ?', [(int)($payload['scan_id'] ?? 0)]);
                if ($sc && $sc['type'] === 'username' && $sc['status'] === 'done' && (int)$sc['found_count'] > 0 && setting('avatars_auto') === '1') {
                    Avatars::queue((int)$sc['id'], $sc['user_id'] !== null ? (int)$sc['user_id'] : null);
                }
                break;
            case 'avatars':
                try {
                    Avatars::run((int)($payload['scan_id'] ?? 0), $log, static fn() => setting_set($hbKey, (string)time()));
                } catch (Throwable $e) {
                    q("UPDATE scans SET avatars_status = 'error' WHERE id = ?", [(int)($payload['scan_id'] ?? 0)]);
                    throw $e;
                }
                break;
            case 'sync':
                $ok = Importer::run($payload['sources'] ?? ['wmn', 'sherlock', 'maigret'], null, $log);
                EmailScan::refreshModules($log);
                if (!$ok) throw new RuntimeException('Sincronização falhou');
                break;
            case 'autotest':
                // heartbeat durante trabalhos longos
                $progress = static function (int $d, int $t) use ($jid, $hbKey) {
                    q('UPDATE jobs SET progress = ? WHERE id = ?', ["$d/$t", $jid]);
                    setting_set('worker_heartbeat', (string)time());
                    setting_set($hbKey, (string)time());
                };
                $ids = isset($payload['site_ids']) ? array_map('intval', (array)$payload['site_ids']) : null;
                if (!empty($payload['email'])) {
                    EmailScan::autotest($log, $cancelled);           // só módulos de email (manual)
                    break;
                }
                // tarefa diária: autoteste de sites (se ativo) + autoteste de email (se ativo) + limpeza
                $daily = !empty($payload['daily']);
                if (!$daily || setting('autotest_enabled') === '1') {
                    Autotest::run($ids ?: null, $log, $cancelled, $progress, $daily);
                }
                if (!$ids && !$cancelled()) {
                    if (setting('email_autotest') === '1') EmailScan::autotest($log, $cancelled, $daily);
                    maintenance_purge($log);
                    if (Updater::configured()) {
                        $r = Updater::check();
                        $log($r['ok'] ? ('Atualizações: última release v' . $r['version'] . ($r['newer'] ? ' — há versão nova' : ' — atualizado')) : ('Atualizações: ' . $r['error']));
                    }
                }
                break;
        }
        if (!$cancelled()) q("UPDATE jobs SET status = 'done', finished_at = ? WHERE id = ?", [now(), $jid]);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        $log('ERRO: ' . $e->getMessage());
        q("UPDATE jobs SET status = 'error', finished_at = ? WHERE id = ?", [now(), $jid]);
        if ($job['type'] === 'scan') {
            q("UPDATE scans SET status = 'error', error = ?, finished_at = ? WHERE id = ?", [$e->getMessage(), now(), (int)($payload['scan_id'] ?? 0)]);
        }
    }
}
$logf('Worker parado');

/**
 * Retenção: apaga pesquisas antigas que não pertencem a nenhum caso, auditoria antiga
 * e trabalhos terminados. 0 dias = nunca apagar.
 */
function maintenance_purge(callable $log): void
{
    $days = (int)setting('retention_days');
    $adays = (int)setting('audit_retention_days');
    $n = $a = 0;
    if ($days > 0) {
        $n = q("DELETE FROM scans WHERE case_id IS NULL AND status NOT IN ('queued','running') AND created_at < ?",
            [date('Y-m-d H:i:s', time() - $days * 86400)])->rowCount();   // resultados apagados em cascata
    }
    if ($adays > 0) {
        $a = q('DELETE FROM audit WHERE created_at < ?', [date('Y-m-d H:i:s', time() - $adays * 86400)])->rowCount();
    }
    $j = q("DELETE FROM jobs WHERE status IN ('done','error','cancelled') AND created_at < ?", [date('Y-m-d H:i:s', time() - 30 * 86400)])->rowCount();
    $im = 0;
    if ($days > 0) {
        $im = q('DELETE FROM images WHERE case_id IS NULL AND created_at < ?', [date('Y-m-d H:i:s', time() - $days * 86400)])->rowCount();
    }
    // ficheiros de imagens/avatares que já não pertencem a nenhuma linha
    $used = [];
    foreach (q('SELECT file FROM images UNION SELECT file FROM avatars WHERE file IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $f) $used[$f] = true;
    $orph = 0;
    foreach (['images', 'avatars'] as $d) {
        foreach (glob(DATA_DIR . "/$d/*/*") ?: [] as $f) {
            $rel = ltrim(substr($f, strlen(DATA_DIR)), '/');
            if (!isset($used[$rel]) && filemtime($f) < time() - 3600) { @unlink($f); $orph++; }
        }
    }
    if ($im || $orph) $log("Limpeza: $im imagens antigas (sem caso), $orph ficheiros órfãos");
    q("UPDATE images SET share_token = NULL, share_expires = NULL WHERE share_expires IS NOT NULL AND share_expires < ?", [now()]);
    db()->exec('PRAGMA optimize');
    if ($n || $a || $j) audit('maintenance.purge', "$n pesquisas, $a registos de auditoria, $j trabalhos");
    $log("Limpeza: $n pesquisas antigas (sem caso), $a registos de auditoria, $j trabalhos");
}
