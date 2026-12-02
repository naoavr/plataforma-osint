<?php
/**
 * IDD Recon — pesquisa por email.
 *
 * Motores (processos Python separados, um JSON por linha):
 *  - Holehe (GPL-3.0)        cli/holehe_runner.py      — sem releases desde 2022, muitos módulos envelhecidos
 *  - user-scanner (MIT)      cli/userscanner_runner.py — mantido; os módulos «loud» (que podem avisar o dono) nunca correm
 * Verificações nativas em PHP: perfil Gravatar, domínio/MX/SPF/DMARC e Have I Been Pwned (com chave API).
 *
 * Autoteste dos módulos:
 *  - negativo: um email inventado — quem disser «existe» tem a lógica partida (falso positivo)
 *  - positivo: emails de teste do próprio administrador (Definições) — quem nunca encontra nada fica
 *    «Sem confirmação» e quem deixa de encontrar uma conta que antes encontrava fica em falha (regressão)
 */
declare(strict_types=1);

final class EmailScan
{
    public const NATIVE = [
        'iddrecon_mx'       => ['Domínio do email (MX/SPF/DMARC)', 'email'],
        'iddrecon_gravatar' => ['Gravatar (perfil público)', 'social_media'],
        'iddrecon_hibp'     => ['Have I Been Pwned (fugas de dados)', 'breaches'],
    ];

    /** motor => [nome, runner, pacote pip, definição que o liga] */
    public const ENGINES = [
        'holehe'       => ['Holehe', 'holehe_runner.py', 'holehe', 'holehe_enabled'],
        'user-scanner' => ['user-scanner', 'userscanner_runner.py', 'user-scanner', 'userscanner_enabled'],
    ];

    /** módulos do Holehe que usam a recuperação de password */
    private const PR_MODULES = ['adobe', 'mail_ru', 'odnoklassniki', 'samsung'];

    /** dias durante os quais uma conta de teste encontrada conta como confirmação */
    private const POSITIVE_DAYS = 30;

