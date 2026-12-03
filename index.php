<?php
// Einsatzplan Veranstaltungen 2027 – mit Benutzerverwaltung
// Aufbau analog zu ../Terminplanung/index.php (Sessions, Rollen admin/user, must_change).
//
// Rollen:
//   admin – alle Felder bearbeiten, Benutzer verwalten
//   user  – leere Felder füllen (bestehende Einträge bleiben unverändert)

// Dateien liegen ein Verzeichnis über diesem (relativ zu index.php, nicht zum Arbeitsverzeichnis von PHP).
// Per Umgebungsvariable überschreibbar, z. B. für Tests.
define('DATA_FILE',  getenv('DIENSTPLAN_DATA')  ?: __DIR__ . '/../dienstplan2027_data.json');
define('USERS_FILE', getenv('DIENSTPLAN_USERS') ?: __DIR__ . '/../users.json');

const COLS    = 3;
const MAX_LEN = 100;
const MIN_PW  = 6;
// Struktur des Plans – muss zu SHEETS im Skript weiter unten passen.
// rows = Zeilenanzahl (flach), locked = [Zeile, Spalte] für graue/feste Felder
const PLAN = [
    'prunk'    => ['rows' => 24, 'locked' => [[22, 0], [22, 1], [22, 2]]],          // Austräger = fest
    'fasching' => ['rows' => 21, 'locked' => [[1, 0], [1, 2], [2, 0], [2, 2], [3, 0], [3, 2],
                                               [7, 0], [7, 2],
                                               [13, 2], [14, 2],                                        // Getränke (letzte 2): Umzug
                                               [15, 1], [15, 2], [16, 1], [16, 2], [17, 1], [17, 2],   // Kuchen
                                               [18, 1], [18, 2],
                                               [19, 0], [19, 2]]],                                      // Springer
];
// gültiger bcrypt-Hash eines zufälligen Passworts: gleicht die Antwortzeit bei unbekanntem Benutzer an
const DUMMY_HASH = '$2y$10$r5JpnoO2Xr/5uH40AzdDQ.QZCdy9mSWIsWyGxuUEuSxeAeCAaJEdC';

session_name('dienstplan_sid'); // eigener Name, damit sich Apps auf demselben Host nicht in die Quere kommen
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

set_exception_handler(function (Throwable $e) {
    error_log('Dienstplan: ' . $e->getMessage());
    if (!headers_sent()) http_response_code(500);
    echo 'Interner Fehler. ' . htmlspecialchars($e->getMessage());
    exit;
});

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// ── User store ────────────────────────────────────────────────────────────────

function users_encode(array $users): string {
    return json_encode(array_values($users), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}

function users_read(): array {
    if (!file_exists(USERS_FILE)) {
        // Erststart: Standard-Admin, Passwort muss beim ersten Login geändert werden
        $default = [[
            'username'    => 'admin',
            'password'    => password_hash('admin', PASSWORD_DEFAULT),
            'role'        => 'admin',
            'must_change' => true,
        ]];
        if (file_put_contents(USERS_FILE, users_encode($default), LOCK_EX) === false) {
            throw new RuntimeException('Benutzerdatei kann nicht angelegt werden: ' . USERS_FILE);
        }
        return $default;
    }
    return json_decode(file_get_contents(USERS_FILE), true) ?? [];
}

// Lesen–Ändern–Schreiben unter Dateisperre. $fn(array &$users) liefert beliebigen Rückgabewert.
function users_modify(callable $fn) {
    users_read(); // legt die Datei bei Bedarf an
    $fp = fopen(USERS_FILE, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) throw new RuntimeException('Benutzerdatei nicht beschreibbar: ' . USERS_FILE);
    $users = json_decode(stream_get_contents($fp), true) ?? [];
    $res   = $fn($users);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, users_encode($users));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $res;
}

function user_find(string $username): ?array {
    foreach (users_read() as $u) {
        if ($u['username'] === $username) return $u;
    }
    return null;
}

function user_update(string $username, array $fields): void {
    users_modify(function (array &$users) use ($username, $fields) {
        foreach ($users as &$u) {
            if ($u['username'] === $username) { $u = array_merge($u, $fields); break; }
        }
    });
}

// ── Auth helpers ──────────────────────────────────────────────────────────────

// Aktueller Benutzer – bei jeder Anfrage gegen die Benutzerdatei geprüft,
// damit gelöschte Konten und geänderte Rollen sofort wirken.
function current_user(): ?array {
    static $cache = false;
    if ($cache !== false) return $cache;
    $u = isset($_SESSION['username']) ? user_find($_SESSION['username']) : null;
    if (!$u) unset($_SESSION['username']);
    return $cache = $u;
}

function is_logged_in(): bool { return current_user() !== null; }
function is_admin(): bool     { return (current_user()['role'] ?? '') === 'admin'; }

