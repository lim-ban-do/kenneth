<?php
/* ============================================================================
   PRMS — TENANT PAYMENT PORTAL
   ----------------------------------------------------------------------------
   Single-file module: PHP (backend + AJAX API) + HTML + CSS + JS (frontend).

   HOW IT CONNECTS TO rent.php
     • Shares the same prms_db database and the same three tables:
         rcm_properties, rcm_tenants, rcm_payments
     • Every payment a tenant submits here is instantly visible in the
       landlord's Rent Collection Module (rent.php) — dashboard, history,
       receipts, monthly summary — with no extra steps.
     • Receipt numbers follow the same RCPT-YYYYMMDD-XXXXXX format.

   FEATURES
     1. Tenant login (by phone number — no password, simple PIN-less lookup)
     2. Current balance & due date at a glance
     3. Make a payment (amount, method, period, optional notes)
     4. Instant printable receipt after every payment
     5. Full personal payment history with receipt viewer
     6. Late-payment warning banner

   SETUP (XAMPP / WAMP)
     1. Drop this file alongside rent.php, e.g. htdocs/prms/tenant-portal.php
     2. The DB_* constants must match rent.php exactly.
     3. Open http://localhost/prms/tenant-portal.php in the browser.
     4. Tenants log in with their registered phone number.

   NOTE: For a production deployment, replace the phone-lookup login with a
   proper PIN or OTP flow and add CSRF tokens.
   ============================================================================ */

error_reporting(E_ALL);
ini_set('display_errors', '1'); // turn OFF in production

date_default_timezone_set('Africa/Lusaka');

// ---- Database configuration — must match rent.php -------------------------
define('DB_HOST', 'localhost');
define('DB_NAME', 'prms_db');
define('DB_USER', 'root');
define('DB_PASS', '');

// ============================================================================
//  DATABASE LAYER  (identical connection helper to rent.php)
// ============================================================================

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]
            );
        } catch (PDOException $e) {
            http_response_code(500);
            header('Content-Type: application/json');
            die(json_encode(['ok' => false, 'error' => 'Database connection failed: ' . $e->getMessage()]));
        }
    }
    return $pdo;
}

// ============================================================================
//  BUSINESS LOGIC (mirrored from rent.php so balances are identical)
// ============================================================================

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

function tenantBalance(PDO $pdo, array $tenant, ?string $asOf = null): array
{
    $periods  = monthsElapsed($tenant['lease_start'], $asOf);
    $expected = count($periods) * (float) $tenant['monthly_rent'];

    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) paid FROM rcm_payments WHERE tenant_id = ?");
    $stmt->execute([$tenant['id']]);
    $paid = (float) $stmt->fetch()['paid'];

    $balance = round($expected - $paid, 2);

    $now = $asOf ? new DateTime($asOf) : new DateTime();
    $stmt = $pdo->prepare("SELECT COUNT(*) c FROM rcm_payments WHERE tenant_id = ? AND period_month = ? AND period_year = ?");
    $stmt->execute([$tenant['id'], (int) $now->format('n'), (int) $now->format('Y')]);
    $paidCurrentPeriod = ((int) $stmt->fetch()['c']) > 0;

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

function generateReceiptNo(PDO $pdo): string
{
    for ($i = 0; $i < 5; $i++) {
        $candidate = 'RCPT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $check = $pdo->prepare("SELECT COUNT(*) c FROM rcm_payments WHERE receipt_no = ?");
        $check->execute([$candidate]);
        if ((int) $check->fetch()['c'] === 0) {
            return $candidate;
        }
    }
    throw new Exception('Could not generate a unique receipt number. Please try again.');
}

// ============================================================================
//  AJAX API
// ============================================================================

