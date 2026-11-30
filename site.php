<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';
require __DIR__ . '/lib/Importer.php';

$u = require_admin();

/** Lê o formulário de regra manual. */
function rule_from_post(): array
{
    $lines = static fn(string $s) => array_values(array_filter(array_map('trim', preg_split('/\R/', $s) ?: []), static fn($x) => $x !== ''));
    $codes = static fn(string $s) => array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', $s) ?: [])));
    $mode = in_array(post('mode'), ['status', 'message', 'redirect', 'wmn'], true) ? post('mode') : 'status';
    $headers = null;
    if (post('headers') !== '') {
        $headers = json_decode(post('headers'), true);
        if (!is_array($headers)) throw new InvalidArgumentException('Cabeçalhos: JSON inválido (ex.: {"Accept": "application/json"}).');
    }
    $profile = post('url_profile');
    if (!preg_match('~^https?://~i', $profile)) throw new InvalidArgumentException('O URL do perfil tem de começar por http:// ou https://.');
    if (!str_contains($profile . post('url_probe') . post('payload'), '{u}')) throw new InvalidArgumentException('Use {u} no URL (ou no corpo do pedido) no sítio do username.');
    if (post('regex_check') !== '' && @preg_match('~' . str_replace('~', '\~', post('regex_check')) . '~u', '') === false) {
        throw new InvalidArgumentException('Expressão regular inválida.');
    }
    $tags = array_values(array_filter(array_map(static fn($t) => strtolower(trim($t)), explode(',', post('tags')))));
    return [
        'name'          => post('name') ?: Importer::hostKey($profile),
        'tags'          => jenc($tags),
        'nsfw'          => post('nsfw') !== '' ? 1 : 0,
        'tier'          => max(1, min(3, (int)post('tier', '1'))),
        'url_profile'   => $profile,
        'url_probe'     => post('url_probe') ?: null,
        'method'        => in_array(strtoupper(post('method')), ['GET', 'POST', 'HEAD'], true) ? strtoupper(post('method')) : 'GET',
        'payload'       => post('payload') ?: null,
        'headers'       => jenc($headers),
        'mode'          => $mode,
        'exists_codes'  => jenc($codes(post('exists_codes'))),
        'missing_codes' => jenc($codes(post('missing_codes'))),
        'exists_strs'   => jenc($lines(post('exists_strs'))),
        'missing_strs'  => jenc($lines(post('missing_strs'))),
        'missing_url'   => post('missing_url') ?: null,
        'regex_check'   => post('regex_check') ?: null,
        'known_user'    => post('known_user') ?: null,
        'unknown_user'  => post('unknown_user') ?: null,
        'ignore403'     => post('ignore403') !== '' ? 1 : 0,
    ];
}

