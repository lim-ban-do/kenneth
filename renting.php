<?php
/* ============================================================================
   PRMS — RENT COLLECTION MODULE
   ----------------------------------------------------------------------------
   Single-file module: PHP (backend + AJAX API) + HTML + CSS + JS (frontend).

   FEATURES
     1. Rent payment recording
     2. Payment history (filterable)
     3. Outstanding balance tracking
     4. Due date management
     5. Late payment monitoring
     6. Receipt generation (printable / save-as-PDF)
     7. Monthly rent summaries

   SETUP (XAMPP / WAMP)
     1. Drop this file anywhere under htdocs, e.g. htdocs/prms/rent-collection.php
     2. Edit the DB_* constants below if your MySQL credentials differ.
     3. Open http://localhost/prms/rent-collection.php in the browser.
        Tables are created automatically on first run, and a small set of
        demo properties/tenants/payments is seeded so the screen isn't empty.
     4. To wire this into the existing PRMS auth/session system, see the
        commented-out guard right under the DB config.

   This file deliberately re-uses the PRMS visual language (Inter font,
   Font Awesome icons, Chart.js, the --primary blue) so it drops into the
   rest of the app without looking like a different product.
   ============================================================================ */

error_reporting(E_ALL);
ini_set('display_errors', '1'); // turn this OFF in production

date_default_timezone_set('Africa/Lusaka');

// ---- Database configuration — edit to match your setup -------------------
define('DB_HOST', 'localhost');
define('DB_NAME', 'prms_db');
define('DB_USER', 'root');
define('DB_PASS', '');

// ---- OPTIONAL: integrate with the existing PRMS session/auth -------------
// Uncomment and adjust once this module lives alongside auth.js / login.php
// session_start();
// if (empty($_SESSION['user']) || !in_array($_SESSION['user']['role'], ['super_admin', 'landlord'])) {
//     header('Location: login.php');
//     exit;
// }

// ============================================================================
//  DATABASE LAYER
// ============================================================================

function db(): mysqli
{
    static $mysqli = null;
    if ($mysqli === null) {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $tmp = new mysqli(DB_HOST, DB_USER, DB_PASS);
            $tmp->query("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $tmp->close();

            $mysqli = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
            $mysqli->set_charset('utf8mb4');
        } catch (mysqli_sql_exception $e) {
            http_response_code(500);
            header('Content-Type: application/json');
            die(json_encode(['ok' => false, 'error' => 'Database connection failed: ' . $e->getMessage()]));
        }
    }
    return $mysqli;
}

