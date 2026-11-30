<?php
/**
 * IDD Recon — importação e normalização das bases WhatsMyName, Sherlock e Maigret.
 *
 * Todas as regras ficam num formato único (tabela rules), com o placeholder {u}
 * para o username. Os sites são fundidos por domínio (tabela sites).
 */
declare(strict_types=1);

final class Importer
{
    /** prioridade de origem quando há várias regras para o mesmo site (menor = preferida) */
    public const SOURCE_PRIORITY = ['custom' => 0, 'wmn' => 1, 'maigret' => 2, 'sherlock' => 3];

    private const NSFW_TAGS = ['porn', 'erotic', 'webcam', 'xx nsfw xx'];

    private array $log = [];

    public function log(): array
    {
        return $this->log;
    }

    /**
     * Executa a sincronização (CLI e worker).
     * @param string[] $sources
     */
    public static function run(array $sources, ?string $dir, callable $out): bool
    {
        $json = [];
        foreach ($sources as $s) {
            try {
                if ($dir) {
                    $f = "$dir/$s.json";
                    if (!is_file($f)) throw new RuntimeException("Ficheiro em falta: $f");
                    $json[$s] = (string)file_get_contents($f);
                } else {
                    $out('A descarregar ' . source_label($s) . '…');
                    $json[$s] = self::download(setting('src_' . $s));
                }
            } catch (Throwable $e) {
                $out('ERRO: ' . $e->getMessage());
            }
        }
        if (!$json) return false;
        $imp = new self();
        try {
            $imp->sync($json);
        } catch (Throwable $e) {
            foreach ($imp->log() as $l) $out($l);
            $out('ERRO: ' . $e->getMessage());
            return false;
        }
        foreach ($imp->log() as $l) $out($l);
        $sites  = (int)qv('SELECT COUNT(*) FROM sites');
        $active = (int)qv('SELECT COUNT(*) FROM sites WHERE active_rule_id IS NOT NULL');
        $out("Sites: $sites ($active com regra ativa)");
        audit('sync', implode(' | ', $imp->log()));
        return true;
    }

    /* ------------------------------------------------------------ download */