/** Repõe os valores do formulário depois de um erro de validação. */
function rule_prefill(): array
{
    $lines = static fn(string $s) => jenc(array_values(array_filter(array_map('trim', preg_split('/\R/', $s) ?: []), static fn($x) => $x !== '')));
    $codes = static fn(string $s) => jenc(array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', $s) ?: []))));
    return [
        'name' => post('name'), 'url_profile' => post('url_profile'), 'url_probe' => post('url_probe'), 'method' => post('method'),
        'tier' => post('tier', '1'), 'payload' => post('payload'), 'headers' => post('headers'),
        'tags' => jenc(array_values(array_filter(array_map('trim', explode(',', post('tags')))))),
        'mode' => post('mode'), 'exists_codes' => $codes(post('exists_codes')), 'missing_codes' => $codes(post('missing_codes')),
        'exists_strs' => $lines(post('exists_strs')), 'missing_strs' => $lines(post('missing_strs')),
        'missing_url' => post('missing_url'), 'regex_check' => post('regex_check'), 'known_user' => post('known_user'),
        'unknown_user' => post('unknown_user'), 'nsfw' => post('nsfw') !== '' ? 1 : 0, 'ignore403' => post('ignore403') !== '' ? 1 : 0,
    ];
}

function rule_save(array $r, int $siteId, ?int $ruleId): int
{
    $cols = array_keys($r);
    if ($ruleId) {
        q('UPDATE rules SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ', test_ok = NULL, test_detail = NULL, updated_at = ? WHERE id = ? AND source = ?',
            array_merge(array_values($r), [now(), $ruleId, 'custom']));
        return $ruleId;
    }
    q('INSERT INTO rules (site_id, source, source_key, ' . implode(', ', $cols) . ', updated_at) VALUES (?, ?, ?, ' . rtrim(str_repeat('?, ', count($cols)), ', ') . ', ?)',
        array_merge([$siteId, 'custom', 'custom-' . bin2hex(random_bytes(6))], array_values($r), [now()]));
    return (int)db()->lastInsertId();
}

/* ------------------------------------------------------------ novo site */
if (get('new') === '1') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        try {
            $r = rule_from_post();
            $host = Importer::hostKey($r['url_profile']);
            if ($host === '') throw new InvalidArgumentException('Não consegui obter o domínio do URL.');
            $site = q1('SELECT id FROM sites WHERE host = ?', [$host]);
            if (!$site) {
                q('INSERT INTO sites (host, name, profile_url, tier, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$host, $r['name'], $r['url_profile'], $r['tier'], now(), now()]);
                $sid = (int)db()->lastInsertId();
            } else {
                $sid = (int)$site['id'];
            }
            rule_save($r, $sid, null);
            Importer::recomputeSite($sid);
            audit('site.add', "$host ({$r['name']})");
            flash($site ? 'O domínio já existia: a regra manual foi acrescentada a esse site.' : 'Site criado.');
            redirect('site.php?id=' . $sid);
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'err');
            $prefill = rule_prefill();
        }
    }
    layout_header('Adicionar site', 'sites');
    ?>
    <div class="pagehead"><div><h1>Adicionar site</h1><div class="sub">Regra manual — nunca é alterada pelas sincronizações.</div></div><div class="actions"><a class="btn" href="sites.php">Voltar</a></div></div>
    <?php rule_form($prefill ?? null); ?>
    <?php
    layout_footer();
    exit;
}

/* --------------------------------------------------------- site existente */
$site = q1('SELECT * FROM sites WHERE id = ?', [(int)get('id')]);
if (!$site) {
    http_response_code(404);
    layout_header('Site', 'sites');
    echo '<div class="flash flash-err">Site não encontrado.</div>';
    layout_footer();
    exit;
}
$sid = (int)$site['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $a = post('action');
    try {
        switch ($a) {
            case 'toggle':
                q('UPDATE sites SET enabled = 1 - enabled WHERE id = ?', [$sid]);
                audit('site.toggle', $site['host']);
                break;
            case 'reenable':
                q('UPDATE sites SET auto_disabled = 0, fail_streak = 0 WHERE id = ?', [$sid]);
                audit('site.reenable', $site['host']);
                flash('Site reativado.');
                break;
            case 'notes':
                q('UPDATE sites SET notes = ? WHERE id = ?', [post('notes'), $sid]);
                flash('Notas guardadas.');
                break;
            case 'pin':
                $rid = (int)post('rule_id') ?: null;
                q('UPDATE sites SET pinned_rule_id = ? WHERE id = ?', [$rid, $sid]);
                Importer::recomputeSite($sid);
                audit('site.pin', $site['host'] . ' regra ' . ($rid ?? 'automática'));
                flash($rid ? 'Regra fixada.' : 'Escolha automática da regra reposta.');
                break;
            case 'test':
                job_add('autotest', ['site_ids' => [$sid]], (int)$u['id']);
                flash('Autoteste deste site colocado na fila.');
                break;
            case 'rule_add':
                rule_save(rule_from_post(), $sid, null);
                Importer::recomputeSite($sid);
                audit('rule.add', $site['host']);
                flash('Regra manual acrescentada.');
                break;
            case 'rule_edit':
                $rid = (int)post('rule_id');
                if (!q1("SELECT id FROM rules WHERE id = ? AND site_id = ? AND source = 'custom'", [$rid, $sid])) throw new InvalidArgumentException('Só as regras manuais podem ser editadas.');
                rule_save(rule_from_post(), $sid, $rid);
                Importer::recomputeSite($sid);
                audit('rule.edit', "{$site['host']} #$rid");
                flash('Regra guardada.');
                break;
            case 'rule_delete':
                $rid = (int)post('rule_id');
                q("DELETE FROM rules WHERE id = ? AND site_id = ? AND source = 'custom'", [$rid, $sid]);
                if ((int)$site['pinned_rule_id'] === $rid) q('UPDATE sites SET pinned_rule_id = NULL WHERE id = ?', [$sid]);
                audit('rule.delete', "{$site['host']} #$rid");
                if (!(int)qv('SELECT COUNT(*) FROM rules WHERE site_id = ?', [$sid])) {
                    q('DELETE FROM sites WHERE id = ?', [$sid]);
                    flash('Regra apagada. O site ficou sem regras e foi removido.');
                    redirect('sites.php');
                }
                Importer::recomputeSite($sid);
                flash('Regra apagada.');
                break;
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'err');
        if (in_array($a, ['rule_add', 'rule_edit'], true)) {
            // repõe o que foi escrito no formulário em vez de o devolver vazio
            $_SESSION['rule_prefill'] = rule_prefill() + ['id' => $a === 'rule_edit' ? (int)post('rule_id') : null];
            redirect('site.php?id=' . $sid . ($a === 'rule_edit' ? '&edit=' . (int)post('rule_id') : '') . '#ruleform');
        }
    }
    redirect('site.php?id=' . $sid . (post('action') === 'rule_edit' || post('action') === 'rule_add' ? '#rules' : ''));
}