    public static function valid(string $email): bool
    {
        return mb_strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function pythonBin(): string
    {
        return setting('python_bin') ?: '/opt/iddrecon-venv/bin/python';
    }

    /** @return array<string,?string> motor => versão instalada (null = não instalado). Uma chamada ao Python por pedido. */
    public static function engineVersions(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $cache = array_fill_keys(array_keys(self::ENGINES), null);
        $py = self::pythonBin();
        if (!is_file($py) || !is_executable($py)) return $cache;
        $pkgs = array_map(static fn($e) => $e[2], self::ENGINES);
        $code = 'import importlib.metadata as m, json' . "\n" . 'r = {}' . "\n"
              . 'for p in ' . json_encode(array_values($pkgs)) . ":\n"
              . "    try: r[p] = m.version(p)\n    except Exception: r[p] = None\n"
              . 'print(json.dumps(r))';
        $j = json_decode(trim((string)shell_exec(escapeshellarg($py) . ' -c ' . escapeshellarg($code) . ' 2>/dev/null')), true);
        if (is_array($j)) foreach (self::ENGINES as $k => $e) $cache[$k] = isset($j[$e[2]]) ? (string)$j[$e[2]] : null;
        return $cache;
    }

    public static function engineInstalled(string $engine): bool
    {
        return (self::engineVersions()[$engine] ?? null) !== null;
    }

    /** instalado e ligado nas Definições */
    public static function engineActive(string $engine): bool
    {
        return self::engineInstalled($engine) && setting(self::ENGINES[$engine][3]) !== '0';
    }

    /** @return string[] motores instalados e ligados */
    public static function activeEngines(): array
    {
        return array_values(array_filter(array_keys(self::ENGINES), [self::class, 'engineActive']));
    }

    public static function engineLabel(string $source): string
    {
        return $source === 'native' ? 'Nativo' : (self::ENGINES[$source][0] ?? $source);
    }

    private static function runnerCmd(string $engine, array $args): string
    {
        $cmd = escapeshellarg(self::pythonBin()) . ' -u ' . escapeshellarg(APP_ROOT . '/cli/' . self::ENGINES[$engine][1]);
        foreach ($args as $a) $cmd .= ' ' . escapeshellarg((string)$a);
        return $cmd;
    }

    /** emails de teste do administrador (Definições), no máximo 5 */
    public static function knownEmails(): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', setting('email_test_known')) as $e) {
            $e = strtolower(trim($e));
            if ($e !== '' && self::valid($e)) $out[$e] = true;
        }
        return array_slice(array_keys($out), 0, 5);
    }

    private static function emailHash(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }

    /* ------------------------------------------------------------ módulos */

    /** Atualiza a lista de módulos dos motores + nativos. */
    public static function refreshModules(callable $log): void
    {
        $ts = now();
        foreach (self::NATIVE as $name => [$label, $cat]) {
            q("INSERT INTO email_modules (name, label, domain, category, method, source, updated_at) VALUES (?, ?, ?, ?, 'api', 'native', ?)
               ON CONFLICT(name) DO UPDATE SET label = excluded.label, category = excluded.category, removed = 0, updated_at = excluded.updated_at",
                [$name, $label, null, $cat, $ts]);
        }
        $msg = [];
        foreach (self::ENGINES as $engine => [$elabel]) {
            if (!self::engineInstalled($engine)) {
                $msg[] = "$elabel não instalado";
                continue;
            }
            $out = shell_exec(self::runnerCmd($engine, ['--list']) . ' 2>/dev/null');
            $j = json_decode(trim((string)$out), true);
            if (!is_array($j) || empty($j['modules'])) {
                $msg[] = "$elabel: não consegui obter a lista de módulos";
                continue;
            }
            $seen = [];
            foreach ($j['modules'] as $m) {
                $seen[] = $m['name'];
                // o "gravatar" do Holehe duplica o módulo nativo (mais completo): entra desativado
                $dup = $engine === 'holehe' && $m['name'] === 'gravatar';
                q("INSERT INTO email_modules (name, label, category, source, enabled, detail, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
                   ON CONFLICT(name) DO UPDATE SET label = excluded.label, category = excluded.category, source = excluded.source, removed = 0, updated_at = excluded.updated_at",
                    [$m['name'], $m['site'] ?? null, $m['category'], $engine, $dup ? 0 : 1, $dup ? 'Desativado: duplicado do módulo nativo Gravatar' : null, $ts]);
            }
            $in = implode(',', array_map(static fn($n) => db()->quote($n), $seen));
            q("UPDATE email_modules SET removed = 1 WHERE source = ? AND name NOT IN ($in)", [$engine]);
            $msg[] = count($seen) . " do $elabel";
        }
        $log('Módulos de email: ' . implode(', ', $msg) . ' + ' . count(self::NATIVE) . ' nativos');
    }

    /** Nomes de módulos de um motor que não correm. */
    /** @param bool $forTest no autoteste, os desativados automaticamente voltam a ser testados (para poderem recuperar) */
    private static function skipped(string $source, bool $forTest = false): array
    {
        $sql = $forTest ? 'SELECT name FROM email_modules WHERE source = ? AND (enabled = 0 OR removed = 1)'
                        : 'SELECT name FROM email_modules WHERE source = ? AND (enabled = 0 OR auto_disabled = 1 OR removed = 1)';
        return q($sql, [$source])->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function countModules(bool $noPr = false, bool $nsfw = false): int
    {
        if (!(int)qv('SELECT COUNT(*) FROM email_modules')) return 0;
        $src = array_merge(['native'], self::activeEngines());
        $in = implode(',', array_map(static fn($n) => db()->quote($n), $src));
        $sql = "SELECT COUNT(*) FROM email_modules WHERE enabled = 1 AND auto_disabled = 0 AND removed = 0 AND source IN ($in)";
        if (!$nsfw) $sql .= " AND NOT (source = 'user-scanner' AND category = 'adult')";
        if ($noPr) $sql .= " AND NOT (source = 'holehe' AND name IN ('" . implode("','", self::PR_MODULES) . "'))";
        if (setting('hibp_api_key') === '') $sql .= " AND name <> 'iddrecon_hibp'";
        return (int)qv($sql);
    }

    /* ------------------------------------------------------------ motores */

    /**
     * Corre um motor e chama $onResult por cada módulo.
     * @param array $o ['nopr' => bool, 'nsfw' => bool]
     * @return string|null mensagem de erro global
     */
    public static function runEngine(string $engine, string $email, array $o, callable $onResult, ?callable $shouldStop = null, bool $forTest = false): ?string
    {
        $elabel = self::ENGINES[$engine][0];
        if (!self::engineInstalled($engine)) return "$elabel não instalado";
        $skip = self::skipped($engine, $forTest);
        $timeout = max(3, (int)setting('holehe_timeout'));
        if ($engine === 'user-scanner') $timeout = max($timeout, 12);   // usa imitação de browser: mais lento
        $args = ['--timeout', (string)$timeout, '--concurrency', (string)max(1, (int)setting('holehe_concurrency'))];
        if ($engine === 'holehe' && !empty($o['nopr'])) $args[] = '--no-password-recovery';
        if ($engine === 'user-scanner' && !empty($o['nsfw'])) $args[] = '--nsfw';
        if ($skip) { $args[] = '--skip'; $args[] = implode(',', $skip); }
        if (setting('proxy') !== '') { $args[] = '--proxy'; $args[] = setting('proxy'); }
        $args[] = '--';          // o email vai depois: um email começado por "-" não é confundido com uma opção
        $args[] = $email;
        $cmd = self::runnerCmd($engine, $args);

        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
        if (!is_resource($proc)) return "Não consegui arrancar o $elabel";
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buf = '';
        $err = '';
        $lastStop = microtime(true);
        $globalError = null;
        $seen = [];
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
                        $n = (string)($j['name'] ?? '');
                        if (in_array($n, $skip, true) || isset($seen[$n])) continue;   // alguns módulos do Holehe respondem 2 vezes
                        $seen[$n] = true;
                        $onResult(self::mapResult($engine, $j));
                    } elseif (($j['type'] ?? '') === 'error') {
                        $globalError = "$elabel: " . $j['message'];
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
        if ($code !== 0 && $globalError === null && $code !== -1) $globalError = "$elabel terminou com erro: " . trim(mb_substr($err, -300));
        return $globalError;
    }

    private static function mapResult(string $engine, array $j): array
    {
        $domain = $j['domain'] ?? null;
        $url = null;
        if ($engine === 'user-scanner') {
            $u = (string)($j['url'] ?? '');
            if (preg_match('~^https?://~i', $u)) {
                $url = $u;
                $domain = preg_replace('/^www\./', '', strtolower((string)parse_url($u, PHP_URL_HOST))) ?: null;
            }
        }
        $others = $j['others'] ?? null;
        $extra = array_filter([
            'method'        => $j['method'] ?? null,
            'emailrecovery' => $j['emailrecovery'] ?? null,
            'phoneNumber'   => $j['phoneNumber'] ?? null,
            'others'        => $others,
            'avatar'        => $j['avatar'] ?? null,
            'frequent_rate_limit' => !empty($j['frequent_rate_limit']) ? true : null,
        ], static fn($v) => $v !== null && $v !== '' && $v !== []);
        if (!empty($j['error'])) {
            $status = 'error';
            $detail = 'Módulo: ' . mb_strimwidth((string)$j['error'], 0, 200, '…');
        } elseif (!empty($j['rateLimit'])) {
            $status = 'error';
            $detail = 'Limite de pedidos / bloqueado';
        } else {
            $status = !empty($j['exists']) ? 'found' : 'not_found';
            $detail = '';
        }
        if ($domain) {
            q('UPDATE email_modules SET domain = ?, method = COALESCE(?, method) WHERE name = ? AND (domain IS NULL OR domain <> ?)',
                [$domain, $j['method'] ?? null, $j['name'], $domain]);
        }
        return [
            'name'     => (string)$j['name'],
            'category' => (string)($j['category'] ?? ''),
            'status'   => $status,
            'url'      => $url ?? ($domain ? 'https://' . $domain : null),
            'detail'   => $detail,
            'extra'    => $extra,
            'ms'       => (int)($j['ms'] ?? 0),
            'http'     => null,
        ];
    }

    /* ------------------------------------------------------------ nativos */

    /** @return array<int,array> resultados no mesmo formato dos motores */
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
        $o = ['nopr' => !empty($opt['nopr']), 'nsfw' => !empty($opt['nsfw'])];
        if (!(int)qv('SELECT COUNT(*) FROM email_modules')) self::refreshModules($log);
        $total = self::countModules($o['nopr'], $o['nsfw']);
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
        $errs = [];
        $engines = self::activeEngines();
        foreach ($engines as $engine) {
            $e = self::runEngine($engine, $email, $o, $add, $stop);
            $flush();
            if ($e === 'Cancelado') break;
            if ($e !== null) $errs[] = $e;
        }
        $flush();
        if (!$engines) $errs[] = 'Nenhum motor de email (Holehe / user-scanner) instalado e ligado: só verificações nativas';

        $cancelled = qv('SELECT status FROM scans WHERE id = ?', [$scanId]) === 'cancelled';
        // o total é uma estimativa (alguns módulos não se aplicam a certos emails): no fim fica o número real
        q('UPDATE scans SET status = ?, finished_at = ?, done_count = ?, found_count = ?, total = ?, error = ? WHERE id = ?', [
            $cancelled ? 'cancelled' : 'done', now(), $done, $found, $cancelled ? max($total, $done) : $done,
            $cancelled || !$errs ? null : implode(' | ', $errs), $scanId,
        ]);
        $log("Pesquisa email #$scanId terminada: $found encontrados em $done");
    }

    /* ---------------------------------------------------------- autoteste */

    /**
     * Autoteste dos módulos de email.
     *  1. negativo — email inventado: «existe» = falso positivo (conta para a desativação automática)
     *  2. positivo — emails de teste do administrador: confirma que o módulo ainda sabe encontrar contas reais
     * Estados: ok (sem falsos positivos e confirmado nos últimos 30 dias), unconfirmed (sem falsos positivos
     * mas nunca encontrou uma conta de teste), fail (falso positivo, regressão ou «esperado» que não encontrou).
     * @param bool $daily só o autoteste diário conta para a desativação automática
     */
    public static function autotest(callable $log, ?callable $shouldStop = null, bool $daily = false): array
    {
        self::refreshModules($log);
        $engines = array_values(array_filter(array_keys(self::ENGINES), [self::class, 'engineInstalled']));
        $all = ['nopr' => false, 'nsfw' => true];

        // 1. negativo
        $email = 'zq' . bin2hex(random_bytes(6)) . 'x@gmail.com';
        $log("Autoteste email (negativo) com $email");
        $neg = [];
        // nativos: Gravatar e HIBP têm de dar "não encontrado" para o email inventado;
        // o domínio gmail.com tem de dar "encontrado" (recebe email)
        $nat = [self::checkGravatar($email)];
        if (setting('hibp_api_key') !== '') $nat[] = self::checkHibp($email);
        $mx = self::checkDomain($email);
        $mx['status'] = $mx['status'] === 'found' ? 'not_found' : ($mx['status'] === 'error' ? 'error' : 'found'); // inverte: aqui "existir" é o correto
        $nat[] = $mx;
        foreach ($nat as $r) $neg[$r['name']] = $r;
        foreach ($engines as $engine) {
            if ($shouldStop && $shouldStop()) break;
            self::runEngine($engine, $email, $all, static function (array $r) use (&$neg) { $neg[$r['name']] = $r; }, $shouldStop, true);
        }
        if (!$engines) $log('Autoteste email: nenhum motor instalado — só nativos');

        // 2. positivo (contas de teste do administrador)
        $known = self::knownEmails();
        $ts = now();
        $hitsNow = [];   // módulo => nº de contas de teste encontradas agora
        foreach ($known as $k) {
            if ($shouldStop && $shouldStop()) break;
            $hash = self::emailHash($k);
            $log('Autoteste email (positivo) com a conta de teste ' . substr($hash, 0, 8) . '…');
            $pos = [];
            $g = self::checkGravatar($k);
            $pos[$g['name']] = $g;
            foreach ($engines as $engine) {
                self::runEngine($engine, $k, $all, static function (array $r) use (&$pos) { $pos[$r['name']] = $r; }, $shouldStop, true);
            }
            foreach ($pos as $name => $r) {
                if ($r['status'] === 'found') {
                    $hitsNow[$name] = ($hitsNow[$name] ?? 0) + 1;
                    q('INSERT INTO email_known_hits (module, email_hash, first_found, last_found, miss_streak) VALUES (?, ?, ?, ?, 0)
                       ON CONFLICT(module, email_hash) DO UPDATE SET last_found = excluded.last_found, miss_streak = 0', [$name, $hash, $ts, $ts]);
                } elseif ($r['status'] === 'not_found') {
                    // só conta como falha se esta conta já tinha sido encontrada antes por este módulo
                    q('UPDATE email_known_hits SET miss_streak = miss_streak + 1 WHERE module = ? AND email_hash = ?', [$name, $hash]);
                }
            }
        }
        // contas de teste retiradas das Definições deixam de contar
        $hashes = array_map([self::class, 'emailHash'], $known);
        $in = $hashes ? implode(',', array_map(static fn($h) => db()->quote($h), $hashes)) : "''";
        q("DELETE FROM email_known_hits WHERE email_hash NOT IN ($in)");

        // 3. estado de cada módulo
        $autoDisable = setting('autotest_auto_disable') === '1';
        $limit = max(1, (int)setting('autotest_fail_limit'));
        $since = date('Y-m-d H:i:s', time() - self::POSITIVE_DAYS * 86400);
        $c = ['ok' => 0, 'unconfirmed' => 0, 'fail' => 0, 'error' => 0];
        $nk = count($known);
        foreach (q("SELECT * FROM email_modules WHERE removed = 0 AND (source = 'native' OR source IN ('" . implode("','", $engines ?: ['-']) . "'))")->fetchAll() as $m) {
            $name = $m['name'];
            $r = $neg[$name] ?? null;
            $lastPos = $m['last_positive_at'];
            $posDetail = $m['positive_detail'];
            if (isset($hitsNow[$name])) {
                $lastPos = $ts;
                $posDetail = 'Encontrou ' . $hitsNow[$name] . ' de ' . $nk . ' conta(s) de teste';
            } elseif ($nk && isset($r)) {
                $posDetail = $lastPos ? 'Não encontrou contas de teste neste autoteste' : 'Nunca encontrou nenhuma conta de teste';
            }
            q('UPDATE email_modules SET last_positive_at = ?, positive_detail = ? WHERE name = ?', [$lastPos, $posDetail, $name]);
            if (!$r) continue;   // não correu (desativado manualmente, sem chave, etc.)

            if ($r['status'] === 'found') {
                $streak = (int)$m['fail_streak'] + ($daily ? 1 : 0);
                q('UPDATE email_modules SET health = ?, detail = ?, fail_streak = ?, auto_disabled = ?, last_test_at = ? WHERE name = ?', [
                    'fail', $name === 'iddrecon_mx' ? 'Não confirmou que gmail.com recebe email (DNS do servidor?)' : 'Falso positivo: diz que um email inventado existe', $streak, $autoDisable && $streak >= $limit ? 1 : (int)$m['auto_disabled'], $ts, $name,
                ]);
                $c['fail']++;
                continue;
            }
            if ($r['status'] !== 'not_found') {
                // erro / bloqueio: não prova nada sobre a lógica, mas fica registado
                q('UPDATE email_modules SET detail = ?, last_test_at = ? WHERE name = ?', [$r['detail'], $ts, $name]);
                $c['error']++;
                continue;
            }
            // negativo correto: falta saber se o módulo ainda consegue encontrar alguma coisa
            $regress = (int)qv('SELECT COUNT(*) FROM email_known_hits WHERE module = ? AND miss_streak >= 2', [$name]);
            $fresh = $lastPos !== null && $lastPos >= $since;
            if ($regress) {
                [$health, $detail] = ['fail', 'Regressão: deixou de encontrar uma conta de teste que encontrava antes (o site mudou?)'];
            } elseif ((int)$m['expected'] && $nk && !$fresh) {
                [$health, $detail] = ['fail', 'Esperado: devia encontrar uma conta de teste e não encontrou'];
            } elseif ($m['source'] === 'native' || $fresh) {
                [$health, $detail] = ['ok', $fresh && $m['source'] !== 'native' ? 'OK — confirmado com conta de teste' : 'OK'];
            } else {
                [$health, $detail] = ['unconfirmed', $nk ? 'Sem falsos positivos, mas não encontrou nenhuma das contas de teste' : 'Sem falsos positivos; sem contas de teste para confirmar (Definições)'];
            }
            // estes estados não produzem falsos positivos: a desativação automática (só para falsos positivos) é levantada
            q('UPDATE email_modules SET health = ?, detail = ?, fail_streak = 0, auto_disabled = 0, last_test_at = ? WHERE name = ?', [$health, $detail, $ts, $name]);
            $c[$health]++;
        }
        setting_set('email_autotest_last_at', $ts);
        $log("Autoteste email: {$c['ok']} confirmados, {$c['unconfirmed']} sem confirmação, {$c['fail']} em falha, {$c['error']} com erro/bloqueio" . ($nk ? " ($nk contas de teste)" : ' (sem contas de teste)'));
        return $c;
    }
}