if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    $pdo = db();

    try {
        switch ($_GET['action']) {

            // ---- Tenant login by phone number ----------------------------------
            case 'tenant_login':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required');
                $phone = trim($_POST['phone'] ?? '');
                if ($phone === '') throw new Exception('Please enter your phone number.');

                $stmt = $pdo->prepare(
                    "SELECT t.*, p.property_name, p.unit_no, p.address
                     FROM rcm_tenants t
                     JOIN rcm_properties p ON p.id = t.property_id
                     WHERE t.phone = ? AND t.status = 'active'
                     LIMIT 1"
                );
                $stmt->execute([$phone]);
                $tenant = $stmt->fetch();

                if (!$tenant) throw new Exception('No active tenant found with that phone number. Please contact your landlord.');

                $bal = tenantBalance($pdo, $tenant);
                echo json_encode(['ok' => true, 'data' => array_merge($tenant, $bal)]);
                break;

            // ---- Current tenant status (refresh after payment) ----------------
            case 'tenant_status':
                $id = (int) ($_GET['tenant_id'] ?? 0);
                if ($id <= 0) throw new Exception('Invalid tenant ID.');

                $stmt = $pdo->prepare(
                    "SELECT t.*, p.property_name, p.unit_no, p.address
                     FROM rcm_tenants t
                     JOIN rcm_properties p ON p.id = t.property_id
                     WHERE t.id = ? AND t.status = 'active'
                     LIMIT 1"
                );
                $stmt->execute([$id]);
                $tenant = $stmt->fetch();
                if (!$tenant) throw new Exception('Tenant not found.');

                $bal = tenantBalance($pdo, $tenant);
                echo json_encode(['ok' => true, 'data' => array_merge($tenant, $bal)]);
                break;

            // ---- Submit a payment ---------------------------------------------
            case 'make_payment':
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('POST required');

                $tenantId    = (int) ($_POST['tenant_id'] ?? 0);
                $amount      = (float) ($_POST['amount'] ?? 0);
                $paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
                $periodMonth = (int) ($_POST['period_month'] ?? date('n'));
                $periodYear  = (int) ($_POST['period_year'] ?? date('Y'));
                $method      = $_POST['method'] ?? 'cash';
                $notes       = trim($_POST['notes'] ?? '');

                if ($tenantId <= 0) throw new Exception('Invalid tenant session. Please log in again.');
                if ($amount <= 0)   throw new Exception('Amount must be greater than zero.');
                if (!in_array($method, ['cash', 'mobile_money', 'bank_transfer', 'cheque', 'other'], true)) {
                    $method = 'other';
                }

                // Verify the tenant still exists and is active
                $chk = $pdo->prepare("SELECT id FROM rcm_tenants WHERE id = ? AND status = 'active'");
                $chk->execute([$tenantId]);
                if (!$chk->fetch()) throw new Exception('Tenant account not found or inactive.');

                $receiptNo = generateReceiptNo($pdo);

                $stmt = $pdo->prepare(
                    "INSERT INTO rcm_payments
                        (tenant_id, amount, payment_date, period_month, period_year, method, receipt_no, notes)
                     VALUES (?,?,?,?,?,?,?,?)"
                );
                $stmt->execute([
                    $tenantId, $amount, $paymentDate,
                    $periodMonth, $periodYear,
                    $method, $receiptNo,
                    $notes ?: null,
                ]);

                $paymentId = (int) $pdo->lastInsertId();
                echo json_encode(['ok' => true, 'payment_id' => $paymentId, 'receipt_no' => $receiptNo]);
                break;

            // ---- Payment history for one tenant --------------------------------
            case 'my_payments':
                $id = (int) ($_GET['tenant_id'] ?? 0);
                if ($id <= 0) throw new Exception('Invalid tenant ID.');

                $stmt = $pdo->prepare(
                    "SELECT pay.*, p.property_name, p.unit_no
                     FROM rcm_payments pay
                     JOIN rcm_tenants t ON t.id = pay.tenant_id
                     JOIN rcm_properties p ON p.id = t.property_id
                     WHERE pay.tenant_id = ?
                     ORDER BY pay.payment_date DESC, pay.id DESC"
                );
                $stmt->execute([$id]);
                echo json_encode(['ok' => true, 'data' => $stmt->fetchAll()]);
                break;

            // ---- Receipt detail for modal -------------------------------------
            case 'receipt':
                $id = (int) ($_GET['id'] ?? 0);
                $tenantId = (int) ($_GET['tenant_id'] ?? 0);
                if ($id <= 0 || $tenantId <= 0) throw new Exception('Invalid request.');

                $stmt = $pdo->prepare(
                    "SELECT pay.*, t.full_name, t.phone, t.email,
                            p.property_name, p.unit_no, p.address
                     FROM rcm_payments pay
                     JOIN rcm_tenants t ON t.id = pay.tenant_id
                     JOIN rcm_properties p ON p.id = t.property_id
                     WHERE pay.id = ? AND pay.tenant_id = ?"
                );
                $stmt->execute([$id, $tenantId]);
                $row = $stmt->fetch();
                if (!$row) throw new Exception('Receipt not found.');
                echo json_encode(['ok' => true, 'data' => $row]);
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

db(); // ensure connection is up before rendering the page
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Tenant Portal — PRMS</title>
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🏠</text></svg>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

<style>
/* ============================================================
   DESIGN TOKENS  — same visual language as rent.php
   ============================================================ */
:root{
  --primary:#1a73e8; --primary-dark:#1557b0; --primary-light:#e8f0fe;
  --success:#16a34a; --success-light:#e8f8ee;
  --warning:#d97706; --warning-light:#fef3e2;
  --danger:#dc2626;  --danger-light:#fdeaea;
  --gray-50:#f8fafc; --gray-100:#f1f5f9; --gray-200:#e2e8f0; --gray-300:#cbd5e1;
  --gray-400:#94a3b8; --gray-500:#64748b; --gray-600:#475569; --gray-700:#334155;
  --gray-800:#1e293b; --gray-900:#0f172a;
  --radius:10px; --radius-sm:6px; --radius-lg:16px;
  --shadow:0 1px 3px rgba(0,0,0,.08),0 1px 2px rgba(0,0,0,.06);
  --shadow-md:0 8px 24px rgba(15,23,42,.1);
  --font-sans:'Inter','Segoe UI',sans-serif;
  --portal-max:680px;
}

*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:var(--font-sans);background:var(--gray-50);color:var(--gray-800);-webkit-font-smoothing:antialiased;min-height:100vh;}
a{color:inherit;text-decoration:none;}
.hidden{display:none !important;}

/* ---- Print: only receipt ---- */
@media print {
  body > *:not(#receipt-overlay){ display:none !important; }
  #receipt-overlay{ position:static !important; background:none !important; }
  .receipt-modal{ box-shadow:none !important; max-width:100% !important; border:none !important; }
  .receipt-actions{ display:none !important; }
}

/* ============================================================
   TOP BAR
   ============================================================ */
.topbar{
  background:var(--gray-900);
  padding:0 24px;
  height:56px;
  display:flex;
  align-items:center;
  justify-content:space-between;
  position:sticky;
  top:0;
  z-index:50;
}
.topbar-brand{display:flex;align-items:center;gap:10px;}
.topbar-brand .icon-wrap{
  width:34px;height:34px;border-radius:8px;
  background:var(--primary);
  display:flex;align-items:center;justify-content:center;
}
.topbar-brand .icon-wrap i{color:#fff;font-size:.9rem;}
.topbar-brand .name{font-weight:700;font-size:.95rem;color:#fff;}
.topbar-brand .sub{font-size:.72rem;color:var(--gray-400);font-weight:500;}
.topbar-right{display:flex;align-items:center;gap:12px;}
#logged-in-info{font-size:.82rem;color:var(--gray-300);}
#logout-btn{
  background:rgba(255,255,255,.08);
  border:1px solid rgba(255,255,255,.12);
  color:var(--gray-300);
  padding:6px 14px;
  border-radius:var(--radius-sm);
  font-family:var(--font-sans);
  font-size:.8rem;
  font-weight:600;
  cursor:pointer;
  transition:.15s;
}
#logout-btn:hover{background:rgba(255,255,255,.14);color:#fff;}

/* ============================================================
   PAGE WRAPPER
   ============================================================ */
.page{max-width:var(--portal-max);margin:0 auto;padding:32px 20px 80px;}

/* ============================================================
   LOGIN CARD
   ============================================================ */
#login-screen{
  min-height:calc(100vh - 56px);
  display:flex;
  align-items:center;
  justify-content:center;
  padding:32px 20px;
}
.login-card{
  background:#fff;
  border:1px solid var(--gray-200);
  border-radius:var(--radius-lg);
  padding:40px 36px;
  width:100%;
  max-width:420px;
  box-shadow:var(--shadow-md);
  text-align:center;
}
.login-hero{
  width:64px;height:64px;
  border-radius:16px;
  background:var(--primary-light);
  display:flex;align-items:center;justify-content:center;
  margin:0 auto 20px;
}
.login-hero i{font-size:1.8rem;color:var(--primary);}
.login-card h2{font-size:1.35rem;font-weight:800;color:var(--gray-900);margin-bottom:6px;}
.login-card p{font-size:.88rem;color:var(--gray-500);margin-bottom:28px;line-height:1.5;}
.login-card .form-group{margin-bottom:18px;text-align:left;}
.login-card label{display:block;font-size:.82rem;font-weight:600;color:var(--gray-700);margin-bottom:6px;}
.login-card input{
  width:100%;padding:12px 14px;
  border:1px solid var(--gray-300);border-radius:var(--radius-sm);
  font-family:var(--font-sans);font-size:.95rem;color:var(--gray-900);
}
.login-card input:focus{outline:none;border-color:var(--primary);box-shadow:0 0 0 3px var(--primary-light);}
.login-card .help{font-size:.76rem;color:var(--gray-400);margin-top:6px;}
.login-error{
  background:var(--danger-light);border:1px solid #fca5a5;
  color:var(--danger);border-radius:var(--radius-sm);
  padding:10px 14px;font-size:.84rem;margin-bottom:16px;
  text-align:left;
}

/* ============================================================
   PORTAL DASHBOARD
   ============================================================ */
#portal-screen{ display:none; }

.welcome-bar{
  background:var(--gray-900);
  color:#fff;
  border-radius:var(--radius);
  padding:20px 24px;
  margin-bottom:20px;
  display:flex;
  align-items:center;
  gap:16px;
}
.welcome-bar .avatar{
  width:46px;height:46px;border-radius:12px;
  background:var(--primary);
  display:flex;align-items:center;justify-content:center;flex-shrink:0;
  font-weight:800;font-size:1.1rem;color:#fff;
}
.welcome-bar .info .name{font-weight:700;font-size:1rem;}
.welcome-bar .info .sub{font-size:.8rem;color:var(--gray-400);margin-top:2px;}

.late-banner{
  background:var(--danger-light);
  border:1px solid #fca5a5;
  border-radius:var(--radius);
  padding:14px 18px;
  display:flex;align-items:flex-start;gap:12px;
  margin-bottom:20px;
  font-size:.88rem;
  color:#7f1d1d;
}
.late-banner i{color:var(--danger);font-size:1.1rem;margin-top:1px;flex-shrink:0;}
.late-banner strong{font-weight:700;}

/* ---- Balance cards ---- */
.balance-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:20px;}
@media(max-width:480px){.balance-grid{grid-template-columns:1fr;}}
.bal-card{
  background:#fff;border:1px solid var(--gray-200);
  border-radius:var(--radius);padding:18px 20px;
  box-shadow:var(--shadow);
}
.bal-card .lbl{font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--gray-500);}
.bal-card .amount{font-size:1.65rem;font-weight:800;color:var(--gray-900);margin:6px 0 2px;}
.bal-card .amount.danger{color:var(--danger);}
.bal-card .amount.success{color:var(--success);}
.bal-card .sub{font-size:.78rem;color:var(--gray-500);}
.bal-card .icon{float:right;margin-top:-2px;width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;}
.icon.blue{background:var(--primary-light);color:var(--primary);}
.icon.green{background:var(--success-light);color:var(--success);}
.icon.amber{background:var(--warning-light);color:var(--warning);}
.icon.red{background:var(--danger-light);color:var(--danger);}