$rules = q('SELECT * FROM rules WHERE site_id = ? ORDER BY removed, id', [$sid])->fetchAll();
usort($rules, [Importer::class, 'cmpRules']);
$editId = (int)get('edit');
$editRule = null;
foreach ($rules as $r) if ((int)$r['id'] === $editId && $r['source'] === 'custom') $editRule = $r;
$prefill = $_SESSION['rule_prefill'] ?? null;
unset($_SESSION['rule_prefill']);
if ($prefill) {
    if (!empty($prefill['id']) && $editRule && (int)$prefill['id'] === (int)$editRule['id']) $editRule = array_merge($editRule, $prefill);
    elseif (empty($prefill['id'])) { unset($prefill['id']); $editRule = $prefill; }
}
$recent = q("SELECT r.status, r.url, r.detail, r.created_at, s.query, s.id AS scan_id FROM results r JOIN scans s ON s.id = r.scan_id WHERE r.site_id = ? AND r.status = 'found' ORDER BY r.id DESC LIMIT 10", [$sid])->fetchAll();

layout_header($site['name'], 'sites');
?>
<div class="pagehead">
    <div>
        <h1><?= h($site['name']) ?> <?= badge($site['health']) ?></h1>
        <div class="sub mono"><?= h(site_host($site['host'])) ?></div>
    </div>
    <div class="actions">
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="test"><button class="btn">Autotestar agora</button></form>
        <?php if ($site['auto_disabled']): ?>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="reenable"><button class="btn btn-primary">Reativar</button></form>
        <?php endif; ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><button class="btn <?= $site['enabled'] ? 'btn-danger' : 'btn-primary' ?>"><?= $site['enabled'] ? 'Desativar' : 'Ativar' ?></button></form>
        <a class="btn" href="sites.php">Voltar</a>
    </div>
</div>

<div class="grid g-main">
    <div class="panel">
        <h2>Resumo</h2>
        <dl class="kv">
            <dt>Estado</dt><dd><?= !$site['enabled'] ? 'Desativado manualmente' : ($site['auto_disabled'] ? 'Desativado automaticamente (' . (int)$site['fail_streak'] . ' autotestes seguidos com falha)' : ($site['active_rule_id'] ? 'Ativo' : 'Sem regra utilizável')) ?></dd>
            <dt>Perfil (exemplo)</dt><dd class="mono"><?= h($site['profile_url']) ?></dd>
            <dt>Âmbito</dt><dd><?= h(['1' => 'Rápido', '2' => 'Normal', '3' => 'Completo'][(string)$site['tier']] ?? '') ?> (tier <?= (int)$site['tier'] ?>)</dd>
            <dt>Rank (Alexa)</dt><dd><?= $site['rank'] ? number_format((int)$site['rank'], 0, ',', ' ') : '—' ?></dd>
            <dt>Categorias</dt><dd><?= tags_html($site['tags'], 20) ?: '—' ?></dd>
            <dt>Escolha da regra</dt><dd><?= $site['pinned_rule_id'] ? 'Fixada manualmente' : 'Automática (melhor regra no autoteste)' ?></dd>
            <dt>Último autoteste</dt><dd><?= fmt_dt($site['last_test_at']) ?></dd>
        </dl>
    </div>
    <form method="post" class="panel">
        <h2>Notas</h2>
        <?= csrf_field() ?><input type="hidden" name="action" value="notes">
        <div class="field"><textarea name="notes" style="font-family:inherit;font-size:14px"><?= h($site['notes']) ?></textarea></div>
        <button class="btn">Guardar notas</button>
    </form>