    public static function download(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT      => APP_NAME . '/' . APP_VERSION,
            CURLOPT_ENCODING       => '',
        ]);
        $proxy = setting('proxy');
        if ($proxy !== '') curl_setopt($ch, CURLOPT_PROXY, $proxy);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            throw new RuntimeException("Falha ao descarregar $url (HTTP $code $err)");
        }
        return (string)$body;
    }

    /**
     * Sincroniza as origens indicadas. Devolve contagens por origem.
     * @param array<string,string> $jsonBySource  ['wmn' => '...json...', ...]
     */
    public function sync(array $jsonBySource): array
    {
        $stats = [];
        foreach ($jsonBySource as $src => $json) {
            $data = json_decode($json, true);
            if (!is_array($data)) throw new RuntimeException("JSON inválido para $src");
            $rules = match ($src) {
                'wmn'      => $this->parseWmn($data),
                'sherlock' => $this->parseSherlock($data),
                'maigret'  => $this->parseMaigret($data),
                default    => throw new RuntimeException("Origem desconhecida: $src"),
            };
            if (count($rules) < 50) throw new RuntimeException("Origem $src devolveu poucas regras (" . count($rules) . ") — importação abortada");
            $stats[$src] = $this->store($src, $rules);
            setting_set("sync_{$src}_at", now());
            setting_set("sync_{$src}_count", (string)count($rules));
        }
        $this->log[] = 'A recalcular sites…';
        self::recomputeAllSites();
        return $stats;
    }

    /* ------------------------------------------------------------- parsers */

    public function parseWmn(array $d): array
    {
        $out = [];
        foreach (($d['sites'] ?? []) as $s) {
            if (empty($s['name']) || empty($s['uri_check'])) continue;
            if (isset($s['valid']) && $s['valid'] === false) continue;
            $check  = self::ph((string)$s['uri_check'], ['{account}']);
            $pretty = !empty($s['uri_pretty']) ? self::ph((string)$s['uri_pretty'], ['{account}']) : null;
            $cat = strtolower((string)($s['cat'] ?? ''));
            $out[] = [
                'source_key'   => (string)$s['name'],
                'name'         => (string)$s['name'],
                'tags'         => $cat !== '' ? [$cat === 'xx nsfw xx' ? 'nsfw' : $cat] : [],
                'rank'         => null,
                'nsfw'         => $cat === 'xx nsfw xx' ? 1 : 0,
                'tier'         => 1,
                'url_profile'  => $pretty ?: $check,
                'url_probe'    => ($pretty && $pretty !== $check) ? $check : null,
                'method'       => !empty($s['post_body']) ? 'POST' : 'GET',
                'payload'      => !empty($s['post_body']) ? self::ph((string)$s['post_body'], ['{account}']) : null,
                'headers'      => !empty($s['headers']) && is_array($s['headers']) ? $s['headers'] : null,
                'mode'         => 'wmn',
                'exists_codes' => [(int)$s['e_code']],
                'missing_codes'=> [(int)$s['m_code']],
                'exists_strs'  => self::strs($s['e_string'] ?? null),
                'missing_strs' => self::strs($s['m_string'] ?? null),
                'error_strs'   => null,
                'missing_url'  => null,
                'regex_check'  => null,
                'strip_chars'  => isset($s['strip_bad_char']) ? (string)$s['strip_bad_char'] : null,
                'ignore403'    => 0,
                'known_user'   => isset($s['known'][0]) ? (string)$s['known'][0] : null,
                'unknown_user' => null,
                'src_disabled' => 0,
                'fuzzy'        => 0,
            ];
        }
        return $out;
    }

    public function parseSherlock(array $d): array
    {
        $out = [];
        foreach ($d as $name => $s) {
            if (!is_array($s) || str_starts_with((string)$name, '$') || empty($s['url'])) continue;
            $types = (array)($s['errorType'] ?? 'status_code');
            $mode = in_array('message', $types, true) ? 'message'
                : (in_array('response_url', $types, true) ? 'redirect' : 'status');
            $payload = null;
            if (!empty($s['request_payload'])) {
                $payload = is_array($s['request_payload'])
                    ? json_encode($s['request_payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string)$s['request_payload'];
                $payload = str_replace('"{}"', '"{u}"', $payload);
            }
            $missingCodes = isset($s['errorCode']) ? array_map('intval', (array)$s['errorCode']) : null;
            $out[] = [
                'source_key'   => (string)$name,
                'name'         => (string)$name,
                'tags'         => !empty($s['isNSFW']) ? ['nsfw'] : [],
                'rank'         => null,
                'nsfw'         => !empty($s['isNSFW']) ? 1 : 0,
                'tier'         => 1,
                'url_profile'  => self::ph((string)$s['url'], ['{}']),
                'url_probe'    => !empty($s['urlProbe']) ? self::ph((string)$s['urlProbe'], ['{}']) : null,
                'method'       => strtoupper((string)($s['request_method'] ?? ($payload ? 'POST' : 'GET'))),
                'payload'      => $payload,
                'headers'      => !empty($s['headers']) && is_array($s['headers']) ? $s['headers'] : null,
                'mode'         => $mode,
                'exists_codes' => null,
                'missing_codes'=> $missingCodes,
                'exists_strs'  => null,
                'missing_strs' => $mode === 'message' ? self::strs($s['errorMsg'] ?? null) : null,
                'error_strs'   => null,
                'missing_url'  => $mode === 'redirect' && !empty($s['errorUrl']) ? self::ph((string)$s['errorUrl'], ['{}']) : null,
                'regex_check'  => !empty($s['regexCheck']) ? (string)$s['regexCheck'] : null,
                'strip_chars'  => null,
                'ignore403'    => 0,
                'known_user'   => isset($s['username_claimed']) ? (string)$s['username_claimed'] : null,
                'unknown_user' => null,
                'src_disabled' => 0,
                'fuzzy'        => 0,
            ];
        }
        return $out;
    }

    public function parseMaigret(array $d): array
    {
        $engines = $d['engines'] ?? [];
        $out = [];
        foreach (($d['sites'] ?? []) as $name => $s) {
            if (!is_array($s)) continue;
            if (!empty($s['type'])) continue;                // IDs numéricos (vk_id, steam_id…) — não são usernames
            $tags = array_map('strtolower', (array)($s['tags'] ?? []));
            if (array_intersect($tags, ['tor', 'i2p'])) continue;

            $engine = $s['engine'] ?? null;
            if ($engine && isset($engines[$engine]['site']) && is_array($engines[$engine]['site'])) {
                $s = array_merge($engines[$engine]['site'], $s);
            }
            if (empty($s['url'])) continue;
            $main = rtrim((string)($s['urlMain'] ?? ''), '/');
            $sub  = (string)($s['urlSubpath'] ?? '');
            $fill = static function (string $t) use ($main, $sub): string {
                return self::ph(str_replace(['{urlMain}', '{urlSubpath}'], [$main, $sub], $t), ['{username}']);
            };
            $url = $fill((string)$s['url']);
            if (str_contains($url, '.onion')) continue;
            $usesUser = str_contains($url, '{u}')
                || str_contains((string)($s['urlProbe'] ?? ''), '{username}')
                || str_contains(json_encode($s['requestPayload'] ?? ''), '{username}');
            if (!$usesUser) continue;

            $check = (string)($s['checkType'] ?? 'status_code');
            $mode = match ($check) {
                'message'      => 'message',
                'response_url' => 'redirect',
                default        => 'status',
            };
            $payload = null;
            if (!empty($s['requestPayload'])) {
                $payload = is_array($s['requestPayload'])
                    ? json_encode($s['requestPayload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string)$s['requestPayload'];
                $payload = self::ph($payload, ['{username}']);
            }
            $mapStrs = static fn($v) => $v === null ? null : array_map(static fn($x) => self::ph((string)$x, ['{username}']), self::strs($v) ?? []);
            $rank = isset($s['alexaRank']) ? (int)$s['alexaRank'] : null;
            $tier = 2;
            if ($engine) $tier = 3;
            if ($rank !== null && $rank > 0 && $rank <= 2000) $tier = 1;

            $out[] = [
                'source_key'   => (string)$name,
                'name'         => (string)$name,
                'tags'         => array_values(array_diff($tags, ['tor', 'i2p'])),
                'rank'         => $rank ?: null,
                'nsfw'         => array_intersect($tags, self::NSFW_TAGS) ? 1 : 0,
                'tier'         => $tier,
                'url_profile'  => $url,
                'url_probe'    => !empty($s['urlProbe']) ? $fill((string)$s['urlProbe']) : null,
                'method'       => strtoupper((string)($s['requestMethod'] ?? ($payload ? 'POST' : 'GET'))),
                'payload'      => $payload,
                'headers'      => !empty($s['headers']) && is_array($s['headers']) ? $s['headers'] : null,
                'mode'         => $mode,
                'exists_codes' => null,
                'missing_codes'=> null,
                'exists_strs'  => $mode === 'message' ? $mapStrs($s['presenseStrs'] ?? null) : null,
                'missing_strs' => $mode === 'message' ? $mapStrs($s['absenceStrs'] ?? null) : null,
                'error_strs'   => !empty($s['errors']) && is_array($s['errors']) ? $s['errors'] : null,
                'missing_url'  => $mode === 'redirect' && !empty($s['errorUrl']) ? $fill((string)$s['errorUrl']) : null,
                'regex_check'  => !empty($s['regexCheck']) ? (string)$s['regexCheck'] : null,
                'strip_chars'  => null,
                'ignore403'    => !empty($s['ignore403']) ? 1 : 0,
                'known_user'   => isset($s['usernameClaimed']) ? (string)$s['usernameClaimed'] : null,
                'unknown_user' => isset($s['usernameUnclaimed']) ? (string)$s['usernameUnclaimed'] : null,
                'src_disabled' => !empty($s['disabled']) ? 1 : 0,
                'fuzzy'        => !empty($s['similarSearch']) ? 1 : 0,   // página de pesquisa: devolve nomes parecidos
            ];
        }
        return $out;
    }

    /* -------------------------------------------------------------- store */

    /** Grava as regras de uma origem; regras que deixaram de existir ficam marcadas como removidas. */
    private function store(string $src, array $rules): array
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $existing = [];
            foreach (q('SELECT id, source_key, site_id FROM rules WHERE source = ?', [$src])->fetchAll() as $r) {
                $existing[$r['source_key']] = $r;
            }
            $siteIds = [];
            foreach (q('SELECT id, host FROM sites')->fetchAll() as $r) $siteIds[$r['host']] = (int)$r['id'];

            $insSite = $pdo->prepare('INSERT INTO sites (host, name, profile_url, tier, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
            $cols = ['site_id','source','source_key','name','tags','rank','nsfw','tier','url_profile','url_probe','method','payload','headers','mode',
                'exists_codes','missing_codes','exists_strs','missing_strs','error_strs','missing_url','regex_check','strip_chars',
                'ignore403','known_user','unknown_user','src_disabled','fuzzy','removed','updated_at'];
            $ins = $pdo->prepare('INSERT INTO rules (' . implode(',', $cols) . ') VALUES (' . rtrim(str_repeat('?,', count($cols)), ',') . ')');
            $updCols = array_slice($cols, 3); // tudo exceto site_id/source/source_key
            $upd = $pdo->prepare('UPDATE rules SET site_id = ?, ' . implode(', ', array_map(fn($c) => "$c = ?", $updCols)) . ', test_ok = CASE WHEN ? THEN NULL ELSE test_ok END WHERE id = ?');
            $old = $pdo->prepare('SELECT url_profile, url_probe, method, payload, mode, exists_codes, missing_codes, exists_strs, missing_strs, missing_url FROM rules WHERE id = ?');

            // só se aceitam URLs http(s)
            $rules = array_values(array_filter($rules, static function (array $r): bool {
                foreach ([$r['url_profile'], $r['url_probe']] as $u) if ($u !== null && !preg_match('~^https?://~i', $u)) return false;
                return true;
            }));
            // vários serviços da MESMA origem no mesmo domínio (ex.: op.gg por região, web.archive.org por rede social)
            // são verificações diferentes: cada um fica num site próprio em vez de serem fundidos
            $perHost = [];
            foreach ($rules as $r) {
                $hk = self::hostKey($r['url_profile']);
                $perHost[$hk][$r['source_key']] = true;
            }

            $seen = [];
            $added = $updated = 0;
            $ts = now();
            foreach ($rules as $r) {
                $key = $r['source_key'];
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $host = self::hostKey($r['url_profile']);
                if ($host === '') continue;
                if (count($perHost[$host] ?? []) > 1) $host .= '|' . $src . ':' . $key;
                if (!isset($siteIds[$host])) {
                    $insSite->execute([$host, $r['name'], $r['url_profile'], $r['tier'], $ts, $ts]);
                    $siteIds[$host] = (int)$pdo->lastInsertId();
                }
                $vals = [
                    $r['name'], jenc($r['tags']), $r['rank'], $r['nsfw'], $r['tier'], $r['url_profile'], $r['url_probe'],
                    $r['method'], $r['payload'], jenc($r['headers']), $r['mode'],
                    jenc($r['exists_codes']), jenc($r['missing_codes']), jenc($r['exists_strs']), jenc($r['missing_strs']),
                    jenc($r['error_strs']), $r['missing_url'], $r['regex_check'], $r['strip_chars'],
                    $r['ignore403'], $r['known_user'], $r['unknown_user'], $r['src_disabled'], $r['fuzzy'], 0, $ts,
                ];
                if (isset($existing[$key])) {
                    // se a lógica de verificação mudou, o resultado do autoteste anterior deixa de valer
                    $old->execute([$existing[$key]['id']]);
                    $o = $old->fetch();
                    $changed = $o && (
                        $o['url_profile'] !== $r['url_profile'] || $o['url_probe'] !== $r['url_probe'] ||
                        $o['method'] !== $r['method'] || $o['payload'] !== $r['payload'] || $o['mode'] !== $r['mode'] ||
                        $o['exists_codes'] !== jenc($r['exists_codes']) || $o['missing_codes'] !== jenc($r['missing_codes']) ||
                        $o['exists_strs'] !== jenc($r['exists_strs']) || $o['missing_strs'] !== jenc($r['missing_strs']) ||
                        $o['missing_url'] !== $r['missing_url']
                    );
                    $upd->execute(array_merge([$siteIds[$host]], $vals, [$changed ? 1 : 0, $existing[$key]['id']]));
                    $updated++;
                } else {
                    $ins->execute(array_merge([$siteIds[$host], $src, $key], $vals));
                    $added++;
                }
            }
            $removed = 0;
            $rm = $pdo->prepare('UPDATE rules SET removed = 1, updated_at = ? WHERE id = ?');
            foreach ($existing as $key => $r) {
                if (!isset($seen[$key])) { $rm->execute([$ts, $r['id']]); $removed++; }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->log[] = source_label($src) . ": +$added novas, $updated atualizadas, $removed removidas";
        return ['added' => $added, 'updated' => $updated, 'removed' => $removed];
    }

    /* ---------------------------------------------------- site aggregates */

    public static function recomputeAllSites(): void
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $ids = q('SELECT id FROM sites')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) self::recomputeSite((int)$id);
            // sites sem nenhuma regra (ex.: regras manuais apagadas)
            q('DELETE FROM sites WHERE id NOT IN (SELECT DISTINCT site_id FROM rules)');
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Recalcula nome, tags, rank, tier e a regra ativa de um site. */
    public static function recomputeSite(int $siteId): void
    {
        $site = q1('SELECT * FROM sites WHERE id = ?', [$siteId]);
        if (!$site) return;
        $rules = q('SELECT * FROM rules WHERE site_id = ? AND removed = 0', [$siteId])->fetchAll();
        if (!$rules) {
            q('UPDATE sites SET active_rule_id = NULL, health = ?, updated_at = ? WHERE id = ?', ['untested', now(), $siteId]);
            return;
        }
        usort($rules, [self::class, 'cmpRules']);
        $tags = [];
        $rank = null;
        $nsfw = 0;
        $tier = 3;
        foreach ($rules as $r) {
            foreach (jdec($r['tags']) as $t) $tags[$t] = true;
            if ($r['rank'] && ($rank === null || $r['rank'] < $rank)) $rank = (int)$r['rank'];
            $nsfw = max($nsfw, (int)$r['nsfw']);
            $tier = min($tier, (int)$r['tier']);
        }
        if ($nsfw) $tags['nsfw'] = true;

        $active = null;
        if ($site['pinned_rule_id']) {
            foreach ($rules as $r) if ((int)$r['id'] === (int)$site['pinned_rule_id']) $active = $r;
        }
        if (!$active) {
            $best = $rules[0];
            // regra desativada na origem só é usada se o nosso autoteste a confirmou
            if (!$best['src_disabled'] || (int)$best['test_ok'] === 1) $active = $best;
        }
        $health = 'untested';
        if ($active && $active['test_ok'] !== null) $health = (int)$active['test_ok'] === 1 ? 'ok' : 'fail';

        q('UPDATE sites SET name = ?, profile_url = ?, tags = ?, rank = ?, nsfw = ?, tier = ?, active_rule_id = ?, health = ?, updated_at = ? WHERE id = ?', [
            $rules[0]['name'] ?: $site['name'],
            ($active ?? $rules[0])['url_profile'],
            jenc(array_keys($tags)),
            $rank,
            $nsfw,
            $tier,
            $active['id'] ?? null,
            $health,
            now(),
            $siteId,
        ]);
    }

    /** Ordenação: testada OK > por testar > falhou; ativa na origem > desativada; depois prioridade da origem. */
    public static function cmpRules(array $a, array $b): int
    {
        $score = static function (array $r): array {
            $t = $r['test_ok'] === null ? 1 : ((int)$r['test_ok'] === 1 ? 0 : 2);
            return [$t, (int)$r['src_disabled'], self::SOURCE_PRIORITY[$r['source']] ?? 9, (int)$r['id']];
        };
        return $score($a) <=> $score($b);
    }

    /* ------------------------------------------------------------ helpers */

    /** Normaliza os placeholders de cada origem para {u}. */
    public static function ph(string $s, array $from): string
    {
        return str_replace($from, '{u}', $s);
    }

    private static function strs($v): ?array
    {
        if ($v === null || $v === '' || $v === []) return null;
        $a = array_values(array_filter(array_map('strval', (array)$v), static fn($x) => $x !== ''));
        return $a ?: null;
    }

    /** Chave do site: host sem www; se o username estiver no subdomínio, fica "*.dominio". */
    public static function hostKey(string $url): string
    {
        $t = str_replace('{u}', 'iddreconuserx', $url);
        $host = strtolower((string)parse_url($t, PHP_URL_HOST));
        if ($host === '') return '';
        if (str_contains($host, 'iddreconuserx')) {
            $host = '*.' . ltrim(str_replace('iddreconuserx', '', $host), '.-');
        }
        return preg_replace('/^www\./', '', $host);
    }
}
