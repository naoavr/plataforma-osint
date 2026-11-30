<?php
/**
 * IDD Recon — motor de verificação de usernames.
 *
 * Pedidos em paralelo com curl_multi e avaliação unificada das regras
 * (modos: wmn, status, message, redirect).
 */
declare(strict_types=1);

final class Checker
{
    private int $concurrency;
    private int $timeout;
    private int $connectTimeout;
    private int $maxBody;
    private string $ua;
    private string $proxy;

    /** Só aparecem em páginas de desafio/bloqueio (seguro verificar mesmo com HTTP 200). */
    private const CHALLENGE_MARKERS = [
        'Just a moment...', 'cf-chl-', 'Attention Required! | Cloudflare', 'cf-browser-verification',
        'captcha-delivery.com', 'px-captcha', 'Request unsuccessful. Incapsula',
    ];
    /** Podem aparecer em páginas normais (scripts injetados): só contam com HTTP 403/429/503. */
    private const BLOCK_MARKERS_WEAK = [
        'challenge-platform', '_Incapsula_Resource', 'perimeterx', 'DDoS-Guard', 'ddos-guard.net',
    ];

    public const FUZZY_DETAIL = 'Pesquisa aproximada (pode ser um nome parecido) — confirmar';

    public function __construct(?array $opt = null)
    {
        $opt ??= [];
        $this->concurrency    = max(1, min(200, (int)($opt['concurrency'] ?? setting('concurrency'))));
        $this->timeout        = max(3, (int)($opt['timeout'] ?? setting('timeout')));
        $this->connectTimeout = max(2, (int)($opt['connect_timeout'] ?? setting('connect_timeout')));
        $this->maxBody        = max(32, (int)($opt['max_body_kb'] ?? setting('max_body_kb'))) * 1024;
        $this->ua             = (string)($opt['user_agent'] ?? setting('user_agent'));
        $this->proxy          = (string)($opt['proxy'] ?? setting('proxy'));
    }

    /* ------------------------------------------------------------ public */

    /**
     * Executa um conjunto de verificações.
     * @param array<int,array{key:mixed,rule:array,username:string}> $tasks
     * @param callable(mixed $key, array $result):void $onResult
     * @param callable():bool|null $shouldStop  devolve true para cancelar
     */
    public function run(array $tasks, callable $onResult, ?callable $shouldStop = null): void
    {
        $mh = curl_multi_init();
        if (defined('CURLMOPT_MAX_HOST_CONNECTIONS')) curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, 4);
        $queue = array_values($tasks);
        $qi = 0;
        $active = [];   // (int)handle => [task, req, start, bufIndex]
        $bufs = [];

        $addNext = function () use (&$queue, &$qi, &$active, &$bufs, $mh, $onResult): bool {
            while ($qi < count($queue)) {
                $t = $queue[$qi++];
                $req = self::buildRequest($t['rule'], $t['username']);
                if (isset($req['invalid'])) {
                    $onResult($t['key'], [
                        'status' => 'invalid', 'http_code' => null, 'url' => $req['profile'] ?? null,
                        'detail' => $req['invalid'], 'ms' => 0,
                    ]);
                    continue;
                }
                $ch = $this->handle($req, $bufs);
                curl_multi_add_handle($mh, $ch);
                $active[(int)$ch] = [$t, $req, microtime(true), $ch];
                return true;
            }
            return false;
        };

        for ($i = 0; $i < $this->concurrency; $i++) if (!$addNext()) break;

