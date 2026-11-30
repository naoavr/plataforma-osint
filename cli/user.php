<?php
/**
 * IDD Recon — gestão de utilizadores pela linha de comandos.
 *
 * Uso:
 *   php cli/user.php add <username> [admin|user]   # pede a password
 *   php cli/user.php passwd <username>              # muda a password
 *   php cli/user.php list
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../lib/bootstrap.php';

$cmd  = $argv[1] ?? '';
$user = $argv[2] ?? '';

function ask_pass(): string
{
    $env = getenv('IDDRECON_PASS');
    if ($env !== false && $env !== '') return $env;
    echo 'Password: ';
    system('stty -echo');
    $p1 = trim((string)fgets(STDIN));
    system('stty echo');
    echo "\nRepetir: ";
    system('stty -echo');
    $p2 = trim((string)fgets(STDIN));
    system('stty echo');
    echo "\n";
    if ($p1 !== $p2) { fwrite(STDERR, "As passwords não coincidem.\n"); exit(1); }
    if (strlen($p1) < 10) { fwrite(STDERR, "A password tem de ter pelo menos 10 caracteres.\n"); exit(1); }
    return $p1;
}

switch ($cmd) {
    case 'add':
        if (!preg_match('/^[a-z0-9._-]{3,40}$/i', $user)) { fwrite(STDERR, "Username inválido.\n"); exit(1); }
        if (q1('SELECT id FROM users WHERE username = ?', [$user])) { fwrite(STDERR, "Já existe.\n"); exit(1); }
        $role = ($argv[3] ?? 'admin') === 'user' ? 'user' : 'admin';
        $pass = ask_pass();
        q('INSERT INTO users (username, name, pass_hash, role, created_at) VALUES (?, ?, ?, ?, ?)', [
            $user, $user, password_hash($pass, PASSWORD_DEFAULT), $role, now(),
        ]);
        audit('user.add', "$user ($role) via CLI");
        echo "Utilizador $user ($role) criado.\n";
        break;
    case 'passwd':
        if (!q1('SELECT id FROM users WHERE username = ?', [$user])) { fwrite(STDERR, "Não existe.\n"); exit(1); }
        $pass = ask_pass();
        q('UPDATE users SET pass_hash = ? WHERE username = ?', [password_hash($pass, PASSWORD_DEFAULT), $user]);
        audit('user.passwd', "$user via CLI");
        echo "Password alterada.\n";
        break;
    case 'list':
        foreach (q('SELECT username, role, active, last_login FROM users ORDER BY username')->fetchAll() as $u) {
            printf("%-25s %-6s %s  último login: %s\n", $u['username'], $u['role'], $u['active'] ? 'ativo  ' : 'inativo', $u['last_login'] ?? '—');
        }
        break;
    default:
        echo "Uso: php cli/user.php add <username> [admin|user] | passwd <username> | list\n";
}
