<?php
/**
 * IDD Recon — sincroniza as bases de sites (WhatsMyName, Sherlock, Maigret).
 *
 * Uso:
 *   php cli/sync.php                 # descarrega as 3 origens do GitHub
 *   php cli/sync.php wmn sherlock    # só as origens indicadas
 *   php cli/sync.php --dir=/caminho  # usa ficheiros locais wmn.json, sherlock.json, maigret.json
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/Importer.php';

$dir = null;
$sources = [];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--dir=')) $dir = rtrim(substr($a, 6), '/');
    elseif (in_array($a, ['wmn', 'sherlock', 'maigret'], true)) $sources[] = $a;
}
if (!$sources) $sources = ['wmn', 'sherlock', 'maigret'];

$ok = Importer::run($sources, $dir, static function (string $m) { echo $m, PHP_EOL; });
exit($ok ? 0 : 1);