/* ---- Tabs ---- */
.tab-bar{
  display:flex;gap:4px;
  background:var(--gray-100);
  border-radius:var(--radius);
  padding:4px;
  margin-bottom:20px;
}
.tab-btn{
  flex:1;padding:9px 10px;
  background:none;border:none;
  border-radius:calc(var(--radius) - 4px);
  font-family:var(--font-sans);font-size:.82rem;font-weight:600;color:var(--gray-600);
  cursor:pointer;transition:.15s;display:flex;align-items:center;justify-content:center;gap:6px;
}
.tab-btn:hover{color:var(--gray-900);}
.tab-btn.active{background:#fff;color:var(--primary);box-shadow:var(--shadow);}

/* ---- Cards ---- */
.card{
  background:#fff;border:1px solid var(--gray-200);
  border-radius:var(--radius);padding:22px 24px;
  box-shadow:var(--shadow);margin-bottom:18px;
}
.card h3{font-size:.95rem;font-weight:700;color:var(--gray-900);margin-bottom:16px;display:flex;align-items:center;gap:8px;}
.card h3 i{color:var(--primary);}

/* ---- Form elements ---- */
.form-group{margin-bottom:16px;}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:14px;}
@media(max-width:480px){.form-row{grid-template-columns:1fr;}}
label{display:block;font-size:.82rem;font-weight:600;color:var(--gray-700);margin-bottom:6px;}
input,select,textarea{
  width:100%;padding:10px 12px;
  border:1px solid var(--gray-300);border-radius:var(--radius-sm);
  font-family:var(--font-sans);font-size:.9rem;color:var(--gray-900);background:#fff;
}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--primary);box-shadow:0 0 0 3px var(--primary-light);}
textarea{resize:vertical;min-height:68px;}
.help{font-size:.76rem;color:var(--gray-500);margin-top:4px;}
.prefill-hint{
  background:var(--primary-light);border-radius:var(--radius-sm);
  padding:10px 14px;font-size:.82rem;color:var(--primary-dark);
  margin-bottom:16px;display:flex;align-items:center;gap:8px;
}
.prefill-hint i{flex-shrink:0;}

