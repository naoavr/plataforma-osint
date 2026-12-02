<?php
/**
 * IDD Recon — atualizações a partir das releases do GitHub (repositório privado, com chave).
 *
 * Fluxo:
 *  1. check()    — pergunta à API do GitHub qual é a última release (web ou worker diário)
 *  2. request()  — a página Atualizações cria data/update.request
 *  3. o systemd (iddrecon-update.path) arranca iddrecon-update.service como root, que corre
 *     install/update.sh:
 *       - cli/update.php wait      (espera que não haja pesquisas a correr)
 *       - cli/update.php download  (descarrega e verifica o ZIP, como utilizador iddrecon)
 *       - install.sh da versão nova (modo atualização, com as opções guardadas)
 *       - cli/update.php finish
 *
 * A chave (fine-grained personal access token, só leitura de "Contents" neste repositório)
 * só é precisa se o repositório for privado; fica nas definições, dentro de data/.
 */
declare(strict_types=1);

final class Updater
{
    public const REQUEST_FILE = DATA_DIR . '/update.request';
    public const LOG_FILE = DATA_DIR . '/update.log';
    public const DIR = DATA_DIR . '/updates';

    public static function repo(): string
    {
        return setting('github_repo') ?: 'naoavr/plataforma-osint';
    }

    /** Repositório válido. A chave só é precisa se o repositório for privado. */
    public static function configured(): bool
    {
        return preg_match('~^[\w.-]+/[\w.-]+$~', self::repo()) === 1;
    }

    /** Cabeçalhos para a API do GitHub (com a chave, se existir). */
    private static function headers(string $accept): array
    {
        $h = ['Accept: ' . $accept, 'X-GitHub-Api-Version: 2022-11-28'];
        if (setting('github_token') !== '') $h[] = 'Authorization: Bearer ' . setting('github_token');
        return $h;
    }

    /* ---------------------------------------------------------------- API */

