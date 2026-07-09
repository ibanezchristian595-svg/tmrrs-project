<?php

session_start();

/* =====================================================================
   1. DATABASE CONNECTION
   ===================================================================== */
define('DB_HOST', 'localhost');
define('DB_NAME', 'tmrrs_db');
define('DB_USER', 'root');
define('DB_PASS', '');

try {
    // Connect without a DB name first so we can create it if missing.
    $pdo = new PDO("mysql:host=" . DB_HOST . ";charset=utf8mb4", DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS " . DB_NAME . " CHARACTER SET utf8mb4");
    $pdo->exec("USE " . DB_NAME);
} catch (PDOException $e) {
    die("Database connection failed. Make sure MySQL is running and the DB_* constants "
        . "near the top of this file are correct.<br>Error: " . htmlspecialchars($e->getMessage()));
}

/* =====================================================================
   2. AUTO-CREATE TABLES (matches the proposed schema)
   ===================================================================== */
$pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        user_id     INT AUTO_INCREMENT PRIMARY KEY,
        student_id  VARCHAR(50) UNIQUE NOT NULL,
        fullname    VARCHAR(100) NOT NULL,
        password    VARCHAR(255) NOT NULL,
        role        ENUM('student', 'admin') DEFAULT 'student',
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS resources (
        resource_id     INT AUTO_INCREMENT PRIMARY KEY,
        item_name       VARCHAR(100) NOT NULL,
        resource_type   ENUM('Book', 'Projector', 'Marker', 'PC Terminal') NOT NULL,
        total_qty       INT NOT NULL,
        available_qty   INT NOT NULL,
        item_location   VARCHAR(100) NOT NULL
    )
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS reservations (
        reservation_id     INT AUTO_INCREMENT PRIMARY KEY,
        user_id             INT,
        resource_id         INT,
        quantity_borrowed   INT DEFAULT 1,
        reservation_date     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        due_date            DATETIME NOT NULL,
        status              ENUM('Pending', 'Active', 'Returned', 'Overdue') DEFAULT 'Pending',
        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
        FOREIGN KEY (resource_id) REFERENCES resources(resource_id) ON DELETE CASCADE
    )
");

/* =====================================================================
   3. AUTO-SEED DEMO DATA (only runs once, when tables are empty)
   ===================================================================== */
if ($pdo->query("SELECT COUNT(*) FROM users")->fetchColumn() == 0) {
    $pdo->prepare("INSERT INTO users (student_id, fullname, password, role) VALUES (?,?,?,'admin')")
        ->execute(['admin', 'Library Administrator', password_hash('admin123', PASSWORD_DEFAULT)]);
    $pdo->prepare("INSERT INTO users (student_id, fullname, password, role) VALUES (?,?,?,'student')")
        ->execute(['2023-00123', 'Juan Dela Cruz', password_hash('student123', PASSWORD_DEFAULT)]);
}

if ($pdo->query("SELECT COUNT(*) FROM resources")->fetchColumn() == 0) {
    $seed = [
        ['Data Structures and Algorithms', 'Book', 5, 5, 'Shelf A1'],
        ['Introduction to Database Systems', 'Book', 3, 3, 'Shelf A2'],
        ['Clean Code', 'Book', 4, 4, 'Shelf A3'],
        ['Web Development Fundamentals', 'Book', 6, 6, 'Shelf B1'],
        ['Epson Projector EB-X06', 'Projector', 4, 4, 'AV Cabinet 1'],
        ['BenQ Projector MW535A', 'Projector', 2, 2, 'AV Cabinet 1'],
        ['Whiteboard Marker (Black)', 'Marker', 20, 20, 'Supply Counter'],
        ['Whiteboard Marker (Blue)', 'Marker', 20, 20, 'Supply Counter'],
        ['PC-01', 'PC Terminal', 1, 1, 'Computer Row A'],
        ['PC-02', 'PC Terminal', 1, 1, 'Computer Row A'],
        ['PC-03', 'PC Terminal', 1, 1, 'Computer Row A'],
        ['PC-04', 'PC Terminal', 1, 1, 'Computer Row A'],
        ['PC-05', 'PC Terminal', 1, 1, 'Computer Row B'],
        ['PC-06', 'PC Terminal', 1, 1, 'Computer Row B'],
    ];
    $ins = $pdo->prepare("INSERT INTO resources (item_name, resource_type, total_qty, available_qty, item_location) VALUES (?,?,?,?,?)");
    foreach ($seed as $s) $ins->execute($s);
}

/* =====================================================================
   4. HELPER FUNCTIONS
   ===================================================================== */
function is_logged_in(): bool { return isset($_SESSION['user_id']); }
function is_admin(): bool { return is_logged_in() && $_SESSION['role'] === 'admin'; }
function is_student(): bool { return is_logged_in() && $_SESSION['role'] === 'student'; }

function redirect(string $page): void {
    header("Location: " . basename($_SERVER['PHP_SELF']) . ($page ? "?page=$page" : ""));
    exit;
}

function flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function render_flash(): void {
    if (empty($_SESSION['flash'])) return;
    foreach ($_SESSION['flash'] as $f) {
        $cls = $f['type'] === 'error' ? 'alert-error' : ($f['type'] === 'success' ? 'alert-success' : 'alert-info');
        echo '<div class="alert ' . $cls . '">' . htmlspecialchars($f['message']) . '</div>';
    }
    unset($_SESSION['flash']);
}

function csrf_field(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}
function csrf_ok(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

function fmt_date(?string $dt): string {
    if (!$dt) return '—';
    return date('M d, Y g:i A', strtotime($dt));
}

function is_overdue(array $reservation): bool {
    return $reservation['status'] === 'Active' && strtotime($reservation['due_date']) < time();
}

function self_url(string $page = '', array $extra = []): string {
    $q = array_merge($page !== '' ? ['page' => $page] : [], $extra);
    return basename($_SERVER['PHP_SELF']) . '?' . http_build_query($q);
}

/* =====================================================================
   5. ROUTE + ACCESS CONTROL
   ===================================================================== */
$page = $_GET['page'] ?? 'home';

if ($page === 'logout') {
    $_SESSION = [];
    session_destroy();
    session_start();
    redirect('login');
}

$studentPages = ['student_dashboard', 'catalog', 'my_reservations'];
$adminPages   = ['admin_dashboard', 'inventory', 'returns'];

if (in_array($page, $studentPages, true) && !is_student()) {
    redirect(is_admin() ? 'admin_dashboard' : 'login');
}
if (in_array($page, $adminPages, true) && !is_admin()) {
    redirect(is_student() ? 'student_dashboard' : 'login');
}
if (in_array($page, ['login', 'register'], true) && is_logged_in()) {
    redirect(is_admin() ? 'admin_dashboard' : 'student_dashboard');
}

/* =====================================================================
   6. HANDLE ALL POST ACTIONS (must run before any HTML is echoed)
   ===================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = $_POST['do'] ?? '';

    // ---------- Auth ----------
    if ($do === 'login') {
        $student_id = trim($_POST['student_id'] ?? '');
        $password   = $_POST['password'] ?? '';

        if ($student_id === '' || $password === '') {
            flash('error', 'Please fill in both fields.');
            $_SESSION['old_login'] = $student_id;
        } else {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE student_id = ?");
            $stmt->execute([$student_id]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                $_SESSION['user_id']    = $user['user_id'];
                $_SESSION['student_id'] = $user['student_id'];
                $_SESSION['fullname']   = $user['fullname'];
                $_SESSION['role']       = $user['role'];
                flash('success', 'Welcome back, ' . $user['fullname'] . '!');
                redirect($user['role'] === 'admin' ? 'admin_dashboard' : 'student_dashboard');
            } else {
                flash('error', 'Invalid student ID or password.');
                $_SESSION['old_login'] = $student_id;
            }
        }
        redirect('login');
    }

    if ($do === 'register') {
        $student_id = trim($_POST['student_id'] ?? '');
        $fullname   = trim($_POST['fullname'] ?? '');
        $password   = $_POST['password'] ?? '';
        $confirm    = $_POST['confirm'] ?? '';
        $_SESSION['old_register'] = ['student_id' => $student_id, 'fullname' => $fullname];

        if ($student_id === '' || $fullname === '' || $password === '') {
            flash('error', 'All fields are required.');
        } elseif ($password !== $confirm) {
            flash('error', 'Passwords do not match.');
        } elseif (strlen($password) < 6) {
            flash('error', 'Password must be at least 6 characters.');
        } else {
            $check = $pdo->prepare("SELECT user_id FROM users WHERE student_id = ?");
            $check->execute([$student_id]);
            if ($check->fetch()) {
                flash('error', 'That Student ID is already registered.');
            } else {
                $pdo->prepare("INSERT INTO users (student_id, fullname, password, role) VALUES (?,?,?,'student')")
                    ->execute([$student_id, $fullname, password_hash($password, PASSWORD_DEFAULT)]);
                unset($_SESSION['old_register']);
                flash('success', 'Account created! You may now log in.');
                redirect('login');
            }
        }
        redirect('register');
    }

    // ---------- Student: create reservation ----------
    if ($do === 'reserve' && is_student() && csrf_ok()) {
        $uid         = $_SESSION['user_id'];
        $resource_id = (int)($_POST['resource_id'] ?? 0);
        $quantity    = max(1, (int)($_POST['quantity'] ?? 1));
        $loan_days   = (int)($_POST['loan_days'] ?? 0);

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM resources WHERE resource_id = ? FOR UPDATE");
            $stmt->execute([$resource_id]);
            $resource = $stmt->fetch();

            if (!$resource) throw new Exception('That resource no longer exists.');
            if ($resource['available_qty'] < $quantity) {
                throw new Exception('Sorry, only ' . $resource['available_qty'] . ' unit(s) left. Please refresh the catalog.');
            }

            $isPc = $resource['resource_type'] === 'PC Terminal';
            if ($isPc) {
                $quantity = 1;
                $due_date = date('Y-m-d H:i:s', strtotime('+1 hour'));
                $status   = 'Active';
            } else {
                $due_date = date('Y-m-d H:i:s', strtotime('+' . max(1, $loan_days) . ' days'));
                $status   = 'Pending';
            }

            $pdo->prepare("UPDATE resources SET available_qty = available_qty - ? WHERE resource_id = ?")
                ->execute([$quantity, $resource_id]);
            $pdo->prepare("INSERT INTO reservations (user_id, resource_id, quantity_borrowed, due_date, status) VALUES (?,?,?,?,?)")
                ->execute([$uid, $resource_id, $quantity, $due_date, $status]);
            $pdo->commit();

            flash('success', $isPc
                ? $resource['item_name'] . ' is now reserved for you until ' . fmt_date($due_date) . '.'
                : 'Reserved ' . $quantity . ' x "' . $resource['item_name'] . '". Pick it up at the counter before ' . fmt_date($due_date) . '.');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', $e->getMessage());
        }
        redirect('catalog');
    }

    // ---------- Student: cancel pending reservation ----------
    if ($do === 'cancel' && is_student() && csrf_ok()) {
        $uid = $_SESSION['user_id'];
        $reservation_id = (int)($_POST['reservation_id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM reservations WHERE reservation_id = ? AND user_id = ? FOR UPDATE");
            $stmt->execute([$reservation_id, $uid]);
            $res = $stmt->fetch();
            if (!$res) throw new Exception('Reservation not found.');
            if ($res['status'] !== 'Pending') throw new Exception('Only pending reservations can be cancelled.');

            $pdo->prepare("UPDATE resources SET available_qty = available_qty + ? WHERE resource_id = ?")
                ->execute([$res['quantity_borrowed'], $res['resource_id']]);
            $pdo->prepare("DELETE FROM reservations WHERE reservation_id = ?")->execute([$reservation_id]);
            $pdo->commit();
            flash('success', 'Reservation cancelled.');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', $e->getMessage());
        }
        redirect('my_reservations');
    }

    // ---------- Admin: inventory CRUD ----------
    if (in_array($do, ['inventory_create', 'inventory_update', 'inventory_delete', 'inventory_terminate_pc'], true) && is_admin() && csrf_ok()) {
        try {
            if ($do === 'inventory_create' || $do === 'inventory_update') {
                $item_name     = trim($_POST['item_name'] ?? '');
                $resource_type = $_POST['resource_type'] ?? '';
                $total_qty     = max(0, (int)($_POST['total_qty'] ?? 0));
                $available_qty = max(0, min($total_qty, (int)($_POST['available_qty'] ?? 0)));
                $item_location = trim($_POST['item_location'] ?? '');

                if ($item_name === '' || $item_location === '') throw new Exception('Item name and location are required.');

                if ($do === 'inventory_create') {
                    $pdo->prepare("INSERT INTO resources (item_name, resource_type, total_qty, available_qty, item_location) VALUES (?,?,?,?,?)")
                        ->execute([$item_name, $resource_type, $total_qty, $available_qty, $item_location]);
                    flash('success', "Added \"$item_name\" to inventory.");
                } else {
                    $id = (int)($_POST['resource_id'] ?? 0);
                    $pdo->prepare("UPDATE resources SET item_name=?, resource_type=?, total_qty=?, available_qty=?, item_location=? WHERE resource_id=?")
                        ->execute([$item_name, $resource_type, $total_qty, $available_qty, $item_location, $id]);
                    flash('success', "Updated \"$item_name\".");
                }
            } elseif ($do === 'inventory_delete') {
                $id = (int)($_POST['resource_id'] ?? 0);
                $pdo->prepare("DELETE FROM resources WHERE resource_id = ?")->execute([$id]);
                flash('success', 'Resource deleted.');
            } elseif ($do === 'inventory_terminate_pc') {
                $id = (int)($_POST['resource_id'] ?? 0);
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE reservations SET status='Returned' WHERE resource_id = ? AND status IN ('Active','Overdue')")
                    ->execute([$id]);
                $pdo->prepare("UPDATE resources SET available_qty = 1 WHERE resource_id = ? AND resource_type='PC Terminal'")
                    ->execute([$id]);
                $pdo->commit();
                flash('success', 'Terminal session terminated and freed.');
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', $e->getMessage());
        }
        redirect('inventory');
    }

    // ---------- Admin: return dispatch status update ----------
    if ($do === 'return_update' && is_admin() && csrf_ok()) {
        $reservation_id = (int)($_POST['reservation_id'] ?? 0);
        $new_status     = $_POST['new_status'] ?? '';

        if (in_array($new_status, ['Active', 'Returned'], true)) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT * FROM reservations WHERE reservation_id = ? FOR UPDATE");
                $stmt->execute([$reservation_id]);
                $res = $stmt->fetch();
                if (!$res) throw new Exception('Reservation not found.');

                $pdo->prepare("UPDATE reservations SET status = ? WHERE reservation_id = ?")
                    ->execute([$new_status, $reservation_id]);

                if ($new_status === 'Returned') {
                    $pdo->prepare("UPDATE resources SET available_qty = available_qty + ? WHERE resource_id = ?")
                        ->execute([$res['quantity_borrowed'], $res['resource_id']]);
                }
                $pdo->commit();
                flash('success', 'Reservation marked as ' . $new_status . '.');
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                flash('error', $e->getMessage());
            }
        } else {
            flash('error', 'Invalid status update.');
        }
        redirect('returns');
    }
}

/* =====================================================================
   7. PAGE TITLE MAP
   ===================================================================== */
$titles = [
    'home' => 'Home', 'login' => 'Log In', 'register' => 'Register',
    'student_dashboard' => 'Student Dashboard', 'catalog' => 'Resource Catalog', 'my_reservations' => 'My Borrows',
    'admin_dashboard' => 'Admin Dashboard', 'inventory' => 'Manage Inventory', 'returns' => 'Returns & Overdue',
];
$page_title = $titles[$page] ?? 'TMRRS';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($page_title) ?> | TMRRS</title>
<style>
/* =====================================================================
   TMRRS Stylesheet — FEU-inspired palette
   Primary Green #006B3F | Dark Green #014421 | Gold #F4C430 | BG #F8FAFC
   ===================================================================== */
:root {
    --green: #006B3F; --green-dark: #014421; --gold: #F4C430; --bg: #F8FAFC;
    --white: #ffffff; --ink: #1C2A24; --muted: #5B6B63; --border: #E1E8E3;
    --danger: #C0392B; --danger-bg: #FDECEA; --success-bg: #E8F5EC;
    --radius: 10px; --shadow: 0 2px 10px rgba(1,68,33,.08); --shadow-lg: 0 10px 30px rgba(1,68,33,.14);
}
* { box-sizing: border-box; }
html, body { margin:0; padding:0; background:var(--bg); color:var(--ink); font-family:"Segoe UI",Roboto,Helvetica,Arial,sans-serif; line-height:1.5; }
a { color: var(--green); text-decoration: none; }
a:hover { text-decoration: underline; }
.container { max-width:1140px; margin:0 auto; padding:0 20px; }
.site-header { background: var(--green-dark); border-bottom: 4px solid var(--gold); }
.nav-wrap { max-width:1140px; margin:0 auto; padding:12px 20px; display:flex; align-items:center; gap:24px; flex-wrap:wrap; }
.brand { display:flex; align-items:center; gap:10px; color:var(--white) !important; text-decoration:none !important; }
.brand-badge { width:38px; height:38px; border-radius:8px; background:var(--gold); color:var(--green-dark); font-weight:800; display:flex; align-items:center; justify-content:center; font-size:.85rem; }
.brand-text strong { display:block; font-size:1.05rem; color:var(--white); }
.brand-text small { display:block; font-size:.7rem; opacity:.85; letter-spacing:.02em; color:#cfe3d4; }
.main-nav { display:flex; gap:4px; flex:1; flex-wrap:wrap; }
.main-nav a { color:#E5EFE8 !important; padding:8px 12px; border-radius:6px; font-size:.92rem; font-weight:600; }
.main-nav a:hover { background:rgba(244,196,48,.15); text-decoration:none; color:var(--gold) !important; }
.nav-user { display:flex; align-items:center; gap:10px; }
.user-chip { color:#E5EFE8; font-size:.85rem; display:flex; align-items:center; gap:6px; }
.user-chip .dot { width:8px; height:8px; border-radius:50%; background:var(--gold); display:inline-block; }
.user-chip em { color:#9db8a5; font-style:normal; }
.btn { display:inline-block; padding:9px 18px; border-radius:7px; font-weight:700; font-size:.88rem; border:2px solid transparent; cursor:pointer; text-align:center; }
.btn:hover { text-decoration:none; }
.btn-primary { background:var(--green); color:var(--white) !important; }
.btn-primary:hover { background:var(--green-dark); }
.btn-gold { background:var(--gold); color:var(--green-dark) !important; }
.btn-gold:hover { background:#e0b429; }
.btn-outline { background:transparent; border-color:var(--green); color:var(--green) !important; }
.btn-outline:hover { background:var(--green); color:var(--white) !important; }
.btn-danger { background:var(--danger); color:var(--white) !important; }
.btn-danger:hover { background:#a53324; }
.btn-ghost { background:transparent; border-color:rgba(255,255,255,.35); color:var(--white) !important; }
.btn-ghost:hover { background:rgba(255,255,255,.12); }
.btn-sm { padding:5px 11px; font-size:.78rem; }
.btn-block { display:block; width:100%; }
.btn[disabled] { opacity:.5; cursor:not-allowed; }
.site-main { min-height:70vh; padding:30px 0 50px; }
.page-head { margin-bottom:22px; }
.page-head h1 { margin:0 0 4px; font-size:1.6rem; color:var(--green-dark); }
.page-head p { margin:0; color:var(--muted); }
.card { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow); padding:22px; }
.grid { display:grid; gap:18px; }
.grid-2 { grid-template-columns:repeat(2,1fr); }
.grid-3 { grid-template-columns:repeat(3,1fr); }
.grid-4 { grid-template-columns:repeat(4,1fr); }
@media (max-width:900px){ .grid-3,.grid-4{ grid-template-columns:repeat(2,1fr);} }
@media (max-width:600px){ .grid-2,.grid-3,.grid-4{ grid-template-columns:1fr;} .nav-wrap{flex-direction:column;align-items:flex-start;} }
.stat-tile { background:var(--white); border:1px solid var(--border); border-left:5px solid var(--green); border-radius:var(--radius); padding:18px 20px; box-shadow:var(--shadow); }
.stat-tile.gold { border-left-color:var(--gold); }
.stat-tile.danger { border-left-color:var(--danger); }
.stat-tile .stat-num { font-size:1.8rem; font-weight:800; color:var(--green-dark); }
.stat-tile .stat-label { color:var(--muted); font-size:.85rem; }
.quick-link { display:block; background:var(--white); border:1px solid var(--border); border-radius:var(--radius); padding:20px; box-shadow:var(--shadow); transition:transform .12s ease, box-shadow .12s ease; color:var(--ink) !important; }
.quick-link:hover { transform:translateY(-2px); box-shadow:var(--shadow-lg); text-decoration:none; }
.quick-link .ql-icon { width:42px; height:42px; border-radius:9px; background:var(--success-bg); color:var(--green); display:flex; align-items:center; justify-content:center; font-weight:800; margin-bottom:10px; }
.quick-link h3 { margin:0 0 4px; font-size:1.05rem; color:var(--green-dark); }
.quick-link p { margin:0; color:var(--muted); font-size:.85rem; }
.tabs { display:flex; gap:6px; border-bottom:2px solid var(--border); margin-bottom:20px; flex-wrap:wrap; }
.tab-btn { padding:10px 18px; border-radius:8px 8px 0 0; font-weight:700; font-size:.9rem; color:var(--muted) !important; background:transparent; border:none; border-bottom:3px solid transparent; margin-bottom:-2px; }
.tab-btn.active { color:var(--green) !important; border-bottom-color:var(--green); background:var(--success-bg); }
.tab-btn:hover { text-decoration:none; color:var(--green) !important; }
table.data-table { width:100%; border-collapse:collapse; background:var(--white); border-radius:var(--radius); overflow:hidden; box-shadow:var(--shadow); }
.data-table th, .data-table td { padding:12px 14px; text-align:left; border-bottom:1px solid var(--border); font-size:.9rem; }
.data-table th { background:var(--green-dark); color:var(--white); font-weight:700; font-size:.78rem; text-transform:uppercase; letter-spacing:.04em; }
.data-table tr:last-child td { border-bottom:none; }
.data-table tr:hover td { background:#FAFDFB; }
.table-wrap { overflow-x:auto; border-radius:var(--radius); }
.badge { display:inline-block; padding:3px 10px; border-radius:20px; font-size:.75rem; font-weight:700; }
.badge-available { background:var(--success-bg); color:var(--green); }
.badge-low { background:#FFF4E0; color:#A9720C; }
.badge-out { background:var(--danger-bg); color:var(--danger); }
.badge-pending { background:#FFF4E0; color:#A9720C; }
.badge-active { background:var(--success-bg); color:var(--green); }
.badge-returned { background:#EEF1F0; color:var(--muted); }
.badge-overdue { background:var(--danger-bg); color:var(--danger); }
.pc-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(110px,1fr)); gap:12px; }
.pc-slot { border-radius:10px; padding:14px 10px; text-align:center; font-weight:700; font-size:.85rem; border:none; cursor:pointer; }
.pc-slot.free { background:var(--success-bg); color:var(--green); border:2px solid var(--green); }
.pc-slot.free:hover { background:var(--green); color:var(--white); }
.pc-slot.occupied { background:var(--gold); color:var(--green-dark); border:2px solid #d9ab1f; cursor:not-allowed; opacity:.9; }
.pc-slot .pc-loc { display:block; font-weight:400; font-size:.7rem; margin-top:4px; opacity:.8; }
.form-group { margin-bottom:16px; }
.form-group label { display:block; font-weight:700; font-size:.85rem; color:var(--green-dark); margin-bottom:6px; }
.form-control { width:100%; padding:10px 12px; border:1.5px solid var(--border); border-radius:7px; font-size:.92rem; background:var(--white); color:var(--ink); }
.form-control:focus { outline:none; border-color:var(--green); box-shadow:0 0 0 3px rgba(0,107,63,.12); }
.form-hint { font-size:.78rem; color:var(--muted); margin-top:4px; }
.form-row { display:flex; gap:14px; flex-wrap:wrap; }
.form-row .form-group { flex:1; min-width:180px; }
.auth-wrap { max-width:420px; margin:20px auto; }
.auth-wrap .card { padding:32px; }
.auth-wrap h1 { color:var(--green-dark); font-size:1.4rem; margin-top:0; }
.auth-sub { color:var(--muted); font-size:.88rem; margin-bottom:22px; }
.auth-switch { text-align:center; margin-top:16px; font-size:.88rem; color:var(--muted); }
.demo-box { background:var(--bg); border:1px dashed var(--border); border-radius:8px; padding:10px 14px; font-size:.78rem; color:var(--muted); margin-top:18px; }
.alert { padding:12px 16px; border-radius:8px; margin-bottom:16px; font-size:.9rem; border:1px solid transparent; }
.alert-success { background:var(--success-bg); color:var(--green-dark); border-color:#bfe3cc; }
.alert-error { background:var(--danger-bg); color:var(--danger); border-color:#f3c6c1; }
.alert-info { background:#FFF7DF; color:#8a6a0a; border-color:#f0dfa0; }
.hero { background:linear-gradient(135deg,var(--green-dark) 0%, var(--green) 100%); border-radius:16px; color:var(--white); padding:56px 40px; margin-bottom:34px; position:relative; overflow:hidden; }
.hero::after { content:""; position:absolute; right:-60px; top:-60px; width:240px; height:240px; border-radius:50%; background:rgba(244,196,48,.15); }
.hero-eyebrow { display:inline-block; background:var(--gold); color:var(--green-dark); font-weight:800; font-size:.72rem; letter-spacing:.06em; text-transform:uppercase; padding:5px 12px; border-radius:20px; margin-bottom:16px; }
.hero h1 { font-size:2.1rem; margin:0 0 12px; max-width:620px; position:relative; }
.hero p { max-width:560px; color:#DCEEE2; margin:0 0 24px; position:relative; }
.hero .btn { position:relative; }
.hero-stats { display:flex; gap:30px; margin-top:30px; flex-wrap:wrap; position:relative; }
.hero-stats div strong { display:block; font-size:1.5rem; color:var(--gold); }
.hero-stats div span { font-size:.78rem; color:#cfe3d4; }
.feature-strip { display:grid; grid-template-columns:repeat(3,1fr); gap:18px; margin-bottom:34px; }
@media (max-width:800px){ .feature-strip{ grid-template-columns:1fr; } }
.feature-strip .card h3 { color:var(--green-dark); margin-top:0; font-size:1rem; }
.feature-strip .card p { color:var(--muted); font-size:.88rem; margin-bottom:0; }
.inline-actions { display:flex; gap:8px; flex-wrap:wrap; }
.site-footer { background:var(--green-dark); color:#cfe3d4; padding:22px 0; margin-top:40px; border-top:4px solid var(--gold); }
.footer-wrap { display:flex; justify-content:space-between; flex-wrap:wrap; gap:10px; font-size:.82rem; }
.footer-sub { color:#9db8a5; font-size:.76rem; margin-top:3px; }
.text-muted { color:var(--muted); }
.mt-0 { margin-top:0; }
.empty-state { text-align:center; padding:40px 20px; color:var(--muted); }
.empty-state .ql-icon { margin:0 auto 14px; }
</style>
</head>
<body>

<header class="site-header">
    <div class="nav-wrap">
        <a class="brand" href="<?= self_url(is_admin() ? 'admin_dashboard' : (is_student() ? 'student_dashboard' : 'home')) ?>">
            <span class="brand-badge">TM</span>
            <span class="brand-text"><strong>TMRRS</strong><small>Tamaraw Media &amp; Resource Reservation</small></span>
        </a>
        <nav class="main-nav">
        <?php if (is_student()): ?>
            <a href="<?= self_url('student_dashboard') ?>">Dashboard</a>
            <a href="<?= self_url('catalog') ?>">Catalog</a>
            <a href="<?= self_url('my_reservations') ?>">My Borrows</a>
        <?php elseif (is_admin()): ?>
            <a href="<?= self_url('admin_dashboard') ?>">Dashboard</a>
            <a href="<?= self_url('inventory') ?>">Inventory</a>
            <a href="<?= self_url('returns') ?>">Returns &amp; Overdue</a>
        <?php endif; ?>
        </nav>
        <div class="nav-user">
        <?php if (is_logged_in()): ?>
            <span class="user-chip"><span class="dot"></span><?= htmlspecialchars($_SESSION['fullname']) ?> <em>(<?= htmlspecialchars($_SESSION['role']) ?>)</em></span>
            <a class="btn btn-ghost" href="<?= self_url('logout') ?>">Log out</a>
        <?php else: ?>
            <a class="btn btn-ghost" href="<?= self_url('login') ?>">Log in</a>
        <?php endif; ?>
        </div>
    </div>
</header>

<main class="site-main">
<div class="container">
<?php render_flash(); ?>

<?php
/* =====================================================================
   8. PAGE RENDERING
   ===================================================================== */
switch ($page):

/* ---------------------------------------------------------------------
   HOME
--------------------------------------------------------------------- */
case 'home': ?>
    <?php
    $totalBooks   = $pdo->query("SELECT COALESCE(SUM(available_qty),0) FROM resources WHERE resource_type='Book'")->fetchColumn();
    $totalPCsFree = $pdo->query("SELECT COUNT(*) FROM resources WHERE resource_type='PC Terminal' AND available_qty > 0")->fetchColumn();
    $totalEquip   = $pdo->query("SELECT COALESCE(SUM(available_qty),0) FROM resources WHERE resource_type IN ('Projector','Marker')")->fetchColumn();
    ?>
    <section class="hero">
        <span class="hero-eyebrow">FEU Institute of Technology &middot; Library Services</span>
        <h1>Reserve books, equipment, and PC terminals without the paper trail.</h1>
        <p>TMRRS replaces manual sign-out sheets with real-time availability, instant reservations,
           and a clear return workflow for both students and library staff.</p>
        <a class="btn btn-gold" href="<?= self_url('login') ?>">Log In to Reserve</a>
        &nbsp;
        <a class="btn btn-ghost" href="<?= self_url('register') ?>">Create Student Account</a>
        <div class="hero-stats">
            <div><strong><?= (int)$totalBooks ?></strong><span>Books available</span></div>
            <div><strong><?= (int)$totalEquip ?></strong><span>Equipment units on shelf</span></div>
            <div><strong><?= (int)$totalPCsFree ?></strong><span>Free PC terminals now</span></div>
        </div>
    </section>

    <div class="feature-strip">
        <div class="card"><h3>📚 Real-time catalog</h3><p>Check book, projector, marker, and PC terminal availability before making the trip to the library.</p></div>
        <div class="card"><h3>⏱ Instant PC slot booking</h3><p>Book a 1-hour computer slot and the terminal updates to Occupied the moment your reservation is confirmed.</p></div>
        <div class="card"><h3>✅ Simple return workflow</h3><p>Library staff toggle a request to Active on pickup and Returned on drop-off — stock replenishes automatically.</p></div>
    </div>

    <div class="card" style="text-align:center;">
        <h3 class="mt-0" style="color:var(--green-dark)">How it works</h3>
        <p class="text-muted">Landing Page → Login (role check) → Student Dashboard or Admin Dashboard →
           Resource Catalog / Manage Inventory → Reservation → Return Dispatch.</p>
        <a class="btn btn-primary" href="<?= self_url('login') ?>">Get Started</a>
    </div>
<?php break;

/* ---------------------------------------------------------------------
   LOGIN
--------------------------------------------------------------------- */
case 'login': ?>
    <div class="auth-wrap">
        <div class="card">
            <h1>Log In</h1>
            <p class="auth-sub">Access your TMRRS student or admin dashboard.</p>
            <form method="POST" action="<?= self_url() ?>">
                <input type="hidden" name="do" value="login">
                <div class="form-group">
                    <label for="student_id">Student / Staff ID</label>
                    <input class="form-control" type="text" id="student_id" name="student_id"
                           placeholder="e.g. 2023-00123 or admin" required
                           value="<?= htmlspecialchars($_SESSION['old_login'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label for="password">Password</label>
                    <input class="form-control" type="password" id="password" name="password" required>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Log In</button>
            </form>
            <?php unset($_SESSION['old_login']); ?>
            <div class="auth-switch">No account yet? <a href="<?= self_url('register') ?>">Register as a student</a></div>
            <div class="demo-box"><strong>Demo accounts:</strong><br>Admin — admin / admin123<br>Student — 2023-00123 / student123</div>
        </div>
    </div>
<?php break;

/* ---------------------------------------------------------------------
   REGISTER
--------------------------------------------------------------------- */
case 'register': ?>
    <?php $old = $_SESSION['old_register'] ?? ['student_id' => '', 'fullname' => '']; ?>
    <div class="auth-wrap">
        <div class="card">
            <h1>Create Student Account</h1>
            <p class="auth-sub">Register with your official FEU Tech student number.</p>
            <form method="POST" action="<?= self_url() ?>">
                <input type="hidden" name="do" value="register">
                <div class="form-group">
                    <label for="student_id">Student ID</label>
                    <input class="form-control" type="text" id="student_id" name="student_id" placeholder="e.g. 2023-00123" required value="<?= htmlspecialchars($old['student_id']) ?>">
                </div>
                <div class="form-group">
                    <label for="fullname">Full Name</label>
                    <input class="form-control" type="text" id="fullname" name="fullname" placeholder="Juan Dela Cruz" required value="<?= htmlspecialchars($old['fullname']) ?>">
                </div>
                <div class="form-row">
                    <div class="form-group"><label for="password">Password</label><input class="form-control" type="password" id="password" name="password" required></div>
                    <div class="form-group"><label for="confirm">Confirm Password</label><input class="form-control" type="password" id="confirm" name="confirm" required></div>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Register</button>
            </form>
            <?php unset($_SESSION['old_register']); ?>
            <div class="auth-switch">Already have an account? <a href="<?= self_url('login') ?>">Log in</a></div>
        </div>
    </div>
<?php break;

/* ---------------------------------------------------------------------
   STUDENT DASHBOARD
--------------------------------------------------------------------- */
case 'student_dashboard': ?>
    <?php
    $uid = $_SESSION['user_id'];
    $pendingCount = (function() use ($pdo,$uid){ $s=$pdo->prepare("SELECT COUNT(*) FROM reservations WHERE user_id=? AND status='Pending'"); $s->execute([$uid]); return $s->fetchColumn(); })();
    $activeCount  = (function() use ($pdo,$uid){ $s=$pdo->prepare("SELECT COUNT(*) FROM reservations WHERE user_id=? AND status='Active'"); $s->execute([$uid]); return $s->fetchColumn(); })();
    $overdueCount = (function() use ($pdo,$uid){ $s=$pdo->prepare("SELECT COUNT(*) FROM reservations WHERE user_id=? AND status='Active' AND due_date < NOW()"); $s->execute([$uid]); return $s->fetchColumn(); })();
    $recentStmt = $pdo->prepare("SELECT r.*, res.item_name, res.resource_type FROM reservations r JOIN resources res ON res.resource_id=r.resource_id WHERE r.user_id=? ORDER BY r.reservation_date DESC LIMIT 5");
    $recentStmt->execute([$uid]);
    $recent = $recentStmt->fetchAll();
    ?>
    <div class="page-head"><h1>Hi, <?= htmlspecialchars($_SESSION['fullname']) ?> 👋</h1><p>Here's a quick look at your reservations and where to go next.</p></div>

    <div class="grid grid-3" style="margin-bottom:26px;">
        <div class="stat-tile gold"><div class="stat-num"><?= (int)$pendingCount ?></div><div class="stat-label">Pending pickups</div></div>
        <div class="stat-tile"><div class="stat-num"><?= (int)$activeCount ?></div><div class="stat-label">Currently borrowed</div></div>
        <div class="stat-tile danger"><div class="stat-num"><?= (int)$overdueCount ?></div><div class="stat-label">Overdue items</div></div>
    </div>

    <div class="grid grid-2" style="margin-bottom:30px;">
        <a class="quick-link" href="<?= self_url('catalog') ?>"><div class="ql-icon">📚</div><h3>Browse Resource Catalog</h3><p>Search books, reserve equipment, or grab a free PC terminal.</p></a>
        <a class="quick-link" href="<?= self_url('my_reservations') ?>"><div class="ql-icon">🗂</div><h3>My Borrows</h3><p>View your pending and active queue, or cancel a pending reservation.</p></a>
    </div>

    <div class="card">
        <h3 class="mt-0" style="color:var(--green-dark)">Recent Activity</h3>
        <?php if (empty($recent)): ?>
            <div class="empty-state"><div class="ql-icon" style="margin:0 auto 10px;">📭</div>You haven't made any reservations yet. <a href="<?= self_url('catalog') ?>">Browse the catalog</a> to get started.</div>
        <?php else: ?>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Item</th><th>Type</th><th>Qty</th><th>Due</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($recent as $r): ?>
            <tr><td><?= htmlspecialchars($r['item_name']) ?></td><td><?= htmlspecialchars($r['resource_type']) ?></td><td><?= (int)$r['quantity_borrowed'] ?></td><td><?= fmt_date($r['due_date']) ?></td>
                <td><?php if (is_overdue($r)): ?><span class="badge badge-overdue">Overdue</span><?php else: ?><span class="badge badge-<?= strtolower($r['status']) ?>"><?= $r['status'] ?></span><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
<?php break;

/* ---------------------------------------------------------------------
   STUDENT CATALOG
--------------------------------------------------------------------- */
case 'catalog': ?>
    <?php
    $search = trim($_GET['q'] ?? '');
    $tab = $_GET['tab'] ?? 'books';
    if (!in_array($tab, ['books','equipment','pcs'], true)) $tab = 'books';

    $fetch = function(array $types, string $search) use ($pdo) {
        $ph = implode(',', array_fill(0, count($types), '?'));
        $sql = "SELECT * FROM resources WHERE resource_type IN ($ph)";
        $params = $types;
        if ($search !== '') { $sql .= " AND item_name LIKE ?"; $params[] = "%$search%"; }
        $sql .= " ORDER BY item_name ASC";
        $stmt = $pdo->prepare($sql); $stmt->execute($params); return $stmt->fetchAll();
    };
    $books = $fetch(['Book'], $tab==='books' ? $search : '');
    $equipment = $fetch(['Projector','Marker'], $tab==='equipment' ? $search : '');
    $pcs = $fetch(['PC Terminal'], '');
    ?>
    <div class="page-head"><h1>Resource Catalog</h1><p>Check real-time availability and reserve what you need.</p></div>

    <div class="tabs">
        <a class="tab-btn <?= $tab==='books'?'active':'' ?>" href="<?= self_url('catalog', ['tab'=>'books']) ?>">📚 Books Collection</a>
        <a class="tab-btn <?= $tab==='equipment'?'active':'' ?>" href="<?= self_url('catalog', ['tab'=>'equipment']) ?>">🎥 Media / Equipment</a>
        <a class="tab-btn <?= $tab==='pcs'?'active':'' ?>" href="<?= self_url('catalog', ['tab'=>'pcs']) ?>">🖥 PC Workstations</a>
    </div>

    <?php if ($tab !== 'pcs'): ?>
    <form method="GET" action="<?= self_url() ?>" style="margin-bottom:20px;display:flex;gap:10px;max-width:420px;">
        <input type="hidden" name="page" value="catalog">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
        <input class="form-control" type="text" name="q" placeholder="Search <?= $tab==='books'?'books':'equipment' ?>..." value="<?= htmlspecialchars($search) ?>">
        <button class="btn btn-outline" type="submit">Search</button>
    </form>
    <?php endif; ?>

    <?php if ($tab === 'books'): ?>
        <div class="grid grid-3">
        <?php if (empty($books)): ?><p class="text-muted">No books found.</p><?php endif; ?>
        <?php foreach ($books as $b): ?>
            <div class="card">
                <span class="badge badge-<?= $b['available_qty']>0 ? ($b['available_qty']<=1?'low':'available') : 'out' ?>"><?= $b['available_qty'] ?> / <?= $b['total_qty'] ?> available</span>
                <h3 style="margin:10px 0 4px;color:var(--green-dark);font-size:1rem;"><?= htmlspecialchars($b['item_name']) ?></h3>
                <p class="text-muted" style="font-size:.82rem;margin:0 0 14px;">📍 <?= htmlspecialchars($b['item_location']) ?></p>
                <?php if ($b['available_qty'] > 0): ?>
                    <form method="POST" action="<?= self_url() ?>">
                        <?= csrf_field() ?><input type="hidden" name="do" value="reserve">
                        <input type="hidden" name="resource_id" value="<?= $b['resource_id'] ?>"><input type="hidden" name="loan_days" value="7">
                        <div class="form-row" style="align-items:end;">
                            <div class="form-group" style="max-width:90px;"><label>Qty</label><input class="form-control" type="number" name="quantity" value="1" min="1" max="<?= $b['available_qty'] ?>"></div>
                            <div class="form-group" style="flex:none;"><button class="btn btn-primary" type="submit">Reserve (7 days)</button></div>
                        </div>
                    </form>
                <?php else: ?><button class="btn btn-primary" disabled>Fully Booked</button><?php endif; ?>
            </div>
        <?php endforeach; ?>
        </div>

    <?php elseif ($tab === 'equipment'): ?>
        <div class="grid grid-3">
        <?php if (empty($equipment)): ?><p class="text-muted">No equipment found.</p><?php endif; ?>
        <?php foreach ($equipment as $e): ?>
            <div class="card">
                <span class="badge badge-<?= $e['available_qty']>0 ? ($e['available_qty']<=1?'low':'available') : 'out' ?>"><?= $e['available_qty'] ?> / <?= $e['total_qty'] ?> available</span>
                <h3 style="margin:10px 0 4px;color:var(--green-dark);font-size:1rem;"><?= htmlspecialchars($e['item_name']) ?></h3>
                <p class="text-muted" style="font-size:.82rem;margin:0 0 14px;">🏷 <?= htmlspecialchars($e['resource_type']) ?> &middot; 📍 <?= htmlspecialchars($e['item_location']) ?></p>
                <?php if ($e['available_qty'] > 0): ?>
                    <form method="POST" action="<?= self_url() ?>">
                        <?= csrf_field() ?><input type="hidden" name="do" value="reserve">
                        <input type="hidden" name="resource_id" value="<?= $e['resource_id'] ?>"><input type="hidden" name="loan_days" value="3">
                        <div class="form-row" style="align-items:end;">
                            <div class="form-group" style="max-width:90px;"><label>Qty</label><input class="form-control" type="number" name="quantity" value="1" min="1" max="<?= $e['available_qty'] ?>"></div>
                            <div class="form-group" style="flex:none;"><button class="btn btn-primary" type="submit">Reserve (3 days)</button></div>
                        </div>
                    </form>
                <?php else: ?><button class="btn btn-primary" disabled>Fully Booked</button><?php endif; ?>
            </div>
        <?php endforeach; ?>
        </div>

    <?php else: ?>
        <div class="card">
            <h3 class="mt-0" style="color:var(--green-dark);font-size:1rem;">Computer Row</h3>
            <p class="text-muted" style="margin-top:-6px;">Green = free, tap to book a 1-hour slot instantly. Gold = currently occupied.</p>
            <div class="pc-grid">
            <?php foreach ($pcs as $pc): ?>
                <?php if ($pc['available_qty'] > 0): ?>
                    <form method="POST" action="<?= self_url() ?>">
                        <?= csrf_field() ?><input type="hidden" name="do" value="reserve">
                        <input type="hidden" name="resource_id" value="<?= $pc['resource_id'] ?>"><input type="hidden" name="quantity" value="1"><input type="hidden" name="loan_days" value="0">
                        <button type="submit" class="pc-slot free"><?= htmlspecialchars($pc['item_name']) ?><span class="pc-loc"><?= htmlspecialchars($pc['item_location']) ?></span></button>
                    </form>
                <?php else: ?>
                    <button class="pc-slot occupied" disabled><?= htmlspecialchars($pc['item_name']) ?><span class="pc-loc">Occupied</span></button>
                <?php endif; ?>
            <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
<?php break;

/* ---------------------------------------------------------------------
   MY RESERVATIONS
--------------------------------------------------------------------- */
case 'my_reservations': ?>
    <?php
    $uid = $_SESSION['user_id'];
    $stmt = $pdo->prepare("SELECT r.*, res.item_name, res.resource_type, res.item_location FROM reservations r JOIN resources res ON res.resource_id=r.resource_id WHERE r.user_id=? ORDER BY FIELD(r.status,'Pending','Active','Overdue','Returned'), r.reservation_date DESC");
    $stmt->execute([$uid]);
    $reservations = $stmt->fetchAll();
    ?>
    <div class="page-head"><h1>My Borrows</h1><p>Your reservation queue — pending pickups, active borrows, and history.</p></div>
    <div class="card">
        <?php if (empty($reservations)): ?>
            <div class="empty-state"><div class="ql-icon" style="margin:0 auto 10px;">🗂</div>No reservations yet. <a href="<?= self_url('catalog') ?>">Browse the catalog</a> to reserve something.</div>
        <?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Item</th><th>Type</th><th>Location</th><th>Qty</th><th>Reserved On</th><th>Due</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($reservations as $r): $overdue = is_overdue($r); ?>
                <tr>
                    <td><?= htmlspecialchars($r['item_name']) ?></td><td><?= htmlspecialchars($r['resource_type']) ?></td><td><?= htmlspecialchars($r['item_location']) ?></td>
                    <td><?= (int)$r['quantity_borrowed'] ?></td><td><?= fmt_date($r['reservation_date']) ?></td><td><?= fmt_date($r['due_date']) ?></td>
                    <td><?php if ($overdue): ?><span class="badge badge-overdue">Overdue</span><?php else: ?><span class="badge badge-<?= strtolower($r['status']) ?>"><?= $r['status'] ?></span><?php endif; ?></td>
                    <td>
                        <?php if ($r['status'] === 'Pending'): ?>
                            <form method="POST" action="<?= self_url() ?>" onsubmit="return confirm('Cancel this reservation?');">
                                <?= csrf_field() ?><input type="hidden" name="do" value="cancel">
                                <input type="hidden" name="reservation_id" value="<?= $r['reservation_id'] ?>">
                                <button class="btn btn-danger btn-sm" type="submit">Cancel</button>
                            </form>
                        <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
<?php break;

/* ---------------------------------------------------------------------
   ADMIN DASHBOARD
--------------------------------------------------------------------- */
case 'admin_dashboard': ?>
    <?php
    $totalResources = $pdo->query("SELECT COUNT(*) FROM resources")->fetchColumn();
    $pendingCount    = $pdo->query("SELECT COUNT(*) FROM reservations WHERE status='Pending'")->fetchColumn();
    $activeCount     = $pdo->query("SELECT COUNT(*) FROM reservations WHERE status='Active'")->fetchColumn();
    $overdueCount    = $pdo->query("SELECT COUNT(*) FROM reservations WHERE status='Active' AND due_date < NOW()")->fetchColumn();
    $lowStock = $pdo->query("SELECT * FROM resources WHERE resource_type != 'PC Terminal' AND available_qty <= 1 ORDER BY available_qty ASC, item_name ASC LIMIT 6")->fetchAll();
    $recent = $pdo->query("SELECT r.*, u.fullname, res.item_name FROM reservations r JOIN users u ON u.user_id=r.user_id JOIN resources res ON res.resource_id=r.resource_id ORDER BY r.reservation_date DESC LIMIT 6")->fetchAll();
    ?>
    <div class="page-head"><h1>Admin Dashboard</h1><p>Library operations at a glance.</p></div>

    <div class="grid grid-4" style="margin-bottom:26px;">
        <div class="stat-tile"><div class="stat-num"><?= (int)$totalResources ?></div><div class="stat-label">Resource types tracked</div></div>
        <div class="stat-tile gold"><div class="stat-num"><?= (int)$pendingCount ?></div><div class="stat-label">Pending pickups</div></div>
        <div class="stat-tile"><div class="stat-num"><?= (int)$activeCount ?></div><div class="stat-label">Active borrows</div></div>
        <div class="stat-tile danger"><div class="stat-num"><?= (int)$overdueCount ?></div><div class="stat-label">Overdue items</div></div>
    </div>

    <div class="grid grid-2" style="margin-bottom:30px;">
        <a class="quick-link" href="<?= self_url('inventory') ?>"><div class="ql-icon">🗄</div><h3>Manage Inventory</h3><p>Add, edit, or remove books, hardware, and PC terminals (full CRUD).</p></a>
        <a class="quick-link" href="<?= self_url('returns') ?>"><div class="ql-icon">↩️</div><h3>Return Dispatch</h3><p>Search by student ID, update pickup/return status, and review overdue items.</p></a>
    </div>

    <div class="grid grid-2">
        <div class="card">
            <h3 class="mt-0" style="color:var(--green-dark)">Low Stock Alerts</h3>
            <?php if (empty($lowStock)): ?><p class="text-muted">Everything is well stocked. ✅</p>
            <?php else: foreach ($lowStock as $l): ?>
                <div style="display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid var(--border);font-size:.88rem;">
                    <span><?= htmlspecialchars($l['item_name']) ?></span><span class="badge badge-<?= $l['available_qty']==0?'out':'low' ?>"><?= $l['available_qty'] ?>/<?= $l['total_qty'] ?> left</span>
                </div>
            <?php endforeach; endif; ?>
        </div>
        <div class="card">
            <h3 class="mt-0" style="color:var(--green-dark)">Recent Transactions</h3>
            <?php if (empty($recent)): ?><p class="text-muted">No reservations yet.</p>
            <?php else: foreach ($recent as $r): ?>
                <div style="display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid var(--border);font-size:.85rem;">
                    <span><?= htmlspecialchars($r['fullname']) ?> &middot; <?= htmlspecialchars($r['item_name']) ?></span><span class="badge badge-<?= strtolower($r['status']) ?>"><?= $r['status'] ?></span>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
<?php break;

/* ---------------------------------------------------------------------
   ADMIN INVENTORY
--------------------------------------------------------------------- */
case 'inventory': ?>
    <?php
    $editItem = null;
    if (isset($_GET['edit'])) {
        $stmt = $pdo->prepare("SELECT * FROM resources WHERE resource_id = ?");
        $stmt->execute([(int)$_GET['edit']]);
        $editItem = $stmt->fetch();
    }
    $filterType = $_GET['type'] ?? 'all';
    $sql = "SELECT * FROM resources"; $params = [];
    if ($filterType !== 'all') { $sql .= " WHERE resource_type = ?"; $params[] = $filterType; }
    $sql .= " ORDER BY resource_type ASC, item_name ASC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params); $resources = $stmt->fetchAll();
    ?>
    <div class="page-head"><h1>Manage Inventory</h1><p>Full CRUD control over books, media/equipment, and PC terminal listings.</p></div>

    <div class="grid" style="grid-template-columns:340px 1fr; gap:22px; align-items:start;">
        <div class="card">
            <h3 class="mt-0" style="color:var(--green-dark)"><?= $editItem ? 'Edit Resource' : 'Add New Resource' ?></h3>
            <form method="POST" action="<?= self_url() ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="do" value="<?= $editItem ? 'inventory_update' : 'inventory_create' ?>">
                <?php if ($editItem): ?><input type="hidden" name="resource_id" value="<?= $editItem['resource_id'] ?>"><?php endif; ?>
                <div class="form-group"><label>Item Name</label><input class="form-control" type="text" name="item_name" required value="<?= htmlspecialchars($editItem['item_name'] ?? '') ?>"></div>
                <div class="form-group"><label>Type</label>
                    <select class="form-control" name="resource_type" required>
                        <?php foreach (['Book','Projector','Marker','PC Terminal'] as $t): ?>
                            <option value="<?= $t ?>" <?= (($editItem['resource_type'] ?? '')===$t)?'selected':'' ?>><?= $t ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-row">
                    <div class="form-group"><label>Total Qty</label><input class="form-control" type="number" name="total_qty" min="0" required value="<?= htmlspecialchars($editItem['total_qty'] ?? '1') ?>"></div>
                    <div class="form-group"><label>Available Qty</label><input class="form-control" type="number" name="available_qty" min="0" required value="<?= htmlspecialchars($editItem['available_qty'] ?? '1') ?>"></div>
                </div>
                <p class="form-hint">Available qty cannot exceed total qty. It updates automatically as students borrow/return.</p>
                <div class="form-group"><label>Location</label><input class="form-control" type="text" name="item_location" required value="<?= htmlspecialchars($editItem['item_location'] ?? '') ?>"></div>
                <button type="submit" class="btn btn-primary btn-block"><?= $editItem ? 'Save Changes' : 'Add Resource' ?></button>
                <?php if ($editItem): ?><a href="<?= self_url('inventory') ?>" class="btn btn-outline btn-block" style="margin-top:8px;">Cancel Edit</a><?php endif; ?>
            </form>
        </div>

        <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
                <h3 class="mt-0" style="color:var(--green-dark)">Current Inventory</h3>
                <div class="inline-actions">
                    <?php foreach (['all'=>'All','Book'=>'Books','Projector'=>'Projectors','Marker'=>'Markers','PC Terminal'=>'PC Terminals'] as $val=>$label): ?>
                        <a class="btn btn-sm <?= $filterType===$val?'btn-primary':'btn-outline' ?>" href="<?= self_url('inventory', ['type'=>$val]) ?>"><?= $label ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th>Item</th><th>Type</th><th>Stock</th><th>Location</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($resources as $r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r['item_name']) ?></td><td><?= htmlspecialchars($r['resource_type']) ?></td>
                        <td><span class="badge badge-<?= $r['available_qty']>0 ? ($r['available_qty']<=1?'low':'available') : 'out' ?>"><?= $r['available_qty'] ?> / <?= $r['total_qty'] ?></span></td>
                        <td><?= htmlspecialchars($r['item_location']) ?></td>
                        <td>
                            <div class="inline-actions">
                                <a class="btn btn-sm btn-outline" href="<?= self_url('inventory', ['edit'=>$r['resource_id']]) ?>">Edit</a>
                                <?php if ($r['resource_type']==='PC Terminal' && $r['available_qty']==0): ?>
                                    <form method="POST" action="<?= self_url() ?>" onsubmit="return confirm('Force-terminate this session and free the terminal?');">
                                        <?= csrf_field() ?><input type="hidden" name="do" value="inventory_terminate_pc">
                                        <input type="hidden" name="resource_id" value="<?= $r['resource_id'] ?>">
                                        <button class="btn btn-sm btn-gold" type="submit">Terminate</button>
                                    </form>
                                <?php endif; ?>
                                <form method="POST" action="<?= self_url() ?>" onsubmit="return confirm('Delete this resource permanently?');">
                                    <?= csrf_field() ?><input type="hidden" name="do" value="inventory_delete">
                                    <input type="hidden" name="resource_id" value="<?= $r['resource_id'] ?>">
                                    <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($resources)): ?><tr><td colspan="5" class="text-muted" style="text-align:center;">No resources in this category.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    </div>
<?php break;

/* ---------------------------------------------------------------------
   ADMIN RETURNS
--------------------------------------------------------------------- */
case 'returns': ?>
    <?php
    $search = trim($_GET['q'] ?? '');
    $sql = "SELECT r.*, u.fullname, u.student_id, res.item_name, res.item_location FROM reservations r JOIN users u ON u.user_id=r.user_id JOIN resources res ON res.resource_id=r.resource_id WHERE r.status IN ('Pending','Active','Overdue')";
    $params = [];
    if ($search !== '') { $sql .= " AND (u.student_id LIKE ? OR u.fullname LIKE ?)"; $params[] = "%$search%"; $params[] = "%$search%"; }
    $sql .= " ORDER BY FIELD(r.status,'Pending','Active','Overdue'), r.due_date ASC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params); $queue = $stmt->fetchAll();

    $overdueList = $pdo->query("SELECT r.*, u.fullname, u.student_id, res.item_name FROM reservations r JOIN users u ON u.user_id=r.user_id JOIN resources res ON res.resource_id=r.resource_id WHERE r.status='Active' AND r.due_date < NOW() ORDER BY r.due_date ASC")->fetchAll();
    ?>
    <div class="page-head"><h1>Return Dispatch</h1><p>Search a student to pick up or return an item, or review the overdue report below.</p></div>

    <form method="GET" action="<?= self_url() ?>" style="margin-bottom:20px;display:flex;gap:10px;max-width:460px;">
        <input type="hidden" name="page" value="returns">
        <input class="form-control" type="text" name="q" placeholder="Search by Student ID or name..." value="<?= htmlspecialchars($search) ?>">
        <button class="btn btn-outline" type="submit">Search</button>
        <?php if ($search): ?><a class="btn btn-ghost" style="color:var(--green) !important;" href="<?= self_url('returns') ?>">Clear</a><?php endif; ?>
    </form>

    <div class="card" style="margin-bottom:26px;">
        <h3 class="mt-0" style="color:var(--green-dark)">Pending &amp; Active Requests</h3>
        <?php if (empty($queue)): ?><p class="text-muted">No matching pending or active requests.</p>
        <?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Student</th><th>Item</th><th>Qty</th><th>Due</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($queue as $r): $overdue = is_overdue($r); ?>
                <tr>
                    <td><?= htmlspecialchars($r['fullname']) ?><br><span class="text-muted" style="font-size:.78rem;"><?= htmlspecialchars($r['student_id']) ?></span></td>
                    <td><?= htmlspecialchars($r['item_name']) ?><br><span class="text-muted" style="font-size:.78rem;"><?= htmlspecialchars($r['item_location']) ?></span></td>
                    <td><?= (int)$r['quantity_borrowed'] ?></td><td><?= fmt_date($r['due_date']) ?></td>
                    <td><?php if ($overdue): ?><span class="badge badge-overdue">Overdue</span><?php else: ?><span class="badge badge-<?= strtolower($r['status']) ?>"><?= $r['status'] ?></span><?php endif; ?></td>
                    <td>
                        <div class="inline-actions">
                            <?php if ($r['status']==='Pending'): ?>
                                <form method="POST" action="<?= self_url() ?>">
                                    <?= csrf_field() ?><input type="hidden" name="do" value="return_update">
                                    <input type="hidden" name="reservation_id" value="<?= $r['reservation_id'] ?>"><input type="hidden" name="new_status" value="Active">
                                    <button class="btn btn-sm btn-primary" type="submit">Mark Active (Picked Up)</button>
                                </form>
                            <?php else: ?>
                                <form method="POST" action="<?= self_url() ?>">
                                    <?= csrf_field() ?><input type="hidden" name="do" value="return_update">
                                    <input type="hidden" name="reservation_id" value="<?= $r['reservation_id'] ?>"><input type="hidden" name="new_status" value="Returned">
                                    <button class="btn btn-sm btn-gold" type="submit">Mark Returned</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>

    <div class="card">
        <h3 class="mt-0" style="color:var(--green-dark)">⚠ Overdue Report</h3>
        <p class="text-muted" style="margin-top:-6px;">Active items past their due date, flagged for follow-up.</p>
        <?php if (empty($overdueList)): ?><p class="text-muted">No overdue items right now. ✅</p>
        <?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Student</th><th>Item</th><th>Due</th><th>Days Overdue</th><th>Est. Fine</th></tr></thead>
            <tbody>
            <?php foreach ($overdueList as $o): $daysLate = max(1, ceil((time()-strtotime($o['due_date']))/86400)); $fine = $daysLate*5; ?>
                <tr>
                    <td><?= htmlspecialchars($o['fullname']) ?> (<?= htmlspecialchars($o['student_id']) ?>)</td>
                    <td><?= htmlspecialchars($o['item_name']) ?></td><td><?= fmt_date($o['due_date']) ?></td>
                    <td><span class="badge badge-overdue"><?= $daysLate ?> day(s)</span></td><td>₱<?= number_format($fine,2) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
<?php break;

default: ?>
    <div class="card"><h1>Page not found</h1><p><a href="<?= self_url('home') ?>">Go back home</a></p></div>
<?php endswitch; ?>

</div>
</main>

<footer class="site-footer">
    <div class="container footer-wrap">
        <div><strong>TMRRS</strong> &mdash; Tamaraw Media and Resource Reservation System
            <div class="footer-sub">FEU Institute of Technology &middot; Department of Information Technology</div>
        </div>
        <div class="footer-sub">CCS0043 &middot; Application Development and Emerging Technologies &middot; TC26</div>
    </div>
</footer>

</body>
</html>