/* ---- Buttons ---- */
.btn{
  display:inline-flex;align-items:center;gap:8px;
  padding:10px 18px;border-radius:var(--radius-sm);
  font-family:var(--font-sans);font-size:.86rem;font-weight:600;
  border:1px solid transparent;cursor:pointer;transition:.15s;
}
.btn-primary{background:var(--primary);color:#fff;}
.btn-primary:hover{background:var(--primary-dark);}
.btn-success{background:var(--success);color:#fff;}
.btn-success:hover{background:#15803d;}
.btn-outline{background:#fff;color:var(--primary);border-color:var(--primary-light);}
.btn-outline:hover{background:var(--primary-light);}
.btn-sm{padding:6px 12px;font-size:.78rem;}
.btn:disabled{opacity:.55;cursor:not-allowed;}
.btn-full{width:100%;justify-content:center;}

/* ---- Payment history table ---- */
.table-wrap{overflow-x:auto;border-radius:var(--radius-sm);border:1px solid var(--gray-200);}
table{width:100%;border-collapse:collapse;font-size:.84rem;}
thead{background:var(--gray-50);}
th{padding:10px 14px;text-align:left;font-weight:700;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;color:var(--gray-500);border-bottom:1px solid var(--gray-200);}
td{padding:11px 14px;border-bottom:1px solid var(--gray-100);color:var(--gray-700);}
tr:last-child td{border-bottom:none;}
.mono{font-family:'Courier New',monospace;font-size:.8rem;color:var(--gray-600);}
.badge{display:inline-block;padding:3px 9px;border-radius:20px;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.03em;}
.badge.green{background:var(--success-light);color:var(--success);}
.badge.amber{background:var(--warning-light);color:var(--warning);}
.badge.blue{background:var(--primary-light);color:var(--primary-dark);}
.empty-row td{text-align:center;color:var(--gray-400);padding:28px 14px;font-style:italic;}
.loading-row td{text-align:center;color:var(--gray-400);padding:22px 14px;}

/* ---- Toast ---- */
.toast{
  position:fixed;bottom:24px;right:24px;
  background:var(--gray-900);color:#fff;
  padding:12px 18px;border-radius:var(--radius);
  font-size:.88rem;font-weight:500;
  box-shadow:var(--shadow-md);
  z-index:200;
  display:flex;align-items:center;gap:10px;
  animation:slideUp .25s ease;
  max-width:340px;
}
.toast.error{background:var(--danger);}
.toast.success{background:var(--success);}
@keyframes slideUp{from{opacity:0;transform:translateY(10px);}to{opacity:1;transform:translateY(0);}}

/* ============================================================
   RECEIPT OVERLAY  (same structure as rent.php)
   ============================================================ */
.receipt-overlay{
  position:fixed;inset:0;background:rgba(15,23,42,.6);
  z-index:100;display:flex;align-items:center;justify-content:center;
  padding:20px;
  animation:fadeIn .2s ease;
}
@keyframes fadeIn{from{opacity:0;}to{opacity:1;}}
.receipt-modal{
  background:#fff;border-radius:var(--radius-lg);
  width:100%;max-width:480px;
  box-shadow:0 24px 64px rgba(0,0,0,.2);
  overflow:hidden;
}
.receipt-modal-header{
  background:var(--gray-900);
  padding:16px 20px;
  display:flex;align-items:center;justify-content:space-between;
}
.receipt-modal-header span{font-weight:700;font-size:.95rem;color:#fff;display:flex;align-items:center;gap:8px;}
.receipt-modal-header button{background:none;border:none;color:var(--gray-400);font-size:1.1rem;cursor:pointer;padding:4px;}
.receipt-modal-header button:hover{color:#fff;}
#receipt-content{padding:0;}
.receipt-actions{
  padding:16px 20px;
  border-top:1px solid var(--gray-100);
  display:flex;gap:10px;justify-content:flex-end;
}

/* Receipt body styles */
.r-head{text-align:center;padding:28px 24px 20px;border-bottom:1px solid var(--gray-100);}
.r-head i{font-size:2rem;color:var(--primary);margin-bottom:10px;}
.r-head h4{font-size:1.1rem;font-weight:800;color:var(--gray-900);margin-bottom:4px;}
.r-head p{font-size:.82rem;color:var(--gray-500);}
.r-amount{text-align:center;padding:22px 24px;background:var(--success-light);}
.r-amount .amt{font-size:2.2rem;font-weight:800;color:var(--success);}
.r-amount .lbl{font-size:.78rem;color:var(--success);font-weight:600;text-transform:uppercase;letter-spacing:.04em;margin-top:4px;}
.r-row{display:flex;justify-content:space-between;align-items:center;padding:11px 24px;border-bottom:1px solid var(--gray-100);font-size:.87rem;}
.r-row span:first-child{color:var(--gray-500);font-weight:500;}
.r-row span:last-child{font-weight:600;color:var(--gray-900);text-align:right;max-width:60%;}
.r-foot{text-align:center;padding:16px 24px;font-size:.76rem;color:var(--gray-400);}

/* Spinner */
.spinner{display:inline-block;width:18px;height:18px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .6s linear infinite;}
@keyframes spin{to{transform:rotate(360deg);}}

/* Success state after payment */
.payment-success{text-align:center;padding:32px 24px;}
.payment-success .check{width:64px;height:64px;background:var(--success-light);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;}
.payment-success .check i{font-size:1.8rem;color:var(--success);}
.payment-success h3{font-size:1.1rem;font-weight:800;color:var(--gray-900);margin-bottom:8px;}
.payment-success p{font-size:.88rem;color:var(--gray-600);margin-bottom:20px;}
.payment-success .rcpt-no{font-family:'Courier New',monospace;font-size:.85rem;background:var(--gray-100);border-radius:var(--radius-sm);padding:8px 14px;display:inline-block;color:var(--gray-700);margin-bottom:20px;}
</style>
</head>
<body>

<!-- =====================================================================
     TOP BAR
===================================================================== -->
<nav class="topbar">
  <div class="topbar-brand">
    <div class="icon-wrap"><i class="fas fa-home"></i></div>
    <div>
      <div class="name">PRMS</div>
      <div class="sub">Tenant Portal</div>
    </div>
  </div>
  <div class="topbar-right">
    <span id="logged-in-info" class="hidden"></span>
    <button id="logout-btn" class="hidden"><i class="fas fa-sign-out-alt"></i> Log out</button>
  </div>
</nav>

<!-- =====================================================================
     LOGIN SCREEN
===================================================================== -->
<div id="login-screen">
  <div class="login-card">
    <div class="login-hero"><i class="fas fa-key"></i></div>
    <h2>Tenant Portal</h2>
    <p>Enter your registered phone number to access your account, make payments, and download receipts.</p>

    <div id="login-error" class="login-error hidden"></div>

    <div class="form-group">
      <label for="login-phone">Phone Number</label>
      <input type="tel" id="login-phone" placeholder="e.g. 0977123456" autocomplete="tel" autofocus>
      <div class="help">Use the same number your landlord registered for you.</div>
    </div>
    <button class="btn btn-primary btn-full" id="login-btn" onclick="doLogin()">
      <i class="fas fa-arrow-right-to-bracket"></i> Access My Account
    </button>
  </div>
</div>

<!-- =====================================================================
     PORTAL (shown after login)
===================================================================== -->
<div id="portal-screen">
  <div class="page">

    <!-- Welcome + property info -->
    <div class="welcome-bar">
      <div class="avatar" id="avatar-initials">?</div>
      <div class="info">
        <div class="name" id="tenant-name-display">—</div>
        <div class="sub" id="tenant-property-display">—</div>
      </div>
    </div>

    <!-- Late payment warning (hidden by default) -->
    <div class="late-banner hidden" id="late-banner">
      <i class="fas fa-triangle-exclamation"></i>
      <div id="late-banner-text"></div>
    </div>

    <!-- Balance summary cards -->
    <div class="balance-grid">
      <div class="bal-card">
        <div class="icon blue" style="float:right"><i class="fas fa-file-invoice"></i></div>
        <div class="lbl">Monthly Rent</div>
        <div class="amount" id="bal-monthly">—</div>
        <div class="sub">Due day <span id="bal-dueday">—</span> of every month</div>
      </div>
      <div class="bal-card">
        <div class="icon" id="bal-icon" style="float:right"><i class="fas fa-scale-balanced"></i></div>
        <div class="lbl">Outstanding Balance</div>
        <div class="amount" id="bal-amount">—</div>
        <div class="sub" id="bal-sub">—</div>
      </div>
    </div>

    <!-- Tab navigation -->
    <div class="tab-bar">
      <button class="tab-btn active" onclick="showTab('pay')" id="tab-pay">
        <i class="fas fa-money-bill-wave"></i> Make Payment
      </button>
      <button class="tab-btn" onclick="showTab('history')" id="tab-history">
        <i class="fas fa-clock-rotate-left"></i> Payment History
      </button>
    </div>

    <!-- ===== TAB: Make Payment ===== -->
    <div id="panel-pay">

      <!-- Payment success state (shown after submit) -->
      <div class="card" id="payment-success-card" style="display:none">
        <div class="payment-success">
          <div class="check"><i class="fas fa-check"></i></div>
          <h3>Payment Recorded!</h3>
          <p>Your payment has been submitted and is now visible to your landlord.</p>
          <div class="rcpt-no" id="success-rcpt-no">—</div>
          <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
            <button class="btn btn-outline" id="view-new-receipt-btn"><i class="fas fa-receipt"></i> View Receipt</button>
            <button class="btn btn-primary" onclick="resetPaymentForm()"><i class="fas fa-plus"></i> Make Another Payment</button>
          </div>
        </div>
      </div>

      <!-- Payment form -->
      <div class="card" id="payment-form-card">
        <h3><i class="fas fa-money-bill-wave"></i> Record a Payment</h3>

        <div class="prefill-hint">
          <i class="fas fa-circle-info"></i>
          Amount is pre-filled with your monthly rent. Adjust if you are paying a different amount.
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="pay-amount">Amount (ZMW)</label>
            <input type="number" id="pay-amount" step="0.01" min="1" placeholder="0.00">
          </div>
          <div class="form-group">
            <label for="pay-method">Payment Method</label>
            <select id="pay-method">
              <option value="mobile_money">Mobile Money (MTN / Airtel)</option>
              <option value="bank_transfer">Bank Transfer</option>
              <option value="cash">Cash</option>
              <option value="cheque">Cheque</option>
              <option value="other">Other</option>
            </select>
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="pay-date">Payment Date</label>
            <input type="date" id="pay-date">
          </div>
          <div class="form-group">
            <label for="pay-period-month">Period Covered</label>
            <div style="display:flex;gap:8px;">
              <select id="pay-period-month" style="flex:1;">
                <option value="1">January</option><option value="2">February</option>
                <option value="3">March</option><option value="4">April</option>
                <option value="5">May</option><option value="6">June</option>
                <option value="7">July</option><option value="8">August</option>
                <option value="9">September</option><option value="10">October</option>
                <option value="11">November</option><option value="12">December</option>
              </select>
              <input type="number" id="pay-period-year" style="width:88px;" placeholder="2026">
            </div>
          </div>
        </div>

        <div class="form-group">
          <label for="pay-notes">Notes (optional)</label>
          <textarea id="pay-notes" placeholder="e.g. MTN transaction ID, bank reference, etc."></textarea>
        </div>

        <button class="btn btn-success btn-full" id="pay-submit-btn" onclick="submitPayment()">
          <i class="fas fa-circle-check"></i> Submit Payment
        </button>
        <p class="help" style="text-align:center;margin-top:10px;">Your landlord will be notified instantly. A receipt will be generated for your records.</p>
      </div>
    </div>

    <!-- ===== TAB: Payment History ===== -->
    <div id="panel-history" class="hidden">
      <div class="card">
        <h3><i class="fas fa-clock-rotate-left"></i> My Payment History</h3>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Date</th>
                <th>Period</th>
                <th>Amount</th>
                <th>Method</th>
                <th>Receipt</th>
              </tr>
            </thead>
            <tbody id="history-body">
              <tr class="loading-row"><td colspan="5"><i class="fas fa-spinner fa-spin"></i> Loading…</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

  </div><!-- /.page -->
</div><!-- /#portal-screen -->

<!-- =====================================================================
     RECEIPT OVERLAY
===================================================================== -->
<div class="receipt-overlay hidden" id="receipt-overlay">
  <div class="receipt-modal">
    <div class="receipt-modal-header">
      <span><i class="fas fa-receipt"></i> Payment Receipt</span>
      <button id="receipt-close"><i class="fas fa-xmark"></i></button>
    </div>
    <div id="receipt-content">
      <div style="text-align:center;padding:40px;color:var(--gray-400);">
        <i class="fas fa-spinner fa-spin" style="font-size:1.5rem;"></i>
      </div>
    </div>
    <div class="receipt-actions">
      <button class="btn btn-outline btn-sm" id="receipt-close-btn"><i class="fas fa-xmark"></i> Close</button>
      <button class="btn btn-primary btn-sm" id="receipt-print"><i class="fas fa-print"></i> Print / Save PDF</button>
    </div>
  </div>
</div>

<!-- =====================================================================
     TOAST CONTAINER
===================================================================== -->
<div id="toast-container"></div>

<script>
'use strict';

// ======================================================================
//  STATE
// ======================================================================
let tenant = null;  // full tenant object from server (includes balance info)
let lastPaymentId = null;

const MONTH_NAMES = ['January','February','March','April','May','June',
                     'July','August','September','October','November','December'];

// ======================================================================
//  UTILITY
// ======================================================================
function esc(s){ return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function money(v){ return 'K ' + Number(v ?? 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }

function toast(msg, type='success'){
  const t = document.createElement('div');
  t.className = 'toast ' + type;
  t.innerHTML = `<i class="fas fa-${type==='error'?'circle-xmark':type==='warning'?'triangle-exclamation':'circle-check'}"></i> ${esc(msg)}`;
  document.getElementById('toast-container').appendChild(t);
  setTimeout(() => t.remove(), 3800);
}

async function api(action, opts={}){
  const url = new URL(window.location.href);
  url.search = '';
  url.searchParams.set('action', action);
  if (opts.params) Object.entries(opts.params).forEach(([k,v]) => url.searchParams.set(k, v));

  const res = await fetch(url, {
    method: opts.method ?? 'GET',
    body: opts.body ? new URLSearchParams(opts.body) : undefined,
    headers: opts.body ? {'Content-Type':'application/x-www-form-urlencoded'} : undefined,
  });
  const json = await res.json();
  if (!json.ok) throw new Error(json.error ?? 'An unknown error occurred.');
  return json.data ?? json;
}

// ======================================================================
//  LOGIN
// ======================================================================
document.getElementById('login-phone').addEventListener('keydown', e => {
  if (e.key === 'Enter') doLogin();
});

async function doLogin(){
  const phone = document.getElementById('login-phone').value.trim();
  const btn   = document.getElementById('login-btn');
  const errEl = document.getElementById('login-error');
  errEl.classList.add('hidden');

  if (!phone){ errEl.textContent='Please enter your phone number.'; errEl.classList.remove('hidden'); return; }

  btn.disabled = true;
  btn.innerHTML = '<span class="spinner"></span> Checking…';

  try {
    const data = await api('tenant_login', { method:'POST', body:{ phone } });
    tenant = data;
    showPortal();
  } catch(e) {
    errEl.textContent = e.message;
    errEl.classList.remove('hidden');
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-arrow-right-to-bracket"></i> Access My Account';
  }
}

// ======================================================================
//  PORTAL — SHOW / SETUP
// ======================================================================
function showPortal(){
  document.getElementById('login-screen').style.display = 'none';
  document.getElementById('portal-screen').style.display = 'block';

  // Top bar
  document.getElementById('logged-in-info').textContent = tenant.full_name;
  document.getElementById('logged-in-info').classList.remove('hidden');
  document.getElementById('logout-btn').classList.remove('hidden');

  refreshDashboard();
  prefillPaymentForm();
  loadHistory();
}

function refreshDashboard(){
  // Avatar initials
  const initials = (tenant.full_name || '?').split(' ').map(w=>w[0]).join('').slice(0,2).toUpperCase();
  document.getElementById('avatar-initials').textContent = initials;

  // Names
  document.getElementById('tenant-name-display').textContent = tenant.full_name;
  const propText = tenant.property_name + (tenant.unit_no ? ` — Unit ${tenant.unit_no}` : '') + (tenant.address ? ` · ${tenant.address}` : '');
  document.getElementById('tenant-property-display').textContent = propText;

  // Monthly rent card
  document.getElementById('bal-monthly').textContent = money(tenant.monthly_rent);
  document.getElementById('bal-dueday').textContent  = tenant.due_day;

  // Balance card
  const bal = parseFloat(tenant.balance);
  const balEl = document.getElementById('bal-amount');
  const balIcon = document.getElementById('bal-icon');
  const balSub  = document.getElementById('bal-sub');

  if (bal > 0){
    balEl.textContent = money(bal);
    balEl.className   = 'amount danger';
    balIcon.className = 'icon red';
    balIcon.innerHTML = '<i class="fas fa-scale-unbalanced"></i>';
    balSub.textContent = 'Amount still owed';
  } else if (bal < 0){
    balEl.textContent = money(Math.abs(bal)) + ' credit';
    balEl.className   = 'amount success';
    balIcon.className = 'icon green';
    balIcon.innerHTML = '<i class="fas fa-thumbs-up"></i>';
    balSub.textContent = 'You have a credit balance';
  } else {
    balEl.textContent = 'Settled';
    balEl.className   = 'amount success';
    balIcon.className = 'icon green';
    balIcon.innerHTML = '<i class="fas fa-circle-check"></i>';
    balSub.textContent = 'All payments up to date';
  }

  // Late banner
  const lateBanner = document.getElementById('late-banner');
  if (tenant.is_late){
    document.getElementById('late-banner-text').innerHTML =
      `<strong>Your payment is overdue.</strong> You are ${tenant.days_late} day${tenant.days_late===1?'':'s'} late for this month. `
      + `Your due date was <strong>${tenant.due_date}</strong>. Please make a payment as soon as possible.`;
    lateBanner.classList.remove('hidden');
  } else {
    lateBanner.classList.add('hidden');
  }
}

// ======================================================================
//  PAYMENT FORM — prefill
// ======================================================================
function prefillPaymentForm(){
  const today = new Date();
  document.getElementById('pay-date').value          = today.toISOString().slice(0,10);
  document.getElementById('pay-amount').value        = parseFloat(tenant.monthly_rent).toFixed(2);
  document.getElementById('pay-period-month').value  = today.getMonth() + 1;
  document.getElementById('pay-period-year').value   = today.getFullYear();
}

// ======================================================================
//  SUBMIT PAYMENT
// ======================================================================
async function submitPayment(){
  const btn = document.getElementById('pay-submit-btn');
  const amount = parseFloat(document.getElementById('pay-amount').value);
  if (!amount || amount <= 0){ toast('Please enter a valid payment amount.', 'error'); return; }

  btn.disabled = true;
  btn.innerHTML = '<span class="spinner"></span> Processing…';

  try {
    const result = await api('make_payment', {
      method: 'POST',
      body: {
        tenant_id:    tenant.id,
        amount:       document.getElementById('pay-amount').value,
        payment_date: document.getElementById('pay-date').value,
        period_month: document.getElementById('pay-period-month').value,
        period_year:  document.getElementById('pay-period-year').value,
        method:       document.getElementById('pay-method').value,
        notes:        document.getElementById('pay-notes').value,
      }
    });

    lastPaymentId = result.payment_id;

    // Show success card
    document.getElementById('payment-form-card').style.display  = 'none';
    document.getElementById('payment-success-card').style.display = 'block';
    document.getElementById('success-rcpt-no').textContent = result.receipt_no;

    // Hook up "View Receipt" button
    document.getElementById('view-new-receipt-btn').onclick = () => viewReceipt(lastPaymentId);

    // Refresh balance
    const freshTenant = await api('tenant_status', { params: { tenant_id: tenant.id } });
    tenant = freshTenant;
    refreshDashboard();

    toast('Payment submitted successfully!');
  } catch(e){
    toast(e.message, 'error');
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-circle-check"></i> Submit Payment';
  }
}

function resetPaymentForm(){
  document.getElementById('payment-success-card').style.display = 'none';
  document.getElementById('payment-form-card').style.display    = 'block';
  prefillPaymentForm();
  document.getElementById('pay-notes').value = '';
}

// ======================================================================
//  PAYMENT HISTORY
// ======================================================================
async function loadHistory(){
  const body = document.getElementById('history-body');
  body.innerHTML = '<tr class="loading-row"><td colspan="5"><i class="fas fa-spinner fa-spin"></i> Loading…</td></tr>';
  try {
    const rows = await api('my_payments', { params: { tenant_id: tenant.id } });
    if (!rows.length){
      body.innerHTML = '<tr class="empty-row"><td colspan="5">No payments yet.</td></tr>';
      return;
    }
    const methodLabel = m => ({ cash:'Cash', mobile_money:'Mobile Money', bank_transfer:'Bank Transfer', cheque:'Cheque', other:'Other' }[m] ?? m);
    body.innerHTML = rows.map(r => `
      <tr>
        <td>${esc(r.payment_date)}</td>
        <td>${MONTH_NAMES[(r.period_month||1)-1]} ${r.period_year}</td>
        <td><strong>${money(r.amount)}</strong></td>
        <td><span class="badge blue">${esc(methodLabel(r.method))}</span></td>
        <td>
          <button class="btn btn-outline btn-sm" onclick="viewReceipt(${r.id})">
            <i class="fas fa-receipt"></i> View
          </button>
        </td>
      </tr>`).join('');
  } catch(e){ body.innerHTML=`<tr class="empty-row"><td colspan="5">${esc(e.message)}</td></tr>`; }
}

// ======================================================================
//  TABS
// ======================================================================
function showTab(name){
  ['pay','history'].forEach(t => {
    document.getElementById('panel-'+t).classList.toggle('hidden', t !== name);
    document.getElementById('tab-'+t).classList.toggle('active', t === name);
  });
  if (name === 'history') loadHistory();
}

// ======================================================================
//  RECEIPT VIEWER
// ======================================================================
async function viewReceipt(paymentId){
  document.getElementById('receipt-overlay').classList.remove('hidden');
  document.getElementById('receipt-content').innerHTML =
    '<div style="text-align:center;padding:40px;color:var(--gray-400);"><i class="fas fa-spinner fa-spin" style="font-size:1.5rem;"></i></div>';
  try {
    const r = await api('receipt', { params: { id: paymentId, tenant_id: tenant.id } });
    document.getElementById('receipt-content').innerHTML = `
      <div class="r-head">
        <i class="fas fa-home"></i>
        <h4>PRMS — Rent Receipt</h4>
        <p>${esc(r.property_name)}${r.unit_no ? ' — Unit '+esc(r.unit_no) : ''}${r.address ? ', '+esc(r.address) : ''}</p>
      </div>
      <div class="r-amount">
        <div class="amt">${money(r.amount)}</div>
        <div class="lbl">Amount paid</div>
      </div>
      <div class="r-row"><span>Receipt No.</span><span class="mono">${esc(r.receipt_no)}</span></div>
      <div class="r-row"><span>Tenant</span><span>${esc(r.full_name)}</span></div>
      <div class="r-row"><span>Period covered</span><span>${MONTH_NAMES[(r.period_month||1)-1]} ${r.period_year}</span></div>
      <div class="r-row"><span>Payment date</span><span>${esc(r.payment_date)}</span></div>
      <div class="r-row"><span>Method</span><span>${esc((r.method||'').replace('_',' '))}</span></div>
      ${r.notes ? `<div class="r-row"><span>Notes</span><span>${esc(r.notes)}</span></div>` : ''}
      <div class="r-foot">Generated by PRMS Tenant Portal · Thank you for your payment</div>
    `;
  } catch(e){
    document.getElementById('receipt-content').innerHTML =
      `<div style="text-align:center;padding:40px;color:var(--danger);">${esc(e.message)}</div>`;
  }
}

document.getElementById('receipt-close').addEventListener('click',     () => document.getElementById('receipt-overlay').classList.add('hidden'));
document.getElementById('receipt-close-btn').addEventListener('click', () => document.getElementById('receipt-overlay').classList.add('hidden'));
document.getElementById('receipt-print').addEventListener('click',     () => window.print());
document.getElementById('receipt-overlay').addEventListener('click',   e => { if(e.target.id==='receipt-overlay') e.currentTarget.classList.add('hidden'); });

// ======================================================================
//  LOGOUT
// ======================================================================
document.getElementById('logout-btn').addEventListener('click', () => {
  tenant = null;
  lastPaymentId = null;
  document.getElementById('portal-screen').style.display = 'none';
  document.getElementById('login-screen').style.display  = 'flex';
  document.getElementById('login-phone').value = '';
  document.getElementById('login-error').classList.add('hidden');
  document.getElementById('logged-in-info').classList.add('hidden');
  document.getElementById('logout-btn').classList.add('hidden');
  // Reset payment form state
  document.getElementById('payment-form-card').style.display    = 'block';
  document.getElementById('payment-success-card').style.display = 'none';
});
</script>
</body>
</html>
