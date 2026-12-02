<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

require_admin();

$fields = [
    'Pedidos' => [
        'concurrency'     => ['Pedidos em paralelo', 'number', 'Por pesquisa/autoteste. 30–60 é um bom valor numa VM pequena.'],
        'timeout'         => ['Timeout total (s)', 'number', 'Tempo máximo por pedido.'],
        'connect_timeout' => ['Timeout de ligação (s)', 'number', ''],
        'max_body_kb'     => ['Tamanho máximo lido por página (KB)', 'number', 'O resto da página é ignorado.'],
        'user_agent'      => ['User-Agent', 'text', ''],
        'proxy'           => ['Proxy de saída', 'text', 'Opcional. Ex.: http://10.0.0.5:3128 ou socks5h://utilizador:pass@host:1080'],
        'trusted_proxies' => ['Proxies de confiança (entrada)', 'text', 'IPs/CIDR separados por vírgula. Ex.: 127.0.0.1 para Cloudflare Tunnel (cloudflared na mesma VM). Com isto, o login e a auditoria usam o IP real (CF-Connecting-IP / X-Forwarded-For). Vazio = usar o IP da ligação.'],
    ],
    'Pesquisas' => [
        'cache_hours'     => ['Cache de resultados (horas)', 'number', 'Resultados conclusivos do mesmo username são reaproveitados. 0 = desligado.'],
        'scan_limit_hour' => ['Limite de pesquisas por hora (utilizadores)', 'number', '0 = sem limite. Os admins não têm limite.'],
        'retention_days'  => ['Apagar pesquisas sem caso ao fim de (dias)', 'number', 'As pesquisas associadas a um caso nunca são apagadas. 0 = nunca apagar. Corre com o autoteste diário.'],
        'audit_retention_days' => ['Apagar registos de auditoria ao fim de (dias)', 'number', '0 = nunca apagar.'],
    ],
    'Email' => [
        'python_bin'         => ['Python da venv (Holehe / user-scanner)', 'text', 'Por omissão: /opt/iddrecon-venv/bin/python'],
        'holehe_enabled'     => ['Usar o Holehe', 'bool', 'Sem releases desde 2022: vários módulos estão partidos. Os que falham ficam marcados no autoteste.'],
        'userscanner_enabled'=> ['Usar o user-scanner', 'bool', 'Motor mantido (MIT). Os módulos que podem enviar um aviso ao dono do email nunca correm.'],
        'holehe_timeout'     => ['Timeout por módulo (s)', 'number', 'O user-scanner usa no mínimo 12 s.'],
        'holehe_concurrency' => ['Módulos em paralelo', 'number', ''],
        'email_test_known'   => ['Emails de teste (autoteste positivo)', 'textarea', 'Até 5 emails seus, um por linha, com contas em vários serviços. O autoteste confirma que cada módulo ainda os encontra: sem isto, um módulo que diga sempre «não existe» parece saudável. Na base de dados fica só o hash.'],
        'hibp_api_key'       => ['Chave API do Have I Been Pwned', 'password', 'Opcional (paga). Sem chave, a verificação de fugas fica desligada.'],
        'email_autotest'     => ['Autotestar módulos de email no autoteste diário', 'bool', ''],
    ],
    'Autoteste' => [
        'autotest_enabled'      => ['Autoteste diário ativo', 'bool', 'Executado pelo timer iddrecon-autotest.timer.'],
        'autotest_tiers'        => ['Âmbito do autoteste', 'tier', 'Por omissão Rápido + Normal (~9 500 pedidos/dia). «Todos» faz ~35 000 pedidos/dia e pode prejudicar a reputação do IP.'],
        'autotest_auto_disable' => ['Desativar sites que falham', 'bool', ''],
        'autotest_fail_limit'   => ['Falhas seguidas até desativar', 'number', ''],
    ],
    'Imagens' => [
        'image_max_mb'        => ['Tamanho máximo por imagem (MB)', 'number', 'Até 20 MB (limite do servidor web).'],
        'image_share_minutes' => ['Duração do link público temporário (minutos)', 'number', 'Usado pelos motores de pesquisa inversa para irem buscar uma imagem carregada.'],
        'public_base_url'     => ['Endereço público da plataforma', 'text', 'Ex.: https://osint.naoavr.top — usado nos links temporários. Vazio = o endereço com que se acede.'],
        'tineye_api_key'      => ['Chave da API do TinEye', 'password', 'Opcional (paga). Guarda os resultados do TinEye na imagem.'],
        'avatars_auto'        => ['Comparar avatares automaticamente no fim de cada pesquisa de username', 'bool', 'Abre as páginas dos perfis encontrados e descarrega as fotos de perfil.'],
        'avatar_threshold'    => ['Tolerância na comparação de imagens (0–20)', 'number', 'Diferença máxima entre hashes (em 64 bits) para considerar que é a mesma imagem. 8 é um bom valor; mais alto = mais coincidências falsas.'],
    ],
    'Atualizações (GitHub)' => [
        'github_repo'  => ['Repositório', 'text', 'dono/repositório, ex.: naoavr/plataforma-osint'],
        'github_token' => ['Chave de acesso (token)', 'password', 'Só para repositórios privados. Fine-grained personal access token com acesso só a este repositório e permissão «Contents: Read-only».'],
    ],
    'Origens dos dados' => [
        'src_wmn'      => ['WhatsMyName (wmn-data.json)', 'text', ''],
        'src_sherlock' => ['Sherlock (data.json)', 'text', ''],
        'src_maigret'  => ['Maigret (data.json)', 'text', ''],
    ],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($fields as $group) {
        foreach ($group as $k => [$label, $type]) {
            $v = $type === 'bool' ? (post($k) === '1' ? '1' : '0') : post($k);
            if ($type === 'password' && $v === '') continue;            // vazio = manter
            if ($type === 'password' && $v === '-') $v = '';            // "-" = apagar
            if ($type === 'number') $v = (string)max(0, (int)$v);
            if ($k === 'concurrency') $v = (string)max(1, min(200, (int)$v));
            if ($k === 'image_max_mb') $v = (string)max(1, min(20, (int)$v));
            if ($k === 'avatar_threshold') $v = (string)max(0, min(20, (int)$v));
            if ($k === 'image_share_minutes') $v = (string)max(5, min(1440, (int)$v));
            if ($k === 'public_base_url' && $v !== '' && !preg_match('~^https?://[^/\s]+$~', rtrim($v, '/'))) { flash("$label: use só o endereço, ex.: https://osint.exemplo.pt", 'err'); continue; }
            if (str_starts_with($k, 'src_') && $v !== '' && !preg_match('~^https://~', $v)) { flash("$label: tem de ser um URL https://", 'err'); continue; }
            if ($k === 'github_repo' && $v !== '' && !preg_match('~^[\w.-]+/[\w.-]+$~', $v)) { flash("$label: use o formato dono/repositório", 'err'); continue; }
            if ($k === 'email_test_known') {
                $list = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $v))));
                $bad = array_filter($list, static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) === false);
                if ($bad) { flash("$label: email inválido (" . (implode(', ', $bad)) . ')', 'err'); continue; }
                if (count($list) > 5) { flash("$label: no máximo 5 emails", 'err'); continue; }
                $v = strtolower(implode("\n", $list));
            }
            if ($k === 'python_bin' && $v !== '' && !preg_match('~^/[\w./-]+$~', $v)) { flash("$label: caminho inválido", 'err'); continue; }
            if ($k === 'trusted_proxies' && $v !== '') {
                $okList = true;
                foreach (array_map('trim', explode(',', $v)) as $net) {
                    [$b, $m] = array_pad(explode('/', $net, 2), 2, null);
                    if (!filter_var($b, FILTER_VALIDATE_IP) || ($m !== null && !ctype_digit($m))) $okList = false;
                }
                if (!$okList) { flash("$label: lista inválida (use IPs ou CIDR separados por vírgula)", 'err'); continue; }
            }
            setting_set($k, $v);
        }
    }
    audit('settings.save');
    flash('Definições guardadas.');
    redirect('settings.php');
}

