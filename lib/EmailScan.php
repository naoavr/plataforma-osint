<?php
/**
 * IDD Recon — pesquisa por email.
 *
 * - Holehe (GPL-3.0) corre como processo Python (cli/holehe_runner.py), um JSON por linha
 * - Verificações nativas em PHP: perfil Gravatar, domínio/MX/SPF/DMARC e Have I Been Pwned (com chave API)
 * - Autoteste dos módulos com um email inventado (deteta falsos positivos)
 */
declare(strict_types=1);

final class EmailScan
{
    public const NATIVE = [
        'iddrecon_mx'       => ['Domínio do email (MX/SPF/DMARC)', 'email'],
        'iddrecon_gravatar' => ['Gravatar (perfil público)', 'social_media'],
        'iddrecon_hibp'     => ['Have I Been Pwned (fugas de dados)', 'breaches'],
    ];

    public static function valid(string $email): bool
    {
        return mb_strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function pythonBin(): string
    {
        return setting('python_bin') ?: '/opt/iddrecon-venv/bin/python';
    }

    public static function holeheAvailable(): bool
    {
        return is_file(self::pythonBin()) && is_executable(self::pythonBin());
    }

    private static function runnerCmd(array $args): string
    {
        $cmd = escapeshellarg(self::pythonBin()) . ' -u ' . escapeshellarg(APP_ROOT . '/cli/holehe_runner.py');
        foreach ($args as $a) $cmd .= ' ' . escapeshellarg((string)$a);
        return $cmd;
    }

    /* ------------------------------------------------------------ módulos */

    /** Atualiza a lista de módulos do Holehe + nativos. */
    public static function refreshModules(callable $log): void
    {
        $ts = now();
        foreach (self::NATIVE as $name => [$label, $cat]) {
            q("INSERT INTO email_modules (name, domain, category, method, source, updated_at) VALUES (?, ?, ?, 'api', 'native', ?)
               ON CONFLICT(name) DO UPDATE SET category = excluded.category, removed = 0, updated_at = excluded.updated_at",
                [$name, null, $cat, $ts]);
        }
        if (!self::holeheAvailable()) {
            $log('Holehe não está instalado (' . self::pythonBin() . ') — só as verificações nativas ficam disponíveis.');
            return;
        }
        $out = shell_exec(self::runnerCmd(['--list']) . ' 2>/dev/null');
        $j = json_decode(trim((string)$out), true);
        if (!is_array($j) || empty($j['modules'])) {
            $log('Não consegui obter a lista de módulos do Holehe.');
            return;
        }
        $seen = [];
        foreach ($j['modules'] as $m) {
            $seen[] = $m['name'];
            // o "gravatar" do Holehe duplica o módulo nativo (mais completo): entra desativado
            $dup = $m['name'] === 'gravatar';
            q("INSERT INTO email_modules (name, category, source, enabled, detail, updated_at) VALUES (?, ?, 'holehe', ?, ?, ?)
               ON CONFLICT(name) DO UPDATE SET category = excluded.category, removed = 0, updated_at = excluded.updated_at",
                [$m['name'], $m['category'], $dup ? 0 : 1, $dup ? 'Desativado: duplicado do módulo nativo Gravatar' : null, $ts]);
        }
        $in = implode(',', array_map(static fn($n) => db()->quote($n), $seen));
        q("UPDATE email_modules SET removed = 1 WHERE source = 'holehe' AND name NOT IN ($in)");
        $log('Módulos de email: ' . count($seen) . ' do Holehe + ' . count(self::NATIVE) . ' nativos');
    }

    /** Nomes de módulos desativados (manual ou automaticamente). */
    /** @param bool $forTest no autoteste, os desativados automaticamente voltam a ser testados (para poderem recuperar) */
    private static function skipped(bool $forTest = false): array
    {
        $sql = $forTest ? 'SELECT name FROM email_modules WHERE enabled = 0 OR removed = 1'
                        : 'SELECT name FROM email_modules WHERE enabled = 0 OR auto_disabled = 1 OR removed = 1';
        return q($sql)->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function countModules(bool $noPr = false): int
    {
        if (!(int)qv('SELECT COUNT(*) FROM email_modules')) return 0;
        $n = (int)qv("SELECT COUNT(*) FROM email_modules WHERE enabled = 1 AND auto_disabled = 0 AND removed = 0 AND (source = 'native' OR ?)", [self::holeheAvailable() ? 1 : 0]);
        if ($noPr) $n -= (int)qv("SELECT COUNT(*) FROM email_modules WHERE name IN ('adobe','mail_ru','odnoklassniki','samsung') AND enabled = 1 AND auto_disabled = 0 AND removed = 0");
        if (setting('hibp_api_key') === '') $n -= (int)qv("SELECT COUNT(*) FROM email_modules WHERE name = 'iddrecon_hibp' AND enabled = 1 AND auto_disabled = 0");
        return max(0, $n);
    }

    /* ------------------------------------------------------------- Holehe */

    /**
     * Corre o Holehe e chama $onResult por cada módulo.
     * @return string|null mensagem de erro global
     */
    public static function runHolehe(string $email, bool $noPr, callable $onResult, ?callable $shouldStop = null, bool $forTest = false): ?string
    {
        if (!self::holeheAvailable()) return 'Holehe não instalado';
        $skip = self::skipped($forTest);
        $args = ['--timeout', (string)max(3, (int)setting('holehe_timeout')), '--concurrency', (string)max(1, (int)setting('holehe_concurrency'))];
        if ($noPr) $args[] = '--no-password-recovery';
        $skipHh = array_values(array_filter($skip, static fn($n) => !isset(self::NATIVE[$n])));
        if ($skipHh) { $args[] = '--skip'; $args[] = implode(',', $skipHh); }
        if (setting('proxy') !== '') { $args[] = '--proxy'; $args[] = setting('proxy'); }
        $args[] = '--';          // o email vai depois: um email começado por "-" não é confundido com uma opção
        $args[] = $email;
        $cmd = self::runnerCmd($args);

        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
        if (!is_resource($proc)) return 'Não consegui arrancar o Holehe';
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buf = '';
        $err = '';
        $lastStop = microtime(true);
        $globalError = null;
        while (true) {
            $r = [$pipes[1], $pipes[2]];
            $w = $e = null;
            @stream_select($r, $w, $e, 1);
            foreach ($r as $p) {
                $chunk = fread($p, 65536);
                if ($chunk === false || $chunk === '') continue;
                if ($p === $pipes[2]) { $err = substr($err . $chunk, -4000); continue; }
                $buf .= $chunk;
                while (($nl = strpos($buf, "\n")) !== false) {
                    $line = substr($buf, 0, $nl);
                    $buf = substr($buf, $nl + 1);
                    $j = json_decode($line, true);
                    if (!is_array($j)) continue;
                    if (($j['type'] ?? '') === 'result') {
                        if (in_array($j['name'] ?? '', $skip, true)) continue;
                        $onResult(self::mapHolehe($j));
                    } elseif (($j['type'] ?? '') === 'error') {
                        $globalError = (string)$j['message'];
                    }
                }
            }
            $st = proc_get_status($proc);
            if (!$st['running'] && feof($pipes[1])) break;
            if ($shouldStop && microtime(true) - $lastStop > 2) {
                $lastStop = microtime(true);
                if ($shouldStop()) { proc_terminate($proc); $globalError = 'Cancelado'; break; }
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 && $globalError === null && $code !== -1) $globalError = 'Holehe terminou com erro: ' . trim(mb_substr($err, -300));
        return $globalError;
    }

    private static function mapHolehe(array $j): array
    {
        $extra = array_filter([
            'method'        => $j['method'] ?? null,
            'emailrecovery' => $j['emailrecovery'] ?? null,
            'phoneNumber'   => $j['phoneNumber'] ?? null,
            'others'        => $j['others'] ?? null,
            'frequent_rate_limit' => !empty($j['frequent_rate_limit']) ? true : null,
        ], static fn($v) => $v !== null && $v !== '' && $v !== []);
        if (!empty($j['error'])) {
            $status = 'error';
            $detail = 'Módulo: ' . $j['error'];
        } elseif (!empty($j['rateLimit'])) {
            $status = 'error';
            $detail = 'Limite de pedidos / bloqueado';
        } else {
            $status = !empty($j['exists']) ? 'found' : 'not_found';
            $detail = '';
        }
        if (!empty($j['domain'])) {
            q('UPDATE email_modules SET domain = ?, method = COALESCE(?, method) WHERE name = ? AND (domain IS NULL OR domain <> ?)',
                [$j['domain'], $j['method'] ?? null, $j['name'], $j['domain']]);
        }
        return [
            'name'     => (string)$j['name'],
            'category' => (string)($j['category'] ?? ''),
            'status'   => $status,
            'url'      => !empty($j['domain']) ? 'https://' . $j['domain'] : null,
            'detail'   => $detail,
            'extra'    => $extra,
            'ms'       => (int)($j['ms'] ?? 0),
            'http'     => null,
        ];
    }

    /* ------------------------------------------------------------ nativos */

    /** @return array<int,array> resultados no mesmo formato do Holehe */
    public static function natives(string $email): array
    {
        $enabled = q("SELECT name FROM email_modules WHERE source = 'native' AND enabled = 1 AND auto_disabled = 0")->fetchAll(PDO::FETCH_COLUMN);
        $out = [];
        if (in_array('iddrecon_mx', $enabled, true)) $out[] = self::checkDomain($email);
        if (in_array('iddrecon_gravatar', $enabled, true)) $out[] = self::checkGravatar($email);
        if (in_array('iddrecon_hibp', $enabled, true) && setting('hibp_api_key') !== '') $out[] = self::checkHibp($email);
        return $out;
    }

    private static function res(string $name, string $status, ?string $url, string $detail, array $extra, float $t0, ?int $http = null): array
    {
        return [
            'name' => $name, 'category' => self::NATIVE[$name][1], 'status' => $status, 'url' => $url,
            'detail' => $detail, 'extra' => $extra, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'http' => $http,
        ];
    }

    public static function checkDomain(string $email): array
    {
        $t0 = microtime(true);
        $domain = strtolower(substr(strrchr($email, '@'), 1));
        $mx = @dns_get_record($domain, DNS_MX);
        if ($mx === false) {
            $a = @dns_get_record($domain, DNS_A);
            if ($a === false) return self::res('iddrecon_mx', 'error', null, 'Falha na consulta DNS (resolver do servidor?)', ['domínio' => $domain], $t0);
            $mx = [];
        }
        usort($mx, static fn($a, $b) => ($a['pri'] ?? 0) <=> ($b['pri'] ?? 0));
        $hosts = array_map(static fn($r) => strtolower((string)$r['target']), $mx);
        $txt = @dns_get_record($domain, DNS_TXT) ?: [];
        $spf = '';
        foreach ($txt as $r) { $v = $r['txt'] ?? ''; if (stripos($v, 'v=spf1') === 0) $spf = $v; }
        $dm = @dns_get_record('_dmarc.' . $domain, DNS_TXT) ?: [];
        $dmarc = '';
        foreach ($dm as $r) { $v = $r['txt'] ?? ''; if (stripos($v, 'v=DMARC1') === 0) $dmarc = $v; }

        $provider = '';
        $map = [
            'google.com' => 'Google Workspace / Gmail', 'googlemail.com' => 'Google Workspace / Gmail',
            'outlook.com' => 'Microsoft 365 / Outlook', 'protection.outlook.com' => 'Microsoft 365 / Outlook',
            'zoho.' => 'Zoho Mail', 'protonmail.ch' => 'Proton Mail', 'yahoodns.net' => 'Yahoo',
            'icloud.com' => 'Apple iCloud', 'ovh.net' => 'OVH', 'mail.ru' => 'Mail.ru', 'yandex' => 'Yandex',
            'sapo.pt' => 'SAPO', 'iol.pt' => 'IOL', 'ptmail' => 'MEO/PT', 'mimecast' => 'Mimecast', 'pphosted' => 'Proofpoint',
            'secureserver.net' => 'GoDaddy', 'hostinger' => 'Hostinger', 'gmx.' => 'GMX', 'fastmail' => 'Fastmail',
        ];
        foreach ($hosts as $h) foreach ($map as $k => $v) if (str_contains($h, $k)) { $provider = $v; break 2; }

        $extra = array_filter([
            'domínio'   => $domain,
            'fornecedor'=> $provider ?: null,
            'MX'        => $hosts ? implode(', ', array_slice($hosts, 0, 5)) : null,
            'SPF'       => $spf ?: null,
            'DMARC'     => $dmarc ?: null,
        ]);
        if (!$hosts) {
            $a = @dns_get_record($domain, DNS_A) ?: [];
            return $a
                ? self::res('iddrecon_mx', 'uncertain', 'https://' . $domain, 'Domínio sem MX (raro: só receberia email pelo registo A)', $extra, $t0)
                : self::res('iddrecon_mx', 'not_found', null, 'Domínio não existe ou sem DNS', $extra, $t0);
        }
        return self::res('iddrecon_mx', 'found', 'https://' . $domain, 'Domínio recebe email' . ($provider ? " — $provider" : ''), $extra, $t0);
    }

    private static function http(string $url, array $headers = []): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => max(5, (int)setting('timeout')),
            CURLOPT_CONNECTTIMEOUT => max(3, (int)setting('connect_timeout')),
            CURLOPT_USERAGENT      => setting('user_agent'),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_ENCODING       => '',
        ]);
        if (setting('proxy') !== '') curl_setopt($ch, CURLOPT_PROXY, setting('proxy'));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        return [$code, (string)$body, $err];
    }

