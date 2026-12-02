<?php
/**
 * IDD Recon — módulo de imagens.
 *
 * - guarda imagens carregadas ou descarregadas (data/images, fora do alcance do nginx)
 * - lê metadados (EXIF, GPS, XMP, texto PNG) e sinais de edição/geração por IA
 * - calcula hashes percetuais (pHash e dHash) para comparar IMAGENS entre si
 *   (não há reconhecimento facial: duas imagens são "iguais" se forem a mesma foto,
 *    eventualmente redimensionada ou recomprimida)
 * - links de pesquisa inversa (Google Lens, Yandex, Bing, TinEye) e API do TinEye (opcional)
 * - descargas seguras: só http(s), nunca para IPs privados/internos, tamanho limitado
 */
declare(strict_types=1);

final class Images
{
    public const DIR = DATA_DIR . '/images';
    public const AVATAR_DIR = DATA_DIR . '/avatars';
    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    public const MAX_PIXELS = 30_000_000;   // limite de memória do GD no PHP-FPM

    /* =============================================================== guardar */

    /**
     * Guarda uma imagem a partir dos bytes. Devolve o id da linha em images.
     * @throws InvalidArgumentException
     */
    public static function store(string $bytes, string $filename, ?string $sourceUrl, ?int $caseId, int $uid): int
    {
        $maxMb = max(1, (int)setting('image_max_mb'));
        if (strlen($bytes) > $maxMb * 1024 * 1024) throw new InvalidArgumentException("A imagem tem mais de $maxMb MB.");
        $info = self::probe($bytes);
        $sha = hash('sha256', $bytes);
        $file = self::saveFile(self::DIR, $sha, self::MIMES[$info['mime']], $bytes);

        $meta = self::metadata($file, $info['mime'], $bytes);
        [$ph, $dh] = self::hashes($bytes);
        q('INSERT INTO images (case_id, user_id, filename, source_url, file, sha256, mime, size, width, height, phash, dhash, meta, flags, gps_lat, gps_lon, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $caseId, $uid, mb_substr($filename, 0, 200), $sourceUrl, self::rel($file), $sha, $info['mime'], strlen($bytes),
            $info['w'], $info['h'], $ph, $dh, jenc($meta['fields']), jenc($meta['flags']), $meta['lat'], $meta['lon'], now(),
        ]);
        $id = (int)db()->lastInsertId();
        audit('image.add', "#$id " . ($sourceUrl ?: $filename) . " sha256=$sha");
        return $id;
    }

    /** Confirma que é uma imagem suportada e devolve mime/dimensões. */
    public static function probe(string $bytes): array
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if (!isset(self::MIMES[$mime])) throw new InvalidArgumentException('Formato não suportado (use JPEG, PNG, WebP ou GIF).');
        $sz = @getimagesizefromstring($bytes);
        if (!$sz || $sz[0] < 1 || $sz[1] < 1) throw new InvalidArgumentException('Não consegui ler a imagem.');
        if ($sz[0] * $sz[1] > self::MAX_PIXELS) throw new InvalidArgumentException('A imagem é demasiado grande (máx. ' . (self::MAX_PIXELS / 1_000_000) . ' megapíxeis).');
        return ['mime' => $mime, 'w' => (int)$sz[0], 'h' => (int)$sz[1]];
    }

    public static function saveFile(string $dir, string $sha, string $ext, string $bytes): string
    {
        $sub = $dir . '/' . substr($sha, 0, 2);
        if (!is_dir($sub)) @mkdir($sub, 0700, true);
        $file = "$sub/$sha.$ext";
        if (!is_file($file)) file_put_contents($file, $bytes);
        return $file;
    }

    /** Caminho relativo a data/ (o que fica na base de dados). */
    public static function rel(string $abs): string
    {
        return ltrim(substr($abs, strlen(DATA_DIR)), '/');
    }

    public static function abs(string $rel): string
    {
        $p = DATA_DIR . '/' . ltrim($rel, '/');
        return str_contains($rel, '..') ? '' : $p;
    }

    /* ============================================================ metadados */

    /** @return array{fields:array,flags:array,lat:?float,lon:?float} */
    public static function metadata(string $file, string $mime, string $bytes): array
    {
        $f = [];
        $flags = [];
        $lat = $lon = null;

        // EXIF (JPEG/TIFF; o PHP não lê EXIF de WebP/PNG)
        $exif = in_array($mime, ['image/jpeg'], true) ? @exif_read_data($file, null, true, false) : false;
        // o PHP devolve sempre as secções FILE/COMPUTED; só há EXIF a sério com IFD0/EXIF/GPS
        if (is_array($exif) && !isset($exif['IFD0']) && !isset($exif['EXIF']) && !isset($exif['GPS'])) $exif = false;
        if (is_array($exif)) {
            $get = static function (string $sec, string $k) use ($exif) {
                $v = $exif[$sec][$k] ?? null;
                return is_string($v) ? trim($v, "\0 \t\r\n") : $v;
            };
            $map = [
                'Fabricante' => ['IFD0', 'Make'], 'Modelo' => ['IFD0', 'Model'], 'Software' => ['IFD0', 'Software'],
                'Data original' => ['EXIF', 'DateTimeOriginal'], 'Data de digitalização' => ['EXIF', 'DateTimeDigitized'],
                'Data de modificação' => ['IFD0', 'DateTime'], 'Objetiva' => ['EXIF', 'UndefinedTag:0xA434'],
                'Autor' => ['IFD0', 'Artist'], 'Direitos' => ['IFD0', 'Copyright'], 'Descrição' => ['IFD0', 'ImageDescription'],
                'Orientação' => ['IFD0', 'Orientation'], 'ISO' => ['EXIF', 'ISOSpeedRatings'], 'Exposição' => ['EXIF', 'ExposureTime'],
                'Abertura' => ['COMPUTED', 'ApertureFNumber'], 'Distância focal' => ['EXIF', 'FocalLength'],
                'Nº de série do corpo' => ['EXIF', 'UndefinedTag:0xA431'], 'Proprietário' => ['EXIF', 'UndefinedTag:0xA430'],
            ];
            foreach ($map as $label => [$sec, $k]) {
                $v = $get($sec, $k);
                if (is_array($v)) $v = implode(', ', array_map('strval', $v));
                if ($v !== null && $v !== '' && mb_check_encoding((string)$v, 'UTF-8')) $f[$label] = mb_substr((string)$v, 0, 300);
            }
            if (isset($exif['GPS']['GPSLatitude'], $exif['GPS']['GPSLongitude'])) {
                $lat = self::gpsDeg($exif['GPS']['GPSLatitude'], (string)($exif['GPS']['GPSLatitudeRef'] ?? 'N'));
                $lon = self::gpsDeg($exif['GPS']['GPSLongitude'], (string)($exif['GPS']['GPSLongitudeRef'] ?? 'E'));
                if ($lat !== null && $lon !== null && abs($lat) <= 90 && abs($lon) <= 180 && !($lat == 0.0 && $lon == 0.0)) {
                    $f['GPS'] = sprintf('%.6f, %.6f', $lat, $lon);
                    if (isset($exif['GPS']['GPSAltitude'])) $f['Altitude'] = round(self::rat($exif['GPS']['GPSAltitude']), 1) . ' m';
                    if (isset($exif['GPS']['GPSDateStamp'])) $f['Data GPS (UTC)'] = $exif['GPS']['GPSDateStamp'] . ' ' . self::gpsTime($exif['GPS']['GPSTimeStamp'] ?? null);
                    $flags[] = ['info', 'Tem coordenadas GPS: mostra onde a foto foi tirada.'];
                } else {
                    $lat = $lon = null;
                }
            }
            // miniatura EXIF com proporções diferentes = a imagem foi recortada depois de tirada
            $tw = $th = 0;
            if (@exif_thumbnail($file, $tw, $th) && $tw > 0 && $th > 0) {
                $sz = @getimagesize($file);
                if ($sz && abs(($tw / $th) - ($sz[0] / $sz[1])) > 0.05) {
                    $flags[] = ['warn', 'A miniatura guardada no EXIF tem proporções diferentes da imagem: provavelmente foi recortada depois de tirada.'];
                }
            }
        }

        // XMP (qualquer formato): ferramenta, datas, histórico de edição, origem digital (IA)
        $xmp = '';
        if (preg_match('~<x:xmpmeta.*?</x:xmpmeta>~s', $bytes, $m)) $xmp = mb_substr($m[0], 0, 200000);
        if ($xmp !== '') {
            $x = static function (string $tag) use ($xmp): ?string {
                if (preg_match('~' . preg_quote($tag, '~') . '="([^"]*)"~', $xmp, $mm)) return html_entity_decode($mm[1]);
                if (preg_match('~<' . preg_quote($tag, '~') . '>(.*?)</' . preg_quote($tag, '~') . '>~s', $xmp, $mm)) return trim(strip_tags(html_entity_decode($mm[1])));
                return null;
            };
            foreach (['Ferramenta (XMP)' => 'xmp:CreatorTool', 'Criada (XMP)' => 'xmp:CreateDate', 'Modificada (XMP)' => 'xmp:ModifyDate', 'Autor (XMP)' => 'dc:creator'] as $label => $tag) {
                $v = $x($tag);
                if ($v) $f[$label] = mb_substr($v, 0, 200);
            }
            $agents = [];
            if (preg_match_all('~stEvt:softwareAgent="([^"]+)"~', $xmp, $mm)) $agents = array_values(array_unique($mm[1]));
            $steps = preg_match_all('~stEvt:action="(saved|converted|derived|edited|produced)"~', $xmp);
            if ($steps > 0) {
                $f['Histórico de edição (XMP)'] = $steps . ' passo(s)' . ($agents ? ': ' . implode(', ', array_slice($agents, 0, 5)) : '');
                $flags[] = ['warn', "Histórico de edição no XMP ($steps passo(s))."];
            }
            $dst = $x('Iptc4xmpExt:DigitalSourceType') ?? '';
            if (stripos($dst, 'trainedAlgorithmicMedia') !== false || stripos($dst, 'compositeWithTrainedAlgorithmicMedia') !== false) {
                $flags[] = ['err', 'Marcada como gerada ou alterada por IA (IPTC DigitalSourceType).'];
                $f['Origem digital (IPTC)'] = basename($dst);
            }
        }

        // texto em PNG (parâmetros do Stable Diffusion, ComfyUI, software…)
        if ($mime === 'image/png') {
            foreach (self::pngText($bytes) as $k => $v) {
                $f['PNG: ' . $k] = mb_substr($v, 0, 500);
                if (in_array(strtolower($k), ['parameters', 'prompt', 'workflow', 'sd-metadata', 'invokeai_metadata', 'dream'], true)) {
                    $flags[] = ['err', "O PNG contém parâmetros de geração por IA («{$k}»)."];
                }
            }
        }

        // Content Credentials (C2PA): presentes, mas não verificados aqui
        if (str_contains($bytes, 'c2pa') && str_contains($bytes, 'jumb')) {
            $flags[] = ['info', 'Tem Content Credentials (C2PA). Para ver o histórico assinado use contentcredentials.org/verify.'];
        }

        // software de edição
        $soft = strtolower(($f['Software'] ?? '') . ' ' . ($f['Ferramenta (XMP)'] ?? '') . ' ' . ($f['PNG: Software'] ?? ''));
        foreach (['photoshop', 'gimp', 'lightroom', 'snapseed', 'picsart', 'canva', 'affinity', 'pixelmator', 'facetune', 'meitu', 'photoscape', 'paint.net', 'firefly', 'midjourney', 'dall'] as $s) {
            if (str_contains($soft, $s)) { $flags[] = ['warn', 'Passou por software de edição/geração: ' . trim($f['Software'] ?? $f['Ferramenta (XMP)'] ?? $f['PNG: Software'] ?? $s) . '.']; break; }
        }
        if (!empty($f['Data original']) && !empty($f['Data de modificação']) && $f['Data original'] !== $f['Data de modificação']) {
            $flags[] = ['warn', 'Data de modificação diferente da data original: a imagem foi gravada de novo depois de tirada.'];
        }
        if (!$exif && $xmp === '' && $mime === 'image/jpeg') {
            $flags[] = ['info', 'Sem metadados EXIF/XMP. É normal em imagens que passaram por redes sociais ou WhatsApp, que os removem.'];
        }
        if ($mime === 'image/jpeg' && !empty($f['Fabricante']) && empty($f['Software'])) {
            $flags[] = ['ok', 'Metadados de câmara presentes e sem software de edição registado.'];
        }
        return ['fields' => $f, 'flags' => $flags, 'lat' => $lat, 'lon' => $lon];
    }

    private static function rat($v): float
    {
        if (is_numeric($v)) return (float)$v;
        if (is_string($v) && str_contains($v, '/')) {
            [$a, $b] = array_map('floatval', explode('/', $v, 2));
            return $b != 0.0 ? $a / $b : 0.0;
        }
        return 0.0;
    }

    private static function gpsDeg($arr, string $ref): ?float
    {
        if (!is_array($arr) || count($arr) < 3) return null;
        $d = self::rat($arr[0]) + self::rat($arr[1]) / 60 + self::rat($arr[2]) / 3600;
        return in_array(strtoupper($ref), ['S', 'W'], true) ? -$d : $d;
    }

    private static function gpsTime($arr): string
    {
        if (!is_array($arr) || count($arr) < 3) return '';
        return sprintf('%02d:%02d:%02d', (int)self::rat($arr[0]), (int)self::rat($arr[1]), (int)self::rat($arr[2]));
    }

    /** Lê os blocos de texto (tEXt/iTXt/zTXt) de um PNG. */
    private static function pngText(string $b): array
    {
        $out = [];
        if (substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n") return $out;
        $pos = 8;
        $len = strlen($b);
        while ($pos + 8 <= $len && count($out) < 30) {
            $n = unpack('N', substr($b, $pos, 4))[1];
            $type = substr($b, $pos + 4, 4);
            if ($n < 0 || $pos + 12 + $n > $len) break;
            $data = substr($b, $pos + 8, $n);
            if ($type === 'tEXt' && ($z = strpos($data, "\0")) !== false) {
                $out[substr($data, 0, $z)] = substr($data, $z + 1);
            } elseif ($type === 'zTXt' && ($z = strpos($data, "\0")) !== false) {
                $t = @gzuncompress(substr($data, $z + 2));
                if ($t !== false) $out[substr($data, 0, $z)] = $t;
            } elseif ($type === 'iTXt' && ($z = strpos($data, "\0")) !== false) {
                $key = substr($data, 0, $z);
                $flag = ord($data[$z + 1] ?? "\0");
                $rest = substr($data, $z + 3);
                $p1 = strpos($rest, "\0");
                $p2 = $p1 === false ? false : strpos($rest, "\0", $p1 + 1);
                if ($p2 !== false) {
                    $txt = substr($rest, $p2 + 1);
                    if ($flag === 1) $txt = (string)@gzuncompress($txt);
                    $out[$key] = $txt;
                }
            }
            if ($type === 'IEND') break;
            $pos += 12 + $n;
        }
        foreach ($out as $k => $v) {
            if (!mb_check_encoding($k . $v, 'UTF-8')) unset($out[$k]);
        }
        return $out;
    }

    /* ============================================================== hashes */

    /** @return array{0:?string,1:?string} [pHash, dHash] em hexadecimal (64 bits) */
    public static function hashes(string $bytes): array
    {
        $im = @imagecreatefromstring($bytes);
        if (!$im) return [null, null];
        $ph = self::phash($im);
        $dh = self::dhash($im);
        imagedestroy($im);
        return [$ph, $dh];
    }

    private static function gray($im, int $w, int $h): array
    {
        $s = imagecreatetruecolor($w, $h);
        imagecopyresampled($s, $im, 0, 0, 0, 0, $w, $h, imagesx($im), imagesy($im));
        $g = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($s, $x, $y);
                $g[$y][$x] = 0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF);
            }
        }
        imagedestroy($s);
        return $g;
    }

    private static function bitsToHex(array $bits): string
    {
        $hex = '';
        foreach (array_chunk($bits, 4) as $n) $hex .= dechex($n[0] << 3 | $n[1] << 2 | $n[2] << 1 | $n[3]);
        return $hex;
    }

    public static function dhash($im): string
    {
        $g = self::gray($im, 9, 8);
        $bits = [];
        for ($y = 0; $y < 8; $y++) for ($x = 0; $x < 8; $x++) $bits[] = $g[$y][$x] < $g[$y][$x + 1] ? 1 : 0;
        return self::bitsToHex($bits);
    }

    /** pHash: DCT 32×32, 8×8 frequências baixas, comparadas com a mediana. */
    public static function phash($im): string
    {
        $n = 32;
        $g = self::gray($im, $n, $n);
        static $cos = null;
        if ($cos === null) {
            for ($u = 0; $u < 8; $u++) for ($x = 0; $x < $n; $x++) $cos[$u][$x] = cos((2 * $x + 1) * $u * M_PI / (2 * $n));
        }
        // DCT separável, só os 8 primeiros coeficientes de cada eixo
        $rows = [];
        for ($y = 0; $y < $n; $y++) for ($u = 0; $u < 8; $u++) {
            $s = 0.0;
            for ($x = 0; $x < $n; $x++) $s += $g[$y][$x] * $cos[$u][$x];
            $rows[$y][$u] = $s;
        }
        $coef = [];
        for ($v = 0; $v < 8; $v++) for ($u = 0; $u < 8; $u++) {
            $s = 0.0;
            for ($y = 0; $y < $n; $y++) $s += $rows[$y][$u] * $cos[$v][$y];
            $coef[] = $s;
        }
        $vals = $coef;
        array_shift($vals);             // ignora a componente contínua (brilho médio)
        sort($vals);
        $med = ($vals[31] + $vals[32]) / 2;
        $bits = [];
        foreach ($coef as $i => $c) $bits[] = $i === 0 ? 0 : ($c > $med ? 1 : 0);
        return self::bitsToHex($bits);
    }

    public static function hamming(?string $a, ?string $b): int
    {
        if (!$a || !$b || strlen($a) !== strlen($b)) return 64;
        static $pc = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];
        $d = 0;
        for ($i = 0, $l = strlen($a); $i < $l; $i++) $d += $pc[hexdec($a[$i]) ^ hexdec($b[$i])];
        return $d;
    }

    /** Duas imagens são a mesma foto (redimensionada/recomprimida)? */
    public static function similar(?string $phA, ?string $phB, ?string $dhA = null, ?string $dhB = null): bool
    {
        $t = max(0, min(20, (int)setting('avatar_threshold')));
        $p = self::hamming($phA, $phB);
        if ($p > $t) return false;
        // confirmação com o dHash quando existe (reduz coincidências entre imagens simples)
        return $dhA === null || $dhB === null || self::hamming($dhA, $dhB) <= $t + 4;
    }

    /* ======================================================= descarga segura */

    /** IP público? (não privado, não reservado, não loopback/link-local) */
    public static function publicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && !preg_match('~^(100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|0\.|169\.254\.|fe80:|fc|fd)~i', $ip);
    }

    /** Resolve o host e devolve um IP público (ou null). */
    public static function resolvePublic(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) return self::publicIp($host) ? $host : null;
        $ips = @gethostbynamel($host) ?: [];
        foreach ((@dns_get_record($host, DNS_AAAA) ?: []) as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        if (!$ips) return null;
        foreach ($ips as $ip) if (!self::publicIp($ip)) return null;   // qualquer IP interno → recusa
        return $ips[0];
    }

    /**
     * Descarrega vários URLs em paralelo, com segurança. Segue até 3 redirecionamentos,
     * verificando cada destino. Devolve [chave => ['ok'=>bool,'body'=>,'type'=>,'url'=>,'error'=>]].
     * @param array<mixed,string> $urls
     */
    public static function fetchMany(array $urls, int $maxBytes, int $concurrency = 16, int $timeout = 15): array
    {
        $out = [];
        $pending = [];
        foreach ($urls as $k => $u) $pending[$k] = ['url' => $u, 'hops' => 0];
        $proxy = setting('proxy');
        for ($round = 0; $round < 4 && $pending; $round++) {
            $mh = curl_multi_init();
            $handles = [];
            $bufs = [];
            $queue = $pending;
            $pending = [];
            $add = function () use (&$queue, &$handles, &$bufs, &$out, $mh, $maxBytes, $timeout, $proxy): void {
                while ($queue) {
                    $k = array_key_first($queue);
                    $item = $queue[$k];
                    unset($queue[$k]);
                    $u = $item['url'];
                    $p = parse_url($u);
                    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) {
                        $out[$k] = ['ok' => false, 'error' => 'URL inválido', 'url' => $u];
                        continue;
                    }
                    $host = trim($p['host'], '[]');
                    $ip = self::resolvePublic($host);
                    if ($ip === null) { $out[$k] = ['ok' => false, 'error' => 'Endereço interno ou não resolvido (bloqueado)', 'url' => $u]; continue; }
                    $port = (int)($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80));
                    $ch = curl_init($u);
                    $id = (int)$ch;
                    $bufs[$id] = '';
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => false,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_TIMEOUT        => $timeout,
                        CURLOPT_CONNECTTIMEOUT => 6,
                        CURLOPT_ENCODING       => '',
                        CURLOPT_USERAGENT      => setting('user_agent'),
                        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml,image/avif,image/webp,image/*,*/*;q=0.8', 'Accept-Language: en-US,en;q=0.9,pt-PT;q=0.8'],
                        CURLOPT_WRITEFUNCTION  => static function ($c, string $chunk) use (&$bufs, $id, $maxBytes): int {
                            if (strlen($bufs[$id]) + strlen($chunk) > $maxBytes) return 0;
                            $bufs[$id] .= $chunk;
                            return strlen($chunk);
                        },
                    ] + Checker::httpOnlyOpts());
                    if ($proxy !== '') curl_setopt($ch, CURLOPT_PROXY, $proxy);
                    else curl_setopt($ch, CURLOPT_RESOLVE, [$host . ':' . $port . ':' . (str_contains($ip, ':') ? "[$ip]" : $ip)]); // impede troca de DNS entre verificação e ligação
                    curl_multi_add_handle($mh, $ch);
                    $handles[$id] = [$ch, $k, $item];
                    return;
                }
            };
            for ($i = 0; $i < $concurrency; $i++) $add();
            while ($handles) {
                do { $st = curl_multi_exec($mh, $running); } while ($st === CURLM_CALL_MULTI_PERFORM);
                while ($info = curl_multi_info_read($mh)) {
                    $ch = $info['handle'];
                    $id = (int)$ch;
                    [, $k, $item] = $handles[$id];
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $type = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
                    $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                    $err = $info['result'] ? curl_strerror($info['result']) : '';
                    if ($info['result'] === CURLE_WRITE_ERROR) $err = 'Ficheiro demasiado grande';
                    if ($code >= 300 && $code < 400 && $loc !== '' && $item['hops'] < 3) {
                        $pending[$k] = ['url' => $loc, 'hops' => $item['hops'] + 1];
                    } elseif ($err !== '' || $code < 200 || $code >= 300) {
                        $out[$k] = ['ok' => false, 'error' => $err ?: "HTTP $code", 'url' => $item['url']];
                    } else {
                        $out[$k] = ['ok' => true, 'body' => $bufs[$id], 'type' => $type, 'url' => $item['url']];
                    }
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                    unset($handles[$id], $bufs[$id]);
                    $add();
                }
                if ($handles) curl_multi_select($mh, 0.5);
            }
            curl_multi_close($mh);
        }
        foreach ($pending as $k => $item) $out[$k] = ['ok' => false, 'error' => 'Demasiados redirecionamentos', 'url' => $item['url']];
        return $out;
    }

    public static function fetch(string $url, int $maxBytes): array
    {
        return self::fetchMany(['x' => $url], $maxBytes, 1, 30)['x'];
    }

    /* ======================================================== pesquisa inversa */

    /** URL público da imagem: link original (se veio de um URL) ou link temporário de partilha. */
    public static function publicUrl(array $img): ?string
    {
        if (!empty($img['source_url'])) return $img['source_url'];
        if (!empty($img['share_token']) && strtotime((string)$img['share_expires']) > time()) {
            return self::baseUrl() . '/img.php?t=' . $img['share_token'];
        }
        return null;
    }

    public static function baseUrl(): string
    {
        $b = rtrim(setting('public_base_url'), '/');
        if ($b !== '') return $b;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $trusted = array_filter(array_map('trim', explode(',', setting('trusted_proxies'))));
        if ($trusted && ip_in_list($remote, $trusted)) {
            $https = $https || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
                || str_contains((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https');
        }
        $host = preg_replace('~[^a-z0-9.\-:\[\]]~i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /** Links dos motores de pesquisa inversa (com o URL público da imagem, ou páginas de carregamento). */
    public static function engines(?string $url): array
    {
        if ($url === null) {
            return [
                'Google Lens' => 'https://lens.google.com/',
                'Yandex'      => 'https://yandex.com/images/',
                'Bing'        => 'https://www.bing.com/visualsearch',
                'TinEye'      => 'https://tineye.com/',
            ];
        }
        $e = rawurlencode($url);
        return [
            'Google Lens' => "https://lens.google.com/uploadbyurl?url=$e",
            'Yandex'      => "https://yandex.com/images/search?rpt=imageview&url=$e",
            'Bing'        => "https://www.bing.com/images/search?view=detailv2&iss=sbi&form=SBIVSP&sbisrc=UrlPaste&q=imgurl:$e",
            'TinEye'      => "https://tineye.com/search?url=$e",
        ];
    }

    /** Cria (ou renova) o link temporário público da imagem. */
    public static function share(int $id, int $minutes): string
    {
        $t = bin2hex(random_bytes(24));
        q('UPDATE images SET share_token = ?, share_expires = ? WHERE id = ?', [$t, date('Y-m-d H:i:s', time() + $minutes * 60), $id]);
        audit('image.share', "#$id durante $minutes min");
        return $t;
    }

    public static function unshare(int $id): void
    {
        q('UPDATE images SET share_token = NULL, share_expires = NULL WHERE id = ?', [$id]);
        audit('image.unshare', "#$id");
    }

    /* ================================================================ TinEye */

    /** Pesquisa na API paga do TinEye e guarda o resultado. @throws RuntimeException */
    public static function tineye(array $img): array
    {
        $key = setting('tineye_api_key');
        if ($key === '') throw new RuntimeException('Sem chave da API do TinEye (Definições → Imagens).');
        $file = self::abs($img['file']);
        if (!is_file($file)) throw new RuntimeException('Ficheiro da imagem em falta.');
        $ch = curl_init('https://api.tineye.com/rest/search/');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => ['image_upload' => new CURLFile($file, $img['mime'], basename($file)), 'limit' => '50', 'backlink_limit' => '5', 'sort' => 'score', 'order' => 'desc'],
            CURLOPT_HTTPHEADER     => ['x-api-key: ' . $key],
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_USERAGENT      => APP_NAME . '/' . APP_VERSION,
        ] + Checker::httpOnlyOpts());
        if (setting('proxy') !== '') curl_setopt($ch, CURLOPT_PROXY, setting('proxy'));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        $j = is_string($body) ? json_decode($body, true) : null;
        if ($err !== '') throw new RuntimeException("Sem ligação ao TinEye: $err");
        if ($code !== 200 || !is_array($j)) {
            $msg = is_array($j) && !empty($j['messages']) ? implode(' ', array_map('strval', (array)$j['messages'])) : "HTTP $code";
            throw new RuntimeException("O TinEye devolveu um erro: $msg");
        }
        $matches = [];
        foreach (array_slice((array)($j['results']['matches'] ?? []), 0, 50) as $m) {
            $bl = [];
            foreach (array_slice((array)($m['backlinks'] ?? []), 0, 5) as $b) {
                $bl[] = ['page' => (string)($b['backlink'] ?? ''), 'image' => (string)($b['url'] ?? ''), 'date' => (string)($b['crawl_date'] ?? '')];
            }
            $matches[] = [
                'domain' => (string)($m['domain'] ?? ''), 'score' => round((float)($m['score'] ?? 0), 1),
                'width' => (int)($m['width'] ?? 0), 'height' => (int)($m['height'] ?? 0), 'thumb' => (string)($m['image_url'] ?? ''),
                'backlinks' => $bl,
            ];
        }
        $res = [
            'total'     => (int)($j['stats']['total_results'] ?? count($matches)),
            'backlinks' => (int)($j['stats']['total_backlinks'] ?? 0),
            'stock'     => (int)($j['stats']['total_stock'] ?? 0),
            'matches'   => $matches,
        ];
        q('UPDATE images SET tineye = ?, tineye_at = ? WHERE id = ?', [jenc($res), now(), $img['id']]);
        audit('image.tineye', "#{$img['id']} {$res['total']} resultados");
        return $res;
    }

    /* ============================================================ permissões */

    public static function canView(array $img): bool
    {
        $u = current_user();
        return $u && ($u['role'] === 'admin' || (int)$img['user_id'] === (int)$u['id'] || !empty($img['case_id']));
    }

    public static function canManage(array $img): bool
    {
        $u = current_user();
        return $u && ($u['role'] === 'admin' || (int)$img['user_id'] === (int)$u['id']);
    }
}
