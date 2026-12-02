<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/Checker.php';
require __DIR__ . '/lib/Updater.php';

$u = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    switch (post('action')) {
        case 'check':
            $r = Updater::check();
            audit('update.check', $r['ok'] ? 'v' . $r['version'] : $r['error']);
            if (!$r['ok']) flash($r['error'], 'err');
            elseif ($r['newer']) flash('Há uma versão nova: v' . $r['version'] . '.');
            else flash('Está na versão mais recente (v' . APP_VERSION . ').');
            break;
        case 'update':
            $e = Updater::request((int)$u['id']);
            $e === '' ? flash('Atualização pedida. A página atualiza sozinha; a plataforma pode ficar indisponível alguns segundos durante a instalação.') : flash($e, 'err');
            break;
        case 'reset':
            // desbloqueia um estado preso (ex.: serviço não arrancou)
            if (Updater::running()) {
                @unlink(Updater::REQUEST_FILE);
                Updater::setStatus('error', 'Estado reposto manualmente.');
                audit('update.reset');
                flash('Estado da atualização reposto.');
            }
            break;
    }
    redirect('updates.php');
}

$latest = Updater::latest();
$status = Updater::status();
$running = Updater::running();
$log = is_readable(Updater::LOG_FILE) ? (string)file_get_contents(Updater::LOG_FILE) : '';
$log = mb_substr($log, -12000);
$started = setting_raw('update_started_at');
$stuck = $running && $status === 'requested' && $started && (time() - strtotime($started)) > 120;
$labels = [
    'idle' => 'Sem atualizações em curso', 'requested' => 'Pedida', 'waiting' => 'À espera de trabalhos em curso',
    'downloading' => 'A descarregar', 'installing' => 'A instalar', 'done' => 'Concluída', 'error' => 'Erro',
];
$badgeClass = ['done' => 'b-ok', 'error' => 'b-error', 'idle' => 'b-cancelled'][$status] ?? 'b-running';

layout_header('Atualizações', 'updates');
?>
<div class="pagehead" <?= $running ? 'data-autorefresh="4"' : '' ?>>
    <div><h1>Atualizações</h1><div class="sub">Releases do repositório privado <b><?= h(Updater::repo()) ?></b> no GitHub.</div></div>
    <div class="actions">
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="check"><button class="btn" <?= Updater::configured() ? '' : 'disabled' ?>>Verificar agora</button></form>
        <?php if (Updater::available() && !$running): ?>
        <form method="post" class="inline" data-confirm="Atualizar para a v<?= h($latest['version']) ?>? A plataforma reinicia os serviços e pode ficar indisponível alguns segundos. Espera primeiro que terminem as pesquisas em curso."><?= csrf_field() ?><input type="hidden" name="action" value="update"><button class="btn btn-primary">Atualizar para a v<?= h($latest['version']) ?></button></form>
        <?php endif; ?>
    </div>
</div>

<?php if (Updater::configured() && setting('github_token') === ''): ?>
<div class="flash flash-ok" style="background:#f3f5f8;color:var(--muted);border-color:var(--line)">Sem chave do GitHub: funciona enquanto o repositório for público (limite de 60 pedidos/hora). Se o tornar privado, indique a chave em <a href="settings.php">Definições</a>.</div>
<?php endif; ?>
<?php if (!Updater::configured()): ?>
<div class="flash flash-warn">Repositório inválido. Indique-o em Definições, no formato dono/repositório.</div>
<?php endif; ?>
<?php if (!Updater::serviceInstalled()): ?>
<div class="flash flash-warn">O serviço de atualização ainda não está instalado nesta máquina. Corra uma vez à mão o <code>install.sh</code> da v1.2.0 ou mais recente (altera o sistema).</div>
<?php endif; ?>
<?php if (setting_raw('update_check_error') !== ''): ?>
<div class="flash flash-err">Última verificação: <?= h(setting_raw('update_check_error')) ?></div>
<?php endif; ?>
<?php if ($stuck): ?>
<div class="flash flash-warn">O pedido está à espera há mais de 2 minutos: o serviço <code>iddrecon-update.path</code> pode não estar ativo. No servidor (só leitura): <code>systemctl status iddrecon-update.path iddrecon-update.service</code>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><button class="btn btn-sm">Repor estado</button></form></div>
<?php endif; ?>

<div class="stats">
    <div class="stat"><span class="v">v<?= h(APP_VERSION) ?></span><span class="l">Versão instalada</span></div>
    <div class="stat <?= Updater::available() ? 's-found' : '' ?>"><span class="v"><?= $latest ? 'v' . h($latest['version']) : '—' ?></span><span class="l">Última release</span></div>
    <div class="stat"><span class="v" style="font-size:16px"><?= fmt_dt(setting_raw('update_checked_at') ?: null) ?></span><span class="l">Última verificação</span></div>
    <div class="stat"><span class="v" style="font-size:16px"><span class="badge <?= $badgeClass ?>"><?= h($labels[$status] ?? $status) ?></span></span><span class="l">Estado</span></div>
</div>

<div class="grid g-main">
    <div class="panel">
        <h2>Notas da última release <?php if ($latest && $latest['url']): ?><a class="btn btn-sm" href="<?= h(safe_url($latest['url'])) ?>" target="_blank" rel="noopener noreferrer">Ver no GitHub</a><?php endif; ?></h2>
        <?php if ($latest): ?>
            <p class="muted" style="margin-top:0"><?= h($latest['name'] ?: 'v' . $latest['version']) ?> · publicada <?= fmt_dt($latest['published'] ? date('Y-m-d H:i:s', strtotime($latest['published'])) : null) ?> · <?= h($latest['asset']) ?> (<?= number_format($latest['size'] / 1024, 0, ',', ' ') ?> KB)</p>
            <pre class="log" style="background:#f8fafc;color:var(--ink);max-height:420px"><?= h($latest['notes']) ?></pre>
        <?php else: ?>
            <div class="empty">Ainda não se verificou. Clique em «Verificar agora».</div>
        <?php endif; ?>
    </div>
    <div class="panel">
        <h2>Última atualização</h2>
        <dl class="kv" style="grid-template-columns:120px minmax(0,1fr)">
            <dt>Estado</dt><dd><?= h($labels[$status] ?? $status) ?></dd>
            <dt>Mensagem</dt><dd><?= h(setting_raw('update_message') ?: '—') ?></dd>
            <dt>Início</dt><dd><?= fmt_dt($started ?: null) ?></dd>
            <dt>Fim</dt><dd><?= fmt_dt(setting_raw('update_finished_at') ?: null) ?></dd>
        </dl>
        <p class="hint">A instalação corre como root pelo serviço <code>iddrecon-update</code>: descarrega o ZIP com a chave, confirma o SHA-256, espera que terminem as pesquisas em curso e corre o <code>install.sh</code> da versão nova com as opções guardadas (a base de dados mantém-se).</p>
    </div>
</div>

<?php if ($log !== ''): ?>
<div class="panel">
    <h2>Registo da última atualização</h2>
    <pre class="log" style="max-height:480px"><?= h($log) ?></pre>
</div>
<?php endif; ?>
<?php layout_footer();
