<?php
/**
 * IDD Recon — autoteste das regras.
 *
 * Para cada regra testa um username conhecido (tem de dar "encontrado") e um
 * inventado (tem de dar "não encontrado"). O site passa a usar a melhor regra
 * que passou.
 *
 * Erros de ligação, timeouts e bloqueios são INCONCLUSIVOS: não provam que a
 * regra está errada, por isso não mudam o resultado anterior nem contam para a
 * desativação automática. A desativação só conta no autoteste diário (timer),
 * para que testes manuais repetidos não acelerem a contagem.
 */
declare(strict_types=1);

require_once __DIR__ . '/Checker.php';
require_once __DIR__ . '/Importer.php';

final class Autotest
{
    /**
     * @param int[]|null $siteIds  null = autoteste completo (respeita a definição autotest_tiers)
     * @param callable(string):void $log
     * @param callable():bool|null $shouldStop
     */
    public static function run(?array $siteIds, callable $log, ?callable $shouldStop = null, ?callable $progress = null, bool $daily = false): array
    {
        $full = !$siteIds;
        if ($siteIds) {
            $in = implode(',', array_map('intval', $siteIds));
            $rules = q("SELECT * FROM rules WHERE removed = 0 AND site_id IN ($in)")->fetchAll();
        } else {
            $tier = max(1, min(3, (int)(setting('autotest_tiers') ?: 2)));
            // os desativados automaticamente entram sempre (seja qual for o âmbito), para poderem recuperar
            $rules = q('SELECT r.* FROM rules r JOIN sites s ON s.id = r.site_id WHERE r.removed = 0 AND (s.tier <= ? OR s.auto_disabled = 1)', [$tier])->fetchAll();
        }
        $log('Autoteste: ' . count($rules) . ' regras' . ($full ? ' (completo)' : ''));

        $tasks = [];
        $byRule = [];
        foreach ($rules as $r) {
            $id = (int)$r['id'];
            $unk = Checker::unknownFor($r);
            $byRule[$id] = [
                'known' => null, 'unknown' => null, 'site' => (int)$r['site_id'], 'fuzzy' => !empty($r['fuzzy']),
                'has_known' => $r['known_user'] !== null && $r['known_user'] !== '',
                'has_unknown' => $unk !== null,
            ];
            if ($byRule[$id]['has_known']) $tasks[] = ['key' => [$id, 'known'], 'rule' => $r, 'username' => (string)$r['known_user']];
            if ($unk !== null) $tasks[] = ['key' => [$id, 'unknown'], 'rule' => $r, 'username' => $unk];
        }
        shuffle($tasks); // espalha os pedidos pelos vários hosts

        $total = count($tasks);
        $done = 0;
        $lastP = 0.0;
        (new Checker())->run($tasks, function ($key, array $res) use (&$byRule, &$done, $total, $progress, &$lastP) {
            $byRule[$key[0]][$key[1]] = $res;
            $done++;
            if ($progress && microtime(true) - $lastP > 2) { $lastP = microtime(true); $progress($done, $total); }
        }, $shouldStop);
        if ($progress) $progress($done, $total);

        // gravar resultado por regra
        $pdo = db();
        $pdo->beginTransaction();
        $upd = $pdo->prepare('UPDATE rules SET test_ok = ?, test_detail = ?, tested_at = ? WHERE id = ?');
        $updInc = $pdo->prepare('UPDATE rules SET test_detail = ?, tested_at = ? WHERE id = ?');
        $ts = now();
        $pass = $fail = $inconclusive = 0;
        $sites = [];   // site_id => ['ok' => bool, 'fail' => bool]
        foreach ($byRule as $id => $b) {
            if (($b['has_known'] && $b['known'] === null) || ($b['has_unknown'] && $b['unknown'] === null)) continue; // cancelado a meio
            if (!$b['has_known'] && !$b['has_unknown']) continue;
            [$verdict, $detail] = self::verdict($b);
            $sites[$b['site']] ??= ['ok' => false, 'fail' => false];
            if ($verdict === 'ok') {
                $upd->execute([1, 'OK', $ts, $id]);
                $pass++;
                $sites[$b['site']]['ok'] = true;
            } elseif ($verdict === 'fail') {
                $upd->execute([0, $detail, $ts, $id]);
                $fail++;
                $sites[$b['site']]['fail'] = true;
            } else {
                $updInc->execute(['Inconclusivo: ' . $detail, $ts, $id]); // mantém o test_ok anterior
                $inconclusive++;
            }
        }
        $pdo->commit();

        // escolher a melhor regra e atualizar a saúde de cada site
        $pdo->beginTransaction();
        $autoDisable = setting('autotest_auto_disable') === '1';
        $limit = max(1, (int)setting('autotest_fail_limit'));
        foreach ($sites as $sid => $st) {
            $site = q1('SELECT * FROM sites WHERE id = ?', [$sid]);
            if (!$site) continue;
            Importer::recomputeSite($sid);   // regra fixada manualmente continua fixada
            $anyOk = (int)qv('SELECT COUNT(*) FROM rules WHERE site_id = ? AND removed = 0 AND test_ok = 1', [$sid]) > 0;
            if ($anyOk) {
                q('UPDATE sites SET fail_streak = 0, auto_disabled = 0, last_test_at = ? WHERE id = ?', [$ts, $sid]);
            } elseif ($st['fail'] && $full && $daily) {   // só o autoteste diário conta para a desativação
                $streak = (int)$site['fail_streak'] + 1;
                $dis = $autoDisable && $streak >= $limit ? 1 : (int)$site['auto_disabled'];
                q('UPDATE sites SET fail_streak = ?, auto_disabled = ?, last_test_at = ? WHERE id = ?', [$streak, $dis, $ts, $sid]);
            } else {
                q('UPDATE sites SET last_test_at = ? WHERE id = ?', [$ts, $sid]);
            }
        }
        $pdo->commit();
        if ($full) setting_set('autotest_last_at', $ts);
        $msg = "Autoteste: $pass regras OK, $fail com falha, $inconclusive inconclusivas (erro/bloqueio), " . count($sites) . ' sites atualizados';
        $log($msg);
        return ['pass' => $pass, 'fail' => $fail, 'inconclusive' => $inconclusive, 'sites' => count($sites)];
    }