        $lastStopCheck = microtime(true);
        while ($active) {
            do { $st = curl_multi_exec($mh, $running); } while ($st === CURLM_CALL_MULTI_PERFORM);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $id = (int)$ch;
                if (!isset($active[$id])) continue;
                [$t, $req, $start] = $active[$id];
                $buf  = $bufs[$id] ?? ['body' => '', 'trunc' => false];
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $eff  = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                $errno = (int)$info['result'];
                $err  = $errno && !($errno === CURLE_WRITE_ERROR && $buf['trunc']) ? curl_strerror($errno) : '';
                [$status, $detail] = self::evaluate($t['rule'], $t['username'], $code, $buf['body'], $eff, $err, $req);
                if ($status === 'found' && !empty($t['rule']['fuzzy'])) {
                    $status = 'uncertain';
                    $detail = self::FUZZY_DETAIL;
                }
                $onResult($t['key'], [
                    'status'    => $status,
                    'http_code' => $code ?: null,
                    'url'       => $req['profile'],
                    'detail'    => $detail,
                    'ms'        => (int)round((microtime(true) - $start) * 1000),
                ]);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($active[$id], $bufs[$id]);
                $addNext();
            }
            if ($shouldStop && microtime(true) - $lastStopCheck > 2) {
                $lastStopCheck = microtime(true);
                if ($shouldStop()) {
                    foreach ($active as [$t, $req, $s, $ch]) { curl_multi_remove_handle($mh, $ch); curl_close($ch); }
                    $active = [];
                    break;
                }
            }
            if ($active) curl_multi_select($mh, 0.5);
        }
        curl_multi_close($mh);
    }

    /** Verificação única e síncrona (útil para testes no backoffice). */
    public function checkOne(array $rule, string $username): array
    {
        $res = null;
        $this->run([['key' => 0, 'rule' => $rule, 'username' => $username]], function ($k, $r) use (&$res) { $res = $r; });
        return $res ?? ['status' => 'error', 'detail' => 'Sem resposta', 'http_code' => null, 'url' => null, 'ms' => 0];
    }

    /* ----------------------------------------------------------- request */

    public static function buildRequest(array $rule, string $username): array
    {
        $u = $username;
        if (!empty($rule['strip_chars'])) $u = str_replace(mb_str_split((string)$rule['strip_chars']), '', $u);
        $profile = str_replace('{u}', rawurlencode($u), (string)$rule['url_profile']);

        if (!empty($rule['regex_check'])) {
            // as regras vêm de projetos Python: «{,n}» (0 a n) não é suportado pelo PCRE antigo
            $re = '~' . str_replace(['~', '{,'], ['\~', '{0,'], (string)$rule['regex_check']) . '~u';
            $m = @preg_match($re, $u);
            if ($m === 0) return ['invalid' => 'Formato de username não aceite por este site', 'profile' => $profile];
            // $m === false → regex incompatível com PCRE: ignora a validação
        }

        $url = str_replace('{u}', rawurlencode($u), (string)(($rule['url_probe'] ?? null) ?: $rule['url_profile']));
        if (!preg_match('~^https?://~i', $url)) return ['invalid' => 'URL da regra não é http(s)', 'profile' => $profile];
        $body = null;
        if (!empty($rule['payload'])) {
            $p = (string)$rule['payload'];
            $isJson = in_array(ltrim($p)[0] ?? '', ['{', '['], true);
            $body = str_replace('{u}', $isJson ? substr(json_encode($u, JSON_UNESCAPED_UNICODE), 1, -1) : rawurlencode($u), $p);
        }
        $headers = [];
        foreach (jdec($rule['headers'] ?? null) as $k => $v) $headers[strtolower((string)$k)] = (string)$v;
        if ($body !== null && !isset($headers['content-type'])) {
            $headers['content-type'] = in_array(ltrim($body)[0] ?? '', ['{', '['], true) ? 'application/json' : 'application/x-www-form-urlencoded';
        }
        return [
            'url'      => $url,
            'profile'  => $profile,
            'method'   => strtoupper((string)($rule['method'] ?: 'GET')),
            'body'     => $body,
            'headers'  => $headers,
            'follow'   => ($rule['mode'] ?? '') !== 'redirect',
            'username' => $u,
        ];
    }

    private function handle(array $req, array &$bufs)
    {
        $ch = curl_init($req['url']);
        $id = (int)$ch;
        $bufs[$id] = ['body' => '', 'trunc' => false];
        $max = $this->maxBody;
        $h = [];
        $base = [
            'user-agent'      => $this->ua,
            'accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,application/json;q=0.8,*/*;q=0.7',
            'accept-language' => 'en-US,en;q=0.9,pt-PT;q=0.8',
        ];
        foreach (array_merge($base, $req['headers']) as $k => $v) $h[] = "$k: $v";
        $opts = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER         => false,
            CURLOPT_FOLLOWLOCATION => $req['follow'],
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_WRITEFUNCTION  => static function ($c, string $chunk) use (&$bufs, $id, $max): int {
                $len = strlen($chunk);
                if (strlen($bufs[$id]['body']) + $len > $max) {
                    $bufs[$id]['body'] .= substr($chunk, 0, max(0, $max - strlen($bufs[$id]['body'])));
                    $bufs[$id]['trunc'] = true;
                    return 0; // termina a transferência; o que já temos chega
                }
                $bufs[$id]['body'] .= $chunk;
                return $len;
            },
        ];
        if ($req['method'] === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = (string)$req['body'];
        } elseif ($req['method'] === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        } elseif ($req['method'] !== 'GET') {
            $opts[CURLOPT_CUSTOMREQUEST] = $req['method'];
            if ($req['body'] !== null) $opts[CURLOPT_POSTFIELDS] = (string)$req['body'];
        }
        if ($this->proxy !== '') $opts[CURLOPT_PROXY] = $this->proxy;
        $opts += self::httpOnlyOpts();
        curl_setopt_array($ch, $opts);
        return $ch;
    }

    /** Limita o curl a http/https (pedido e redirecionamentos). */
    public static function httpOnlyOpts(): array
    {
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            return [CURLOPT_PROTOCOLS_STR => 'http,https', CURLOPT_REDIR_PROTOCOLS_STR => 'http,https'];
        }
        return [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
    }

    /* ---------------------------------------------------------- evaluate */

    /** @return array{0:string,1:string} [status, detalhe] */
    public static function evaluate(array $rule, string $username, int $code, string $body, string $effUrl, string $err, array $req = []): array
    {
        if ($err !== '') return ['error', 'Ligação: ' . $err];
        if ($code === 0) return ['error', 'Sem resposta'];

        $u = $req['username'] ?? $username;
        $sub = static fn(array $a) => array_map(static fn($s) => str_replace('{u}', $u, (string)$s), $a);
        $existsStrs  = $sub(jdec($rule['exists_strs'] ?? null));
        $missingStrs = $sub(jdec($rule['missing_strs'] ?? null));
        $existsCodes = array_map('intval', jdec($rule['exists_codes'] ?? null));
        $missingCodes = array_map('intval', jdec($rule['missing_codes'] ?? null));
        $has = static function (array $needles) use ($body): bool {
            foreach ($needles as $n) if ($n !== '' && str_contains($body, $n)) return true;
            return false;
        };

        // erros conhecidos definidos pela origem (Maigret)
        foreach (jdec($rule['error_strs'] ?? null) as $needle => $reason) {
            if ($needle !== '' && str_contains($body, (string)$needle)) return ['error', 'Site: ' . $reason];
        }
        // proteções anti-bot
        $markers = self::CHALLENGE_MARKERS;
        if (in_array($code, [403, 429, 503], true)) $markers = array_merge($markers, self::BLOCK_MARKERS_WEAK);
        foreach ($markers as $m) {
            if (str_contains($body, $m) && !$has($existsStrs)) return ['error', 'Bloqueado por proteção anti-bot'];
        }
        if ($code === 429) return ['error', 'Limite de pedidos (429)'];
        if ($code >= 500 && !in_array($code, $existsCodes, true) && !in_array($code, $missingCodes, true)) {
            return ['error', "Erro do servidor ($code)"];
        }
        if ($code === 403 && empty($rule['ignore403']) && !in_array(403, $missingCodes, true) && !in_array(403, $existsCodes, true)) {
            return ['error', 'Acesso negado (403)'];
        }

        switch ($rule['mode']) {
            case 'wmn':
                $eCode = $existsCodes[0] ?? 200;
                $mCode = $missingCodes[0] ?? 404;
                if ($code === $eCode && $has($existsStrs)) return ['found', ''];
                if ($code === $mCode && ($has($missingStrs) || $mCode !== $eCode)) return ['not_found', ''];
                if ($has($missingStrs)) return ['not_found', ''];
                return ['uncertain', "Resposta inesperada (HTTP $code)"];

            case 'status':
                if ($missingCodes && in_array($code, $missingCodes, true)) return ['not_found', ''];
                if ($code >= 200 && $code < 300) return ['found', ''];
                return ['not_found', ''];

            case 'message':
                if ($missingCodes && in_array($code, $missingCodes, true)) return ['not_found', ''];
                if ($has($missingStrs)) return ['not_found', ''];
                if ($existsStrs && !$has($existsStrs)) return ['not_found', ''];
                if ($code >= 400 && !$existsStrs) return ['not_found', "HTTP $code"];
                return ['found', ''];

            case 'redirect':
                if (!empty($rule['missing_url']) && $effUrl !== '' && rtrim($effUrl, '/') === rtrim(str_replace('{u}', $u, (string)$rule['missing_url']), '/')) {
                    return ['not_found', ''];
                }
                if ($code >= 200 && $code < 300) return ['found', ''];
                return ['not_found', ''];
        }
        return ['uncertain', 'Modo de verificação desconhecido'];
    }

    /** Username improvável, para o autoteste de "não existe". */
    public static function randomUnknown(): string
    {
        return 'zq' . bin2hex(random_bytes(5)) . 'x';
    }

    /**
     * Username inventado que respeite o formato aceite pela regra.
     * Devolve null se nenhum candidato servir (teste "não existe" fica inconclusivo).
     */
    public static function unknownFor(array $rule): ?string
    {
        $rnd = static function (string $chars, int $len): string {
            $o = '';
            for ($i = 0; $i < $len; $i++) $o .= $chars[random_int(0, strlen($chars) - 1)];
            return $o;
        };
        $lower = 'abcdefghijkmnpqrstuvwxyz';
        $cands = [
            self::randomUnknown(),                                  // 13 caracteres, letras+números
            'zq' . $rnd($lower . '23456789', 6),                    // 8 caracteres
            'zq' . $rnd($lower, 6),                                 // só letras
            'Zq' . $rnd($lower, 5),                                 // começa por maiúscula
            '9' . $rnd('0123456789', 8),                            // só números
            'zq' . $rnd($lower, 3),                                 // 5 caracteres
            'zq' . $rnd($lower, 4) . '_' . $rnd($lower, 5),          // com underscore (ex.: Nome_Apelido)
            'zq' . $rnd($lower . '0123456789', 12) . 'x',           // 15 caracteres
        ];
        $custom = (string)($rule['unknown_user'] ?? '');
        if ($custom !== '' && ($rule['source'] ?? '') === 'custom') array_unshift($cands, $custom);
        elseif ($custom !== '') $cands[] = $custom;
        foreach ($cands as $c) {
            if (!isset(self::buildRequest($rule, $c)['invalid'])) return $c;
        }
        return null;
    }
}