function migrate(): void
{
    $pdo = db();

    $pdo->query("CREATE TABLE IF NOT EXISTS rcm_properties (
        id INT AUTO_INCREMENT PRIMARY KEY,
        property_name VARCHAR(120) NOT NULL,
        unit_no VARCHAR(50) DEFAULT NULL,
        address VARCHAR(255) DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->query("CREATE TABLE IF NOT EXISTS rcm_tenants (
        id INT AUTO_INCREMENT PRIMARY KEY,
        full_name VARCHAR(120) NOT NULL,
        phone VARCHAR(30) DEFAULT NULL,
        email VARCHAR(120) DEFAULT NULL,
        property_id INT NOT NULL,
        monthly_rent DECIMAL(12,2) NOT NULL DEFAULT 0,
        due_day TINYINT UNSIGNED NOT NULL DEFAULT 5,
        lease_start DATE NOT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (property_id) REFERENCES rcm_properties(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->query("CREATE TABLE IF NOT EXISTS rcm_payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        payment_date DATE NOT NULL,
        period_month TINYINT UNSIGNED NOT NULL,
        period_year SMALLINT UNSIGNED NOT NULL,
        method ENUM('cash','mobile_money','bank_transfer','cheque','other') NOT NULL DEFAULT 'cash',
        receipt_no VARCHAR(40) NOT NULL UNIQUE,
        notes VARCHAR(255) DEFAULT NULL,
        recorded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (tenant_id) REFERENCES rcm_tenants(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $count = (int) $pdo->query("SELECT COUNT(*) c FROM rcm_properties")->fetch_assoc()['c'];
    if ($count === 0) {
        seedDemoData($pdo);
    }
}

function seedDemoData(mysqli $pdo): void
{
    $pdo->query("INSERT INTO rcm_properties (property_name, unit_no, address) VALUES
        ('Kabulonga Apartments', 'A1', 'Plot 14, Kabulonga, Lusaka'),
        ('Kabulonga Apartments', 'A2', 'Plot 14, Kabulonga, Lusaka'),
        ('Northmead House', 'Main House', 'Northmead, Lusaka'),
        ('Roma Court', 'B3', 'Roma, Lusaka')");

    $pdo->query("INSERT INTO rcm_tenants (full_name, phone, email, property_id, monthly_rent, due_day, lease_start, status) VALUES
        ('Chanda Mwansa', '0977123456', 'chanda.mwansa@example.com', 1, 4500.00, 5, '2025-09-01', 'active'),
        ('Bwalya Tembo', '0966234567', 'bwalya.tembo@example.com', 2, 4500.00, 5, '2025-11-01', 'active'),
        ('Mutale Banda', '0955345678', 'mutale.banda@example.com', 3, 7800.00, 1, '2025-06-01', 'active'),
        ('Natasha Phiri', '0976456789', 'natasha.phiri@example.com', 4, 5200.00, 10, '2026-01-01', 'active')");

    $pdo->query("INSERT INTO rcm_payments (tenant_id, amount, payment_date, period_month, period_year, method, receipt_no, notes) VALUES
        (1, 4500.00, '2026-04-04', 4, 2026, 'mobile_money', 'RCPT-20260404-A1B2C3', 'Paid via MTN MoMo'),
        (1, 4500.00, '2026-05-05', 5, 2026, 'mobile_money', 'RCPT-20260505-D4E5F6', NULL),
        (2, 4500.00, '2026-05-07', 5, 2026, 'cash', 'RCPT-20260507-G7H8I9', NULL),
        (3, 7800.00, '2026-05-02', 5, 2026, 'bank_transfer', 'RCPT-20260502-J1K2L3', NULL)");
}

// ============================================================================
//  BUSINESS LOGIC HELPERS
// ============================================================================

/** All [year, month] periods from a tenant's lease_start up to $asOf, inclusive. */
function monthsElapsed(string $leaseStart, ?string $asOf = null): array
{
    $start = new DateTime(date('Y-m-01', strtotime($leaseStart)));
    $end   = new DateTime(date('Y-m-01', strtotime($asOf ?? 'now')));
    $periods = [];
    while ($start <= $end) {
        $periods[] = [(int) $start->format('Y'), (int) $start->format('n')];
        $start->modify('+1 month');
    }
    return $periods;
}

/** Outstanding balance + late status for a single tenant. */
function tenantBalance(mysqli $pdo, array $tenant, ?string $asOf = null): array
{
    $periods = monthsElapsed($tenant['lease_start'], $asOf);
    $expected = count($periods) * (float) $tenant['monthly_rent'];

    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) paid FROM rcm_payments WHERE tenant_id = ?");
    $stmt->execute([$tenant['id']]);
    $paid = (float) $stmt->get_result()->fetch_assoc()['paid'];

    $balance = round($expected - $paid, 2);

    $now = $asOf ? new DateTime($asOf) : new DateTime();
    $stmt = $pdo->prepare("SELECT COUNT(*) c FROM rcm_payments WHERE tenant_id = ? AND period_month = ? AND period_year = ?");
    $stmt->execute([$tenant['id'], (int) $now->format('n'), (int) $now->format('Y')]);
    $paidCurrentPeriod = ((int) $stmt->get_result()->fetch_assoc()['c']) > 0;

    $dueDay  = max(1, min(28, (int) $tenant['due_day']));
    $dueDate = new DateTime($now->format('Y-m-') . str_pad((string) $dueDay, 2, '0', STR_PAD_LEFT));
    $today   = new DateTime($now->format('Y-m-d'));

    $isLate   = !$paidCurrentPeriod && $today > $dueDate;
    $daysLate = $isLate ? $today->diff($dueDate)->days : 0;

    return [
        'expected'            => round($expected, 2),
        'paid'                => round($paid, 2),
        'balance'             => $balance,
        'paid_current_period' => $paidCurrentPeriod,
        'is_late'             => $isLate,
        'days_late'           => $daysLate,
        'due_date'            => $dueDate->format('Y-m-d'),
    ];
}

/** Generate a unique receipt number, retrying on the rare collision. */
function generateReceiptNo(mysqli $pdo): string
{
    for ($i = 0; $i < 5; $i++) {
        $candidate = 'RCPT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $check = $pdo->prepare("SELECT COUNT(*) c FROM rcm_payments WHERE receipt_no = ?");
        $check->execute([$candidate]);
        if ((int) $check->get_result()->fetch_assoc()['c'] === 0) {
            return $candidate;
        }
    }
    throw new Exception('Could not generate a unique receipt number, please try again.');
}

// ============================================================================
//  AJAX API  (everything below runs before any HTML is sent)
// ============================================================================

migrate();

if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    $pdo = db();

    try {
        switch ($_GET['action']) {

            // ---- Reference data ------------------------------------------------
            case 'list_properties':
                echo json_encode(['ok' => true, 'data' => $pdo->query(
                    "SELECT * FROM rcm_properties ORDER BY property_name, unit_no"
                )->fetch_all(MYSQLI_ASSOC)]);
                break;

            case 'list_tenants':
                echo json_encode(['ok' => true, 'data' => $pdo->query(
                    "SELECT t.*, p.property_name, p.unit_no
                     FROM rcm_tenants t JOIN rcm_properties p ON p.id = t.property_id
                     ORDER BY t.full_name"
                )->fetch_all(MYSQLI_ASSOC)]);
                break;

            // ---- Property / tenant management ----------------------------------
            case 'add_property':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required');
                $name = trim($_POST['property_name'] ?? '');
                if ($name === '') throw new Exception('Property name is required.');
                $stmt = $pdo->prepare("INSERT INTO rcm_properties (property_name, unit_no, address) VALUES (?,?,?)");
                $stmt->execute([$name, trim($_POST['unit_no'] ?? '') ?: null, trim($_POST['address'] ?? '') ?: null]);
                echo json_encode(['ok' => true, 'id' => $pdo->insert_id]);
                break;

            case 'add_tenant':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required');
                $name       = trim($_POST['full_name'] ?? '');
                $propertyId = (int) ($_POST['property_id'] ?? 0);
                $rent       = (float) ($_POST['monthly_rent'] ?? 0);
                $dueDay     = max(1, min(28, (int) ($_POST['due_day'] ?? 5)));
                $leaseStart = $_POST['lease_start'] ?? date('Y-m-d');

                if ($name === '' || $propertyId <= 0 || $rent <= 0) {
                    throw new Exception('Tenant name, property and a valid rent amount are required.');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO rcm_tenants (full_name, phone, email, property_id, monthly_rent, due_day, lease_start)
                     VALUES (?,?,?,?,?,?,?)"
                );
                $stmt->execute([
                    $name,
                    trim($_POST['phone'] ?? '') ?: null,
                    trim($_POST['email'] ?? '') ?: null,
                    $propertyId, $rent, $dueDay, $leaseStart,
                ]);
                echo json_encode(['ok' => true, 'id' => $pdo->insert_id]);
                break;

            case 'update_tenant':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required');
                $id = (int) ($_POST['id'] ?? 0);
                if ($id <= 0) throw new Exception('Invalid tenant.');
                $rent   = (float) ($_POST['monthly_rent'] ?? 0);
                $dueDay = max(1, min(28, (int) ($_POST['due_day'] ?? 5)));
                $status = in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
                if ($rent <= 0) throw new Exception('Monthly rent must be greater than zero.');
                $stmt = $pdo->prepare("UPDATE rcm_tenants SET monthly_rent = ?, due_day = ?, status = ? WHERE id = ?");
                $stmt->execute([$rent, $dueDay, $status, $id]);
                echo json_encode(['ok' => true]);
                break;

            // ---- 1. Rent payment recording --------------------------------------
            case 'record_payment':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required');
                $tenantId    = (int) ($_POST['tenant_id'] ?? 0);
                $amount      = (float) ($_POST['amount'] ?? 0);
                $paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
                $periodMonth = (int) ($_POST['period_month'] ?? date('n'));
                $periodYear  = (int) ($_POST['period_year'] ?? date('Y'));
                $method      = $_POST['method'] ?? 'cash';
                $notes       = trim($_POST['notes'] ?? '');

                if ($tenantId <= 0) throw new Exception('Please select a tenant.');
                if ($amount <= 0) throw new Exception('Amount must be greater than zero.');
                if (!in_array($method, ['cash', 'mobile_money', 'bank_transfer', 'cheque', 'other'], true)) {
                    $method = 'other';
                }

                $tenantCheck = $pdo->prepare("SELECT id FROM rcm_tenants WHERE id = ?");
                $tenantCheck->execute([$tenantId]);
                if (!$tenantCheck->get_result()->fetch_assoc()) throw new Exception('Tenant not found.');

                $receiptNo = generateReceiptNo($pdo);

                $stmt = $pdo->prepare(
                    "INSERT INTO rcm_payments (tenant_id, amount, payment_date, period_month, period_year, method, receipt_no, notes)
                     VALUES (?,?,?,?,?,?,?,?)"
                );
                $stmt->execute([$tenantId, $amount, $paymentDate, $periodMonth, $periodYear, $method, $receiptNo, $notes ?: null]);

                echo json_encode(['ok' => true, 'payment_id' => $pdo->insert_id, 'receipt_no' => $receiptNo]);
                break;

            // ---- 2. Payment history ----------------------------------------------
            case 'payment_history':
                $where = [];
                $params = [];
                if (!empty($_GET['tenant_id']))   { $where[] = 'pay.tenant_id = ?';        $params[] = $_GET['tenant_id']; }
                if (!empty($_GET['property_id'])) { $where[] = 'p.id = ?';                 $params[] = $_GET['property_id']; }
                if (!empty($_GET['month']))       { $where[] = 'pay.period_month = ?';     $params[] = $_GET['month']; }
                if (!empty($_GET['year']))        { $where[] = 'pay.period_year = ?';      $params[] = $_GET['year']; }
                if (!empty($_GET['q'])) {
                    $where[] = '(t.full_name LIKE ? OR pay.receipt_no LIKE ?)';
                    $params[] = '%' . $_GET['q'] . '%';
                    $params[] = '%' . $_GET['q'] . '%';
                }

                $sql = "SELECT pay.*, t.full_name, p.property_name, p.unit_no
                        FROM rcm_payments pay
                        JOIN rcm_tenants t ON t.id = pay.tenant_id
                        JOIN rcm_properties p ON p.id = t.property_id";
                if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
                $sql .= ' ORDER BY pay.payment_date DESC, pay.id DESC LIMIT 300';

                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                echo json_encode(['ok' => true, 'data' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
                break;

            // ---- 6. Receipt generation --------------------------------------------
            case 'receipt':
                $id = (int) ($_GET['id'] ?? 0);
                $stmt = $pdo->prepare(
                    "SELECT pay.*, t.full_name, t.phone, t.email, p.property_name, p.unit_no, p.address
                     FROM rcm_payments pay
                     JOIN rcm_tenants t ON t.id = pay.tenant_id
                     JOIN rcm_properties p ON p.id = t.property_id
                     WHERE pay.id = ?"
                );
                $stmt->execute([$id]);
                $row = $stmt->get_result()->fetch_assoc();
                if (!$row) throw new Exception('Receipt not found.');
                echo json_encode(['ok' => true, 'data' => $row]);
                break;

            // ---- 3 & 4 & 5. Outstanding balances, due dates, late monitoring -----
            case 'tenant_balances':
                $tenants = $pdo->query(
                    "SELECT t.*, p.property_name, p.unit_no
                     FROM rcm_tenants t JOIN rcm_properties p ON p.id = t.property_id
                     WHERE t.status = 'active' ORDER BY t.full_name"
                )->fetch_all(MYSQLI_ASSOC);
                $result = [];
                foreach ($tenants as $t) {
                    $result[] = array_merge($t, tenantBalance($pdo, $t));
                }
                echo json_encode(['ok' => true, 'data' => $result]);
                break;

            // ---- Dashboard cards ---------------------------------------------------
            case 'dashboard_summary':
                $now = new DateTime();
                $month = (int) $now->format('n');
                $year  = (int) $now->format('Y');

                $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) c FROM rcm_payments WHERE period_month=? AND period_year=?");
                $stmt->execute([$month, $year]);
                $collectedThisMonth = (float) $stmt->get_result()->fetch_assoc()['c'];

                $tenants = $pdo->query("SELECT * FROM rcm_tenants WHERE status = 'active'")->fetch_all(MYSQLI_ASSOC);
                $expectedThisMonth = 0.0;
                $lateCount = 0;
                $totalOutstanding = 0.0;
                foreach ($tenants as $t) {
                    $expectedThisMonth += (float) $t['monthly_rent'];
                    $bal = tenantBalance($pdo, $t);
                    if ($bal['is_late']) $lateCount++;
                    $totalOutstanding += max(0, $bal['balance']);
                }
                $rate = $expectedThisMonth > 0 ? round($collectedThisMonth / $expectedThisMonth * 100, 1) : 0;

                echo json_encode(['ok' => true, 'data' => [
                    'collected_this_month' => $collectedThisMonth,
                    'expected_this_month'  => $expectedThisMonth,
                    'collection_rate'      => $rate,
                    'late_count'           => $lateCount,
                    'active_tenants'       => count($tenants),
                    'total_outstanding'    => round($totalOutstanding, 2),
                ]]);
                break;

            // ---- Trailing 6-month chart for the Dashboard tab ----------------------
            case 'monthly_chart':
                $months = [];
                for ($i = 5; $i >= 0; $i--) {
                    $d = new DateTime("first day of -$i month");
                    $months[] = ['y' => (int) $d->format('Y'), 'm' => (int) $d->format('n'), 'label' => $d->format('M')];
                }
                $out = [];
                foreach ($months as $mm) {
                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) c FROM rcm_payments WHERE period_month=? AND period_year=?");
                    $stmt->execute([$mm['m'], $mm['y']]);
                    $out[] = ['label' => $mm['label'], 'collected' => (float) $stmt->get_result()->fetch_assoc()['c']];
                }
                echo json_encode(['ok' => true, 'data' => $out]);
                break;

            // ---- 7. Monthly rent summaries (dedicated tab, any month/year) ---------
            case 'monthly_summary':
                $month = (int) ($_GET['month'] ?? date('n'));
                $year  = (int) ($_GET['year'] ?? date('Y'));

                $tenants = $pdo->query(
                    "SELECT t.*, p.property_name, p.unit_no
                     FROM rcm_tenants t JOIN rcm_properties p ON p.id = t.property_id
                     WHERE t.status = 'active' ORDER BY t.full_name"
                )->fetch_all(MYSQLI_ASSOC);

                $rows = [];
                $totalExpected = 0.0;
                $totalCollected = 0.0;
                $paidCount = 0;
                $byProperty = [];

                foreach ($tenants as $t) {
                    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) c FROM rcm_payments WHERE tenant_id=? AND period_month=? AND period_year=?");
                    $stmt->execute([$t['id'], $month, $year]);
                    $collected = (float) $stmt->get_result()->fetch_assoc()['c'];
                    $paid = $collected > 0;
                    if ($paid) $paidCount++;

                    $totalExpected  += (float) $t['monthly_rent'];
                    $totalCollected += $collected;

                    $propName = $t['property_name'];
                    if (!isset($byProperty[$propName])) $byProperty[$propName] = ['expected' => 0.0, 'collected' => 0.0];
                    $byProperty[$propName]['expected']  += (float) $t['monthly_rent'];
                    $byProperty[$propName]['collected'] += $collected;

                    $rows[] = [
                        'tenant_id'    => $t['id'],
                        'full_name'    => $t['full_name'],
                        'property_name'=> $propName,
                        'unit_no'      => $t['unit_no'],
                        'monthly_rent' => (float) $t['monthly_rent'],
                        'collected'    => $collected,
                        'paid'         => $paid,
                    ];
                }

                $propertyBreakdown = [];
                foreach ($byProperty as $name => $v) {
                    $propertyBreakdown[] = ['property' => $name, 'expected' => $v['expected'], 'collected' => $v['collected']];
                }

                echo json_encode(['ok' => true, 'data' => [
                    'month' => $month, 'year' => $year,
                    'total_expected' => round($totalExpected, 2),
                    'total_collected' => round($totalCollected, 2),
                    'rate' => $totalExpected > 0 ? round($totalCollected / $totalExpected * 100, 1) : 0,
                    'paid_count' => $paidCount,
                    'tenant_count' => count($tenants),
                    'tenants' => $rows,
                    'by_property' => $propertyBreakdown,
                ]]);
                break;

            default:
                throw new Exception('Unknown action.');
        }
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Page render reaches here only when no ?action= was requested.
db();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rent Collection — PRMS</title>
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🏠</text></svg>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root{
  --primary:#1a73e8; --primary-dark:#1557b0; --primary-light:#e8f0fe;
  --success:#16a34a; --success-light:#e8f8ee;
  --warning:#d97706; --warning-light:#fef3e2;
  --danger:#dc2626;  --danger-light:#fdeaea;
  --gray-50:#f8fafc; --gray-100:#f1f5f9; --gray-200:#e2e8f0; --gray-300:#cbd5e1;
  --gray-400:#94a3b8; --gray-500:#64748b; --gray-600:#475569; --gray-700:#334155;
  --gray-800:#1e293b; --gray-900:#0f172a;
  --radius:10px; --radius-sm:6px;
  --shadow:0 1px 3px rgba(0,0,0,.08),0 1px 2px rgba(0,0,0,.06);
  --shadow-md:0 8px 24px rgba(15,23,42,.08);
  --font-sans:'Inter','Segoe UI',sans-serif;
}
*{box-sizing:border-box;}
body{margin:0;font-family:var(--font-sans);background:var(--gray-50);color:var(--gray-800);-webkit-font-smoothing:antialiased;}
a{color:inherit;text-decoration:none;}
.hidden{display:none !important;}
.container{max-width:1200px;margin:0 auto;padding:0 24px;}

/* ---- Sidebar ---- */
.sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:var(--gray-900);display:flex;flex-direction:column;z-index:50;overflow-y:auto;}
.sidebar-brand{display:flex;align-items:center;gap:12px;padding:20px;border-bottom:1px solid rgba(255,255,255,.08);}
.sidebar-brand .brand-icon{width:40px;height:40px;border-radius:10px;background:var(--primary);display:flex;align-items:center;justify-content:center;flex-shrink:0;}
.sidebar-brand .brand-icon i{font-size:1.1rem;color:#fff;}
.sidebar-brand .name{font-weight:700;font-size:1.05rem;color:#fff;line-height:1.2;}
.sidebar-brand .module{font-weight:500;color:#94a3b8;font-size:.78rem;line-height:1.2;}
.sidebar-nav{padding:18px 12px;flex:1;}
.nav-section{margin-bottom:22px;}
.nav-section-label{padding:0 12px;margin-bottom:8px;font-size:.68rem;font-weight:700;letter-spacing:.06em;color:#64748b;text-transform:uppercase;}
.tab-btn{display:flex;align-items:center;gap:10px;width:100%;padding:10px 12px;border:none;background:none;border-radius:var(--radius-sm);font-family:var(--font-sans);font-size:.86rem;font-weight:600;color:#cbd5e1;cursor:pointer;white-space:nowrap;text-align:left;transition:.15s;margin-bottom:2px;}
.tab-btn i{width:16px;text-align:center;font-size:.92rem;}
.tab-btn:hover{color:#fff;background:rgba(255,255,255,.06);}
.tab-btn.active{color:#fff;background:var(--primary);}
.tab-panel{padding:28px 0 60px;}

/* ---- Main area (offset by sidebar) ---- */
.main-wrap{margin-left:260px;min-height:100vh;}
.content-topbar{background:#fff;border-bottom:1px solid var(--gray-200);position:sticky;top:0;z-index:40;}
.content-topbar .inner{display:flex;align-items:center;justify-content:flex-end;height:64px;}
.content-topbar .date{font-size:.85rem;color:var(--gray-500);}
@media (max-width:900px){
  .sidebar{width:210px;}
  .main-wrap{margin-left:210px;}
}

/* ---- Cards / grid ---- */
.grid{display:grid;gap:18px;}
.grid.cols-4{grid-template-columns:repeat(4,1fr);}
.grid.cols-2{grid-template-columns:1fr 1fr;}
.grid.cols-3{grid-template-columns:repeat(3,1fr);}
@media (max-width:900px){.grid.cols-4{grid-template-columns:repeat(2,1fr);}.grid.cols-2,.grid.cols-3{grid-template-columns:1fr;}}

.card{background:#fff;border:1px solid var(--gray-200);border-radius:var(--radius);padding:20px;box-shadow:var(--shadow);}
.card h3{margin:0 0 16px;font-size:.95rem;font-weight:700;color:var(--gray-900);display:flex;align-items:center;gap:8px;}
.card h3 i{color:var(--primary);}
.card .sub{font-size:.8rem;color:var(--gray-500);margin-top:-10px;margin-bottom:16px;}

.stat-card{background:#fff;border:1px solid var(--gray-200);border-radius:var(--radius);padding:18px 20px;box-shadow:var(--shadow);}
.stat-card .label{font-size:.78rem;color:var(--gray-500);font-weight:600;text-transform:uppercase;letter-spacing:.03em;}
.stat-card .value{font-size:1.6rem;font-weight:800;color:var(--gray-900);margin-top:6px;}
.stat-card .value.success{color:var(--success);}
.stat-card .value.danger{color:var(--danger);}
.stat-card .footnote{font-size:.78rem;color:var(--gray-500);margin-top:4px;}
.stat-card .icon{float:right;width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:1rem;}
.icon.blue{background:var(--primary-light);color:var(--primary);}
.icon.green{background:var(--success-light);color:var(--success);}
.icon.amber{background:var(--warning-light);color:var(--warning);}
.icon.red{background:var(--danger-light);color:var(--danger);}

/* ---- Forms ---- */
.form-group{margin-bottom:16px;}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:14px;}
@media (max-width:640px){.form-row{grid-template-columns:1fr;}}
label{display:block;font-size:.82rem;font-weight:600;color:var(--gray-700);margin-bottom:6px;}
input,select,textarea{width:100%;padding:10px 12px;border:1px solid var(--gray-300);border-radius:var(--radius-sm);font-family:var(--font-sans);font-size:.9rem;color:var(--gray-900);background:#fff;}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--primary);box-shadow:0 0 0 3px var(--primary-light);}
textarea{resize:vertical;min-height:70px;}
.help{font-size:.76rem;color:var(--gray-500);margin-top:4px;}

/* ---- Buttons ---- */
.btn{display:inline-flex;align-items:center;gap:8px;padding:10px 18px;border-radius:var(--radius-sm);font-family:var(--font-sans);font-size:.86rem;font-weight:600;border:1px solid transparent;cursor:pointer;transition:.15s;}
.btn-primary{background:var(--primary);color:#fff;}
.btn-primary:hover{background:var(--primary-dark);}
.btn-secondary{background:var(--gray-100);color:var(--gray-700);border-color:var(--gray-200);}
.btn-secondary:hover{background:var(--gray-200);}
.btn-outline{background:#fff;color:var(--primary);border-color:var(--primary-light);}
.btn-outline:hover{background:var(--primary-light);}
.btn-sm{padding:6px 12px;font-size:.78rem;}
.btn:disabled{opacity:.6;cursor:not-allowed;}
.btn-icon{width:34px;height:34px;padding:0;justify-content:center;border-radius:var(--radius-sm);background:var(--gray-100);color:var(--gray-600);border:1px solid var(--gray-200);}
.btn-icon:hover{background:var(--gray-200);}

/* ---- Tables ---- */
.table-wrap{overflow-x:auto;}
table{width:100%;border-collapse:collapse;font-size:.86rem;}
thead th{text-align:left;padding:10px 14px;background:var(--gray-50);color:var(--gray-500);font-weight:600;text-transform:uppercase;font-size:.72rem;letter-spacing:.03em;border-bottom:1px solid var(--gray-200);white-space:nowrap;}
tbody td{padding:12px 14px;border-bottom:1px solid var(--gray-100);color:var(--gray-800);vertical-align:middle;}
tbody tr:hover{background:var(--gray-50);}
.muted{color:var(--gray-500);}
.mono{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:.82rem;}
.empty-row td{text-align:center;color:var(--gray-400);padding:36px 0;}

/* ---- Badges ---- */
.badge{display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:999px;font-size:.74rem;font-weight:700;white-space:nowrap;}
.badge.green{background:var(--success-light);color:var(--success);}
.badge.red{background:var(--danger-light);color:var(--danger);}
.badge.amber{background:var(--warning-light);color:var(--warning);}
.badge.gray{background:var(--gray-100);color:var(--gray-600);}

/* ---- Filter bar ---- */
.filter-bar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px;align-items:flex-end;}
.filter-bar .field{min-width:150px;}
.filter-bar .field.grow{flex:1;min-width:200px;}

/* ---- Toast ---- */
#toast-stack{position:fixed;top:80px;right:24px;z-index:1000;display:flex;flex-direction:column;gap:10px;}
.toast{background:var(--gray-900);color:#fff;padding:12px 18px;border-radius:var(--radius-sm);box-shadow:var(--shadow-md);font-size:.86rem;display:flex;align-items:center;gap:10px;min-width:220px;animation:slideIn .2s ease;}
.toast.success{background:var(--success);}
.toast.error{background:var(--danger);}
@keyframes slideIn{from{transform:translateX(20px);opacity:0;}to{transform:translateX(0);opacity:1;}}

/* ---- Modal ---- */
.modal-overlay{position:fixed;inset:0;background:rgba(15,23,42,.5);display:flex;align-items:center;justify-content:center;z-index:900;padding:20px;}
.modal{background:#fff;border-radius:var(--radius);max-width:420px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:var(--shadow-md);}
.modal-head{display:flex;justify-content:space-between;align-items:center;padding:18px 20px;border-bottom:1px solid var(--gray-200);}
.modal-head h3{margin:0;font-size:1rem;}
.modal-body{padding:20px;}
.modal-foot{padding:14px 20px;border-top:1px solid var(--gray-200);display:flex;justify-content:flex-end;gap:10px;}
.modal-close{background:none;border:none;font-size:1.1rem;color:var(--gray-400);cursor:pointer;}

/* ---- Receipt ---- */
.receipt{border:1px dashed var(--gray-300);border-radius:var(--radius-sm);padding:20px;}
.receipt .r-head{text-align:center;margin-bottom:14px;}
.receipt .r-head i{font-size:1.6rem;color:var(--primary);}
.receipt .r-head h4{margin:6px 0 0;font-size:1.05rem;color:var(--gray-900);}
.receipt .r-head p{margin:2px 0;font-size:.76rem;color:var(--gray-500);}
.receipt .r-row{display:flex;justify-content:space-between;padding:6px 0;font-size:.85rem;border-bottom:1px solid var(--gray-100);}
.receipt .r-row span:first-child{color:var(--gray-500);}
.receipt .r-amount{text-align:center;margin:14px 0;}
.receipt .r-amount .amt{font-size:1.8rem;font-weight:800;color:var(--primary);}
.receipt .r-amount .lbl{font-size:.76rem;color:var(--gray-500);text-transform:uppercase;letter-spacing:.04em;}
.receipt .r-foot{text-align:center;margin-top:14px;font-size:.74rem;color:var(--gray-400);}

@media print{
  body *{visibility:hidden;}
  #print-area, #print-area *{visibility:visible;}
  #print-area{position:absolute;top:0;left:0;width:100%;}
}

/* progress bar used for collection rate */
.progress{height:6px;background:var(--gray-100);border-radius:999px;overflow:hidden;margin-top:8px;}
.progress > div{height:100%;background:var(--primary);}

.editable-cell input{width:90px;padding:6px 8px;font-size:.82rem;}
.editable-cell select{padding:6px 8px;font-size:.82rem;}
</style>
</head>
<body>

<div id="toast-stack"></div>

<aside class="sidebar">
  <div class="sidebar-brand">
    <div class="brand-icon"><i class="fas fa-home"></i></div>
    <div>
      <div class="name">PRMS</div>
      <div class="module">Rent Collection</div>
    </div>
  </div>
  <nav class="sidebar-nav" id="tabs">
    <div class="nav-section">
      <div class="nav-section-label">Main</div>
      <button class="tab-btn active" data-tab="dashboard"><i class="fas fa-chart-line"></i> Dashboard</button>
    </div>
    <div class="nav-section">
      <div class="nav-section-label">Rent Collection</div>
      <button class="tab-btn" data-tab="record"><i class="fas fa-money-bill-wave"></i> Record Payment</button>
      <button class="tab-btn" data-tab="history"><i class="fas fa-receipt"></i> Payment History</button>
      <button class="tab-btn" data-tab="balances"><i class="fas fa-calendar-check"></i> Balances &amp; Due Dates</button>
      <button class="tab-btn" data-tab="summary"><i class="fas fa-calendar-alt"></i> Monthly Summary</button>
      <button class="tab-btn" data-tab="manage"><i class="fas fa-users"></i> Tenants &amp; Properties</button>
    </div>
  </nav>
</aside>

<div class="main-wrap">
<header class="content-topbar">
  <div class="container inner">
    <div class="date" id="today-label"></div>
  </div>
</header>

<main class="container">

  <!-- ================= DASHBOARD ================= -->
  <section class="tab-panel" id="panel-dashboard">
    <div class="grid cols-4" id="dash-cards" style="margin-bottom:20px;"></div>
    <div class="grid cols-2">
      <div class="card">
        <h3><i class="fas fa-chart-bar"></i> Rent collected — last 6 months</h3>
        <canvas id="chart-monthly" height="220"></canvas>
      </div>
      <div class="card">
        <h3><i class="fas fa-triangle-exclamation"></i> Late tenants this month</h3>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Tenant</th><th>Property</th><th>Days late</th><th>Owing</th></tr></thead>
            <tbody id="dash-late-body"><tr class="empty-row"><td colspan="4">Loading…</td></tr></tbody>
          </table>
        </div>
      </div>
    </div>
  </section>

  <!-- ================= RECORD PAYMENT ================= -->
  <section class="tab-panel hidden" id="panel-record">
    <div class="grid cols-2">
      <div class="card">
        <h3><i class="fas fa-money-bill-wave"></i> Record a rent payment</h3>
        <form id="payment-form">
          <div class="form-group">
            <label>Tenant</label>
            <select id="pf-tenant" required></select>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label>Amount (ZMW)</label>
              <input type="number" step="0.01" min="0.01" id="pf-amount" required>
            </div>
            <div class="form-group">
              <label>Payment date</label>
              <input type="date" id="pf-date" required>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label>Period covered — month</label>
              <select id="pf-month"></select>
            </div>
            <div class="form-group">
              <label>Period covered — year</label>
              <input type="number" id="pf-year" min="2020" max="2100">
            </div>
          </div>
          <div class="form-group">
            <label>Payment method</label>
            <select id="pf-method">
              <option value="cash">Cash</option>
              <option value="mobile_money">Mobile Money</option>
              <option value="bank_transfer">Bank Transfer</option>
              <option value="cheque">Cheque</option>
              <option value="other">Other</option>
            </select>
          </div>
          <div class="form-group">
            <label>Notes (optional)</label>
            <textarea id="pf-notes" placeholder="e.g. partial payment, reference number…"></textarea>
          </div>
          <button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> Record payment</button>
        </form>
      </div>

      <div class="card">
        <h3><i class="fas fa-clock-rotate-left"></i> Most recent payments</h3>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Tenant</th><th>Amount</th><th>Date</th><th></th></tr></thead>
            <tbody id="record-recent-body"><tr class="empty-row"><td colspan="4">Loading…</td></tr></tbody>
          </table>
        </div>
      </div>
    </div>
  </section>

  <!-- ================= PAYMENT HISTORY ================= -->
  <section class="tab-panel hidden" id="panel-history">
    <div class="card">
      <h3><i class="fas fa-receipt"></i> Payment history</h3>
      <div class="filter-bar">
        <div class="field grow">
          <label>Search tenant / receipt no.</label>
          <input type="text" id="hf-q" placeholder="e.g. Chanda or RCPT-...">
        </div>
        <div class="field">
          <label>Property</label>
          <select id="hf-property"><option value="">All properties</option></select>
        </div>
        <div class="field">
          <label>Month</label>
          <select id="hf-month"><option value="">All</option></select>
        </div>
        <div class="field">
          <label>Year</label>
          <input type="number" id="hf-year" placeholder="e.g. 2026">
        </div>
        <button class="btn btn-secondary" id="hf-apply"><i class="fas fa-filter"></i> Filter</button>
        <button class="btn btn-secondary" id="hf-reset"><i class="fas fa-rotate-left"></i> Reset</button>
      </div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Receipt #</th><th>Tenant</th><th>Property</th><th>Period</th><th>Amount</th><th>Method</th><th>Date</th><th></th></tr>
          </thead>
          <tbody id="history-body"><tr class="empty-row"><td colspan="8">Loading…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

  <!-- ================= BALANCES & DUE DATES ================= -->
  <section class="tab-panel hidden" id="panel-balances">
    <div class="card">
      <h3><i class="fas fa-calendar-check"></i> Outstanding balances, due dates &amp; late monitoring</h3>
      <p class="sub">Balance reflects total rent due for every month since lease start, less payments received. Edit a tenant's due day from the Tenants &amp; Properties tab.</p>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Tenant</th><th>Property</th><th>Monthly rent</th><th>Due date</th><th>Status</th><th>Balance</th></tr>
          </thead>
          <tbody id="balances-body"><tr class="empty-row"><td colspan="6">Loading…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

  <!-- ================= MONTHLY SUMMARY ================= -->
  <section class="tab-panel hidden" id="panel-summary">
    <div class="card" style="margin-bottom:18px;">
      <div class="filter-bar" style="margin-bottom:0;">
        <div class="field">
          <label>Month</label>
          <select id="sf-month"></select>
        </div>
        <div class="field">
          <label>Year</label>
          <input type="number" id="sf-year">
        </div>
        <button class="btn btn-primary" id="sf-load"><i class="fas fa-magnifying-glass-chart"></i> View summary</button>
      </div>
    </div>

    <div class="grid cols-4" id="summary-cards" style="margin-bottom:20px;"></div>

    <div class="grid cols-2">
      <div class="card">
        <h3><i class="fas fa-building"></i> By property</h3>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Property</th><th>Expected</th><th>Collected</th></tr></thead>
            <tbody id="summary-property-body"><tr class="empty-row"><td colspan="3">Loading…</td></tr></tbody>
          </table>
        </div>
      </div>
      <div class="card">
        <h3><i class="fas fa-list-check"></i> Paid vs unpaid this period</h3>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Tenant</th><th>Property</th><th>Status</th></tr></thead>
            <tbody id="summary-tenants-body"><tr class="empty-row"><td colspan="3">Loading…</td></tr></tbody>
          </table>
        </div>
      </div>
    </div>
  </section>

  <!-- ================= TENANTS & PROPERTIES ================= -->
  <section class="tab-panel hidden" id="panel-manage">
    <div class="grid cols-2" style="margin-bottom:20px;">
      <div class="card">
        <h3><i class="fas fa-building"></i> Add a property</h3>
        <form id="property-form">
          <div class="form-group">
            <label>Property name</label>
            <input type="text" id="prop-name" required>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label>Unit / house no. (optional)</label>
              <input type="text" id="prop-unit">
            </div>
            <div class="form-group">
              <label>Address (optional)</label>
              <input type="text" id="prop-address">
            </div>
          </div>
          <button class="btn btn-primary" type="submit"><i class="fas fa-plus"></i> Add property</button>
        </form>
      </div>

      <div class="card">
        <h3><i class="fas fa-user-plus"></i> Add a tenant</h3>
        <form id="tenant-form">
          <div class="form-group">
            <label>Full name</label>
            <input type="text" id="ten-name" required>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label>Phone</label>
              <input type="text" id="ten-phone">
            </div>
            <div class="form-group">
              <label>Email</label>
              <input type="email" id="ten-email">
            </div>
          </div>
          <div class="form-group">
            <label>Property / unit</label>
            <select id="ten-property" required></select>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label>Monthly rent (ZMW)</label>
              <input type="number" step="0.01" min="0.01" id="ten-rent" required>
            </div>
            <div class="form-group">
              <label>Due day of month (1–28)</label>
              <input type="number" min="1" max="28" id="ten-dueday" value="5" required>
            </div>
          </div>
          <div class="form-group">
            <label>Lease start date</label>
            <input type="date" id="ten-leasestart" required>
          </div>
          <button class="btn btn-primary" type="submit"><i class="fas fa-plus"></i> Add tenant</button>
        </form>
      </div>
    </div>

    <div class="card">
      <h3><i class="fas fa-users"></i> All tenants</h3>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Tenant</th><th>Property</th><th>Monthly rent</th><th>Due day</th><th>Status</th><th></th></tr>
          </thead>
          <tbody id="manage-body"><tr class="empty-row"><td colspan="6">Loading…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

</main>
</div>

<!-- ================= RECEIPT MODAL ================= -->
<div class="modal-overlay hidden" id="receipt-overlay">
  <div class="modal">
    <div class="modal-head">
      <h3>Payment receipt</h3>
      <button class="modal-close" id="receipt-close"><i class="fas fa-xmark"></i></button>
    </div>
    <div class="modal-body" id="print-area">
      <div class="receipt" id="receipt-content"></div>
    </div>
    <div class="modal-foot">
      <button class="btn btn-secondary" id="receipt-close-btn">Close</button>
      <button class="btn btn-primary" id="receipt-print"><i class="fas fa-print"></i> Print / Save as PDF</button>
    </div>
  </div>
</div>

<script>
/* ============================================================================
   FRONTEND APP — talks to this same file via ?action=... (JSON responses)
   ============================================================================ */
const MONTH_NAMES = ['January','February','March','April','May','June','July','August','September','October','November','December'];
let TENANTS = [];
let PROPERTIES = [];

document.getElementById('today-label').textContent = new Date().toLocaleDateString('en-GB', { day:'numeric', month:'long', year:'numeric' });

// ---- small helpers ---------------------------------------------------------
function esc(s){ return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function money(n){ const v = Number(n||0); return 'K ' + v.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2}); }
function qs(params){ return Object.entries(params).filter(([,v])=>v!==''&&v!==null&&v!==undefined).map(([k,v])=>encodeURIComponent(k)+'='+encodeURIComponent(v)).join('&'); }

async function api(action, opts = {}) {
  const { method = 'GET', params = {}, body = null } = opts;
  let url = '?action=' + encodeURIComponent(action);
  if (method === 'GET' && Object.keys(params).length) url += '&' + qs(params);
  const fetchOpts = { method };
  if (method === 'POST') {
    const fd = new FormData();
    Object.entries(body || {}).forEach(([k, v]) => fd.append(k, v));
    fetchOpts.body = fd;
  }
  const res = await fetch(url, fetchOpts);
  const json = await res.json();
  if (!json.ok) throw new Error(json.error || 'Something went wrong.');
  return json.data;
}

function toast(msg, type = 'success') {
  const stack = document.getElementById('toast-stack');
  const el = document.createElement('div');
  el.className = 'toast ' + type;
  el.innerHTML = `<i class="fas ${type === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation'}"></i><span>${esc(msg)}</span>`;
  stack.appendChild(el);
  setTimeout(() => el.remove(), 3800);
}

function fillMonthSelect(sel, includeBlank = false) {
  sel.innerHTML = (includeBlank ? '<option value="">All</option>' : '') +
    MONTH_NAMES.map((m, i) => `<option value="${i+1}">${m}</option>`).join('');
}

// ---- tabs -------------------------------------------------------------------
document.querySelectorAll('.tab-btn').forEach(btn => {
  btn.addEventListener('click', () => switchTab(btn.dataset.tab));
});
function switchTab(tab) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.toggle('hidden', p.id !== 'panel-' + tab));
  if (tab === 'dashboard') loadDashboard();
  if (tab === 'history') loadHistory();
  if (tab === 'balances') loadBalances();
  if (tab === 'summary') loadSummary();
  if (tab === 'manage') loadManage();
}

// ---- shared reference data ---------------------------------------------------
async function refreshReferenceData() {
  [TENANTS, PROPERTIES] = await Promise.all([api('list_tenants'), api('list_properties')]);

  const tenantOptionsHtml = TENANTS.map(t =>
    `<option value="${t.id}">${esc(t.full_name)} — ${esc(t.property_name)}${t.unit_no ? ' ('+esc(t.unit_no)+')' : ''}</option>`
  ).join('');
  document.getElementById('pf-tenant').innerHTML = tenantOptionsHtml || '<option value="">No tenants yet</option>';
  document.getElementById('ten-property').innerHTML = PROPERTIES.map(p =>
    `<option value="${p.id}">${esc(p.property_name)}${p.unit_no ? ' — '+esc(p.unit_no) : ''}</option>`
  ).join('') || '<option value="">Add a property first</option>';

  const histPropSel = document.getElementById('hf-property');
  histPropSel.innerHTML = '<option value="">All properties</option>' + PROPERTIES.map(p =>
    `<option value="${p.id}">${esc(p.property_name)}${p.unit_no ? ' — '+esc(p.unit_no) : ''}</option>`
  ).join('');
}

// =================== DASHBOARD ===================
async function loadDashboard() {
  try {
    const [summary, chart, balances] = await Promise.all([
      api('dashboard_summary'), api('monthly_chart'), api('tenant_balances')
    ]);
    renderDashCards(summary);
    renderMonthlyChart(chart);
    renderLateTenants(balances.filter(b => b.is_late));
  } catch (e) { toast(e.message, 'error'); }
}

function renderDashCards(s) {
  const cards = [
    { label: 'Collected this month', value: money(s.collected_this_month), icon: 'fa-sack-dollar', cls: 'blue' },
    { label: 'Collection rate', value: s.collection_rate + '%', icon: 'fa-percent', cls: 'green', bar: s.collection_rate },
    { label: 'Late tenants', value: s.late_count, icon: 'fa-triangle-exclamation', cls: s.late_count > 0 ? 'red' : 'green' },
    { label: 'Total outstanding', value: money(s.total_outstanding), icon: 'fa-hand-holding-dollar', cls: 'amber' },
  ];
  document.getElementById('dash-cards').innerHTML = cards.map(c => `
    <div class="stat-card">
      <div class="icon ${c.cls}"><i class="fas ${c.icon}"></i></div>
      <div class="label">${c.label}</div>
      <div class="value">${c.value}</div>
      ${c.bar !== undefined ? `<div class="progress"><div style="width:${Math.min(100,c.bar)}%"></div></div>` : ''}
    </div>`).join('');
}

let monthlyChartInstance = null;
function renderMonthlyChart(data) {
  const ctx = document.getElementById('chart-monthly');
  const cfg = {
    type: 'bar',
    data: {
      labels: data.map(d => d.label),
      datasets: [{ label: 'Collected (ZMW)', data: data.map(d => d.collected), backgroundColor: '#1a73e8', borderRadius: 6 }]
    },
    options: { responsive: true, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
  };
  if (monthlyChartInstance) { monthlyChartInstance.data = cfg.data; monthlyChartInstance.update(); }
  else { monthlyChartInstance = new Chart(ctx, cfg); }
}

function renderLateTenants(rows) {
  const body = document.getElementById('dash-late-body');
  if (!rows.length) { body.innerHTML = '<tr class="empty-row"><td colspan="4">No late tenants right now 🎉</td></tr>'; return; }
  body.innerHTML = rows.map(r => `
    <tr>
      <td>${esc(r.full_name)}</td>
      <td>${esc(r.property_name)}${r.unit_no ? ' ('+esc(r.unit_no)+')' : ''}</td>
      <td><span class="badge red">${r.days_late}d late</span></td>
      <td>${money(Math.max(0, r.balance))}</td>
    </tr>`).join('');
}

// =================== RECORD PAYMENT ===================
document.getElementById('pf-date').value = new Date().toISOString().slice(0,10);
fillMonthSelect(document.getElementById('pf-month'));
document.getElementById('pf-month').value = new Date().getMonth() + 1;
document.getElementById('pf-year').value = new Date().getFullYear();

document.getElementById('payment-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const submitBtn = e.target.querySelector('button[type=submit]');
  submitBtn.disabled = true;
  try {
    const payload = {
      tenant_id: document.getElementById('pf-tenant').value,
      amount: document.getElementById('pf-amount').value,
      payment_date: document.getElementById('pf-date').value,
      period_month: document.getElementById('pf-month').value,
      period_year: document.getElementById('pf-year').value,
      method: document.getElementById('pf-method').value,
      notes: document.getElementById('pf-notes').value,
    };
    const res = await api('record_payment', { method: 'POST', body: payload });
    toast('Payment recorded — receipt ' + res.receipt_no);
    document.getElementById('pf-amount').value = '';
    document.getElementById('pf-notes').value = '';
    await loadRecentPayments();
    await viewReceipt(res.payment_id);
  } catch (err) { toast(err.message, 'error'); }
  finally { submitBtn.disabled = false; }
});

async function loadRecentPayments() {
  try {
    const rows = await api('payment_history', { params: {} });
    const top = rows.slice(0, 8);
    const body = document.getElementById('record-recent-body');
    body.innerHTML = top.length ? top.map(r => `
      <tr>
        <td>${esc(r.full_name)}</td>
        <td>${money(r.amount)}</td>
        <td>${r.payment_date}</td>
        <td><button class="btn-icon" onclick="viewReceipt(${r.id})" title="View receipt"><i class="fas fa-eye"></i></button></td>
      </tr>`).join('') : '<tr class="empty-row"><td colspan="4">No payments recorded yet</td></tr>';
  } catch (e) { toast(e.message, 'error'); }
}

// =================== PAYMENT HISTORY ===================
fillMonthSelect(document.getElementById('hf-month'), true);

async function loadHistory() {
  try {
    const params = {
      q: document.getElementById('hf-q').value,
      property_id: document.getElementById('hf-property').value,
      month: document.getElementById('hf-month').value,
      year: document.getElementById('hf-year').value,
    };
    const rows = await api('payment_history', { params });
    const body = document.getElementById('history-body');
    body.innerHTML = rows.length ? rows.map(r => `
      <tr>
        <td class="mono">${esc(r.receipt_no)}</td>
        <td>${esc(r.full_name)}</td>
        <td>${esc(r.property_name)}${r.unit_no ? ' ('+esc(r.unit_no)+')' : ''}</td>
        <td>${MONTH_NAMES[r.period_month-1].slice(0,3)} ${r.period_year}</td>
        <td>${money(r.amount)}</td>
        <td><span class="badge gray">${esc(r.method.replace('_',' '))}</span></td>
        <td>${r.payment_date}</td>
        <td><button class="btn-icon" onclick="viewReceipt(${r.id})" title="View receipt"><i class="fas fa-eye"></i></button></td>
      </tr>`).join('') : '<tr class="empty-row"><td colspan="8">No payments match your filters</td></tr>';
  } catch (e) { toast(e.message, 'error'); }
}
document.getElementById('hf-apply').addEventListener('click', loadHistory);
document.getElementById('hf-reset').addEventListener('click', () => {
  document.getElementById('hf-q').value = '';
  document.getElementById('hf-property').value = '';
  document.getElementById('hf-month').value = '';
  document.getElementById('hf-year').value = '';
  loadHistory();
});

// =================== BALANCES & DUE DATES ===================
async function loadBalances() {
  try {
    const rows = await api('tenant_balances');
    const body = document.getElementById('balances-body');
    body.innerHTML = rows.length ? rows.map(r => {
      let statusBadge;
      if (r.is_late) statusBadge = `<span class="badge red"><i class="fas fa-circle-exclamation"></i> ${r.days_late}d late</span>`;
      else if (r.paid_current_period) statusBadge = `<span class="badge green"><i class="fas fa-check"></i> Paid this month</span>`;
      else statusBadge = `<span class="badge amber"><i class="fas fa-clock"></i> Due ${r.due_date}</span>`;

      const balHtml = r.balance > 0
        ? `<span style="color:var(--danger);font-weight:700;">${money(r.balance)} owing</span>`
        : r.balance < 0
          ? `<span style="color:var(--success);font-weight:700;">${money(Math.abs(r.balance))} credit</span>`
          : `<span style="color:var(--success);font-weight:700;">Settled</span>`;

      return `<tr>
        <td>${esc(r.full_name)}</td>
        <td>${esc(r.property_name)}${r.unit_no ? ' ('+esc(r.unit_no)+')' : ''}</td>
        <td>${money(r.monthly_rent)}</td>
        <td>Day ${r.due_day} <span class="muted">(next: ${r.due_date})</span></td>
        <td>${statusBadge}</td>
        <td>${balHtml}</td>
      </tr>`;
    }).join('') : '<tr class="empty-row"><td colspan="6">No active tenants yet</td></tr>';
  } catch (e) { toast(e.message, 'error'); }
}

// =================== MONTHLY SUMMARY ===================
fillMonthSelect(document.getElementById('sf-month'));
document.getElementById('sf-month').value = new Date().getMonth() + 1;
document.getElementById('sf-year').value = new Date().getFullYear();
document.getElementById('sf-load').addEventListener('click', loadSummary);

async function loadSummary() {
  try {
    const month = document.getElementById('sf-month').value;
    const year = document.getElementById('sf-year').value;
    const d = await api('monthly_summary', { params: { month, year } });

    document.getElementById('summary-cards').innerHTML = `
      <div class="stat-card"><div class="icon blue"><i class="fas fa-bullseye"></i></div><div class="label">Expected</div><div class="value">${money(d.total_expected)}</div></div>
      <div class="stat-card"><div class="icon green"><i class="fas fa-coins"></i></div><div class="label">Collected</div><div class="value">${money(d.total_collected)}</div></div>
      <div class="stat-card"><div class="icon amber"><i class="fas fa-percent"></i></div><div class="label">Collection rate</div><div class="value">${d.rate}%</div><div class="progress"><div style="width:${Math.min(100,d.rate)}%"></div></div></div>
      <div class="stat-card"><div class="icon ${d.paid_count===d.tenant_count?'green':'red'}"><i class="fas fa-user-check"></i></div><div class="label">Tenants paid</div><div class="value">${d.paid_count} / ${d.tenant_count}</div></div>
    `;

    document.getElementById('summary-property-body').innerHTML = d.by_property.length ? d.by_property.map(p => `
      <tr><td>${esc(p.property)}</td><td>${money(p.expected)}</td><td>${money(p.collected)}</td></tr>
    `).join('') : '<tr class="empty-row"><td colspan="3">No data</td></tr>';

    document.getElementById('summary-tenants-body').innerHTML = d.tenants.length ? d.tenants.map(t => `
      <tr>
        <td>${esc(t.full_name)}</td>
        <td>${esc(t.property_name)}${t.unit_no ? ' ('+esc(t.unit_no)+')' : ''}</td>
        <td>${t.paid ? '<span class="badge green">Paid</span>' : '<span class="badge red">Unpaid</span>'}</td>
      </tr>
    `).join('') : '<tr class="empty-row"><td colspan="3">No tenants</td></tr>';
  } catch (e) { toast(e.message, 'error'); }
}

// =================== TENANTS & PROPERTIES ===================
document.getElementById('ten-leasestart').value = new Date().toISOString().slice(0,10);

document.getElementById('property-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    await api('add_property', { method: 'POST', body: {
      property_name: document.getElementById('prop-name').value,
      unit_no: document.getElementById('prop-unit').value,
      address: document.getElementById('prop-address').value,
    }});
    toast('Property added');
    e.target.reset();
    await refreshReferenceData();
    await loadManage();
  } catch (err) { toast(err.message, 'error'); }
});

document.getElementById('tenant-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    await api('add_tenant', { method: 'POST', body: {
      full_name: document.getElementById('ten-name').value,
      phone: document.getElementById('ten-phone').value,
      email: document.getElementById('ten-email').value,
      property_id: document.getElementById('ten-property').value,
      monthly_rent: document.getElementById('ten-rent').value,
      due_day: document.getElementById('ten-dueday').value,
      lease_start: document.getElementById('ten-leasestart').value,
    }});
    toast('Tenant added');
    e.target.reset();
    document.getElementById('ten-leasestart').value = new Date().toISOString().slice(0,10);
    document.getElementById('ten-dueday').value = 5;
    await refreshReferenceData();
    await loadManage();
  } catch (err) { toast(err.message, 'error'); }
});

async function loadManage() {
  try {
    const rows = await api('list_tenants');
    const body = document.getElementById('manage-body');
    body.innerHTML = rows.length ? rows.map(t => `
      <tr data-id="${t.id}">
        <td>${esc(t.full_name)}<br><span class="muted" style="font-size:.76rem;">${esc(t.phone||'')}</span></td>
        <td>${esc(t.property_name)}${t.unit_no ? ' ('+esc(t.unit_no)+')' : ''}</td>
        <td class="editable-cell"><input type="number" step="0.01" value="${t.monthly_rent}" class="ed-rent"></td>
        <td class="editable-cell"><input type="number" min="1" max="28" value="${t.due_day}" class="ed-dueday"></td>
        <td class="editable-cell">
          <select class="ed-status">
            <option value="active" ${t.status==='active'?'selected':''}>Active</option>
            <option value="inactive" ${t.status==='inactive'?'selected':''}>Inactive</option>
          </select>
        </td>
        <td><button class="btn btn-sm btn-outline" onclick="saveTenantRow(${t.id})"><i class="fas fa-save"></i> Save</button></td>
      </tr>`).join('') : '<tr class="empty-row"><td colspan="6">No tenants yet — add one above</td></tr>';
  } catch (e) { toast(e.message, 'error'); }
}

async function saveTenantRow(id) {
  const row = document.querySelector(`#manage-body tr[data-id="${id}"]`);
  try {
    await api('update_tenant', { method: 'POST', body: {
      id,
      monthly_rent: row.querySelector('.ed-rent').value,
      due_day: row.querySelector('.ed-dueday').value,
      status: row.querySelector('.ed-status').value,
    }});
    toast('Tenant updated');
    await refreshReferenceData();
  } catch (e) { toast(e.message, 'error'); }
}

// =================== RECEIPT MODAL ===================
async function viewReceipt(paymentId) {
  try {
    const r = await api('receipt', { params: { id: paymentId } });
    document.getElementById('receipt-content').innerHTML = `
      <div class="r-head">
        <i class="fas fa-home"></i>
        <h4>PRMS — Rent Receipt</h4>
        <p>${esc(r.property_name)}${r.unit_no ? ' — '+esc(r.unit_no) : ''}${r.address ? ', '+esc(r.address) : ''}</p>
      </div>
      <div class="r-amount">
        <div class="amt">${money(r.amount)}</div>
        <div class="lbl">Amount paid</div>
      </div>
      <div class="r-row"><span>Receipt No.</span><span class="mono">${esc(r.receipt_no)}</span></div>
      <div class="r-row"><span>Tenant</span><span>${esc(r.full_name)}</span></div>
      <div class="r-row"><span>Period covered</span><span>${MONTH_NAMES[r.period_month-1]} ${r.period_year}</span></div>
      <div class="r-row"><span>Payment date</span><span>${r.payment_date}</span></div>
      <div class="r-row"><span>Method</span><span>${esc(r.method.replace('_',' '))}</span></div>
      ${r.notes ? `<div class="r-row"><span>Notes</span><span>${esc(r.notes)}</span></div>` : ''}
      <div class="r-foot">Generated by PRMS Rent Collection Module · Thank you for your payment</div>
    `;
    document.getElementById('receipt-overlay').classList.remove('hidden');
  } catch (e) { toast(e.message, 'error'); }
}
document.getElementById('receipt-close').addEventListener('click', () => document.getElementById('receipt-overlay').classList.add('hidden'));
document.getElementById('receipt-close-btn').addEventListener('click', () => document.getElementById('receipt-overlay').classList.add('hidden'));
document.getElementById('receipt-print').addEventListener('click', () => window.print());
document.getElementById('receipt-overlay').addEventListener('click', (e) => { if (e.target.id === 'receipt-overlay') e.currentTarget.classList.add('hidden'); });

// =================== INIT ===================
(async function init() {
  try {
    await refreshReferenceData();
    await loadDashboard();
    await loadRecentPayments();
  } catch (e) { toast(e.message, 'error'); }
})();
</script>
</body>
</html>