    /**
     * @return array{0:string,1:string} ['ok'|'fail'|'inconclusive', detalhe]
     *  - fail: a lógica deu o resultado errado (conhecido não encontrado, inventado encontrado/incerto)
     *  - inconclusive: erro de ligação/bloqueio/formato, sem nenhuma contradição lógica
     */
    private static function verdict(array $b): array
    {
        $fails = [];
        $incs = [];
        $fmt = static function (string $what, array $r): string {
            return $what . ' → ' . status_label($r['status']) . ($r['detail'] ? " ({$r['detail']})" : '') . ($r['http_code'] ? " HTTP {$r['http_code']}" : '');
        };
        if ($b['has_known']) {
            $k = $b['known'];
            $kOk = $k['status'] === 'found' || ($b['fuzzy'] && $k['status'] === 'uncertain' && $k['detail'] === Checker::FUZZY_DETAIL);
            if (!$kOk) {
                if (in_array($k['status'], ['error', 'invalid'], true)) $incs[] = $fmt('conhecido', $k);
                else $fails[] = $fmt('conhecido', $k);
            }
        }
        if ($b['has_unknown']) {
            $u = $b['unknown'];
            if ($u['status'] !== 'not_found') {
                if (in_array($u['status'], ['error', 'invalid'], true)) $incs[] = $fmt('inventado', $u);
                else $fails[] = $fmt('inventado', $u);
            }
        } else {
            $incs[] = 'sem username inventado compatível com o formato do site';
        }
        if ($fails) return ['fail', implode('; ', array_merge($fails, $incs))];
        if ($incs) {
            // sem username conhecido, um "não encontrado" correto não chega para validar
            return ['inconclusive', implode('; ', $incs)];
        }
        if (!$b['has_known']) return ['inconclusive', 'Sem username conhecido para confirmar'];
        return ['ok', 'OK'];
    }
}