function json_fail(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function require_login(bool $json = false): void {
    $u = current_user();
    if (!$u) {
        if ($json) json_fail(401, 'Nicht angemeldet.');
        header('Location: ?action=login'); exit;
    }
    $action = $_GET['action'] ?? '';
    if (!empty($u['must_change']) && $action !== 'change_password' && $action !== 'logout') {
        if ($json) json_fail(403, 'Bitte zuerst ein persönliches Passwort vergeben.');
        header('Location: ?action=change_password'); exit;
    }
}

function require_admin(bool $json = false): void {
    require_login($json);
    if (!is_admin()) {
        if ($json) json_fail(403, 'Zugriff verweigert.');
        http_response_code(403); echo 'Zugriff verweigert.'; exit;
    }
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_check(bool $json = false): void {
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        if ($json) json_fail(403, 'Ungültiges Sicherheitstoken – bitte Seite neu laden.');
        http_response_code(403); echo 'Ungültiges Sicherheitstoken – bitte Seite neu laden.'; exit;
    }
}

function lc(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s); }

function valid_username(string $n): bool {
    return (bool)preg_match('/^[\p{L}\p{N}._@ -]{1,50}$/u', $n);
}

// ── Plan data ─────────────────────────────────────────────────────────────────

function plan_locked(string $sheet, int $ri, int $ci): bool {
    foreach (PLAN[$sheet]['locked'] as [$lr, $lc]) {
        if ($lr === $ri && $lc === $ci) return true;
    }
    return false;
}

// Eingehende Daten auf die bekannte Struktur zuschneiden und bereinigen
function plan_normalize($data): array {
    $out = [];
    foreach (PLAN as $id => $def) {
        for ($ri = 0; $ri < $def['rows']; $ri++) {
            for ($ci = 0; $ci < COLS; $ci++) {
                $v = is_array($data) ? ($data[$id][$ri][$ci] ?? '') : '';
                $v = is_string($v) ? trim($v) : '';
                if (plan_locked($id, $ri, $ci)) $v = '';
                $out[$id][$ri][$ci] = function_exists('mb_substr')
                    ? mb_substr($v, 0, MAX_LEN)
                    : (preg_match('/^.{0,' . MAX_LEN . '}/su', $v, $m) ? $m[0] : '');
            }
        }
    }
    return $out;
}

function plan_load(): array {
    $raw = file_exists(DATA_FILE) ? json_decode(file_get_contents(DATA_FILE), true) : null;
    return plan_normalize($raw);
}

// ── Routing ───────────────────────────────────────────────────────────────────

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

