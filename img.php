<?php
/**
 * Serve imagens guardadas em data/ (que o nginx não serve diretamente).
 *   img.php?id=N      imagem carregada (sessão + permissão)
 *   img.php?a=N       avatar de uma pesquisa (sessão + permissão sobre a pesquisa)
 *   img.php?t=TOKEN   link temporário público (para os motores de pesquisa inversa)
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/Checker.php';
require __DIR__ . '/lib/Images.php';

function deny(int $code = 404): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($code === 404 ? 'Não encontrado.' : 'Sem permissão.');
}

$file = null;
$mime = null;
$public = false;

if (($t = get('t')) !== '') {
    if (!preg_match('~^[a-f0-9]{48}$~', $t)) deny();
    $img = q1('SELECT * FROM images WHERE share_token = ?', [$t]);
    if (!$img || strtotime((string)$img['share_expires']) < time()) deny();
    $file = Images::abs($img['file']);
    $mime = $img['mime'];
    $public = true;
} else {
    require_login();
    if (($id = (int)get('id')) > 0) {
        $img = q1('SELECT * FROM images WHERE id = ?', [$id]);
        if (!$img) deny();
        if (!Images::canView($img)) deny(403);
        $file = Images::abs($img['file']);
        $mime = $img['mime'];
    } elseif (($aid = (int)get('a')) > 0) {
        $a = q1('SELECT a.file, s.* FROM avatars a JOIN scans s ON s.id = a.scan_id WHERE a.id = ?', [$aid]);
        if (!$a || !$a['file']) deny();
        if (!can_view_scan($a)) deny(403);
        $file = Images::abs($a['file']);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $mime = array_search($ext, Images::MIMES, true) ?: 'application/octet-stream';
    } else {
        deny();
    }
}

if (!$file || !is_file($file) || !isset(Images::MIMES[$mime])) deny();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: ' . ($public ? 'public, max-age=300' : 'private, max-age=3600'));
if (get('download') === '1' && !$public) header('Content-Disposition: attachment; filename="' . basename($file) . '"');
readfile($file);