</div>

<div class="panel panel-flush" id="rules">
    <h2>Regras (<?= count($rules) ?>) <?php if ($site['pinned_rule_id']): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="pin"><input type="hidden" name="rule_id" value=""><button class="btn btn-sm">Voltar à escolha automática</button></form><?php endif; ?></h2>
    <div class="tablewrap"><table class="list">
        <tr><th>Origem</th><th>Verificação</th><th>Pedido</th><th>Teste</th><th>Conhecido</th><th>Teste ao vivo</th><th></th></tr>
        <?php foreach ($rules as $r): $isActive = (int)$r['id'] === (int)$site['active_rule_id']; ?>
        <tr style="<?= $r['removed'] ? 'opacity:.5' : '' ?>">
            <td class="nowrap">
                <span class="src src-<?= h($r['source']) ?>"><?= h(source_label($r['source'])) ?></span>
                <?= $isActive ? '<span class="badge b-ok">ativa</span>' : '' ?>
                <?= (int)$r['id'] === (int)$site['pinned_rule_id'] ? '<span class="badge b-running">fixada</span>' : '' ?>
                <?= $r['src_disabled'] ? '<span class="badge b-cancelled" title="Desativada na origem">desativada na origem</span>' : '' ?>
                <?= !empty($r['fuzzy']) ? '<span class="badge b-uncertain" title="Página de pesquisa: pode devolver nomes parecidos; os encontrados aparecem como «Incerto»">pesquisa aproximada</span>' : '' ?>
                <?= $r['removed'] ? '<span class="badge b-cancelled">removida da origem</span>' : '' ?>
                <div class="muted"><?= h($r['source_key']) ?></div>
            </td>
            <td style="min-width:260px">
                <b><?= h($r['mode']) ?></b>
                <?php if ($r['exists_codes']): ?><div class="muted">existe: HTTP <?= h(implode(', ', jdec($r['exists_codes']))) ?></div><?php endif; ?>
                <?php if ($r['missing_codes']): ?><div class="muted">não existe: HTTP <?= h(implode(', ', jdec($r['missing_codes']))) ?></div><?php endif; ?>
                <?php if ($r['exists_strs']): ?><div class="muted">contém: <code><?= h(mb_strimwidth(implode(' | ', jdec($r['exists_strs'])), 0, 120, '…')) ?></code></div><?php endif; ?>
                <?php if ($r['missing_strs']): ?><div class="muted">não existe se contém: <code><?= h(mb_strimwidth(implode(' | ', jdec($r['missing_strs'])), 0, 120, '…')) ?></code></div><?php endif; ?>
                <?php if ($r['missing_url']): ?><div class="muted">não existe se redireciona para: <code><?= h($r['missing_url']) ?></code></div><?php endif; ?>
                <?php if ($r['regex_check']): ?><div class="muted">formato: <code><?= h($r['regex_check']) ?></code></div><?php endif; ?>
            </td>
            <td class="mono" style="max-width:340px;overflow-wrap:anywhere">
                <?= h($r['method']) ?> <?= h($r['url_probe'] ?: $r['url_profile']) ?>
                <?php if ($r['payload']): ?><div class="muted">corpo: <?= h(mb_strimwidth($r['payload'], 0, 120, '…')) ?></div><?php endif; ?>
                <?php if ($r['headers']): ?><div class="muted">cabeçalhos: <?= h(mb_strimwidth($r['headers'], 0, 120, '…')) ?></div><?php endif; ?>
            </td>
            <td><?= $r['test_ok'] === null ? badge('untested') : badge((int)$r['test_ok'] === 1 ? 'ok' : 'fail') ?>
                <?php if ($r['test_detail'] && $r['test_detail'] !== 'OK'): ?><div class="muted" style="max-width:240px"><?= h($r['test_detail']) ?></div><?php endif; ?>
                <div class="muted"><?= fmt_dt($r['tested_at']) ?></div></td>
            <td class="mono"><?= h($r['known_user'] ?? '—') ?></td>
            <td style="min-width:260px">
                <form class="livetest filters">
                    <input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>">
                    <input type="text" name="username" value="<?= h($r['known_user'] ?? '') ?>" style="min-width:120px;flex:1" required>
                    <button class="btn btn-sm">Testar</button>
                    <div class="liveout" style="width:100%"></div>
                </form>
            </td>
            <td class="nowrap">
                <?php if (!$r['removed'] && (int)$site['pinned_rule_id'] !== (int)$r['id']): ?>
                    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="pin"><input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm">Fixar</button></form>
                <?php endif; ?>
                <?php if ($r['source'] === 'custom'): ?>
                    <a class="btn btn-sm" href="site.php?id=<?= $sid ?>&amp;edit=<?= (int)$r['id'] ?>#ruleform">Editar</a>
                    <form method="post" class="inline" data-confirm="Apagar esta regra manual?"><?= csrf_field() ?><input type="hidden" name="action" value="rule_delete"><input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-danger">Apagar</button></form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </table></div>
