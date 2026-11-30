<?php
/**
 * IDD Recon — passos da atualização (corre como utilizador iddrecon, chamado por install/update.sh).
 *
 * Uso:
 *   php cli/update.php check              # consulta a última release (só leitura do GitHub)
 *   php cli/update.php wait               # espera que não haja trabalhos a correr (máx. 15 min)
 *   php cli/update.php download           # descarrega e verifica o ZIP; escreve o caminho no stdout
 *   php cli/update.php status <estado> [mensagem]
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/Checker.php';
require __DIR__ . '/../lib/Updater.php';

$cmd = $argv[1] ?? '';
$err = static function (string $m) { fwrite(STDERR, $m . PHP_EOL); };

try {
    switch ($cmd) {
        case 'check':
            $r = Updater::check();
            if (!$r['ok']) { $err($r['error']); exit(1); }
            echo 'Instalada: v' . APP_VERSION . ' · última release: v' . $r['version'] . ($r['newer'] ? ' (há atualização)' : ' (atualizado)') . PHP_EOL;
            break;

        case 'wait':
            if (!Updater::waitIdle(900, $err)) {
                Updater::setStatus('error', 'Há trabalhos a correr há mais de 15 minutos — atualização adiada. Tente de novo mais tarde.');
                exit(1);
            }
            break;

        case 'download':
            Updater::setStatus('downloading', 'A descarregar a versão nova do GitHub…');
            echo Updater::download($err) . PHP_EOL;
            break;

        case 'status':
            $st = $argv[2] ?? '';
            if (!in_array($st, ['idle', 'requested', 'waiting', 'downloading', 'installing', 'done', 'error'], true)) { $err('Estado inválido'); exit(2); }
            Updater::setStatus($st, (string)($argv[3] ?? ''));
            if ($st === 'done') audit('update.done', (string)($argv[3] ?? ''));
            if ($st === 'error') audit('update.error', (string)($argv[3] ?? ''));
            break;

        default:
            $err('Uso: php cli/update.php check|wait|download|status <estado> [mensagem]');
            exit(2);
    }
} catch (Throwable $e) {
    Updater::setStatus('error', $e->getMessage());
    audit('update.error', $e->getMessage());
    $err('ERRO: ' . $e->getMessage());
    exit(1);
}