    public static function checkGravatar(string $email): array
    {
        $t0 = microtime(true);
        $hash = hash('sha256', strtolower(trim($email)));   // formato atual do Gravatar (o MD5 é o antigo)
        [$code, $body, $err] = self::http("https://gravatar.com/$hash.json", ['Accept: application/json']);
        if ($err) return self::res('iddrecon_gravatar', 'error', null, "Ligação: $err", [], $t0);
        if ($code === 404) return self::res('iddrecon_gravatar', 'not_found', null, '', [], $t0, $code);
        $j = json_decode($body, true);
        $e = $j['entry'][0] ?? null;
        if ($code !== 200 || !is_array($e)) return self::res('iddrecon_gravatar', 'uncertain', null, "Resposta inesperada (HTTP $code)", [], $t0, $code);
        $accounts = [];
        foreach (($e['accounts'] ?? []) as $a) if (!empty($a['url'])) $accounts[] = $a['url'];
        foreach (($e['urls'] ?? []) as $a) if (!empty($a['value'])) $accounts[] = $a['value'];
        $extra = array_filter([
            'nome'        => $e['displayName'] ?? null,
            'username'    => $e['preferredUsername'] ?? null,
            'localização' => $e['currentLocation'] ?? null,
            'sobre'       => isset($e['aboutMe']) ? mb_strimwidth((string)$e['aboutMe'], 0, 300, '…') : null,
            'avatar'      => $e['thumbnailUrl'] ?? null,
            'ligações'    => $accounts ? implode(' ', array_slice(array_unique($accounts), 0, 15)) : null,
        ]);
        $purl = (string)($e['profileUrl'] ?? '');
        if (!preg_match('~^https?://~i', $purl)) $purl = "https://gravatar.com/$hash";
        return self::res('iddrecon_gravatar', 'found', $purl, trim(($e['displayName'] ?? '') . ' ' . (!empty($e['preferredUsername']) ? '(@' . $e['preferredUsername'] . ')' : '')), $extra, $t0, $code);
    }