</div>

<div id="ruleform">
    <h2 style="font-size:16px;margin:0 0 12px"><?= !empty($editRule['id']) ? 'Editar regra manual' : 'Acrescentar regra manual a este site' ?></h2>
    <?php rule_form($editRule, $sid); ?>
</div>

<?php if ($recent): ?>
<div class="panel panel-flush">
    <h2>Encontrados recentemente neste site</h2>
    <div class="tablewrap"><table class="list">
        <tr><th>Username</th><th>URL</th><th>Data</th></tr>
        <?php foreach ($recent as $x): ?>
        <tr><td><a href="scan.php?id=<?= (int)$x['scan_id'] ?>"><?= h($x['query']) ?></a></td><td class="mono"><?php if (safe_url($x['url'])): ?><a href="<?= h(safe_url($x['url'])) ?>" target="_blank" rel="noopener noreferrer"><?= h($x['url']) ?></a><?php else: ?><?= h($x['url']) ?><?php endif; ?></td><td class="muted nowrap"><?= fmt_dt($x['created_at']) ?></td></tr>
        <?php endforeach; ?>
    </table></div>
</div>
<?php endif; ?>
<?php layout_footer();

/* --------------------------------------------------------- formulário */
function rule_form(?array $r, ?int $siteId = null): void
{
    $v = static fn(string $k, string $d = '') => h($r[$k] ?? $d);
    $lines = static fn(?string $j) => h(implode("\n", jdec($j)));
    $codes = static fn(?string $j) => h(implode(', ', jdec($j)));
    $isEdit = $r !== null && !empty($r['id']);
    $action = $siteId === null ? 'new' : ($isEdit ? 'rule_edit' : 'rule_add');
    ?>
    <form method="post" class="panel">
        <?= csrf_field() ?>
        <?php if ($action !== 'new'): ?><input type="hidden" name="action" value="<?= $action ?>"><?php endif; ?>
        <?php if ($isEdit): ?><input type="hidden" name="rule_id" value="<?= (int)$r['id'] ?>"><?php endif; ?>
        <p class="hint" style="margin-top:0">Use <code>{u}</code> no sítio do username. Exemplo: <code>https://exemplo.pt/perfil/{u}</code></p>
        <div class="grid g2">
            <div>
                <div class="field"><label>Nome</label><input type="text" name="name" value="<?= $v('name') ?>" placeholder="ex.: Fórum Exemplo"></div>
                <div class="field"><label>URL do perfil *</label><input type="text" name="url_profile" value="<?= $v('url_profile') ?>" required placeholder="https://exemplo.pt/u/{u}"><small>É o link mostrado nos resultados.</small></div>
                <div class="field"><label>URL a consultar (opcional)</label><input type="text" name="url_probe" value="<?= $v('url_probe') ?>" placeholder="https://exemplo.pt/api/users/{u}"><small>Se a verificação for feita noutro endereço (ex.: API).</small></div>
                <div class="row">
                    <div class="field"><label>Método</label><select name="method"><?php foreach (['GET', 'POST', 'HEAD'] as $m): ?><option <?= ($r['method'] ?? 'GET') === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label>Âmbito</label><select name="tier"><?php foreach ([1 => 'Rápido', 2 => 'Normal', 3 => 'Completo'] as $k => $l): ?><option value="<?= $k ?>" <?= (int)($r['tier'] ?? 1) === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="field" style="margin-top:16px"><label>Corpo do pedido (POST)</label><textarea name="payload" placeholder='{"username":"{u}"}'><?= $v('payload') ?></textarea></div>
                <div class="field"><label>Cabeçalhos (JSON)</label><textarea name="headers" placeholder='{"Accept":"application/json"}'><?= $v('headers') ?></textarea></div>
                <div class="field"><label>Categorias (separadas por vírgula)</label><input type="text" name="tags" value="<?= h(implode(', ', jdec($r['tags'] ?? null))) ?>" placeholder="social, pt"></div>
            </div>
            <div>
                <div class="field"><label>Modo de verificação</label>
                    <select name="mode">
                        <?php foreach (['status' => 'status — HTTP 2xx = existe', 'message' => 'message — procurar texto na página', 'redirect' => 'redirect — redireciona = não existe', 'wmn' => 'wmn — código + texto para cada caso'] as $k => $l): ?>
                            <option value="<?= $k ?>" <?= ($r['mode'] ?? 'status') === $k ? 'selected' : '' ?>><?= h($l) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="row">
                    <div class="field"><label>HTTP quando existe</label><input type="text" name="exists_codes" value="<?= $codes($r['exists_codes'] ?? null) ?>" placeholder="200"></div>
                    <div class="field"><label>HTTP quando não existe</label><input type="text" name="missing_codes" value="<?= $codes($r['missing_codes'] ?? null) ?>" placeholder="404"></div>
                </div>
                <div class="field" style="margin-top:16px"><label>Texto presente quando existe (um por linha)</label><textarea name="exists_strs"><?= $lines($r['exists_strs'] ?? null) ?></textarea><small>Pode usar {u}. Basta um dos textos.</small></div>
                <div class="field"><label>Texto presente quando NÃO existe (um por linha)</label><textarea name="missing_strs"><?= $lines($r['missing_strs'] ?? null) ?></textarea></div>
                <div class="field"><label>URL de destino quando não existe (modo redirect)</label><input type="text" name="missing_url" value="<?= $v('missing_url') ?>"></div>
                <div class="field"><label>Formato aceite (regex)</label><input type="text" name="regex_check" value="<?= $v('regex_check') ?>" placeholder="^[a-z0-9_]{3,30}$"></div>
                <div class="row">
                    <div class="field"><label>Username que existe *</label><input type="text" name="known_user" value="<?= $v('known_user') ?>" required><small>Usado no autoteste.</small></div>
                    <div class="field"><label>Username que não existe</label><input type="text" name="unknown_user" value="<?= $v('unknown_user') ?>" placeholder="(aleatório)"></div>
                </div>
                <div class="field" style="margin-top:16px"><label class="check"><input type="checkbox" name="nsfw" value="1" <?= !empty($r['nsfw']) ? 'checked' : '' ?>> Site para adultos</label></div>
                <div class="field"><label class="check"><input type="checkbox" name="ignore403" value="1" <?= !empty($r['ignore403']) ? 'checked' : '' ?>> Tratar HTTP 403 como resposta normal</label></div>
            </div>
        </div>
        <div class="actions">
            <button class="btn btn-primary"><?= $isEdit ? 'Guardar regra' : ($siteId === null ? 'Criar site' : 'Acrescentar regra') ?></button>
            <?php if ($isEdit): ?><a class="btn" href="site.php?id=<?= (int)$siteId ?>#rules">Cancelar</a><?php endif; ?>
        </div>
    </form>
    <?php
}
