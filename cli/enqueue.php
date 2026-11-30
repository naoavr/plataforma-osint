<?php
/**
 * IDD Recon — coloca um trabalho de manutenção na fila (usado pelos timers systemd).
 *
 * Uso:  php cli/enqueue.php sync | autotest
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../lib/bootstrap.php';

$type = $argv[1] ?? '';
if (!in_array($type, ['sync', 'autotest'], true)) {
    fwrite(STDERR, "Uso: php cli/enqueue.php sync|autotest\n");
    exit(1);
}
if (job_running($type)) {
    echo "Já existe um trabalho '$type' em fila ou a correr.\n";
    exit(0);
}
// "autotest" vindo do timer é a tarefa diária: o autoteste de sites só corre se estiver ativo,
// mas o autoteste de email e a limpeza correm sempre
$id = job_add($type, $type === 'autotest' ? ['daily' => true] : []);
if ($type === 'autotest' && setting('autotest_enabled') !== '1') echo "Autoteste de sites desativado: só email + limpeza.\n";
echo "Trabalho #$id ($type) colocado na fila.\n";