    public static function checkHibp(string $email): array
    {
        $t0 = microtime(true);
        [$code, $body, $err] = self::http('https://haveibeenpwned.com/api/v3/breachedaccount/' . rawurlencode($email) . '?truncateResponse=false', [
            'hibp-api-key: ' . setting('hibp_api_key'),
            'Accept: application/json',
        ]);
        if ($err) return self::res('iddrecon_hibp', 'error', null, "Ligação: $err", [], $t0);
        if ($code === 404) return self::res('iddrecon_hibp', 'not_found', null, 'Não aparece em fugas conhecidas', [], $t0, $code);
        if ($code === 401) return self::res('iddrecon_hibp', 'error', null, 'Chave API do HIBP inválida', [], $t0, $code);
        if ($code === 429) return self::res('iddrecon_hibp', 'error', null, 'Limite de pedidos do HIBP (429)', [], $t0, $code);
        $j = json_decode($body, true);
        if ($code !== 200 || !is_array($j)) return self::res('iddrecon_hibp', 'error', null, "Resposta inesperada (HTTP $code)", [], $t0, $code);
        usort($j, static fn($a, $b) => strcmp((string)($b['BreachDate'] ?? ''), (string)($a['BreachDate'] ?? '')));
        $list = [];
        foreach ($j as $b) {
            $list[] = ($b['Title'] ?? $b['Name']) . ' (' . substr((string)($b['BreachDate'] ?? ''), 0, 7) . '): ' . implode(', ', array_slice((array)($b['DataClasses'] ?? []), 0, 6));
        }
        return self::res('iddrecon_hibp', 'found', 'https://haveibeenpwned.com/', count($j) . ' fugas de dados', ['fugas' => implode("\n", $list)], $t0, $code);
    }

