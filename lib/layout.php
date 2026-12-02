<?php
/**
 * IDD Recon — layout comum das páginas.
 */
declare(strict_types=1);

function layout_header(string $title, string $active = ''): void
{
    $u = current_user();
    $nav = [
        'index'  => ['index.php', 'Pesquisa'],
        'scans'  => ['scans.php', 'Histórico'],
        'cases'  => ['cases.php', 'Casos'],
        'images' => ['images.php', 'Imagens'],
    ];
    $admin = [
        'sites'    => ['sites.php', 'Sites'],
        'email'    => ['email.php', 'Email'],
        'jobs'     => ['jobs.php', 'Trabalhos'],
        'users'    => ['users.php', 'Utilizadores'],
        'settings' => ['settings.php', 'Definições'],
        'audit'    => ['audit.php', 'Auditoria'],
        'updates'  => ['updates.php', 'Atualizações'],
    ];
    ?><!DOCTYPE html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<title><?= h($title) ?> · <?= h(APP_NAME) ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= h(APP_VERSION) ?>">
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php"><span class="brand-mark">◎</span> <?= h(APP_NAME) ?></a>
    <?php if ($u): ?>
    <nav class="mainnav">
        <?php foreach ($nav as $k => [$href, $label]): ?>
            <a href="<?= $href ?>" class="<?= $active === $k ? 'on' : '' ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
        <?php if ($u['role'] === 'admin'): ?>
            <span class="navsep"></span>
            <?php foreach ($admin as $k => [$href, $label]): ?>
                <a href="<?= $href ?>" class="<?= $active === $k ? 'on' : '' ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
        <?php endif; ?>
    </nav>
    <div class="usermenu">
        <?php if ($u['role'] === 'admin' && update_available_cached()): ?><a href="updates.php" class="pill" style="background:#3fd1ae;color:#0f1722">Nova versão</a><?php endif; ?>
        <?php if (!worker_alive('scan')): ?><span class="pill pill-err" title="O serviço iddrecon-worker@scan não está a responder">Worker parado</span><?php endif; ?>
        <a href="account.php" class="<?= $active === 'account' ? 'on' : '' ?>"><?= h($u['name'] ?: $u['username']) ?></a>
        <a href="logout.php">Sair</a>
    </div>
    <?php endif; ?>
</header>
<main class="page">
<?php foreach (flashes() as [$t, $m]): ?>
    <div class="flash flash-<?= h($t) ?>"><?= h($m) ?></div>
<?php endforeach;
}

function layout_footer(): void
{
    ?>
</main>
<footer class="footer">
    <span><?= h(APP_NAME) ?> v<?= h(APP_VERSION) ?> · IDDigital</span>
    <span>Uses data from the WhatsMyName project (CC BY-SA 4.0), Sherlock (MIT) and Maigret (MIT). Email checks: Holehe (GPL-3.0) and user-scanner (MIT).</span>
</footer>
<script src="assets/app.js?v=<?= h(APP_VERSION) ?>"></script>
</body>
</html>
<?php
}

function pager(int $page, int $pages, array $params): string
{
    if ($pages <= 1) return '';
    $out = '<div class="pager">';
    $link = static function (int $p) use ($params): string {
        return '?' . http_build_query(array_merge($params, ['p' => $p]));
    };
    if ($page > 1) $out .= '<a href="' . h($link($page - 1)) . '">‹</a>';
    $from = max(1, $page - 3);
    $to = min($pages, $page + 3);
    if ($from > 1) $out .= '<a href="' . h($link(1)) . '">1</a>' . ($from > 2 ? '<span>…</span>' : '');
    for ($i = $from; $i <= $to; $i++) {
        $out .= $i === $page ? '<b>' . $i . '</b>' : '<a href="' . h($link($i)) . '">' . $i . '</a>';
    }
    if ($to < $pages) $out .= ($to < $pages - 1 ? '<span>…</span>' : '') . '<a href="' . h($link($pages)) . '">' . $pages . '</a>';
    if ($page < $pages) $out .= '<a href="' . h($link($page + 1)) . '">›</a>';
    return $out . '</div>';
}

function badge(string $status): string
{
    return '<span class="badge b-' . h($status) . '">' . h(status_label($status)) . '</span>';
}

function tags_html(?string $json, int $max = 4): string
{
    $t = jdec($json);
    $out = '';
    foreach (array_slice($t, 0, $max) as $x) $out .= '<span class="tag">' . h($x) . '</span>';
    if (count($t) > $max) $out .= '<span class="tag tag-more">+' . (count($t) - $max) . '</span>';
    return $out;
}