layout_header('Definições', 'settings');
?>
<div class="pagehead"><div><h1>Definições</h1></div></div>
<form method="post">
    <?= csrf_field() ?>
    <div class="grid g2">
    <?php foreach ($fields as $group => $items): ?>
        <div class="panel">
            <h2><?= h($group) ?></h2>
            <?php foreach ($items as $k => [$label, $type, $hint]): $val = setting($k); ?>
            <div class="field">
                <?php if ($type === 'bool'): ?>
                    <label class="check"><input type="checkbox" name="<?= $k ?>" value="1" <?= $val === '1' ? 'checked' : '' ?>> <?= h($label) ?></label>
                <?php elseif ($type === 'tier'): ?>
                    <label for="<?= $k ?>"><?= h($label) ?></label>
                    <select name="<?= $k ?>" id="<?= $k ?>">
                        <?php foreach (['1' => 'Só Rápido', '2' => 'Rápido + Normal', '3' => 'Todos (inclui fóruns)'] as $tv => $tl): ?>
                            <option value="<?= $tv ?>" <?= ($val ?: '2') === $tv ? 'selected' : '' ?>><?= $tl ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <label for="<?= $k ?>"><?= h($label) ?></label>
                    <?php if ($type === 'textarea'): ?>
                    <textarea name="<?= $k ?>" id="<?= $k ?>" rows="4" autocomplete="off" spellcheck="false"><?= h($val) ?></textarea>
                    <?php elseif ($type === 'password'): ?>
                    <input type="password" name="<?= $k ?>" id="<?= $k ?>" value="" placeholder="<?= $val !== '' ? '•••••• (definida — deixe vazio para manter, «-» para apagar)' : '(não definida)' ?>" autocomplete="off">
                    <?php else: ?>
                    <input type="<?= $type ?>" name="<?= $k ?>" id="<?= $k ?>" value="<?= h($val) ?>">
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($hint): ?><small><?= h($hint) ?></small><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
    </div>
    <button class="btn btn-primary">Guardar definições</button>
</form>
<?php layout_footer();