    /* ----------------------------------------------------------- execução */

    public static function execute(array $scan, callable $log): void
    {
        $scanId = (int)$scan['id'];
        $opt = jdec($scan['options']);
        $email = $scan['query'];
        if (!(int)qv('SELECT COUNT(*) FROM email_modules')) self::refreshModules($log);
        $total = self::countModules(!empty($opt['nopr']));
        // só arranca se ainda estiver em fila (pode ter sido cancelada entretanto)
        if (q("UPDATE scans SET status = 'running', started_at = ?, total = ? WHERE id = ? AND status = 'queued'", [now(), $total, $scanId])->rowCount() !== 1) return;
        $log("Pesquisa email #$scanId: $email ($total módulos)");

        $done = 0;
        $found = 0;
        $buffer = [];
        $lastFlush = microtime(true);
        $flush = static function () use (&$buffer, &$done, &$found, $scanId): void {
            if (!$buffer) return;
            $pdo = db();
            $pdo->beginTransaction();
            $ins = $pdo->prepare('INSERT INTO results (scan_id, site_id, rule_id, name, category, status, http_code, url, detail, extra, ms, created_at) VALUES (?, NULL, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($buffer as $b) $ins->execute($b);
            $pdo->prepare('UPDATE scans SET done_count = ?, found_count = ? WHERE id = ?')->execute([$done, $found, $scanId]);
            $pdo->commit();
            $buffer = [];
        };
        $add = static function (array $r) use (&$buffer, &$done, &$found, &$lastFlush, $flush, $scanId): void {
            setting_set('worker_heartbeat_scan', (string)time());
            $done++;
            if ($r['status'] === 'found') $found++;
            $buffer[] = [$scanId, $r['name'], $r['category'], $r['status'], $r['http'], $r['url'], $r['detail'], jenc($r['extra']), $r['ms'], now()];
            if (count($buffer) >= 20 || microtime(true) - $lastFlush > 1) { $flush(); $lastFlush = microtime(true); }
        };

        setting_set('worker_heartbeat_scan', (string)time());
        foreach (self::natives($email) as $r) $add($r);
        $flush();

        $stop = static function () use ($scanId): bool {
            setting_set('worker_heartbeat_scan', (string)time());
            return qv('SELECT status FROM scans WHERE id = ?', [$scanId]) === 'cancelled';
        };
        $err = null;
        if (self::holeheAvailable()) {
            $err = self::runHolehe($email, !empty($opt['nopr']), $add, $stop);
        }
        $flush();

        $cancelled = qv('SELECT status FROM scans WHERE id = ?', [$scanId]) === 'cancelled';
        q('UPDATE scans SET status = ?, finished_at = ?, done_count = ?, found_count = ?, total = MAX(total, ?), error = ? WHERE id = ?', [
            $cancelled ? 'cancelled' : 'done', now(), $done, $found, $done,
            $cancelled ? null : ($err ?: (!self::holeheAvailable() ? 'Holehe não instalado: só verificações nativas' : null)), $scanId,
        ]);
        $log("Pesquisa email #$scanId terminada: $found encontrados em $done");
    }

    /* ---------------------------------------------------------- autoteste */

    /** Testa os módulos com um email inventado: quem disser "existe" dá falso positivo. */
    /** @param bool $daily só o autoteste diário conta para a desativação automática */
    public static function autotest(callable $log, ?callable $shouldStop = null, bool $daily = false): array
    {
        self::refreshModules($log);
        $email = 'zq' . bin2hex(random_bytes(6)) . 'x@gmail.com';
        $log("Autoteste email com $email");
        $res = [];

        // nativos: Gravatar e HIBP têm de dar "não encontrado" para o email inventado;
        // o domínio gmail.com tem de dar "encontrado" (recebe email)
        $nat = [self::checkGravatar($email)];
        if (setting('hibp_api_key') !== '') $nat[] = self::checkHibp($email);
        $mx = self::checkDomain($email);
        $mx['status'] = $mx['status'] === 'found' ? 'not_found' : ($mx['status'] === 'error' ? 'error' : 'found'); // inverte: aqui "existir" é o correto
        $nat[] = $mx;
        foreach ($nat as $r) $res[$r['name']] = $r;

        if (self::holeheAvailable()) {
            self::runHolehe($email, false, static function (array $r) use (&$res) { $res[$r['name']] = $r; }, $shouldStop, true);
        } else {
            $log('Autoteste email: Holehe não instalado — só nativos');
        }

        $ts = now();
        $autoDisable = setting('autotest_auto_disable') === '1';
        $limit = max(1, (int)setting('autotest_fail_limit'));
        $ok = $fail = $unk = 0;
        foreach ($res as $name => $r) {
            $m = q1('SELECT * FROM email_modules WHERE name = ?', [$name]);
            if (!$m) continue;
            if ($r['status'] === 'found') {
                $streak = (int)$m['fail_streak'] + ($daily ? 1 : 0);
                q('UPDATE email_modules SET health = ?, detail = ?, fail_streak = ?, auto_disabled = ?, last_test_at = ? WHERE name = ?', [
                    'fail', $name === 'iddrecon_mx' ? 'Não confirmou que gmail.com recebe email (DNS do servidor?)' : 'Falso positivo: diz que um email inventado existe', $streak, $autoDisable && $streak >= $limit ? 1 : (int)$m['auto_disabled'], $ts, $name,
                ]);
                $fail++;
            } elseif ($r['status'] === 'not_found') {
                q('UPDATE email_modules SET health = ?, detail = ?, fail_streak = 0, auto_disabled = 0, last_test_at = ? WHERE name = ?', ['ok', 'OK', $ts, $name]);
                $ok++;
            } else {
                // erro / bloqueio: não prova nada sobre a lógica, mas fica registado
                q('UPDATE email_modules SET detail = ?, last_test_at = ? WHERE name = ?', [$r['detail'], $ts, $name]);
                $unk++;
            }
        }
        setting_set('email_autotest_last_at', $ts);
        $log("Autoteste email: $ok OK, $fail falsos positivos, $unk com erro/bloqueio");
        return ['ok' => $ok, 'fail' => $fail, 'error' => $unk];
    }
}
