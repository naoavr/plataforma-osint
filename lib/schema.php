<?php
/**
 * IDD Recon — schema SQLite e migrações
 */
declare(strict_types=1);

const SCHEMA_VERSION = 5;

function schema_migrate(PDO $pdo): void
{
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($v >= SCHEMA_VERSION) return;

    $pdo->beginTransaction();
    try {
        if ($v < 1) {
            $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS settings (
    k TEXT PRIMARY KEY,
    v TEXT
);

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
    name TEXT NOT NULL DEFAULT '',
    pass_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'user',
    active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    last_login TEXT
);

CREATE TABLE IF NOT EXISTS audit (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    action TEXT NOT NULL,
    detail TEXT,
    ip TEXT,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit(created_at);

CREATE TABLE IF NOT EXISTS cases (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    description TEXT,
    created_by INTEGER,
    created_at TEXT NOT NULL,
    archived INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS sites (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    host TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    profile_url TEXT,
    tags TEXT,
    rank INTEGER,
    nsfw INTEGER NOT NULL DEFAULT 0,
    tier INTEGER NOT NULL DEFAULT 3,
    enabled INTEGER NOT NULL DEFAULT 1,
    pinned_rule_id INTEGER,
    active_rule_id INTEGER,
    health TEXT NOT NULL DEFAULT 'untested',
    fail_streak INTEGER NOT NULL DEFAULT 0,
    auto_disabled INTEGER NOT NULL DEFAULT 0,
    last_test_at TEXT,
    notes TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_sites_tier ON sites(tier, enabled);

CREATE TABLE IF NOT EXISTS rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE,
    source TEXT NOT NULL,
    source_key TEXT NOT NULL,
    name TEXT NOT NULL DEFAULT '',
    tags TEXT,
    rank INTEGER,
    nsfw INTEGER NOT NULL DEFAULT 0,
    tier INTEGER NOT NULL DEFAULT 3,
    url_profile TEXT NOT NULL,
    url_probe TEXT,
    method TEXT NOT NULL DEFAULT 'GET',
    payload TEXT,
    headers TEXT,
    mode TEXT NOT NULL,
    exists_codes TEXT,
    missing_codes TEXT,
    exists_strs TEXT,
    missing_strs TEXT,
    error_strs TEXT,
    missing_url TEXT,
    regex_check TEXT,
    strip_chars TEXT,
    ignore403 INTEGER NOT NULL DEFAULT 0,
    known_user TEXT,
    unknown_user TEXT,
    src_disabled INTEGER NOT NULL DEFAULT 0,
    removed INTEGER NOT NULL DEFAULT 0,
    test_ok INTEGER,
    test_detail TEXT,
    tested_at TEXT,
    updated_at TEXT NOT NULL,
    UNIQUE(source, source_key)
);
CREATE INDEX IF NOT EXISTS idx_rules_site ON rules(site_id);

CREATE TABLE IF NOT EXISTS scans (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    case_id INTEGER REFERENCES cases(id) ON DELETE SET NULL,
    user_id INTEGER,
    query TEXT NOT NULL,
    type TEXT NOT NULL DEFAULT 'username',
    profile TEXT NOT NULL DEFAULT 'quick',
    options TEXT,
    status TEXT NOT NULL DEFAULT 'queued',
    total INTEGER NOT NULL DEFAULT 0,
    done_count INTEGER NOT NULL DEFAULT 0,
    found_count INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    started_at TEXT,
    finished_at TEXT,
    error TEXT
);
CREATE INDEX IF NOT EXISTS idx_scans_query ON scans(query);

CREATE TABLE IF NOT EXISTS results (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scan_id INTEGER NOT NULL REFERENCES scans(id) ON DELETE CASCADE,
    site_id INTEGER,
    rule_id INTEGER,
    status TEXT NOT NULL,
    http_code INTEGER,
    url TEXT,
    detail TEXT,
    ms INTEGER,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_results_scan ON results(scan_id, status);

CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL,
    payload TEXT,
    status TEXT NOT NULL DEFAULT 'queued',
    progress TEXT,
    message TEXT,
    created_by INTEGER,
    created_at TEXT NOT NULL,
    started_at TEXT,
    finished_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_jobs_status ON jobs(status, id);
SQL);
        }
        if ($v < 2) {
            // v1.1.0 — pesquisa por email (Holehe + verificações nativas)
            $pdo->exec('ALTER TABLE results ADD COLUMN name TEXT');
            $pdo->exec('ALTER TABLE results ADD COLUMN category TEXT');
            $pdo->exec('ALTER TABLE results ADD COLUMN extra TEXT');
            $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS email_modules (
    name TEXT PRIMARY KEY,
    domain TEXT,
    category TEXT,
    method TEXT,
    source TEXT NOT NULL DEFAULT 'holehe',
    enabled INTEGER NOT NULL DEFAULT 1,
    health TEXT NOT NULL DEFAULT 'untested',
    detail TEXT,
    fail_streak INTEGER NOT NULL DEFAULT 0,
    auto_disabled INTEGER NOT NULL DEFAULT 0,
    last_test_at TEXT,
    removed INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT
);
SQL);
        }
        if ($v < 3) {
            // v1.1.1 — dono do trabalho (vários workers), pesquisa aproximada, Gravatar duplicado
            $pdo->exec('ALTER TABLE jobs ADD COLUMN worker TEXT');
            $pdo->exec('ALTER TABLE rules ADD COLUMN fuzzy INTEGER NOT NULL DEFAULT 0');
            $pdo->exec("UPDATE email_modules SET enabled = 0, detail = 'Desativado: duplicado do módulo nativo Gravatar' WHERE name = 'gravatar' AND source = 'holehe'");
        }
        if ($v < 4) {
            // v1.3.0 — módulo de imagens (pesquisa inversa, metadados) e comparação de avatares
            $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS images (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    case_id INTEGER REFERENCES cases(id) ON DELETE SET NULL,
    user_id INTEGER,
    filename TEXT,
    source_url TEXT,
    file TEXT NOT NULL,
    sha256 TEXT NOT NULL,
    mime TEXT,
    size INTEGER,
    width INTEGER,
    height INTEGER,
    phash TEXT,
    dhash TEXT,
    meta TEXT,
    flags TEXT,
    gps_lat REAL,
    gps_lon REAL,
    share_token TEXT,
    share_expires TEXT,
    tineye TEXT,
    tineye_at TEXT,
    notes TEXT,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_images_case ON images(case_id);
CREATE INDEX IF NOT EXISTS idx_images_token ON images(share_token);

CREATE TABLE IF NOT EXISTS avatars (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scan_id INTEGER NOT NULL REFERENCES scans(id) ON DELETE CASCADE,
    result_id INTEGER,
    site_id INTEGER,
    page_url TEXT,
    image_url TEXT,
    file TEXT,
    sha256 TEXT,
    phash TEXT,
    dhash TEXT,
    width INTEGER,
    height INTEGER,
    generic INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL,
    detail TEXT,
    cluster INTEGER,
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_avatars_scan ON avatars(scan_id);
CREATE INDEX IF NOT EXISTS idx_avatars_site ON avatars(site_id);
SQL);
            $pdo->exec('ALTER TABLE scans ADD COLUMN avatars_status TEXT');
            $pdo->exec('ALTER TABLE scans ADD COLUMN avatars_at TEXT');
        }
        if ($v < 5) {
            // v1.4.0 — segundo motor de email (user-scanner) e autoteste positivo com contas de teste
            $pdo->exec('ALTER TABLE email_modules ADD COLUMN label TEXT');
            $pdo->exec('ALTER TABLE email_modules ADD COLUMN expected INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE email_modules ADD COLUMN last_positive_at TEXT');
            $pdo->exec('ALTER TABLE email_modules ADD COLUMN positive_detail TEXT');
            $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS email_known_hits (
    module TEXT NOT NULL,
    email_hash TEXT NOT NULL,
    first_found TEXT,
    last_found TEXT,
    miss_streak INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (module, email_hash)
);
SQL);
            // «OK» antigo só provava a ausência de falsos positivos: passa a «Sem confirmação» até haver contas de teste
            $pdo->exec("UPDATE email_modules SET health = 'unconfirmed', detail = 'Sem falsos positivos; falta confirmar com contas de teste' WHERE health = 'ok' AND source <> 'native'");
        }
        $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
