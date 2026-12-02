<?php
/**
 * IDD Recon — comparação de avatares entre as contas encontradas numa pesquisa de username.
 *
 * 1. abre a página de cada perfil encontrado e lê a imagem de perfil (og:image, twitter:image…)
 * 2. descarrega as imagens e calcula pHash/dHash
 * 3. marca as imagens genéricas (logótipos, avatares por omissão do site)
 * 4. agrupa as contas cujo avatar é a MESMA imagem (comparação de imagens, não de rostos)
 */
declare(strict_types=1);

require_once __DIR__ . '/Images.php';

final class Avatars
{
    private const GENERIC_URL = '~(logo|default|placeholder|og[-_]?image|opengraph|favicon|apple-touch|share[-_]?(image|card)|social[-_]?(card|image|preview)|banner|blank|no[-_]?avatar|avatar[-_]?(default|placeholder)|anonymous|defaultuser|guest|sprite|icon[-_]?\d+)~i';

    public static function queue(int $scanId, ?int $uid): void
    {
        q("UPDATE scans SET avatars_status = 'queued' WHERE id = ?", [$scanId]);
        job_add('avatars', ['scan_id' => $scanId], $uid);
    }

    /** Executado pelo worker. */
    public static function run(int $scanId, callable $log, ?callable $heartbeat = null): void
    {
        $scan = q1('SELECT * FROM scans WHERE id = ?', [$scanId]);
        if (!$scan || $scan['type'] !== 'username') return;
        q("UPDATE scans SET avatars_status = 'running' WHERE id = ?", [$scanId]);
        q('DELETE FROM avatars WHERE scan_id = ?', [$scanId]);

        $rows = q("SELECT r.id, r.site_id, r.url, s.name FROM results r LEFT JOIN sites s ON s.id = r.site_id
                   WHERE r.scan_id = ? AND r.status = 'found' AND r.url IS NOT NULL ORDER BY r.id", [$scanId])->fetchAll();
        $log("Avatares: " . count($rows) . ' perfis encontrados para analisar');
        if (!$rows) {
            q("UPDATE scans SET avatars_status = 'done', avatars_at = ? WHERE id = ?", [now(), $scanId]);
            return;
        }

        // 1) páginas dos perfis
        $pages = [];
        foreach ($rows as $r) $pages[(int)$r['id']] = (string)$r['url'];
        $resp = Images::fetchMany($pages, 768 * 1024, max(4, min(32, (int)setting('concurrency'))), max(8, (int)setting('timeout')));
        if ($heartbeat) $heartbeat();

        $imgUrls = [];
        $ins = [];
        foreach ($rows as $r) {
            $rid = (int)$r['id'];
            $p = $resp[$rid] ?? ['ok' => false, 'error' => 'sem resposta'];
            $base = ['scan_id' => $scanId, 'result_id' => $rid, 'site_id' => $r['site_id'], 'page_url' => $r['url']];
            if (!$p['ok']) { $ins[$rid] = $base + ['status' => 'error', 'detail' => 'Página: ' . $p['error']]; continue; }
            $img = self::extract((string)$p['body'], (string)$p['url'], (string)$p['type']);
            if ($img === null) { $ins[$rid] = $base + ['status' => 'none', 'detail' => 'A página não indica imagem de perfil']; continue; }
            $ins[$rid] = $base + ['status' => 'pending', 'image_url' => $img];
            $imgUrls[$rid] = $img;
        }

        // 2) imagens
        $maxImg = 3 * 1024 * 1024;
        $imgs = $imgUrls ? Images::fetchMany($imgUrls, $maxImg, max(4, min(32, (int)setting('concurrency'))), max(8, (int)setting('timeout'))) : [];
        if ($heartbeat) $heartbeat();
        foreach ($imgUrls as $rid => $u) {
            $f = $imgs[$rid] ?? ['ok' => false, 'error' => 'sem resposta'];
            if (!$f['ok']) { $ins[$rid]['status'] = 'error'; $ins[$rid]['detail'] = 'Imagem: ' . $f['error']; continue; }
            try {
                $info = Images::probe((string)$f['body']);
            } catch (InvalidArgumentException $e) {
                $ins[$rid]['status'] = 'error';
                $ins[$rid]['detail'] = 'Imagem: ' . $e->getMessage();
                continue;
            }
            if ($info['w'] < 40 || $info['h'] < 40) { $ins[$rid]['status'] = 'none'; $ins[$rid]['detail'] = 'Imagem demasiado pequena (ícone)'; continue; }
            $sha = hash('sha256', (string)$f['body']);
            $file = Images::saveFile(Images::AVATAR_DIR, $sha, Images::MIMES[$info['mime']], (string)$f['body']);
            [$ph, $dh] = Images::hashes((string)$f['body']);
            $ins[$rid] += ['file' => Images::rel($file), 'sha256' => $sha, 'phash' => $ph, 'dhash' => $dh, 'width' => $info['w'], 'height' => $info['h']];
            $ins[$rid]['status'] = $ph ? 'ok' : 'error';
            if (!$ph) $ins[$rid]['detail'] = 'Não consegui processar a imagem';
            if ($heartbeat && $rid % 10 === 0) $heartbeat();
        }

        // 3) genéricos: padrão no URL, ou a mesma imagem do mesmo site para outro username
        $others = [];
        foreach (q("SELECT a.site_id, a.phash, a.dhash, s.query FROM avatars a JOIN scans s ON s.id = a.scan_id
                    WHERE a.status = 'ok' AND a.scan_id <> ? AND s.query <> ? COLLATE NOCASE", [$scanId, $scan['query']])->fetchAll() as $o) {
            $others[(int)$o['site_id']][] = $o;
        }
        foreach ($ins as $rid => &$a) {
            if (($a['status'] ?? '') !== 'ok') continue;
            $generic = (bool)preg_match(self::GENERIC_URL, parse_url((string)$a['image_url'], PHP_URL_PATH) ?? '');
            foreach ($others[(int)$a['site_id']] ?? [] as $o) {
                if (Images::hamming($a['phash'], $o['phash']) <= 4) { $generic = true; break; }
            }
            $a['generic'] = $generic ? 1 : 0;
            if ($generic) $a['detail'] = 'Imagem genérica do site (logótipo ou avatar por omissão)';
        }
        unset($a);

        // 4) grupos (union-find) entre avatares não genéricos
        $ok = array_filter($ins, static fn($a) => ($a['status'] ?? '') === 'ok' && empty($a['generic']));
        $ids = array_keys($ok);
        $parent = array_combine($ids, $ids) ?: [];
        $find = static function ($x) use (&$parent) {
            while ($parent[$x] !== $x) { $parent[$x] = $parent[$parent[$x]]; $x = $parent[$x]; }
            return $x;
        };
        for ($i = 0, $n = count($ids); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $ok[$ids[$i]];
                $b = $ok[$ids[$j]];
                if (Images::similar($a['phash'], $b['phash'], $a['dhash'], $b['dhash'])) {
                    $ra = $find($ids[$i]);
                    $rb = $find($ids[$j]);
                    if ($ra !== $rb) $parent[$rb] = $ra;
                }
            }
        }
        $groups = [];
        foreach ($ids as $id) $groups[$find($id)][] = $id;
        $cluster = 0;
        foreach ($groups as $members) {
            if (count($members) < 2) continue;
            $cluster++;
            foreach ($members as $m) $ins[$m]['cluster'] = $cluster;
        }

        // gravar
        $pdo = db();
        $pdo->beginTransaction();
        $st = $pdo->prepare('INSERT INTO avatars (scan_id, result_id, site_id, page_url, image_url, file, sha256, phash, dhash, width, height, generic, status, detail, cluster, created_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($ins as $a) {
            $st->execute([
                $a['scan_id'], $a['result_id'], $a['site_id'], $a['page_url'], $a['image_url'] ?? null, $a['file'] ?? null, $a['sha256'] ?? null,
                $a['phash'] ?? null, $a['dhash'] ?? null, $a['width'] ?? null, $a['height'] ?? null, (int)($a['generic'] ?? 0),
                $a['status'] === 'pending' ? 'error' : $a['status'], $a['detail'] ?? null, $a['cluster'] ?? null, now(),
            ]);
        }
        q("UPDATE scans SET avatars_status = 'done', avatars_at = ? WHERE id = ?", [now(), $scanId]);
        $pdo->commit();
        $nOk = count(array_filter($ins, static fn($a) => ($a['status'] ?? '') === 'ok'));
        $log("Avatares: $nOk imagens obtidas, $cluster grupo(s) de contas com o mesmo avatar");
        audit('avatars.run', "pesquisa #$scanId: $nOk imagens, $cluster grupos", (int)$scan['user_id']);
    }

    /** Lê o URL da imagem de perfil de uma página HTML (ou devolve o próprio URL se já for uma imagem). */
    public static function extract(string $html, string $pageUrl, string $type): ?string
    {
        if (str_starts_with($type, 'image/')) return $pageUrl;
        if (!str_contains($type, 'html') && $type !== '') return null;
        $cands = [];
        $metaRe = '~<meta\s+[^>]*?(?:property|name|itemprop)\s*=\s*["\'](%s)["\'][^>]*>~i';
        foreach (['og:image(?::secure_url|:url)?', 'twitter:image(?::src)?', 'image'] as $p) {
            if (preg_match_all(sprintf($metaRe, $p), $html, $m)) {
                foreach ($m[0] as $tag) if (preg_match('~content\s*=\s*["\']([^"\']+)["\']~i', $tag, $c)) $cands[] = $c[1];
            }
        }
        if (preg_match('~<link\s+[^>]*rel\s*=\s*["\']image_src["\'][^>]*href\s*=\s*["\']([^"\']+)["\']~i', $html, $m)) $cands[] = $m[1];
        foreach ($cands as $c) {
            $c = html_entity_decode(trim($c), ENT_QUOTES | ENT_HTML5);
            $abs = self::absUrl($c, $pageUrl);
            if ($abs !== null) return $abs;
        }
        return null;
    }

    private static function absUrl(string $u, string $base): ?string
    {
        if ($u === '' || str_starts_with($u, 'data:')) return null;
        if (preg_match('~^https?://~i', $u)) return $u;
        $b = parse_url($base);
        if (!$b || empty($b['host'])) return null;
        $scheme = $b['scheme'] ?? 'https';
        if (str_starts_with($u, '//')) return "$scheme:$u";
        $root = $scheme . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($u, '/')) return $root . $u;
        $dir = rtrim(dirname($b['path'] ?? '/'), '/');
        return $root . $dir . '/' . $u;
    }

    /** Grupos de uma pesquisa: [cluster => [linhas]] + estatística. */
    public static function groups(int $scanId): array
    {
        $rows = q('SELECT a.*, s.name, r.url AS profile_url FROM avatars a LEFT JOIN sites s ON s.id = a.site_id LEFT JOIN results r ON r.id = a.result_id
                   WHERE a.scan_id = ? ORDER BY a.cluster, s.name', [$scanId])->fetchAll();
        $g = [];
        $stats = ['ok' => 0, 'none' => 0, 'error' => 0, 'generic' => 0, 'single' => 0];
        foreach ($rows as $r) {
            if ($r['status'] === 'ok' && $r['generic']) $stats['generic']++;
            elseif ($r['status'] === 'ok' && $r['cluster']) $g[(int)$r['cluster']][] = $r;
            elseif ($r['status'] === 'ok') $stats['single']++;
            else $stats[$r['status'] === 'none' ? 'none' : 'error']++;
            if ($r['status'] === 'ok') $stats['ok']++;
        }
        uasort($g, static fn($a, $b) => count($b) <=> count($a));
        return ['groups' => $g, 'stats' => $stats, 'rows' => $rows];
    }
}