if ($action === 'login') {
    if (is_logged_in()) { header('Location: ?'); exit; }
    if ($method === 'POST') {
        csrf_check();
        $username = trim($_POST['username'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $user = user_find($username);
        $ok   = password_verify($password, $user['password'] ?? DUMMY_HASH) && $user;
        if ($ok) {
            session_regenerate_id(true);
            $_SESSION['username'] = $user['username'];
            header('Location: ' . (!empty($user['must_change']) ? '?action=change_password' : '?'));
            exit;
        }
        usleep(500000); // Durchprobieren bremsen
        $login_error = 'Benutzername oder Passwort falsch.';
    }
    render_login($login_error ?? null);
    exit;
}

if ($action === 'logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: ?action=login');
    exit;
}

if ($action === 'change_password') {
    if (!is_logged_in()) { header('Location: ?action=login'); exit; }
    $cp_error = null;
    if ($method === 'POST') {
        csrf_check();
        $me   = current_user();
        $cur  = (string)($_POST['current'] ?? '');
        $new1 = (string)($_POST['password1'] ?? '');
        $new2 = (string)($_POST['password2'] ?? '');
        if (empty($me['must_change']) && !password_verify($cur, $me['password'])) {
            usleep(500000);
            $cp_error = 'Das aktuelle Passwort ist falsch.';
        } elseif (strlen($new1) < MIN_PW) {
            $cp_error = 'Das Passwort muss mindestens ' . MIN_PW . ' Zeichen lang sein.';
        } elseif ($new1 !== $new2) {
            $cp_error = 'Die Passwörter stimmen nicht überein.';
        } else {
            user_update($me['username'], [
                'password'    => password_hash($new1, PASSWORD_DEFAULT),
                'must_change' => false,
            ]);
            session_regenerate_id(true);
            header('Location: ?');
            exit;
        }
    }
    render_change_password($cp_error);
    exit;
}

if ($action === 'data') {
    require_login(true);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(plan_load(), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'save' && $method === 'POST') {
    require_login(true);
    csrf_check(true);
    $incoming = json_decode(file_get_contents('php://input'), true);
    if (!is_array($incoming)) json_fail(400, 'Ungültige Daten.');
    $incoming = plan_normalize($incoming);
    $admin    = is_admin();

    // Lesen + Schreiben unter Sperre, damit gleichzeitige Eingaben sich nicht überschreiben
    $fp = fopen(DATA_FILE, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) json_fail(500, 'Datendatei nicht beschreibbar.');
    $raw     = stream_get_contents($fp);
    $current = plan_normalize($raw ? json_decode($raw, true) : null);

    if ($admin) {
        $result = $incoming;
    } else {
        // Benutzer: nur leere Felder füllen, nichts ändern oder löschen
        $result = $current;
        foreach (PLAN as $id => $def) {
            for ($ri = 0; $ri < $def['rows']; $ri++) {
                for ($ci = 0; $ci < COLS; $ci++) {
                    if ($result[$id][$ri][$ci] === '' && $incoming[$id][$ri][$ci] !== '') {
                        $result[$id][$ri][$ci] = $incoming[$id][$ri][$ci];
                    }
                }
            }
        }
    }

    ftruncate($fp, 0);
    rewind($fp);
    $ok = fwrite($fp, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    if (!$ok) json_fail(500, 'Speichern fehlgeschlagen.');

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'state' => $result], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'users') {
    require_admin();
    render_users();
    exit;
}

if ($action === 'add_user' && $method === 'POST') {
    require_admin();
    csrf_check();
    $newname = trim($_POST['username'] ?? '');
    $newpass = (string)($_POST['password'] ?? '');
    $newrole = in_array($_POST['role'] ?? '', ['admin', 'user'], true) ? $_POST['role'] : 'user';
    $msg = '';
    if ($newname === '' || $newpass === '') {
        $msg = 'Benutzername und Passwort dürfen nicht leer sein.';
    } elseif (!valid_username($newname)) {
        $msg = 'Benutzername: 1–50 Zeichen, erlaubt sind Buchstaben, Ziffern und . _ - @ Leerzeichen.';
    } elseif (strlen($newpass) < MIN_PW) {
        $msg = 'Das Passwort muss mindestens ' . MIN_PW . ' Zeichen lang sein.';
    } else {
        $hash = password_hash($newpass, PASSWORD_DEFAULT);
        $dup  = users_modify(function (array &$users) use ($newname, $newrole, $hash) {
            foreach ($users as $u) {
                if (lc($u['username']) === lc($newname)) return true;
            }
            $users[] = ['username' => $newname, 'password' => $hash, 'role' => $newrole, 'must_change' => true];
            return false;
        });
        if (!$dup) { header('Location: ?action=users'); exit; }
        $msg = 'Benutzername bereits vergeben.';
    }
    render_users($msg);
    exit;
}

if ($action === 'delete_user' && $method === 'POST') {
    require_admin();
    csrf_check();
    $delname = (string)($_POST['username'] ?? '');
    if ($delname === current_user()['username']) {
        render_users('Du kannst dein eigenes Konto nicht löschen.');
        exit;
    }
    users_modify(function (array &$users) use ($delname) {
        $users = array_filter($users, fn($u) => $u['username'] !== $delname);
    });
    header('Location: ?action=users');
    exit;
}

if ($action === 'reset_password' && $method === 'POST') {
    require_admin();
    csrf_check();
    $target  = (string)($_POST['username'] ?? '');
    $newpass = (string)($_POST['password'] ?? '');
    if ($target === '' || $newpass === '') {
        render_users('Benutzername und Passwort dürfen nicht leer sein.');
        exit;
    }
    if (strlen($newpass) < MIN_PW) {
        render_users('Das Passwort muss mindestens ' . MIN_PW . ' Zeichen lang sein.');
        exit;
    }
    if (!user_find($target)) {
        render_users('Benutzer nicht gefunden.');
        exit;
    }
    user_update($target, [
        'password'    => password_hash($newpass, PASSWORD_DEFAULT),
        'must_change' => true,
    ]);
    header('Location: ?action=users');
    exit;
}

// Default: Einsatzplan
require_login();
render_sheet();
exit;

// ── Layout ────────────────────────────────────────────────────────────────────

function html_head(string $title, string $bodyClass = ''): void { ?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($title) ?></title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: Arial, sans-serif; font-size: 13px; background: #eef0f4; }

  /* ── Header ── */
  header {
    background: #1a3a5c; color: white;
    padding: 10px 20px; display: flex; align-items: center;
    justify-content: space-between; gap: 12px; flex-wrap: wrap;
  }
  header h1 { font-size: 15px; font-weight: bold; }
  .header-right { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
  .counter {
    display: flex; align-items: center; gap: 5px;
    background: rgba(255,255,255,0.15); border-radius: 6px; padding: 4px 10px;
  }
  .counter .num { font-weight: bold; font-size: 15px; }

  .btn-ghost {
    padding: 5px 14px; border-radius: 6px; border: none; cursor: pointer;
    font-size: 12px; font-weight: bold; font-family: inherit;
    background: rgba(255,255,255,0.2); color: white; text-decoration: none; display: inline-block;
  }
  .btn-ghost:hover { background: rgba(255,255,255,0.3); }
  .header-user { font-size: 12px; opacity: .85; }
  .role-badge {
    font-size: 11px; font-weight: bold; color: #ffa726;
    background: rgba(255,166,38,0.15); border-radius: 4px; padding: 3px 8px;
  }
  .alert {
    background: #fff3e0; border-left: 4px solid #e65100; color: #5d4037;
    padding: 8px 20px; font-size: 12px; font-weight: bold;
  }
  .muted { color: #777; font-weight: 400; font-size: 12px; }

  /* ── Login / Passwort-Karte ── */
  .card-wrap { display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 16px; }
  .card {
    background: #fff; border-radius: 10px; padding: 32px 36px;
    box-shadow: 0 2px 12px rgba(0,0,0,.14); width: 100%; max-width: 380px;
  }
  .card h2 { font-size: 17px; color: #1a3a5c; margin-bottom: 6px; }
  .card .subtitle { font-size: 13px; color: #888; margin-bottom: 20px; }
  .form-group { margin-bottom: 14px; }
  .form-group label { display: block; font-size: 12px; margin-bottom: 4px; font-weight: bold; color: #444; }
  .form-group input, .form-group select {
    width: 100%; padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px;
    font-size: 14px; font-family: inherit; background: #fff;
  }
  .form-group input:focus, .form-group select:focus { outline: none; border-color: #1565c0; }
  .error-msg { color: #c62828; font-size: 13px; margin-bottom: 14px; }
  .btn, .btn-outline, .btn-danger {
    padding: 7px 16px; border-radius: 6px; border: none; cursor: pointer;
    font-size: 13px; font-weight: bold; font-family: inherit;
  }
  .btn-primary { background: #1565c0; color: white; }
  .btn-outline { background: #fff; color: #1565c0; border: 1px solid #1565c0; padding: 4px 10px; font-size: 12px; }
  .btn-danger  { background: #c62828; color: white; padding: 5px 10px; font-size: 12px; }
  .btn:hover, .btn-outline:hover, .btn-danger:hover { filter: brightness(0.9); }

  /* ── Benutzerverwaltung ── */
  .page-content { padding: 20px; max-width: 820px; }
  .page-content h2 { font-size: 17px; color: #1a3a5c; margin-bottom: 14px; }
  .page-content h3 { font-size: 14px; color: #1a3a5c; margin-bottom: 12px; }
  table.user-table { min-width: 0; margin-bottom: 28px; }
  table.user-table th { background: #1a3a5c; color: #fff; padding: 8px 12px; text-align: left; font-size: 12px; }
  table.user-table td { padding: 8px 12px; text-align: left; font-size: 13px; }
  table.user-table td.actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; border: none; }
  .inline-form { display: flex; gap: 4px; align-items: center; }
  .small-input { padding: 4px 6px; border: 1px solid #ccc; border-radius: 4px; font-size: 12px; width: 140px; }
  .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: bold; }
  .badge-admin   { background: #e3ebf6; color: #1a3a5c; }
  .badge-user    { background: #f0f0f0; color: #555; }
  .badge-pending { background: #fff3e0; color: #e65100; }
  .add-box { background: #fff; border-radius: 8px; padding: 18px 22px; box-shadow: 0 1px 4px rgba(0,0,0,.12); }
  .form-row { display: flex; gap: 10px; flex-wrap: wrap; }
  .form-row .form-group { flex: 1; min-width: 120px; }

  /* ── Tabs ── */
  .tabs {
    display: flex; padding: 0 20px; flex-wrap: wrap;
    background: #1a3a5c; border-bottom: 3px solid #eef0f4;
  }
  .tab {
    padding: 8px 22px; cursor: pointer; border-radius: 8px 8px 0 0;
    background: rgba(255,255,255,0.1); color: rgba(255,255,255,0.65);
    font-size: 13px; font-weight: bold; border: none; margin-right: 4px; transition: 0.15s;
  }
  .tab.active { background: #eef0f4; color: #1a3a5c; }
  .tab:hover:not(.active) { background: rgba(255,255,255,0.2); color: white; }

  /* ── Sheets ── */
  .sheet { display: none; padding: 16px 20px; }
  .sheet.active { display: block; }

  .btn-row {
    display: flex; gap: 8px; margin-bottom: 12px; flex-wrap: wrap; align-items: center;
  }
  .admin-only { display: none !important; }
  body.admin .admin-only { display: inline-flex !important; }

  button.action {
    padding: 6px 14px; border-radius: 6px; border: none; cursor: pointer;
    font-size: 13px; font-weight: bold; transition: 0.12s; display: inline-flex;
    align-items: center;
  }
  button.action:hover { filter: brightness(0.88); }
  .btn-save  { background: #1565c0; color: white; }
  .btn-reset { background: #c62828; color: white; }
  .btn-print { background: #2e7d32; color: white; }
  .hint { font-size: 11px; color: #777; }

  /* ── Table ── */
  .table-wrap { overflow-x: auto; }
  table {
    border-collapse: collapse; width: 100%; min-width: 560px;
    background: white; border-radius: 8px; overflow: hidden;
    box-shadow: 0 1px 4px rgba(0,0,0,0.12);
  }
  th, td { border: 1px solid #d0d0d0; padding: 5px 8px; text-align: center; vertical-align: middle; }
  th { background: #1a3a5c; color: white; font-size: 13px; }
  th.date { background: #2c5282; font-size: 12px; }

  /* Datenzeilen: Farbe pro Rolle (--bg), Kasten um zusammengehörige Zeilen */
  tbody td { border-color: rgba(0,0,0,0.12); }
  tr.row > td { background: var(--bg); }
  tr.row.gtop    > td { border-top-color: #000; }
  tr.row.gbottom > td { border-bottom-color: #000; }
  tr.row > td.lbl { border-left-color: #000; }
  tr.row > td:last-child { border-right-color: #000; }

  td.lbl {
    text-align: left; font-weight: 500;
    color: #222; padding-left: 10px; white-space: nowrap; min-width: 150px;
  }
  tr.info td { background: #f5f6f8; font-size: 12px; color: #555; font-style: italic; }
  tr.info td.lbl { font-style: normal; font-weight: bold; }
  td.fixed { color: #222; font-weight: bold; }

  /* Graue Felder: nicht bearbeitbar */
  tr.row > td.ro {
    background: #999;
    border-left-color: #000; border-right-color: #000;
    border-top-color: #999; border-bottom-color: #999;
  }
  tr.row.gtop    > td.ro { border-top-color: #000; }
  tr.row.gbottom > td.ro { border-bottom-color: #000; }

  td.cell { min-width: 140px; }
  .name-input {
    width: 100%; border: none; outline: none;
    background: transparent; color: #0d47a1;
    font-size: 13px; font-family: inherit;
    text-align: center; padding: 3px 0; cursor: text;
  }
  .name-input::placeholder { color: rgba(0,0,0,0.35); }
  tr.row > td.cell:focus-within { background: #fff; }
  td.cell.filled .name-input, .name-text { font-weight: bold; color: #0d47a1; }
  .name-text { min-height: 18px; padding: 3px 0; }

  @media print {
    header, .tabs, .btn-row, .alert { display: none !important; }
    .sheet { display: block !important; padding: 0; page-break-after: always; }
    body { background: white; }
    table { box-shadow: none; border-radius: 0; }
    th, th.date { background: #ddd !important; color: black !important; }
    tr.row > td, tr.row > td.ro, tr.info td {
      -webkit-print-color-adjust: exact; print-color-adjust: exact;
    }
  }
</style>
</head>
<body class="<?= h($bodyClass) ?>">
<?php }

function html_header(bool $counter = false): void {
    $me  = current_user();
    $cur = $_GET['action'] ?? '';
    ?>
<header>
  <h1>Einsatzplan Veranstaltungen 2027</h1>
  <div class="header-right">
    <?php if ($counter): ?>
      <div class="counter">Belegt <span class="num" id="cnt-filled">–</span> / <span class="num" id="cnt-total">–</span></div>
    <?php endif; ?>
    <?php if (is_admin()): ?><span class="role-badge">Admin</span><?php endif; ?>
    <span class="header-user"><?= h($me['username']) ?></span>
    <?php if (is_admin() && $cur !== 'users'): ?>
      <a class="btn-ghost" href="?action=users">Benutzerverwaltung</a>
    <?php endif; ?>
    <?php if ($cur === 'users' || $cur === 'change_password'): ?>
      <a class="btn-ghost" href="?">← Einsatzplan</a>
    <?php endif; ?>
    <?php if ($cur !== 'change_password'): ?>
      <a class="btn-ghost" href="?action=change_password">Passwort ändern</a>
    <?php endif; ?>
    <a class="btn-ghost" href="?action=logout">Abmelden</a>
  </div>
</header>
<?php }

function render_login(?string $error): void {
    html_head('Einsatzplan 2027 – Anmelden'); ?>
<div class="card-wrap">
  <div class="card">
    <h2>Einsatzplan Veranstaltungen 2027</h2>
    <p class="subtitle">Bitte anmelden</p>
    <?php if ($error): ?><p class="error-msg"><?= h($error) ?></p><?php endif; ?>
    <form method="post" action="?action=login">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <div class="form-group">
        <label for="username">Benutzername</label>
        <input type="text" id="username" name="username" autofocus autocomplete="username" required>
      </div>
      <div class="form-group">
        <label for="password">Passwort</label>
        <input type="password" id="password" name="password" autocomplete="current-password" required>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px">Anmelden</button>
    </form>
  </div>
</div>
</body></html>
<?php }

function render_change_password(?string $error): void {
    $forced = !empty(current_user()['must_change']);
    html_head('Einsatzplan 2027 – Passwort ändern');
    if (!$forced) html_header(); ?>
<div class="card-wrap" <?= $forced ? '' : 'style="min-height:70vh"' ?>>
  <div class="card">
    <h2>Passwort ändern</h2>
    <p class="subtitle">
      <?= $forced ? 'Bitte lege ein persönliches Passwort fest, bevor du fortfährst.' : 'Neues Passwort vergeben' ?>
    </p>
    <?php if ($error): ?><p class="error-msg"><?= h($error) ?></p><?php endif; ?>
    <form method="post" action="?action=change_password">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <?php if (!$forced): ?>
      <div class="form-group">
        <label for="cur">Aktuelles Passwort</label>
        <input type="password" id="cur" name="current" autofocus autocomplete="current-password" required>
      </div>
      <?php endif; ?>
      <div class="form-group">
        <label for="pw1">Neues Passwort <span class="muted">(mind. <?= MIN_PW ?> Zeichen)</span></label>
        <input type="password" id="pw1" name="password1" <?= $forced ? 'autofocus' : '' ?> autocomplete="new-password" required>
      </div>
      <div class="form-group">
        <label for="pw2">Passwort wiederholen</label>
        <input type="password" id="pw2" name="password2" autocomplete="new-password" required>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px">Speichern</button>
      <?php if ($forced): ?>
        <p style="text-align:center;margin-top:14px;font-size:12px"><a href="?action=logout">Abmelden</a></p>
      <?php endif; ?>
    </form>
  </div>
</div>
</body></html>
<?php }

function render_users(?string $msg = null): void {
    $users = users_read();
    $me    = current_user()['username'];
    html_head('Benutzerverwaltung – Einsatzplan 2027');
    html_header(); ?>
<div class="page-content">
  <h2>Benutzerverwaltung</h2>
  <?php if ($msg): ?><p class="error-msg" style="margin-bottom:12px"><?= h($msg) ?></p><?php endif; ?>

  <div class="table-wrap">
  <table class="user-table">
    <thead>
      <tr><th>Benutzername</th><th>Rolle</th><th>Status</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr>
        <td><?= h($u['username']) ?><?= $u['username'] === $me ? ' <span class="muted">(du)</span>' : '' ?></td>
        <td><span class="badge badge-<?= h($u['role']) ?>"><?= $u['role'] === 'admin' ? 'Admin' : 'Benutzer' ?></span></td>
        <td><?php if (!empty($u['must_change'])): ?><span class="badge badge-pending">Passwort ausstehend</span><?php endif; ?></td>
        <td class="actions">
          <form method="post" action="?action=reset_password" class="inline-form">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="username" value="<?= h($u['username']) ?>">
            <input type="password" name="password" placeholder="Neues Passwort" class="small-input"
                   autocomplete="new-password" required minlength="<?= MIN_PW ?>">
            <button type="submit" class="btn-outline">Setzen</button>
          </form>
          <?php if ($u['username'] !== $me): ?>
          <form method="post" action="?action=delete_user"
                onsubmit="return confirm('Benutzer «<?= h(addslashes($u['username'])) ?>» wirklich löschen?')">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="username" value="<?= h($u['username']) ?>">
            <button type="submit" class="btn-danger">Löschen</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <div class="add-box">
    <h3>Neuen Benutzer anlegen</h3>
    <form method="post" action="?action=add_user">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <div class="form-row">
        <div class="form-group">
          <label>Benutzername</label>
          <input type="text" name="username" required maxlength="50">
        </div>
        <div class="form-group">
          <label>Initiales Passwort</label>
          <input type="password" name="password" required minlength="<?= MIN_PW ?>" autocomplete="new-password">
        </div>
        <div class="form-group" style="flex:0;min-width:130px">
          <label>Rolle</label>
          <select name="role">
            <option value="user">Benutzer</option>
            <option value="admin">Admin</option>
          </select>
        </div>
      </div>
      <p class="muted" style="margin:6px 0 10px">
        Benutzer dürfen leere Felder im Plan füllen, Admins können alles ändern und Benutzer verwalten.
        Das Passwort muss beim ersten Login geändert werden.
      </p>
      <button type="submit" class="btn btn-primary">Anlegen</button>
    </form>
  </div>
</div>
</body></html>
<?php }

function render_sheet(): void {
    $admin = is_admin();
    html_head('Einsatzplan Veranstaltungen 2027', $admin ? 'admin' : '');
    html_header(true);
    if ($admin && array_filter(users_read(), fn($u) => !empty($u['must_change']))): ?>
  <div class="alert">Ein oder mehrere Benutzer haben noch kein persönliches Passwort gesetzt.</div>
<?php endif; ?>
<div class="tabs" id="tabs"></div>
<div id="sheets"></div>

<script>
const CSRF    = <?= json_encode(csrf_token()) ?>;
const isAdmin = <?= $admin ? 'true' : 'false' ?>;
// ── Data definition ──────────────────────────────────────────────────────────
// Zeile: l = Bezeichnung, n = Anzahl gleichnamiger Zeilen,
//        ro = Spaltenindizes, die schwarz/gesperrt sind,
//        fixed = fester Text pro Spalte (nicht editierbar)
// Zeilenfarben aus Dienstplan.ods
const PEACH = '#ffdbb6', BLUE = '#dee6ef', GREEN = '#afd095', LGREEN = '#dde8cb',
      LYELLOW = '#f6f9d4', YELLOW = '#fff5ce', CAKE = '#ffd8ce';

const SHEETS = [
  {
    id: 'prunk', tab: 'Prunksitzungen', title: 'Prunksitzungen',
    events: [
      { name: '1. Prunksitzung', date: '23.01.27', open: '17:00 Uhr' },
      { name: '2. Prunksitzung', date: '29.01.27', open: '17:00 Uhr' },
      { name: '3. Prunksitzung', date: '30.01.27', open: '17:00 Uhr' },
    ],
    rows: [
      { l: 'Hallenöffnung Dienst',  g: 'halle',  bg: PEACH },
      { l: 'Eingang',               g: 'eingang', bg: BLUE, n: 2 },
      { l: 'Küchenführung',         g: 'kueche', bg: GREEN },
      { l: 'Küche Bon / Tresen',    g: 'kueche', bg: GREEN },
      { l: 'Küche',                 g: 'kueche', bg: LGREEN, n: 8 },
      { l: 'Küche Flammkuchen',     g: 'kueche', bg: GREEN },
      { l: 'Küche Spüle',           g: 'kueche', bg: LGREEN },
      { l: 'Getränkeausschank',     g: 'getr',   bg: LYELLOW, n: 6 },
      { l: 'Springer',              g: 'springer', bg: PEACH },
      { l: 'Austräger',             g: 'austr',  bg: BLUE, fixed: ['Abiturienten', 'Abiturienten', 'Abiturienten'] },
      { l: 'Schliessdienst',        g: 'schluss', bg: YELLOW },
    ]
  },
  {
    id: 'fasching', tab: 'Kinderfasching / Jukeboxparty / Umzug', title: 'Kinderfasching · Jukebox Party · Umzug',
    events: [
      { name: 'Kinderfasching', date: '05.02.27', open: '16:00 Uhr' },
      { name: 'Jukebox Party',  date: '06.02.27', open: '18:00 Uhr' },
      { name: 'Umzug',          date: '07.02.27', open: '12:00 Uhr' },
    ],
    rows: [
      { l: 'Hallenöffnung Dienst',  g: 'halle',  bg: PEACH },
      { l: 'Eingang',               g: 'eingang', bg: BLUE, n: 3, ro: [0, 2] },
      { l: 'Küchenführung',         g: 'kueche', bg: GREEN },
      { l: 'Küche',                 g: 'kueche', bg: LGREEN, n: 2 },
      { l: 'Küche Flammkuchen',     g: 'kueche', bg: GREEN, ro: [0, 2] },
      { l: 'Küche Spüle',           g: 'kueche', bg: LGREEN },
      { l: 'Getränkeausschank',     g: 'getr',   bg: LYELLOW, n: 4 },
      { l: 'Getränkeausschank',     g: 'getr',   bg: LYELLOW, n: 2, ro: [2] },
      { l: 'Kuchen',                g: 'kuchen', bg: CAKE, n: 4, ro: [1, 2] },
      { l: 'Springer',              g: 'springer', bg: PEACH, ro: [0, 2] },
      { l: 'Schliessdienst',        g: 'schluss', bg: YELLOW },
    ]
  }
];

// Zeilen mit n>1 ausklappen → flache Liste
SHEETS.forEach(s => {
  s.flat = [];
  s.rows.forEach(r => {
    for (let i = 0; i < (r.n || 1); i++) s.flat.push({ l: r.l, g: r.g, bg: r.bg, ro: r.ro || [], fixed: r.fixed || null });
  });
});

const NCOLS = 3;

// ── State: { sheetId: [ [name,name,name], … ] } ──────────────────────────────
let state;

function buildInitialState() {
  const s = {};
  SHEETS.forEach(sh => { s[sh.id] = sh.flat.map(() => Array(NCOLS).fill('')); });
  return s;
}

// gespeicherte Daten auf die aktuelle Struktur abbilden (robust gegen Änderungen)
function normalize(data) {
  const s = buildInitialState();
  SHEETS.forEach(sh => {
    const rows = data && Array.isArray(data[sh.id]) ? data[sh.id] : [];
    sh.flat.forEach((def, ri) => {
      for (let ci = 0; ci < NCOLS; ci++) {
        const v = rows[ri] && rows[ri][ci];
        if (typeof v === 'string' && !isLocked(def, ci)) s[sh.id][ri][ci] = v;
      }
    });
  });
  return s;
}

function isLocked(def, ci) { return def.ro.includes(ci) || (def.fixed && def.fixed[ci]); }

async function initState() {
  try {
    const res = await fetch('?action=data');
    if (res.ok) { state = normalize(await res.json()); return; }
  } catch (_) {}
  state = buildInitialState();
}

async function post() {
  const res = await fetch('?action=save', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify(state)
  });
  if (res.status === 401) { location.href = '?action=login'; throw new Error('Sitzung abgelaufen – bitte neu anmelden.'); }
  if (res.status === 403) {
    const e = (await res.json().catch(() => ({}))).error || 'Zugriff verweigert.';
    throw new Error(e);
  }
  if (!res.ok) throw new Error((await res.json().catch(() => ({}))).error || res.statusText);
  // Server liefert den gültigen Stand (z. B. wenn jemand anderes schneller war)
  const data = await res.json();
  if (data.state) state = normalize(data.state);
}

// Benutzer: Eintrag in leere Zelle wird sofort gespeichert
async function userSave(sheet, ri, ci, value) {
  const v = value.trim();
  if (!v) return;
  state[sheet][ri][ci] = v;
  try { await post(); } catch (e) { alert('Fehler beim Speichern: ' + e.message); }
  render(sheet);
}

function collectInputs() {
  document.querySelectorAll('input.name-input').forEach(inp => {
    const { sheet, ri, ci } = inp.dataset;
    state[sheet][ri][ci] = inp.value.trim();
  });
}

async function save(btn) {
  try {
    collectInputs();
    await post();
    SHEETS.forEach(s => render(s.id));
    const orig = btn.textContent;
    btn.textContent = '✓ Gespeichert';
    btn.style.background = '#1b5e20';
    setTimeout(() => { btn.textContent = orig; btn.style.background = ''; }, 1600);
    updateCounters();
  } catch (e) { alert('Fehler beim Speichern: ' + e.message); }
}

function resetSheet(id) {
  if (!confirm('Alle eingetragenen Namen in diesem Blatt zurücksetzen?')) return;
  state[id] = buildInitialState()[id];
  render(id);
  updateCounters();
}

// ── Render ───────────────────────────────────────────────────────────────────
function el(tag, cls, text) {
  const e = document.createElement(tag);
  if (cls) e.className = cls;
  if (text !== undefined) e.textContent = text;
  return e;
}

function buildSheets() {
  const tabs = document.getElementById('tabs');
  const host = document.getElementById('sheets');
  SHEETS.forEach((sh, i) => {
    const tab = el('button', 'tab' + (i === 0 ? ' active' : ''), sh.tab);
    tab.onclick = () => showTab(sh.id, tab);
    tabs.appendChild(tab);

    const sec = el('div', 'sheet' + (i === 0 ? ' active' : ''));
    sec.id = 'sheet-' + sh.id;

    const row = el('div', 'btn-row');
    const bSave = el('button', 'action btn-save', 'Speichern');
    bSave.onclick = () => save(bSave);
    const bPrint = el('button', 'action btn-print', 'Drucken / PDF');
    bPrint.onclick = () => window.print();
    const bReset = el('button', 'action btn-reset admin-only', 'Zurücksetzen');
    bReset.onclick = () => resetSheet(sh.id);
    const hint = el('span', 'hint', 'Leeres Feld: Namen eintragen (wird beim Verlassen des Feldes gespeichert). Graue Felder sind gesperrt.');
    const hintAdmin = el('span', 'hint admin-only', 'Admin: alle Felder bearbeitbar, danach Speichern klicken.');
    row.append(bSave, bPrint, bReset, hint, hintAdmin);
    sec.appendChild(row);

    const wrap = el('div', 'table-wrap');
    const table = el('table');
    const thead = el('thead');
    const tr1 = el('tr'), tr2 = el('tr');
    const th0 = el('th', '', sh.title); th0.rowSpan = 2;
    tr1.appendChild(th0);
    sh.events.forEach(ev => { tr1.appendChild(el('th', '', ev.name)); tr2.appendChild(el('th', 'date', ev.date)); });
    thead.append(tr1, tr2);
    const tbody = el('tbody'); tbody.id = 'tb-' + sh.id;
    table.append(thead, tbody);
    wrap.appendChild(table);
    sec.appendChild(wrap);
    host.appendChild(sec);
  });
}

function makeCell(sh, def, ri, ci) {
  if (def.ro.includes(ci)) return el('td', 'ro');
  if (def.fixed && def.fixed[ci]) return el('td', 'fixed', def.fixed[ci]);

  const name = state[sh.id][ri][ci];
  const td = el('td', 'cell' + (name ? ' filled' : ''));
  if (isAdmin || !name) {
    const inp = el('input', 'name-input');
    inp.type = 'text'; inp.placeholder = 'Name …'; inp.value = name;
    inp.dataset.sheet = sh.id; inp.dataset.ri = ri; inp.dataset.ci = ci;
    if (!isAdmin) {
      inp.addEventListener('blur', () => userSave(sh.id, ri, ci, inp.value));
      inp.addEventListener('keydown', e => { if (e.key === 'Enter') inp.blur(); });
    }
    td.appendChild(inp);
  } else {
    td.appendChild(el('div', 'name-text', name));
  }
  return td;
}

function render(id) {
  const sh = SHEETS.find(s => s.id === id);
  const tbody = document.getElementById('tb-' + id);
  tbody.innerHTML = '';

  const info = el('tr', 'info');
  info.appendChild(el('td', 'lbl', 'Hallenöffnung'));
  sh.events.forEach(ev => info.appendChild(el('td', '', ev.open)));
  tbody.appendChild(info);

  sh.flat.forEach((def, ri) => {
    const tr = el('tr', 'row');
    tr.style.setProperty('--bg', def.bg);
    if (!sh.flat[ri - 1] || sh.flat[ri - 1].g !== def.g) tr.classList.add('gtop');
    if (!sh.flat[ri + 1] || sh.flat[ri + 1].g !== def.g) tr.classList.add('gbottom');
    tr.appendChild(el('td', 'lbl', def.l));
    for (let ci = 0; ci < NCOLS; ci++) tr.appendChild(makeCell(sh, def, ri, ci));
    tbody.appendChild(tr);
  });
  updateCounters();
}

function updateCounters() {
  let total = 0, filled = 0;
  SHEETS.forEach(sh => sh.flat.forEach((def, ri) => {
    for (let ci = 0; ci < NCOLS; ci++) {
      if (isLocked(def, ci)) continue;
      total++;
      if (state[sh.id][ri][ci]) filled++;
    }
  }));
  document.getElementById('cnt-filled').textContent = filled;
  document.getElementById('cnt-total').textContent = total;
}

function showTab(id, btn) {
  document.querySelectorAll('.sheet').forEach(e => e.classList.remove('active'));
  document.querySelectorAll('.tab').forEach(e => e.classList.remove('active'));
  document.getElementById('sheet-' + id).classList.add('active');
  btn.classList.add('active');
}

// ── Init ─────────────────────────────────────────────────────────────────────
(async () => {
  buildSheets();
  await initState();
  SHEETS.forEach(s => render(s.id));
})();
</script>
</body></html>
<?php }