    /** @return array{0:int,1:array|null,2:string} [http, json, erro] */
    private static function api(string $path): array
    {
        $ch = curl_init('https://api.github.com/repos/' . self::repo() . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT      => APP_NAME . '/' . APP_VERSION,
            CURLOPT_HTTPHEADER     => self::headers('application/vnd.github+json'),
        ] + Checker::httpOnlyOpts());
        if (setting('proxy') !== '') curl_setopt($ch, CURLOPT_PROXY, setting('proxy'));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        $j = is_string($body) ? json_decode($body, true) : null;
        return [$code, is_array($j) ? $j : null, $err];
    }

    private static function apiError(int $code, ?array $j, string $err): string
    {
        if ($err !== '') return "Sem ligação ao GitHub: $err";
        return match ($code) {
            401 => 'Chave do GitHub inválida ou expirada.',
            403 => 'O GitHub recusou o pedido (limite de 60 pedidos/hora sem chave, ou chave sem permissão): ' . ($j['message'] ?? ''),
            404 => 'Repositório ou release não encontrados — confirme o nome do repositório' . (setting('github_token') === '' ? ' (se for privado, indique a chave)' : ' e se a chave tem acesso a ele') . '.',
            default => "Resposta inesperada do GitHub (HTTP $code)" . (isset($j['message']) ? ': ' . $j['message'] : ''),
        };
    }

    /**
     * Consulta a última release e guarda o resultado nas definições.
     * @return array{ok:bool,error?:string,version?:string,newer?:bool}
     */
    public static function check(): array
    {
        if (!self::configured()) return ['ok' => false, 'error' => 'Indique o repositório (dono/repositório) em Definições → Atualizações.'];
        [$code, $j, $err] = self::api('/releases/latest');
        setting_set('update_checked_at', now());
        if ($code !== 200 || !$j) {
            $e = self::apiError($code, $j, $err);
            setting_set('update_check_error', $e);
            return ['ok' => false, 'error' => $e];
        }
        $ver = ltrim((string)($j['tag_name'] ?? ''), 'v');
        $asset = null;
        foreach (($j['assets'] ?? []) as $a) {
            if (preg_match('~^iddrecon-v[\d.]+\.zip$~', (string)$a['name'])) { $asset = $a; break; }
        }
        if (!preg_match('~^\d+\.\d+\.\d+$~', $ver) || !$asset) {
            $e = 'A última release não tem versão válida ou não tem o ZIP iddrecon-vX.Y.Z.zip anexado.';
            setting_set('update_check_error', $e);
            return ['ok' => false, 'error' => $e];
        }
        setting_set('update_check_error', '');
        setting_set('update_latest', json_encode([
            'version'   => $ver,
            'name'      => (string)($j['name'] ?? ''),
            'notes'     => mb_substr((string)($j['body'] ?? ''), 0, 20000),
            'published' => (string)($j['published_at'] ?? ''),
            'url'       => (string)($j['html_url'] ?? ''),
            'asset_id'  => (int)$asset['id'],
            'asset'     => (string)$asset['name'],
            'size'      => (int)$asset['size'],
            'digest'    => (string)($asset['digest'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['ok' => true, 'version' => $ver, 'newer' => version_compare($ver, APP_VERSION, '>')];
    }

    public static function latest(): ?array
    {
        $j = json_decode(setting_raw('update_latest'), true);
        return is_array($j) ? $j : null;
    }

    public static function available(): bool
    {
        $l = self::latest();
        return $l !== null && version_compare($l['version'], APP_VERSION, '>');
    }

    /* ------------------------------------------------------------- estado */

    public static function status(): string
    {
        return setting_raw('update_status') ?: 'idle';
    }

    public static function setStatus(string $status, string $msg = ''): void
    {
        setting_set('update_status', $status);
        setting_set('update_message', $msg);
        if (in_array($status, ['done', 'error'], true)) setting_set('update_finished_at', now());
    }

    public static function running(): bool
    {
        return in_array(self::status(), ['requested', 'waiting', 'downloading', 'installing'], true);
    }

    public static function serviceInstalled(): bool
    {
        return is_file('/etc/systemd/system/iddrecon-update.path');
    }

    /** Pede a atualização ao serviço root (cria o ficheiro que o systemd vigia). */
    public static function request(int $uid): string
    {
        if (!self::available()) return 'Não há nenhuma versão mais recente para instalar.';
        if (self::running()) return 'Já há uma atualização em curso.';
        if (!self::serviceInstalled()) return 'O serviço de atualização não está instalado nesta máquina (corra o install.sh da v1.2.0 ou mais recente uma vez à mão).';
        $l = self::latest();
        $ok = @file_put_contents(self::REQUEST_FILE, json_encode(['version' => $l['version'], 'user' => $uid, 'at' => now()]));
        if ($ok === false) return 'Não consegui criar o pedido de atualização em data/.';
        setting_set('update_started_at', now());
        setting_set('update_target', $l['version']);
        self::setStatus('requested', 'A aguardar o serviço de atualização…');
        audit('update.request', 'v' . APP_VERSION . ' → v' . $l['version'], $uid);
        return '';
    }

    /* --------------------------------------------- passos (cli/update.php) */

    /** Espera até não haver pesquisas nem trabalhos a correr (máx. $max segundos). */
    public static function waitIdle(int $max, callable $log): bool
    {
        $t0 = time();
        $said = false;
        while (time() - $t0 < $max) {
            $n = (int)qv("SELECT COUNT(*) FROM jobs WHERE status = 'running'");
            if ($n === 0) return true;
            if (!$said) { $log("À espera que terminem $n trabalho(s) em curso…"); $said = true; }
            self::setStatus('waiting', "À espera que terminem $n trabalho(s) em curso");
            sleep(5);
        }
        return false;
    }

    /**
     * Descarrega o ZIP da release e verifica-o. Devolve o caminho do ZIP.
     * @throws RuntimeException
     */
    public static function download(callable $log): string
    {
        $chk = self::check();
        if (!$chk['ok']) throw new RuntimeException($chk['error']);
        $l = self::latest();
        $target = setting_raw('update_target') ?: $l['version'];
        if ($l['version'] !== $target) $log("Aviso: pedida a v$target, a última release é a v{$l['version']} — instala-se a última.");
        if (!version_compare($l['version'], APP_VERSION, '>')) throw new RuntimeException('A versão instalada (v' . APP_VERSION . ') já é a mais recente.');

        if (!is_dir(self::DIR)) @mkdir(self::DIR, 0700, true);
        foreach (glob(self::DIR . '/*.zip') ?: [] as $old) @unlink($old);
        $file = self::DIR . '/' . basename($l['asset']);
        $log("A descarregar {$l['asset']} (" . number_format($l['size'] / 1024, 0, ',', ' ') . ' KB)…');

        // 1.º pedido à API (com a chave) devolve um redirecionamento para o armazenamento do GitHub;
        // o 2.º pedido segue esse link SEM a chave (não se envia a chave a outro domínio)
        $ch = curl_init('https://api.github.com/repos/' . self::repo() . '/releases/assets/' . $l['asset_id']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER         => false,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => APP_NAME . '/' . APP_VERSION,
            CURLOPT_HTTPHEADER     => self::headers('application/octet-stream'),
        ] + Checker::httpOnlyOpts());
        if (setting('proxy') !== '') curl_setopt($ch, CURLOPT_PROXY, setting('proxy'));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $err = $body === false ? curl_error($ch) : '';
        curl_close($ch);

        if ($code === 200 && is_string($body) && $body !== '') {
            file_put_contents($file, $body);   // servido diretamente
        } elseif ($code >= 300 && $code < 400 && $loc !== '') {
            $fh = fopen($file, 'wb');
            $ch = curl_init($loc);
            curl_setopt_array($ch, [
                CURLOPT_FILE           => $fh,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_TIMEOUT        => 300,
                CURLOPT_USERAGENT      => APP_NAME . '/' . APP_VERSION,
                CURLOPT_FAILONERROR    => true,
            ] + Checker::httpOnlyOpts());
            if (setting('proxy') !== '') curl_setopt($ch, CURLOPT_PROXY, setting('proxy'));
            $ok = curl_exec($ch);
            $e2 = curl_error($ch);
            curl_close($ch);
            fclose($fh);
            if (!$ok) throw new RuntimeException("Falha a descarregar o ZIP: $e2");
        } else {
            throw new RuntimeException(self::apiError($code, null, $err));
        }

        // verificações
        if (filesize($file) !== $l['size']) throw new RuntimeException('Tamanho do ZIP diferente do anunciado pelo GitHub.');
        if (str_starts_with($l['digest'], 'sha256:')) {
            if (!hash_equals(substr($l['digest'], 7), hash_file('sha256', $file))) throw new RuntimeException('O SHA-256 do ZIP não confere com o do GitHub.');
            $log('SHA-256 verificado.');
        }
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) throw new RuntimeException('O ZIP está corrompido.');
        $ver = trim((string)$zip->getFromName('iddrecon/VERSION'));
        $hasInstaller = $zip->locateName('iddrecon/install/install.sh') !== false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string)$zip->getNameIndex($i);
            if (!str_starts_with($n, 'iddrecon/') || str_contains($n, '..')) { $zip->close(); throw new RuntimeException("Caminho inesperado no ZIP: $n"); }
        }
        $zip->close();
        if ($ver !== $l['version']) throw new RuntimeException("O ZIP diz ser a versão «$ver», esperava-se a {$l['version']}.");
        if (!$hasInstaller) throw new RuntimeException('O ZIP não tem install/install.sh.');
        $log("ZIP da v$ver verificado.");
        return $file;
    }
}
