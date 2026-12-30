<?php

declare(strict_types=1);

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

require dirname(__DIR__) . '/vendor/autoload.php';
\App\View\Assets::serveIfRequested($uri);

try {
    $config = require dirname(__DIR__) . '/src/bootstrap.php';
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "JaySub bootstrap error.\n";
    echo "Run on server: bash /var/www/vpn-panel/scripts/doctor\n";
    exit;
}

use App\Auth\AuthService;
use App\Core\Csrf;
use App\Core\Encryption;
use App\Core\Format;
use App\Core\Response;
use App\Core\Database;
use App\Core\Session;
use App\Services\CustomerService;
use App\Services\PanelService;
use App\Services\SettingsService;
use App\Services\TelegramService;
use App\Services\TelegramPool;
use App\Services\TrafficSyncService;
use App\Services\BackupService;
use App\Services\SslBackupService;
use App\Services\ServerMonitor;
use App\View\ServerPage;
use App\Services\SslServerService;
use App\Services\MigrationJobStore;
use App\Services\PanelMigrationService;
use App\Services\DashboardService;
use App\Services\PanelRoutingService;
use App\Services\BulkRoutingService;
use App\Services\PanelOutboundService;
use App\Services\BulkOutboundService;
use App\View\Layout;

/** @param array<string, mixed> $config */
function app_encryption(array $config): Encryption
{
    static $instance = null;
    if ($instance === null) {
        $instance = new Encryption((string) $config['security']['encryption_key']);
    }
    return $instance;
}

/** PHP CLI for background workers (PHP_BINARY is empty under php-fpm; /usr/bin/php may be php-fpm). */
function app_php_cli_sapi_is_cli(string $path): bool
{
    if (!is_executable($path) || str_contains(basename($path), 'fpm')) {
        return false;
    }
    $probe = escapeshellarg($path) . ' -n -r ' . escapeshellarg('echo PHP_SAPI;') . ' 2>/dev/null';
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)) {
        $sapi = @shell_exec($probe);
        return is_string($sapi) && trim($sapi) === 'cli';
    }
    $out = [];
    $code = 1;
    @exec($probe, $out, $code);

    return $code === 0 && isset($out[0]) && trim((string) $out[0]) === 'cli';
}

function app_php_cli_binary(): string
{
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    global $config;
    $configured = '';
    if (isset($config) && is_array($config)) {
        $configured = trim((string) ($config['paths']['php_cli'] ?? ''));
    }
    if ($configured !== '' && app_php_cli_sapi_is_cli($configured)) {
        $resolved = $configured;
        return $resolved;
    }

    $candidates = [
        '/usr/bin/php8.3-cli',
        '/usr/bin/php8.2-cli',
        '/usr/bin/php-cli',
        '/usr/bin/php8.3',
        '/usr/bin/php8.2',
        '/usr/bin/php8.1',
        '/usr/local/bin/php8.3',
        '/usr/local/bin/php',
    ];
    if (PHP_BINARY !== '' && is_executable(PHP_BINARY) && !str_contains(basename(PHP_BINARY), 'fpm')) {
        array_unshift($candidates, PHP_BINARY);
    }
    foreach ($candidates as $path) {
        if (app_php_cli_sapi_is_cli($path)) {
            $resolved = $path;
            return $resolved;
        }
    }

    error_log('JaySub: PHP CLI not found — install php8.3-cli and/or set paths.php_cli in config.php');
    $resolved = '/usr/bin/php8.3-cli';

    return $resolved;
}

function app_php_cli(): string
{
    return app_php_cli_binary();
}

/** @param array<string, mixed> $config */
function app_spawn_migration_runner(array $config, string $jobId): void
{
    $script = dirname(__DIR__) . '/scripts/migration-run.php';
    if (!is_file($script)) {
        error_log('JaySub migration: missing ' . $script);
        return;
    }
    $logDir = dirname(__DIR__) . '/logs';
    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }
    $logFile = $logDir . '/migration-spawn.log';
    $wrapper = dirname(__DIR__) . '/scripts/run-php-cli.sh';
    if (is_executable($wrapper)) {
        $cmd = escapeshellarg($wrapper) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($jobId);
    } else {
        $cmd = escapeshellarg(app_php_cli()) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($jobId);
    }
    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
        pclose(popen('start /B ' . $cmd, 'r'));
        return;
    }
    $stamp = date('c') . ' ' . $cmd . "\n";
    @file_put_contents($logFile, $stamp, FILE_APPEND | LOCK_EX);
    exec($cmd . ' >> ' . escapeshellarg($logFile) . ' 2>&1 &');
}

/** @param array<string, mixed> $config */
function app_base_url(array $config): string
{
    $url = trim((string) ($config['app']['url'] ?? ''));
    if ($url === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $scheme . '://' . $host;
    }
    return rtrim($url, '/');
}

/** @param array<string, mixed> $config */
function app_telegram(array $config): TelegramService
{
    static $instance = null;
    if ($instance === null) {
        $instance = new TelegramService(SettingsService::get('telegram_bot_token'));
    }
    return $instance;
}

/** @param array<string, mixed> $config */
function app_traffic_sync(array $config): TrafficSyncService
{
    static $instance = null;
    if ($instance === null) {
        $instance = new TrafficSyncService(app_encryption($config), app_telegram($config));
    }
    return $instance;
}

/** @param array<string, mixed> $config */
function sync_panel_traffic(array $config, int $panelId): void
{
    try {
        app_traffic_sync($config)->syncPanelAndAggregate($panelId);
    } catch (\Throwable $e) {
        error_log('JaySub panel sync after create: ' . $e->getMessage());
    }
}

$maxAttempts = (int) ($config['security']['login_max_attempts'] ?? 5);
$lockout = (int) ($config['security']['login_lockout_minutes'] ?? 15);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function requireCsrf(): void
{
    if (!Csrf::validate($_POST['_csrf'] ?? null)) {
        $body = Layout::card('<div class="alert alert-error">توکن امنیتی نامعتبر است.</div>');
        Response::html(Layout::admin('خطا', 'dashboard', $body), 403);
    }
}

/** @return array<string, mixed> */
function requireCsrfJson(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode(is_string($raw) && $raw !== '' ? $raw : '{}', true);
    if (!is_array($data)) {
        Response::json(['ok' => false, 'error' => 'JSON نامعتبر'], 400);
    }
    if (!Csrf::validate(isset($data['_csrf']) && is_string($data['_csrf']) ? $data['_csrf'] : null)) {
        Response::json(['ok' => false, 'error' => 'csrf'], 403);
    }

    return $data;
}

function adminPage(string $title, string $activeNav, string $content, string $headerActionHtml = ''): void
{
    Response::html(Layout::admin($title, $activeNav, $content, $headerActionHtml));
}

function customerPage(string $title, string $activeNav, string $content): void
{
    Response::html(Layout::customer($title, $activeNav, $content));
}

/** @return array{upload:int, download:int, total:int, source:string} */
function customerTrafficUsage(int $customerId): array
{
    return CustomerService::trafficUsageForCustomer($customerId);
}

function adminPlaceholder(string $title, string $activeNav, string $description): void
{
    requireAdmin();
    $body = Layout::card(
        '<div class="placeholder-page"><div class="big-ico">◈</div><p>' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '</p><p class="muted">این بخش در نسخه‌های بعدی تکمیل می‌شود.</p></div>'
    );
    adminPage($title, $activeNav, $body);
}

function customerPlaceholder(string $title, string $activeNav, string $description): void
{
    requireCustomer();
    $body = Layout::card(
        '<div class="placeholder-page"><div class="big-ico">◈</div><p>' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '</p></div>'
    );
    customerPage($title, $activeNav, $body);
}

/** وضعیت نمایشی مشتری — JaySub سرویس را به‌خاطر سقف قطع نمی‌کند. */
function customerDisplayStatusKey(array $customer, int $quotaBytes, float $pct): string
{
    $statusKey = (string) ($customer['service_status'] ?? 'inactive');
    if (in_array($statusKey, ['disabled', 'expired', 'inactive'], true)) {
        return $statusKey;
    }
    if ($statusKey === 'exhausted') {
        $statusKey = 'active';
    }
    if ($quotaBytes > 0 && $pct >= 100) {
        return 'warning';
    }

    return $statusKey;
}

function serviceStatusBadge(string $status): string
{
    $map = [
        'active' => ['badge-success', 'فعال'],
        'exhausted' => ['badge-warning', 'اتمام سقف (نمایشی)'],
        'disabled' => ['badge-danger', 'غیرفعال'],
        'expired' => ['badge-danger', 'منقضی'],
        'warning' => ['badge-warning', 'هشدار مصرف'],
        'inactive' => ['badge-danger', 'غیرفعال'],
    ];
    [$cls, $label] = $map[$status] ?? ['badge-warning', $status];
    return '<span class="badge ' . $cls . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

function alertTypeLabel(string $type): string
{
    return match ($type) {
        'warning_1' => 'رسیدن به آستانه هشدار ۱',
        'warning_2' => 'رسیدن به آستانه هشدار ۲',
        'limit_reached' => 'اتمام حجم سرویس',
        'quota_recharged' => 'شارژ مجدد حجم',
        'service_restored' => 'بازگردانی سرویس',
        default => $type,
    };
}

function requireAdmin(): void
{
    if (AuthService::adminId() === null) {
        Response::redirect('/admin/login');
    }
}

function requireCustomer(): void
{
    if (AuthService::customerId() === null) {
        Response::redirect('/login');
    }
}

// --- Customer auth ---
if ($uri === '/login' && $method === 'GET') {
    if (isset($_GET['e'])) {
        Response::redirect('/login');
    }
    if (AuthService::customerId()) {
        Response::redirect('/dashboard');
    }
    $loginErr = Session::get('login_error_customer');
    Session::remove('login_error_customer');
    $msg = is_string($loginErr) ? $loginErr : null;
    Response::html(Layout::loginPage('ورود مشتری', '/login', 'customer', $msg));
}

if ($uri === '/login' && $method === 'POST') {
    requireCsrf();
    $failMsg = 'نام کاربری یا رمز اشتباه است.';
    try {
        $ok = AuthService::loginCustomer(trim($_POST['username'] ?? ''), $_POST['password'] ?? '', $maxAttempts, $lockout);
        if ($ok) {
            Response::redirect('/dashboard');
        }
        Session::set('login_error_customer', $failMsg);
        Response::redirect('/login');
    } catch (Throwable $e) {
        error_log('JaySub customer login: ' . $e->getMessage());
        Session::set('login_error_customer', 'خطای سرور. روی VPS: bash scripts/reset-admin');
        Response::redirect('/login');
    }
}

if ($uri === '/logout') {
    AuthService::logout();
    Response::redirect('/login');
}

if (preg_match('#^/u/([a-fA-F0-9]{64}|[a-z0-9]{16})$#', $uri, $m) && $method === 'GET') {
    $customer = \App\Services\UsageLink::resolve($m[1]);
    if ($customer === null) {
        http_response_code(404);
        echo 'لینک نامعتبر یا غیرفعال است.';
        return;
    }
    $cid = (int) $customer['id'];
    $sub = CustomerService::activeSubscription($cid);
    if ($sub === null) {
        Response::html(Layout::publicUsagePage('مصرف سرویس', '<div class="usage-view-page"><p class="uv-empty muted">سرویس فعالی ثبت نشده است.</p></div>'));
        return;
    }
    $traffic = customerTrafficUsage($cid);
    $upload = $traffic['upload'];
    $download = $traffic['download'];
    $total = $traffic['total'];
    $quota = (int) $sub['quota_bytes'];
    $pct = Format::percent($total, $quota);
    $endsAt = $sub['ends_at'] ?? null;
    $statusKey = customerDisplayStatusKey($customer, $quota, $pct);
    $brand = trim((string) ($customer['username'] ?? '')) !== ''
        ? (string) $customer['username']
        : (string) $customer['name'];
    try {
        $week = \App\Services\UsageWeek::fetch($cid, (int) $sub['id']);
    } catch (\Throwable $e) {
        error_log('Usage history unavailable: ' . get_class($e));
        $week = [];
    }
    $body = Layout::publicUsageViewContent(
        $brand,
        (float) $total,
        (float) $quota,
        $pct,
        $endsAt !== null && $endsAt !== '' ? (string) $endsAt : null,
        $statusKey,
        $week,
    );
    Response::html(Layout::publicUsagePage('مصرف سرویس', $body));
    return;
}

if ($uri === '/dashboard' && $method === 'GET') {
    requireCustomer();
    $cid = AuthService::customerId();
    $customer = CustomerService::findById($cid);
    $sub = CustomerService::activeSubscription($cid);
    if (!$customer || !$sub) {
        customerPage('داشبورد', 'home', Layout::card('<p class="muted">سرویس فعالی برای حساب شما ثبت نشده است.</p>'));
        return;
    }

    $traffic = customerTrafficUsage($cid);
    $upload = $traffic['upload'];
    $download = $traffic['download'];
    $total = $traffic['total'];
    $quota = (int) $sub['quota_bytes'];
    $pct = Format::percent($total, $quota);
    $remaining = max(0, $quota - $total);
    $vpnReady = (int) $customer['vpn_enabled'] === 1
        && in_array((string) $customer['service_status'], ['active', 'warning'], true)
        && $sub['status'] === 'active';
    $dotClass = $vpnReady ? 'on' : 'off';
    $connLabel = $vpnReady ? 'فعال' : 'غیرفعال';

    $endsAt = $sub['ends_at'] ?? null;
    $expiryText = $endsAt ? Format::jalaliOrGregorian((string) $endsAt) : '—';
    $statusKey = customerDisplayStatusKey($customer, $quota, $pct);
    $statusBadge = serviceStatusBadge($statusKey);
    $subLink = DashboardService::subscriptionLinkForCustomer($cid);
    $userName = htmlspecialchars((string) $customer['name'], ENT_QUOTES, 'UTF-8');

    $body = '
    <p class="customer-greeting">سلام، <strong>' . $userName . '</strong></p>
    <section class="vpn-status-card">
        <span class="status-dot ' . $dotClass . '"></span>
        <h2>وضعیت سرویس</h2>
        <p>' . $statusBadge . ' · ' . htmlspecialchars($connLabel, ENT_QUOTES, 'UTF-8') . '</p>
    </section>
    ' . Layout::usageProgress((float) $total, (float) $quota, $pct) . '
    ' . Layout::card('
        <div class="data-card-row"><span>حجم کل</span><span>' . Format::bytesToGb($quota) . '</span></div>
        <div class="data-card-row"><span>مصرف‌شده</span><span>' . Format::usageVolume((float) $total) . '</span></div>
        <div class="data-card-row"><span>باقی‌مانده</span><span>' . Format::bytesToGb($remaining) . '</span></div>
        <div class="data-card-row"><span>تاریخ انقضا</span><span>' . htmlspecialchars($expiryText, ENT_QUOTES, 'UTF-8') . '</span></div>
    ', 'اشتراک من') . '
    ' . Layout::subscriptionLinkCard($subLink) . '
    <div class="action-grid">
        <a class="action-tile" href="/app/subscription"><span class="at-ico">◈</span><span>جزئیات اشتراک</span></a>
        <a class="action-tile" href="/app/profile"><span class="at-ico">👤</span><span>پروفایل</span></a>
    </div>';
    customerPage('داشبورد', 'home', $body);
}

// --- Customer app pages ---
if ($uri === '/app/subscription' && $method === 'GET') {
    requireCustomer();
    $cid = AuthService::customerId();
    $customer = CustomerService::findById($cid);
    $sub = CustomerService::activeSubscription($cid);
    if (!$sub || !$customer) {
        customerPage('اشتراک من', 'subscription', Layout::card('<p class="muted">اشتراک فعالی ثبت نشده است.</p>'));
        return;
    }
    $traffic = customerTrafficUsage($cid);
    $total = $traffic['total'];
    $quota = (int) $sub['quota_bytes'];
    $pct = Format::percent($total, $quota);
    $endsAt = $sub['ends_at'] ?? null;
    $expiryText = $endsAt ? Format::jalaliOrGregorian((string) $endsAt) : '—';
    $body = Layout::usageProgress((float) $total, (float) $quota, $pct)
        . Layout::card('
        <div class="data-card-row"><span>حجم کل</span><span>' . Format::bytesToGb($quota) . '</span></div>
        <div class="data-card-row"><span>مصرف‌شده</span><span>' . Format::usageVolume((float) $total) . '</span></div>
        <div class="data-card-row"><span>آپلود (Sent)</span><span>' . Format::bytesAuto((float) $traffic['upload']) . '</span></div>
        <div class="data-card-row"><span>دانلود (Received)</span><span>' . Format::bytesAuto((float) $traffic['download']) . '</span></div>
        <div class="data-card-row"><span>باقی‌مانده</span><span>' . Format::bytesToGb(max(0, $quota - $total)) . '</span></div>
        <div class="data-card-row"><span>انقضا</span><span>' . htmlspecialchars($expiryText, ENT_QUOTES, 'UTF-8') . '</span></div>
        <div class="data-card-row"><span>وضعیت</span><span>' . serviceStatusBadge((string) $customer['service_status']) . '</span></div>
    ', 'اشتراک فعال')
        . Layout::subscriptionLinkCard(DashboardService::subscriptionLinkForCustomer($cid));
    customerPage('اشتراک من', 'subscription', $body);
}

if ($uri === '/app/profile' && $method === 'GET') {
    requireCustomer();
    $cid = AuthService::customerId();
    $customer = CustomerService::findById($cid);
    if (!$customer) {
        Response::redirect('/login');
    }
    $mobile = htmlspecialchars((string) ($customer['mobile'] ?? '—'), ENT_QUOTES, 'UTF-8');
    $body = Layout::card('
        <div class="data-card-row"><span>نام</span><span>' . htmlspecialchars((string) $customer['name'], ENT_QUOTES, 'UTF-8') . '</span></div>
        <div class="data-card-row"><span>نام کاربری</span><span>' . htmlspecialchars((string) $customer['username'], ENT_QUOTES, 'UTF-8') . '</span></div>
        <div class="data-card-row"><span>تماس</span><span>' . $mobile . '</span></div>
        <p style="margin-top:1.25rem"><a class="btn btn-secondary block" href="/logout">خروج از حساب</a></p>
    ', 'پروفایل');
    customerPage('پروفایل', 'profile', $body);
}

if (in_array($uri, ['/app/buy', '/app/renew', '/app/messages', '/app/more', '/app/support', '/app/link'], true) && $method === 'GET') {
    Response::redirect('/dashboard');
}

// --- Admin ---
if ($uri === '/admin/login' && $method === 'GET') {
    if (isset($_GET['e'])) {
        Response::redirect('/admin/login');
    }
    if (AuthService::adminId()) {
        Response::redirect('/admin/dashboard');
    }
    $loginErr = Session::get('login_error_admin');
    Session::remove('login_error_admin');
    $msg = is_string($loginErr) ? $loginErr : null;
    Response::html(Layout::loginPage('ورود مدیریت', '/admin/login', 'admin', $msg));
}

if ($uri === '/admin/login' && $method === 'POST') {
    requireCsrf();
    $failMsg = 'نام کاربری یا رمز اشتباه است. اگر مطمئنید: bash /var/www/vpn-panel/scripts/reset-admin \'RamzShoma\'';
    try {
        $ok = AuthService::loginAdmin(trim($_POST['username'] ?? ''), $_POST['password'] ?? '', $maxAttempts, $lockout);
        if ($ok) {
            Response::redirect('/admin/dashboard');
        }
        Session::set('login_error_admin', $failMsg);
        Response::redirect('/admin/login');
    } catch (Throwable $e) {
        error_log('JaySub admin login: ' . $e->getMessage());
        Session::set('login_error_admin', 'خطای دیتابیس. روی سرور: cd /var/www/vpn-panel && bash scripts/reset-admin');
        Response::redirect('/admin/login');
    }
}

if ($uri === '/admin/logout') {
    AuthService::logout();
    Response::redirect('/admin/login');
}

if ($uri === '/admin/dashboard' && $method === 'GET') {
    requireAdmin();
    session_write_close();
    $started = hrtime(true);
    $summary = DashboardService::adminSummary();
    $periods = null;
    $chart = null;
    // Explicit no-JavaScript fallback; normal navigation is never blocked by history.
    if (($_GET['full'] ?? '') === '1') {
        $periods = DashboardService::trafficPeriods($summary['total_traffic']);
        $chart = DashboardService::trafficChartLastDays(7);
    }
    header('Server-Timing: dashboard;dur=' . round((hrtime(true)-$started)/1e6, 1));
    adminPage('داشبورد', 'dashboard', Layout::adminDashboardPage($summary,$periods,$chart));
}

if ($uri === '/admin/dashboard/api/traffic' && $method === 'GET') {
    if (AuthService::adminId() === null) Response::json(['ok'=>false,'error'=>'نشست منقضی شده است'],401);
    session_write_close();
    header('Cache-Control: no-store');
    $started=hrtime(true);
    try {
        $data=DashboardService::cachedDashboardTraffic($config);
        if ($data===null) Response::json(['ok'=>false,'busy'=>true,'error'=>'آمار در حال محاسبه است'],503);
        $periods=[];
        foreach (['today','week','month'] as $key) $periods[$key]=Format::bytesAuto((float)$data['periods'][$key]);
        header('Server-Timing: traffic;dur=' . round((hrtime(true)-$started)/1e6,1));
        Response::json(['ok'=>true,'periods'=>$periods,
            'chart_html'=>str_replace('class="traffic-chart"','class="traffic-chart admin-dash-chart"',Layout::barChart($data['chart'])),
            'generated_at'=>(int)$data['generated_at']]);
    } catch (\Throwable $e) {
        error_log('JaySub dashboard traffic: '.$e->getMessage());
        Response::json(['ok'=>false,'error'=>'خواندن آمار مصرف ناموفق بود'],502);
    }
}

if ($uri === '/admin/panels' && $method === 'GET') {
    requireAdmin();
    $panels = DashboardService::allPanels();
    $customers = CustomerService::listAll();
    $customerOptions = '';
    foreach ($customers as $c) {
        $customerOptions .= '<option value="' . (int) $c['id'] . '">' . htmlspecialchars($c['username'] . ' — ' . $c['name'], ENT_QUOTES, 'UTF-8') . '</option>';
    }
    if ($customerOptions === '') {
        $customerOptions = '<option value="">ابتدا یک کاربر ایجاد کنید</option>';
    }

    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    $flashError = is_string($flash) && $flash !== '' ? $flash : '';
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    $flashSuccess = is_string($flashOk) && $flashOk !== '' ? $flashOk : '';

    $body = Layout::adminXuiPanelsPage(
        $flashError,
        $flashSuccess,
        Csrf::field(),
        $customerOptions,
        $panels,
    );
    $panelsHeaderAction = '<button type="button" class="btn btn-primary btn-sm admin-top-action-btn" data-open-modal="panel-connect-modal">اتصال پنل جدید</button>';
    adminPage('پنل‌های 3X-UI', 'panels', $body, $panelsHeaderAction);
}

if ($uri === '/admin/panels' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $cid = (int) ($_POST['customer_id'] ?? 0);
    if ($cid <= 0) {
        Session::set('flash_admin', 'کاربر را انتخاب کنید.');
        Response::redirect('/admin/panels');
    }
    $panelId = PanelService::create(
        $cid,
        trim($_POST['name'] ?? ''),
        trim($_POST['base_url'] ?? ''),
        trim((string) ($_POST['api_token'] ?? '')),
        app_encryption($config),
        AuthService::adminId()
    );
    if (($_POST['action'] ?? '') === 'save_test') {
        $result = PanelService::testConnection($panelId, app_encryption($config));
        if ($result['ok']) {
            Session::set('flash_admin_ok', 'پنل ذخیره شد. وضعیت: ' . $result['message']);
        } else {
            Session::set('flash_admin', 'پنل ذخیره شد اما تست ناموفق: ' . $result['message']);
        }
    } else {
        Session::set('flash_admin_ok', 'پنل با موفقیت ذخیره شد.');
    }
    sync_panel_traffic($config, $panelId);
    Response::redirect('/admin/panels');
}

if (preg_match('#^/admin/panels/(\d+)/edit$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    $pid = (int) $m[1];
    $panel = PanelService::findById($pid);
    if (!$panel) {
        Response::redirect('/admin/panels');
    }
    $form = '<form class="stack" method="post" action="/admin/panels/' . $pid . '/edit">' . Csrf::field() . '
        <label>نام پنل</label><input name="name" required value="' . htmlspecialchars((string) $panel['name'], ENT_QUOTES, 'UTF-8') . '">
        <label>آدرس پنل</label><input name="base_url" required value="' . htmlspecialchars((string) $panel['base_url'], ENT_QUOTES, 'UTF-8') . '">
        <label>API Token (خالی = بدون تغییر)</label><input name="api_token" autocomplete="off" placeholder="توکن یک‌باره از 3x-ui (حدود ۴۸ کاراکتر)">
        <p class="muted form-hint">بعد از ساخت توکن در 3x-ui باید <strong>اینجا بچسبانید و ذخیره کنید</strong>؛ دکمهٔ «تست اتصال» در لیست فقط توکن <em>ذخیره‌شده</em> را امتحان می‌کند. نام توکن یا شناسهٔ لیست نیست — فقط رشتهٔ طولانی که یک‌بار نشان داده می‌شود.</p>
        <div class="form-actions-row">
            <button class="btn btn-primary" type="submit" name="action" value="save">ذخیره</button>
            <button class="btn btn-secondary" type="submit" name="action" value="save_test">ذخیره و تست اتصال</button>
            <a class="btn btn-secondary" href="/admin/panels">بازگشت</a>
        </div>
    </form>';
    adminPage('ویرایش پنل', 'panels', Layout::card($form));
}

if (preg_match('#^/admin/panels/(\d+)/edit$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $pid = (int) $m[1];
    $token = trim($_POST['api_token'] ?? '');
    PanelService::update(
        $pid,
        trim($_POST['name'] ?? ''),
        trim($_POST['base_url'] ?? ''),
        $token !== '' ? $token : null,
        app_encryption($config),
        AuthService::adminId()
    );
    if (($_POST['action'] ?? '') === 'save_test') {
        $result = PanelService::testConnection(
            $pid,
            app_encryption($config),
            $token !== '' ? $token : null
        );
        if ($result['ok']) {
            Session::set('flash_admin_ok', 'ذخیره شد. تست اتصال: ' . $result['message']);
        } else {
            Session::set('flash_admin', 'ذخیره شد اما تست ناموفق: ' . $result['message']);
        }
    } else {
        Session::set('flash_admin_ok', 'تغییرات پنل ذخیره شد.');
    }
    sync_panel_traffic($config, $pid);
    Response::redirect('/admin/panels');
}

if (preg_match('#^/admin/panels/(\d+)/toggle-internet$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $pid = (int) $m[1];
    $enc = app_encryption($config);
    try {
        $connected = PanelService::togglePanelInternet($pid, $enc, AuthService::adminId());
        Session::set(
            'flash_admin_ok',
            $connected
                ? 'اینترنت کلاینت‌های این پنل در 3x-ui وصل شد.'
                : 'اینترنت کلاینت‌های این پنل در 3x-ui قطع شد.'
        );
    } catch (\Throwable $e) {
        Session::set('flash_admin', $e->getMessage());
    }
    Response::redirect('/admin/panels');
}

if (preg_match('#^/admin/panels/(\d+)/test$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $result = PanelService::testConnection((int) $m[1], app_encryption($config));
    if ($result['ok']) {
        Session::set('flash_admin_ok', 'تست اتصال: ' . $result['message']);
        sync_panel_traffic($config, (int) $m[1]);
    } else {
        Session::set('flash_admin', 'تست اتصال: ' . $result['message']);
    }
    Response::redirect('/admin/panels');
}

if (preg_match('#^/admin/panels/(\d+)/clients$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    $pid = (int) $m[1];
    $panel = PanelService::findById($pid);
    if (!$panel) {
        Response::redirect('/admin/panels');
    }
    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    if (is_string($flashOk) && $flashOk !== '') {
        $flashHtml .= '<div class="alert" style="background:rgba(34,197,94,.12);color:#86efac;border:1px solid rgba(34,197,94,.25)">' . htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    try {
        app_traffic_sync($config)->syncPanelAndAggregate($pid);
    } catch (\Throwable $e) {
        Session::set('flash_admin', 'Sync: ' . $e->getMessage());
    }
    $tracked = PanelService::listTrackedClients($pid);
    $panelTotal = 0;
    $tableRows = [];
    foreach ($tracked as $c) {
        $panelTotal += $c['tracked_bytes'];
        $tableRows[] = [
            htmlspecialchars($c['email'], ENT_QUOTES, 'UTF-8'),
            Format::bytesToGb($c['tracked_bytes']),
            ($c['enabled'] ? 'فعال' : 'غیرفعال') . ' · sync خودکار',
            '',
        ];
    }
    $intro = '<p class="muted">' . htmlspecialchars((string) $panel['name'], ENT_QUOTES, 'UTF-8')
        . ' — <strong>' . count($tracked) . '</strong> کلاینت · مصرف تجمیعی پنل (JaySub): <strong>'
        . Format::bytesToGb($panelTotal) . '</strong></p>'
        . '<p class="muted form-hint">همهٔ کلاینت‌های 3x-ui این پنل خودکار import و هر ~۱ دقیقه با worker به‌روز می‌شوند. اختصاص دستی لازم نیست.</p>';
    $html = $flashHtml . $intro
        . ($tableRows === []
            ? '<p class="muted">هنوز کلاینتی از XUI دریافت نشده — اتصال پنل و worker را بررسی کنید.</p>'
            : Layout::responsiveTable(['ایمیل', 'مصرف ثبت‌شده', 'وضعیت', ''], $tableRows))
        . '<p><a href="/admin/panels">بازگشت به پنل‌ها</a></p>';
    adminPage('کلاینت‌های پنل', 'panels', Layout::card($html));
}

if ($uri === '/admin/services' && $method === 'GET') {
    requireAdmin();
    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    if (is_string($flashOk) && $flashOk !== '') {
        $flashHtml .= '<div class="alert" style="background:rgba(34,197,94,.12);color:#86efac;border:1px solid rgba(34,197,94,.25)">' . htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $rows = CustomerService::listAll();
    $tableRows = [];
    foreach ($rows as $r) {
        $traffic = customerTrafficUsage((int) $r['id']);
        $used = $traffic['total'];
        $quota = (int) ($r['quota_bytes'] ?? 0);
        $pct = $quota > 0 ? Format::percent($used, $quota) : 0;
        $clientCount = (int) ($r['client_count'] ?? 0);
        $panelCount = (int) ($r['panel_count'] ?? 0);
        $mapHint = '';
        if ($panelCount > 0 && $clientCount === 0) {
            $mapHint = ' <span class="muted" title="بعد از sync worker کلاینت‌ها خودکار ثبت می‌شوند">(در انتظار sync)</span>';
        }
        $tableRows[] = [
            htmlspecialchars($r['username'], ENT_QUOTES, 'UTF-8') . $mapHint,
            Format::bytesToGb($used) . ' / ' . Format::bytesToGb($quota),
            $pct . '٪',
            '<a class="btn btn-sm btn-primary" href="/admin/customers/' . (int) $r['id'] . '/service">تنظیم سرویس</a>'
                . ' <a class="btn btn-sm btn-ghost" href="/admin/customers/' . (int) $r['id'] . '">مدیریت</a>',
        ];
    }
    $hint = '<p class="muted form-hint">حجم، تاریخ انقضا و لینک اشتراک را از دکمهٔ <strong>تنظیم سرویس</strong> برای هر کاربر تنظیم کنید. مصرف از 3x-ui برای پنل‌های فعال خودکار sync می‌شود.</p>';
    adminPage('سرویس‌ها', 'services', $flashHtml . $hint . Layout::card(Layout::responsiveTable(['کاربر', 'مصرف', '٪', ''], $tableRows)));
}

if ($uri === '/admin/reports' && $method === 'GET') {
    requireAdmin();
    $periods = DashboardService::trafficPeriods();
    $byPanel = DashboardService::trafficByPanel();
    $panelRows = '';
    $totalPanels = 0;
    foreach ($byPanel as $p) {
        $totalPanels += $p['bytes'];
        $panelRows .= '<div class="data-card-row"><span>' . htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') . '</span><span>' . Format::bytesAuto((float) $p['bytes']) . '</span></div>';
    }
    $users = CustomerService::listAll();
    $userRows = '';
    foreach ($users as $u) {
        $used = customerTrafficUsage((int) $u['id'])['total'];
        $userRows .= '<div class="data-card-row"><span>' . htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8') . '</span><span>' . Format::bytesAuto((float) $used) . '</span></div>';
    }
    $body = Layout::card('
        <div class="data-card-row"><span>امروز</span><span>' . Format::bytesAuto((float) $periods['today']) . '</span></div>
        <div class="data-card-row"><span>این هفته</span><span>' . Format::bytesAuto((float) $periods['week']) . '</span></div>
        <div class="data-card-row"><span>این ماه</span><span>' . Format::bytesAuto((float) $periods['month']) . '</span></div>
        <div class="data-card-row"><span>کل</span><span>' . Format::bytesAuto((float) $periods['total']) . '</span></div>
    ', 'Total Traffic')
        . Layout::card($panelRows . '<div class="data-card-row"><strong>جمع پنل‌ها</strong><strong>' . Format::bytesAuto((float) $totalPanels) . '</strong></div>', 'مصرف هر XUI')
        . Layout::card($userRows, 'مصرف کاربران');
    adminPage('گزارش مصرف', 'reports', $body);
}

if ($uri === '/admin/notifications' && $method === 'GET') {
    requireAdmin();
    $items = DashboardService::notifications(80);
    $rows = [];
    foreach ($items as $n) {
        $rows[] = [
            htmlspecialchars((string) $n['customer_username'], ENT_QUOTES, 'UTF-8'),
            alertTypeLabel((string) $n['alert_type']),
            Format::jalaliOrGregorian((string) $n['sent_at']),
        ];
    }
    adminPage('اعلان‌ها', 'notifications', Layout::card(
        $rows === [] ? '<p class="muted">هنوز اعلانی ثبت نشده. هشدارها پس از sync و رسیدن به آستانه در Telegram و اینجا ثبت می‌شوند.</p>'
            : Layout::responsiveTable(['کاربر', 'رویداد', 'زمان'], $rows)
    ));
}

if (in_array($uri, ['/admin/subscriptions', '/admin/sales', '/admin/payments', '/admin/messages'], true) && $method === 'GET') {
    Response::redirect('/admin/services');
}

if ($uri === '/admin/customers' && $method === 'GET') {
    requireAdmin();
    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    if (is_string($flashOk) && $flashOk !== '') {
        $flashHtml .= '<div class="alert" style="background:rgba(34,197,94,.12);color:#86efac;border:1px solid rgba(34,197,94,.25)">' . htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $q = trim($_GET['q'] ?? '');
    $statusFilter = trim($_GET['status'] ?? '');
    $rows = CustomerService::listAll();
    $tableRows = [];
    foreach ($rows as $r) {
        if ($q !== '' && stripos($r['username'] . $r['name'], $q) === false) {
            continue;
        }
        if ($statusFilter !== '' && (string) $r['service_status'] !== $statusFilter) {
            continue;
        }
        $traffic = customerTrafficUsage((int) $r['id']);
        $used = $traffic['total'];
        $quota = (int) ($r['quota_bytes'] ?? 0);
        $pct = $quota > 0 ? Format::percent($used, $quota) . '٪' : '—';
        $ends = $r['ends_at'] ?? null;
        $expiry = $ends ? Format::jalaliOrGregorian((string) $ends) : '—';
        $tableRows[] = [
            htmlspecialchars($r['username'], ENT_QUOTES, 'UTF-8'),
            Format::bytesToGb($used) . ' / ' . Format::bytesToGb($quota),
            $pct,
            $expiry,
            serviceStatusBadge((string) $r['service_status']),
            '<a class="btn btn-sm btn-secondary" href="/admin/customers/' . (int) $r['id'] . '">مدیریت</a>',
        ];
    }
    $html = '<form class="toolbar filters" method="get" action="/admin/customers">
        <input name="q" placeholder="جستجو..." value="' . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . '">
        <select name="status"><option value="">همه وضعیت‌ها</option>
        <option value="active"' . ($statusFilter === 'active' ? ' selected' : '') . '>فعال</option>
        <option value="exhausted"' . ($statusFilter === 'exhausted' ? ' selected' : '') . '>قطع‌شده</option></select>
        <button class="btn btn-secondary" type="submit">فیلتر</button></form>
        <p class="toolbar"><a class="btn btn-primary" href="/admin/customers/new">ایجاد کاربر</a></p>'
        . Layout::responsiveTable(['کاربر', 'مصرف', '٪', 'انقضا', 'وضعیت', ''], $tableRows);
    adminPage('کاربران', 'users', $flashHtml . Layout::card($html));
}

if ($uri === '/admin/customers/new' && $method === 'GET') {
    requireAdmin();
    $form = '<form class="stack" method="post" action="/admin/customers/new">' . Csrf::field() . '
        <label>نام کاربری</label><input name="username" required autocomplete="off" placeholder="مثلاً user123">
        <label>شماره تماس</label><input name="mobile" type="tel">
        <label>توضیحات</label><textarea name="notes" rows="3"></textarea>
        <label>Telegram Chat ID</label><input name="telegram_chat_id">
        <label><input type="checkbox" name="is_active" value="1" checked> حساب فعال</label>
        <p class="muted form-hint">فقط پروفایل کاربر — بدون مرحلهٔ بعد. حجم، تاریخ انقضا و لینک اشتراک را بعداً از <a href="/admin/services">سرویس‌ها</a> تنظیم کنید.</p>
        <button class="btn btn-primary" type="submit">ایجاد کاربر</button>
    </form>';
    adminPage('مشتری جدید', 'users', Layout::card($form));
}

if ($uri === '/admin/customers/new' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    try {
        $username = trim($_POST['username'] ?? '');
        if ($username === '') {
            throw new \InvalidArgumentException('نام کاربری الزامی است.');
        }
        CustomerService::createUser([
            'name' => $username,
            'username' => $username,
            'mobile' => trim($_POST['mobile'] ?? '') ?: null,
            'notes' => trim($_POST['notes'] ?? '') ?: null,
            'telegram_chat_id' => trim($_POST['telegram_chat_id'] ?? '') ?: null,
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
            'warning1_percent' => 80,
            'warning2_percent' => 90,
        ], AuthService::adminId());
        Session::set(
            'flash_admin_ok',
            'کاربر «' . $username . '» اضافه شد. برای حجم و انقضا به منوی سرویس‌ها بروید.'
        );
        Response::redirect('/admin/customers');
    } catch (\Throwable $e) {
        adminPage('خطا', 'users', Layout::card('<div class="alert alert-error">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>'));
    }
}

if (preg_match('#^/admin/customers/(\d+)/service$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    $id = (int) $m[1];
    $customer = CustomerService::findById($id);
    if (!$customer) {
        Response::redirect('/admin/customers');
    }
    $sub = CustomerService::activeSubscription($id);
    $panels = PanelService::forCustomer($id);
    $breakdown = CustomerService::panelUsageBreakdown($id);
    $traffic = customerTrafficUsage($id);
    $used = $traffic['total'];
    $quota = $sub ? (int) $sub['quota_bytes'] : 0;
    $panelChecks = '';
    foreach ($panels as $p) {
        $checked = (int) $p['is_active'] === 1 ? 'checked' : '';
        $panelChecks .= '<label class="check-row"><input type="checkbox" name="panel_ids[]" value="' . (int) $p['id'] . '" ' . $checked . '> '
            . htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') . '</label>';
    }
    $breakRows = '';
    foreach ($breakdown as $b) {
        $t = (int) $b['upload_bytes'] + (int) $b['download_bytes'];
        $breakRows .= '<div class="data-card-row"><span>' . htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') . '</span><span>'
            . Format::bytesAuto((float) $b['upload_bytes']) . ' ↑ / ' . Format::bytesAuto((float) $b['download_bytes']) . ' ↓'
            . ' · ' . Format::bytesToGb($t) . '</span></div>';
    }
    $endsVal = $sub && $sub['ends_at'] ? Format::gregorianDateForInput((string) $sub['ends_at']) : '';
    $body = '<h3>' . htmlspecialchars($customer['username'], ENT_QUOTES, 'UTF-8') . '</h3>
        <p class="muted">مصرف سهمیه (جمع همهٔ پنل‌های فعال): <strong>' . Format::usageVolume((float) $used) . '</strong> / ' . Format::bytesToGb($quota) . '</p>'
        . ($breakRows ? Layout::card($breakRows, 'کل ترافیک اینباند هر پنل (مثل صفحه Inbounds 3x-ui)') : '')
        . '<form class="stack" method="post" action="/admin/customers/' . $id . '/service">' . Csrf::field() . '
        <label>حجم کل (GB)</label><input name="quota_gb" type="number" step="0.1" required value="' . ($quota > 0 ? Format::bytesToGbNumber($quota) : '20') . '">
        <label>هشدار در (٪)</label><input name="warning1_percent" type="number" value="' . (int) $customer['warning1_percent'] . '">
        <label>هشدار دوم (٪)</label><input name="warning2_percent" type="number" value="' . (int) $customer['warning2_percent'] . '">
        <label>تاریخ انقضا</label><input name="ends_at" type="date" value="' . $endsVal . '">
        <fieldset class="panel-pick"><legend>پنل‌های فعال برای این سرویس</legend>' . ($panelChecks ?: '<p class="muted">ابتدا از صفحه مشتری پنل XUI اضافه کنید.</p>') . '</fieldset>
        <p class="muted form-hint">پنل‌های فعال را تیک بزنید؛ مصرف همهٔ کلاینت‌های همان پنل در 3x-ui خودکار sync می‌شود.</p>
        <button class="btn btn-primary" type="submit">ذخیره سرویس</button></form>
        <p style="margin-top:1rem"><a href="/admin/customers/' . $id . '">مدیریت پنل و کلاینت</a></p>';
    adminPage('تنظیم سرویس', 'services', Layout::card($body));
}

if (preg_match('#^/admin/customers/(\d+)/service$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $id = (int) $m[1];
    $ends = trim($_POST['ends_at'] ?? '');
    CustomerService::createOrUpdateService($id, [
        'quota_gb' => (float) ($_POST['quota_gb'] ?? 0),
        'warning1_percent' => (int) ($_POST['warning1_percent'] ?? 80),
        'warning2_percent' => (int) ($_POST['warning2_percent'] ?? 90),
        'ends_at' => $ends !== '' ? $ends . ' 23:59:59' : null,
    ], AuthService::adminId());
    $panelIds = array_map('intval', $_POST['panel_ids'] ?? []);
    CustomerService::setPanelActivation($id, $panelIds);
    $sync = new TrafficSyncService(app_encryption($config), app_telegram($config));
    $sync->aggregateCustomer($id);
    Response::redirect('/admin/customers/' . $id . '/service');
}

if (preg_match('#^/admin/customers/(\d+)$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    $id = (int) $m[1];
    $customer = CustomerService::findById($id);
    if (!$customer) {
        Response::redirect('/admin/customers');
    }
    $sub = CustomerService::activeSubscription($id);
    $traffic = customerTrafficUsage($id);
    $used = $traffic['total'];
    $quota = $sub ? (int) $sub['quota_bytes'] : 0;
    $usageViewUrl = '';
    try {
        $usageViewUrl = app_base_url($config) . \App\Services\UsageLink::path($id);
    } catch (\Throwable $e) {
        error_log('JaySub usage_view_token: ' . $e->getMessage());
    }
    $panels = PanelService::forCustomer($id);

    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    if (is_string($flashOk) && $flashOk !== '') {
        $flashHtml .= '<div class="alert" style="background:rgba(34,197,94,.12);color:#86efac;border:1px solid rgba(34,197,94,.25)">' . htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') . '</div>';
    }

    $displayName = trim((string) ($customer['username'] ?? '')) !== ''
        ? (string) $customer['username']
        : (string) $customer['name'];
    $statusKey = customerDisplayStatusKey(
        $customer,
        $quota,
        $quota > 0 ? Format::percent($used, $quota) : 0.0,
    );
    $heroSub = $statusKey === 'active'
        ? 'اشتراک فعال و در حال استفاده'
        : 'وضعیت سرویس را در پایین بررسی کنید';
    $endsAt = $sub && !empty($sub['ends_at']) ? (string) $sub['ends_at'] : null;
    $quotaGbVal = $quota > 0
        ? htmlspecialchars((string) Format::bytesToGbNumber($quota), ENT_QUOTES, 'UTF-8')
        : '0';
    $subLink = trim((string) ($customer['subscription_link'] ?? ''));

    $body = Layout::adminCustomerManagePage(
        $id,
        $displayName,
        $heroSub,
        $statusKey,
        $endsAt,
        (float) $used,
        (float) $quota,
        $panels,
        $subLink,
        $usageViewUrl,
        Csrf::field(),
        $quotaGbVal,
        $flashHtml,
    );
    adminPage('مدیریت اشتراک', 'users', $body);
}

if (preg_match('#^/admin/customers/(\d+)/panels/new$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    $id = (int) $m[1];
    $form = '<form class="stack" method="post" action="/admin/customers/' . $id . '/panels/new">' . Csrf::field() . '
        <label>نام پنل</label><input name="name" required>
        <label>آدرس پنل (مثلاً https://panel.example.com)</label><input name="base_url" required>
        <p class="muted form-hint">API Token از وب‌پنل 3x-ui: Panel settings → API Tokens (نه رمز ورود ادمین).</p>
        <label>API Token</label><input name="api_token" required autocomplete="off" placeholder="توکن Bearer (بدون کلمه Bearer)">
        <button class="btn primary" type="submit">ذخیره</button></form>';
    adminPage('پنل جدید', 'users', Layout::card($form));
}

if (preg_match('#^/admin/customers/(\d+)/panels/new$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $cid = (int) $m[1];
    $panelId = PanelService::create($cid, trim($_POST['name'] ?? ''), trim($_POST['base_url'] ?? ''), $_POST['api_token'] ?? '', app_encryption($config), AuthService::adminId());
    sync_panel_traffic($config, $panelId);
    Response::redirect('/admin/customers/' . $cid);
}

if (preg_match('#^/admin/customers/(\d+)/add-quota$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $id = (int) $m[1];
    CustomerService::adjustQuota($id, (float) ($_POST['gb'] ?? 0), app_encryption($config), app_telegram($config), AuthService::adminId());
    Response::redirect('/admin/customers/' . $id);
}

if (preg_match('#^/admin/customers/(\d+)/set-quota$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $id = (int) $m[1];
    try {
        CustomerService::setQuotaCeiling(
            $id,
            (float) ($_POST['quota_gb'] ?? 0),
            app_encryption($config),
            app_telegram($config),
            AuthService::adminId()
        );
        Session::set('flash_admin_ok', 'سقف حجم ذخیره شد.');
    } catch (\Throwable $e) {
        Session::set('flash_admin', $e->getMessage());
    }
    Response::redirect('/admin/customers/' . $id);
}

if (preg_match('#^/admin/customers/(\d+)/sync$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    $id = (int) $m[1];
    $sync = new TrafficSyncService(app_encryption($config), app_telegram($config));
    $panels = PanelService::forCustomer($id);
    foreach ($panels as $p) {
        try {
            $sync->syncPanel((int) $p['id']);
        } catch (\Throwable) {
            // logged inside service
        }
    }
    $sync->aggregateCustomer($id);
    Response::redirect('/admin/customers/' . $id);
}

if (preg_match('#^/admin/panels/(\d+)/assign$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $pid = (int) $m[1];
    sync_panel_traffic($config, $pid);
    Session::set('flash_admin_ok', 'مصرف پنل از 3x-ui sync شد (همه کلاینت‌ها خودکار).');
    Response::redirect('/admin/panels/' . $pid . '/clients');
}

if ($uri === '/admin/telegram' && $method === 'GET') {
    requireAdmin();
    $tab = trim($_GET['tab'] ?? 'overview');
    if (!in_array($tab, ['overview', 'setup', 'proxy', 'activity', 'users', 'announce'], true)) {
        $tab = 'overview';
    }
    $token = trim((string) SettingsService::get('telegram_bot_token', ''));
    $tg = new TelegramService($token !== '' ? $token : null);
    $botInfo = $tab === 'overview' && $token !== '' ? $tg->getBotInfo() : ['ok' => false, 'error' => 'توکن تنظیم نشده'];
    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    if (is_string($flashOk) && $flashOk !== '') {
        $flashHtml .= '<div class="alert" style="background:rgba(34,197,94,.12);color:#86efac;border:1px solid rgba(34,197,94,.25)">' . htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $body = Layout::adminTelegramPage($tab, $flashHtml, [
        'token' => $token,
        'enabled' => SettingsService::get('telegram_notifications_enabled', '1') === '1',
        'admin_chat_id' => trim((string) SettingsService::get('telegram_admin_chat_id', '')),
        'proxy_enabled' => SettingsService::get('telegram_proxy_enabled', '0') === '1',
        'pool_mode' => SettingsService::get('telegram_pool_mode') === '1',
        'proxy_url' => trim((string) SettingsService::get('telegram_proxy_url', '')),
        'v2ray_config' => (string) SettingsService::get('telegram_v2ray_config', ''),
        'bot_info' => $botInfo,
    ], Csrf::field());
    adminPage('ربات تلگرام', 'telegram', $body);
}

if ($uri === '/admin/telegram' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $tab = trim($_GET['tab'] ?? $_POST['tab'] ?? 'overview');
    if (!in_array($tab, ['overview', 'setup', 'proxy', 'activity', 'users', 'announce'], true)) {
        $tab = 'overview';
    }
    $action = $_POST['action'] ?? 'save_setup';
    $redirect = '/admin/telegram?tab=' . rawurlencode($tab);

    if ($action === 'announce') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            echo json_encode(\App\Services\TelegramAnnouncement::dispatch(app_telegram($config)));
        } catch (InvalidArgumentException $e) {
            echo json_encode(['error'=>$e->getMessage()]);
        } catch (Throwable) {
            echo json_encode(['error'=>'ارسال متوقف شد. نتیجه را در فعالیت ربات بررسی کنید.']);
        }
        exit;
    }

    if ($action === 'telegram_invite') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            $id = (int)($_POST['customer'] ?? 0);
            if (($_POST['operation'] ?? '') === 'revoke') {
                SettingsService::set('tg_invite_'.$id, null);
                echo json_encode(['revoked'=>true]);
            } else {
                echo json_encode(['url'=>\App\Services\TelegramStart::issue($id, app_telegram($config))]);
            }
        } catch (InvalidArgumentException $e) {
            echo json_encode(['error'=>$e->getMessage()]);
        } catch (Throwable) {
            echo json_encode(['error'=>'ساخت لینک انجام نشد.']);
        }
        exit;
    }

    if ($action === 'recipient') {
        $mode = $_POST['mode'] ?? '';
        if (in_array($mode, ['on','off','chat'], true)) {
            try {
                \App\Services\TelegramAlerts::update((int)($_POST['customer'] ?? 0), $mode, trim((string)($_POST['chat'] ?? '')));
                Session::set('flash_admin_ok', $mode === 'chat' ? 'شناسه ذخیره شد. در صورت تغییر، ارسال را دوباره فعال کنید.' : 'تنظیم اعلان کاربر ذخیره شد.');
            } catch (\InvalidArgumentException $e) {
                Session::set('flash_admin', $e->getMessage());
            }
        }
        Response::redirect('/admin/telegram?'.http_build_query(['tab'=>'users','page'=>(int)($_GET['page'] ?? 1),'q'=>(string)($_GET['q'] ?? '')]));
    }

    if (in_array($action, ['pool_add','pool_delete','pool_enable','pool_disable','pool_test'], true)) {
        try {
            $nodes = TelegramPool::nodes();
            if ($action === 'pool_add') {
                $raw = (string) ($_POST['node'] ?? '');
                if (strlen($raw) > 20000) throw new RuntimeException();
                $node = TelegramPool::normalize(json_decode($raw, true, 16, JSON_THROW_ON_ERROR));
                if (in_array($node['id'], array_column($nodes,'id'), true)) {
                    Session::set('flash_admin','این کانفیگ قبلاً اضافه شده است.');
                    Response::redirect($redirect);
                }
                $nodes[] = $node;
                TelegramPool::save($nodes);

            } elseif ($action === 'pool_delete') {
                $nodes = array_values(array_filter($nodes, fn($n)=>$n['id'] !== ($_POST['id'] ?? '')));
                TelegramPool::save($nodes);

            }
            if ($action === 'pool_disable') {
                SettingsService::set('telegram_proxy_enabled','0');
                SettingsService::set('telegram_last_route',null);

            } elseif ($action !== 'pool_delete') {
                if (!$nodes) throw new RuntimeException();
                SettingsService::set('telegram_pool_mode','1');
                SettingsService::set('telegram_proxy_enabled','1');
                $info = app_telegram($config)->getBotInfo();
                Session::set($info['ok'] ? 'flash_admin_ok' : 'flash_admin',
                    $info['ok'] ? 'ارتباط با ربات برقرار شد.' : 'فهرست ذخیره شد. ' . $info['error']);
            }
        } catch (Throwable) {
            Session::set('flash_admin','کانفیگ را بررسی کنید. حداکثر ۱۰ مسیر قابل ثبت است.');
        }
        Response::redirect($redirect);
    }

    if ($action === 'test') {
        $chat = trim((string) SettingsService::get('telegram_admin_chat_id', ''));
        if ($chat === '') {
            Session::set('flash_admin', 'در تب «ستاپ ربات» Chat ID ادمین را ذخیره کنید.');
        } else {
            $token = trim((string) SettingsService::get('telegram_bot_token', ''));
            $tg = new TelegramService($token !== '' ? $token : null);
            $info = $tg->getBotInfo();
            if (!$info['ok']) {
                Session::set('flash_admin', 'اتصال API ناموفق: ' . ($info['error'] ?? ''));
            } else {
                $ok = $tg->sendMessage($chat, "✅ <b>JaySub</b>\nاتصال ربات و پروکسی (در صورت فعال) برقرار است.", true);
                Session::set(
                    $ok ? 'flash_admin_ok' : 'flash_admin',
                    $ok ? 'getMe موفق و پیام تست ارسال شد.' : 'getMe OK بود اما sendMessage ناموفق — Chat ID را بررسی کنید.'
                );
            }
        }
        Response::redirect($redirect);
    }

    if ($action === 'save_setup') {
        SettingsService::set('telegram_bot_token', trim($_POST['telegram_bot_token'] ?? ''));
        SettingsService::set('telegram_admin_chat_id', trim($_POST['telegram_admin_chat_id'] ?? ''));
        SettingsService::set(
            'telegram_notifications_enabled',
            isset($_POST['telegram_notifications_enabled']) ? '1' : '0'
        );
        Session::set('flash_admin_ok', 'ستاپ ربات ذخیره شد.');
        Response::redirect('/admin/telegram?tab=setup');
    }

    if ($action === 'save_proxy') {
        SettingsService::set('telegram_pool_mode','0');
        SettingsService::set('telegram_last_route',null);
        SettingsService::set('tg_manual_connected','0');
        SettingsService::set('telegram_proxy_enabled', isset($_POST['telegram_proxy_enabled']) ? '1' : '0');
        SettingsService::set('telegram_proxy_url', trim($_POST['telegram_proxy_url'] ?? ''));
        $v2 = trim($_POST['telegram_v2ray_config'] ?? '');
        SettingsService::set('telegram_v2ray_config', $v2 !== '' ? $v2 : null);
        Session::set('flash_admin_ok', 'تنظیمات پروکسی ذخیره شد.');
        Response::redirect('/admin/telegram?tab=proxy');
    }

    Response::redirect('/admin/telegram?tab=overview');
}

if ($uri === '/admin/backup' && $method === 'GET') {
    requireAdmin();
    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    if (is_string($flashOk) && $flashOk !== '') {
        $flashHtml .= '<div class="alert" style="background:rgba(34,197,94,.12);color:#86efac;border:1px solid rgba(34,197,94,.25)">' . htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    BackupService::applyWeeklyRetention($config);
    $tab = trim($_GET['tab'] ?? 'latest');
    if (!in_array($tab, ['latest', 'week', 'month'], true)) {
        $tab = 'latest';
    }
    $jNow = \App\Services\BackupCalendar::jalaliFromTimestamp(time());
    $jalaliYear = (int) ($_GET['jy'] ?? $jNow['jy']);
    $jalaliMonth = (int) ($_GET['jm'] ?? $jNow['jm']);
    if ($jalaliMonth < 1 || $jalaliMonth > 12) {
        $jalaliMonth = $jNow['jm'];
    }
    if ($jalaliYear < 1300 || $jalaliYear > 1500) {
        $jalaliYear = $jNow['jy'];
    }
    if ($tab === 'week') {
        $files = BackupService::listCurrentWeek($config);
        $wStart = \App\Services\BackupCalendar::weekStartSaturday(\App\Services\BackupCalendar::tehranNow());
        $wEnd = \App\Services\BackupCalendar::weekEndFriday($wStart);
        $cardTitle = 'هفته جاری (' . $wStart->format('Y/m/d') . ' – ' . $wEnd->format('Y/m/d') . ' تهران)';
    } elseif ($tab === 'month') {
        $files = BackupService::listMonthWeekly($config, $jalaliYear, $jalaliMonth);
        $cardTitle = 'ماه ' . $jalaliMonth . ' سال ' . $jalaliYear . ' — آخرین بک‌آپ هر هفته';
    } else {
        $files = BackupService::listLatestPerPanel($config);
        $cardTitle = 'آخرین بک‌آپ هر پنل';
    }
    $body = Layout::adminBackupPage($flashHtml, $tab, $files, $jalaliYear, $jalaliMonth, $cardTitle, Csrf::field());
    $backupPostUrl = '/admin/backup?tab=' . rawurlencode($tab);
    if ($tab === 'month') {
        $backupPostUrl .= '&jy=' . $jalaliYear . '&jm=' . $jalaliMonth;
    }
    $backupHeaderAction = '<form method="post" action="' . htmlspecialchars($backupPostUrl, ENT_QUOTES, 'UTF-8') . '" class="admin-top-action-form">'
        . Csrf::field()
        . '<button type="submit" class="btn btn-primary btn-sm admin-top-action-btn">بکاپ‌گیری آنی</button></form>';
    adminPage('بک‌آپ پنل‌های 3x-ui', 'backup', $body, $backupHeaderAction);
}

if ($uri === '/admin/backup' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    try {
        $encryption = new Encryption($config['security']['encryption_key']);
        $results = BackupService::backupAllActivePanels($config, $encryption);
        $ok = array_filter($results, static fn ($r) => $r['ok']);
        $fail = array_filter($results, static fn ($r) => !$r['ok']);
        if ($ok === [] && $fail !== []) {
            $first = reset($fail);
            Session::set('flash_admin', ($first['error'] ?? 'خطا') . ' (پنل: ' . ($first['panel_name'] ?? '') . ')');
        } elseif ($fail !== []) {
            Session::set(
                'flash_admin_ok',
                count($ok) . ' پنل OK، ' . count($fail) . ' خطا — جزئیات در لاگ worker.'
            );
            Session::set(
                'flash_admin',
                implode(' · ', array_map(static fn ($r) => $r['panel_name'] . ': ' . ($r['error'] ?? ''), $fail))
            );
        } else {
            $names = implode(', ', array_map(static fn ($r) => $r['panel_name'] . ' → ' . $r['filename'], $ok));
            Session::set('flash_admin_ok', 'بک‌آپ گرفته شد: ' . $names);
        }
    } catch (\Throwable $e) {
        Session::set('flash_admin', $e->getMessage());
    }
    $tab = trim($_GET['tab'] ?? $_POST['tab'] ?? 'latest');
    if (!in_array($tab, ['latest', 'week', 'month'], true)) {
        $tab = 'latest';
    }
    $redir = '/admin/backup?tab=' . rawurlencode($tab);
    if ($tab === 'month') {
        $jy = (int) ($_GET['jy'] ?? $_POST['jy'] ?? 0);
        $jm = (int) ($_GET['jm'] ?? $_POST['jm'] ?? 0);
        if ($jy > 0 && $jm > 0) {
            $redir .= '&jy=' . $jy . '&jm=' . $jm;
        }
    }
    Response::redirect($redir);
}

if ($uri === '/admin/backup/download' && $method === 'GET') {
    requireAdmin();
    $panelId = (int) ($_GET['panel'] ?? 0);
    $file = trim($_GET['file'] ?? '');
    $path = BackupService::resolveDownloadPath($config, $panelId, $file);
    if ($path === null) {
        http_response_code(404);
        echo 'فایل یافت نشد';
        return;
    }
    $mime = str_ends_with(strtolower($file), '.dump') ? 'application/octet-stream' : 'application/x-sqlite3';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    header('Content-Length: ' . (string) filesize($path));
    readfile($path);
    exit;
}

if ($uri === '/admin/servers' && $method === 'GET') {
    requireAdmin();
    $notice = (string)Session::get('server_message');
    Session::remove('server_message');
    adminPage('سرورها', 'servers', ServerPage::render(DashboardService::allPanels(), SslServerService::listAll(), Csrf::field(), false, $notice));
}

if ($uri === '/admin/servers' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $id = (int)($_POST['panel'] ?? 0);
    $enc = app_encryption($config);
    try {
        if (($_POST['action'] ?? '') === 'save') {
            $result = \App\Services\PanelHostKey::enroll($id, $_POST, $enc, $config['paths']['storage'] ?? null);
            if (!empty($result['challenge'])) Response::json($result);
        }
        ServerMonitor::check($id, $config, $enc);
        if (($_SERVER['HTTP_X_JAYSUB_CHECK'] ?? '') === '1') Response::json(['ok'=>true]);
        Session::set('server_message', 'بررسی انجام شد. نتیجه را در کارت سرور ببینید.');
    } catch (\Throwable $e) {
        if (($_SERVER['HTTP_X_JAYSUB_CHECK'] ?? '') === '1') {
            Response::json(['ok'=>false,'error'=>get_class($e) === RuntimeException::class ? $e->getMessage() : 'خطا در بررسی اتصال یا ذخیره اطلاعات'],409);
        }
        Session::set('server_message', $e instanceof \PDOException ? 'خطای ذخیره اطلاعات' : $e->getMessage());
    }
    Response::redirect(!empty($_POST['status']) ? '/admin/ssl-backup?tab=status' : '/admin/servers#server-'.$id);
}

if ($uri === '/admin/ssl-backup' && $method === 'GET') {
    requireAdmin();
    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $flashOk = Session::get('flash_admin_ok');
    Session::remove('flash_admin_ok');
    if (is_string($flashOk) && $flashOk !== '') {
        $flashHtml .= '<div class="alert" style="background:rgba(34,197,94,.12);color:#86efac;border:1px solid rgba(34,197,94,.25)">'
            . htmlspecialchars($flashOk, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $tab = trim($_GET['tab'] ?? 'files');
    if (!in_array($tab, ['files', 'servers', 'status'], true)) {
        $tab = 'files';
    }
    $openAdd = isset($_GET['add']) && (string) $_GET['add'] === '1';
    $panels = DashboardService::allPanels();
    $servers = SslServerService::listAll();
    $files = ServerMonitor::latest(SslBackupService::listFiles($config));
    $body = Layout::adminSslBackupPage($flashHtml, $tab, $panels, $servers, $files, Csrf::field(), $openAdd);
    $sslHeaderAction = '<button type="button" class="btn btn-primary btn-sm admin-top-action-btn" data-open-modal="ssl-add-server-modal">افزودن سرور جدید</button>';
    adminPage('بکاپ SSL', 'ssl_backup', $body, $sslHeaderAction);
}

if ($uri === '/admin/ssl-backup' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $encryption = app_encryption($config);
    try {
        $secret = trim((string) ($_POST['ssh_secret'] ?? ''));
        if ($secret === '') {
            throw new \InvalidArgumentException('رمز یا کلید SSH الزامی است.');
        }
        SslServerService::create(
            (int) ($_POST['vpn_panel_id'] ?? 0),
            (string) ($_POST['host'] ?? ''),
            (int) ($_POST['ssh_port'] ?? 22),
            (string) ($_POST['ssh_username'] ?? 'root'),
            (string) ($_POST['auth_type'] ?? 'password'),
            $secret,
            (string) ($_POST['cert_path'] ?? '/root/cert'),
            $encryption,
        );
        Session::set('flash_admin_ok', 'سرور ثبت شد.');
    } catch (\Throwable $e) {
        Session::set('flash_admin', $e->getMessage());
        Response::redirect('/admin/ssl-backup?add=1');
        return;
    }
    Response::redirect('/admin/ssl-backup?tab=servers');
}

if ($uri === '/admin/ssl-backup/run' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    try {
        $encryption = app_encryption($config);
        $results = SslBackupService::backupAllActive($config, $encryption);
        $ok = array_filter($results, static fn ($r) => $r['ok']);
        $fail = array_filter($results, static fn ($r) => !$r['ok']);
        if ($ok === [] && $fail !== []) {
            $first = reset($fail);
            Session::set('flash_admin', ($first['error'] ?? 'خطا') . ' (' . ($first['server_name'] ?? '') . ')');
        } elseif ($fail !== []) {
            Session::set('flash_admin_ok', count($ok) . ' سرور OK، ' . count($fail) . ' خطا');
            Session::set(
                'flash_admin',
                implode(' · ', array_map(static fn ($r) => $r['server_name'] . ': ' . ($r['error'] ?? ''), $fail))
            );
        } else {
            $names = implode(', ', array_map(static fn ($r) => $r['server_name'] . ' → ' . $r['filename'], $ok));
            Session::set('flash_admin_ok', 'بکاپ SSL: ' . $names);
        }
    } catch (\Throwable $e) {
        Session::set('flash_admin', $e->getMessage());
    }
    Response::redirect('/admin/ssl-backup');
}

if (preg_match('#^/admin/ssl-backup/(\d+)/edit$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    $sid = (int) $m[1];
    $server = SslServerService::findById($sid);
    $flashHtml = '';
    $flash = Session::get('flash_admin');
    Session::remove('flash_admin');
    if (is_string($flash) && $flash !== '') {
        $flashHtml = '<div class="alert alert-error">' . htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $panels = DashboardService::allPanels();
    $allServers = SslServerService::listAll();
    adminPage(
        'ویرایش سرور SSL',
        'ssl_backup',
        Layout::adminSslServerEditPage($server, $flashHtml, Csrf::field(), $panels, $allServers),
    );
}

if (preg_match('#^/admin/ssl-backup/(\d+)/edit$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $sid = (int) $m[1];
    $encryption = app_encryption($config);
    $secret = trim((string) ($_POST['ssh_secret'] ?? ''));
    try {
        SslServerService::update(
            $sid,
            (int) ($_POST['vpn_panel_id'] ?? 0),
            (string) ($_POST['host'] ?? ''),
            (int) ($_POST['ssh_port'] ?? 22),
            (string) ($_POST['ssh_username'] ?? 'root'),
            (string) ($_POST['auth_type'] ?? 'password'),
            $secret !== '' ? $secret : null,
            (string) ($_POST['cert_path'] ?? '/root/cert'),
            $encryption,
        );
        Session::set('flash_admin_ok', 'سرور به‌روز شد.');
    } catch (\Throwable $e) {
        Session::set('flash_admin', $e->getMessage());
    }
    Response::redirect('/admin/ssl-backup');
}

if (preg_match('#^/admin/ssl-backup/(\d+)/run$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $sid = (int) $m[1];
    try {
        $r = SslBackupService::backupServer($config, $sid, app_encryption($config));
        Session::set('flash_admin_ok', 'بکاپ: ' . $r['server_name'] . ' → ' . $r['filename']);
    } catch (\Throwable $e) {
        Session::set('flash_admin', $e->getMessage());
    }
    Response::redirect('/admin/ssl-backup');
}

if (preg_match('#^/admin/ssl-backup/(\d+)/active$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $sid = (int) $m[1];
    $active = (int) ($_POST['is_active'] ?? 0) === 1;
    SslServerService::setActive($sid, $active);
    Session::set('flash_admin_ok', $active ? 'سرور فعال شد.' : 'سرور غیرفعال شد.');
    Response::redirect('/admin/ssl-backup');
}

if ($uri === '/admin/ssl-backup/download' && $method === 'GET') {
    requireAdmin();
    $serverId = (int) ($_GET['server'] ?? 0);
    $file = trim($_GET['file'] ?? '');
    $path = SslBackupService::resolveDownloadPath($config, $serverId, $file);
    if ($path === null) {
        http_response_code(404);
        echo 'فایل یافت نشد';
        return;
    }
    $mime = str_ends_with($file, '.tar.gz') ? 'application/gzip' : 'application/zip';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    header('Content-Length: ' . (string) filesize($path));
    readfile($path);
    exit;
}

if ($uri === '/admin/migration/offline-upload' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    try {
        $architecture = trim((string) ($_POST['architecture'] ?? ''));
        $file = $_FILES['xui_archive'] ?? [];
        if (!is_array($file)) {
            throw new \RuntimeException('بسته نصب آفلاین در درخواست پیدا نشد.');
        }
        \App\Services\OfflineXuiInstaller::stageUpload($config, $architecture, $file);
        Session::set('flash_admin', 'بسته 3x-ui v3.4.2 (' . $architecture . ') آپلود و SHA-256 آن تأیید شد.');
    } catch (\Throwable $e) {
        Session::set('flash_admin', 'خطای بسته نصب آفلاین: ' . $e->getMessage());
    }
    Response::redirect('/admin/migration');
}

if ($uri === '/admin/migration/status' && $method === 'GET') {
    requireAdmin();
    $jobId = trim((string) ($_GET['job'] ?? ''));
    if ($jobId === '') {
        Response::json(['error' => 'missing job'], 400);
    }
    $job = MigrationJobStore::load($config, $jobId);
    if ($job === null) {
        Response::json(['error' => 'not found'], 404);
    }
    unset($job['target_secret_encrypted'], $job['target_key'], $job['source_revision']);
    Response::json($job);
}

if ($uri === '/admin/migration' && $method === 'GET') {
    requireAdmin();
    try {
        $sslServers = SslServerService::listAll();
        $jobId = trim((string) ($_GET['job'] ?? ''));
        if ($jobId !== '') {
            $existing = MigrationJobStore::load($config, $jobId);
            if ($existing !== null && ($existing['status'] ?? '') === 'queued') {
                app_spawn_migration_runner($config, $jobId);
            }
        }
        $body = Layout::adminMigrationPage(Csrf::field(), $sslServers, $jobId !== '' ? $jobId : null, [
            'amd64' => \App\Services\OfflineXuiInstaller::archiveExists($config, 'amd64'),
            'arm64' => \App\Services\OfflineXuiInstaller::archiveExists($config, 'arm64'),
        ]);
        adminPage('انتقال سرور', 'migration', $body);
    } catch (\Throwable $e) {
        error_log('JaySub /admin/migration: ' . $e->getMessage());
        adminPage(
            'انتقال سرور',
            'migration',
            Layout::card(
                '<div class="alert alert-error"><p>خطا در بارگذاری صفحه انتقال: '
                . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
                . '</p><p class="muted form-hint">روی سرور: <code>bash scripts/doctor</code> و لاگ PHP-FPM را ببینید.</p></div>',
            ),
        );
    }
}

if ($uri === '/admin/migration/identity' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    try {
        $target = \App\Services\MigrationSwitch::identity($_POST);
        Response::json(['ok'=>true,'ip'=>$target['ip'],'fingerprint'=>$target['fingerprint'],'token'=>$target['token']]);
    } catch (\Throwable $e) {
        Response::json(['ok'=>false,'error'=>'هویت مقصد دریافت نشد. IP، پورت و دسترسی SSH را بررسی کنید.'],422);
    }
}

if ($uri === '/admin/migration' && $method === 'POST') {
    requireAdmin();
    requireCsrf();
    $sslId = (int) ($_POST['source_ssl_server_id'] ?? 0);
    $host = trim((string) ($_POST['target_host'] ?? ''));
    $secret = (string) ($_POST['target_secret'] ?? '');
    $sslRow = $sslId > 0 ? SslServerService::findById($sslId) : null;
    $panelId = $sslRow !== null ? (int) ($sslRow['vpn_panel_id'] ?? 0) : 0;
    if ($sslId <= 0 || $panelId <= 0 || $host === '' || trim($secret) === '') {
        $msg = 'فیلدهای الزامی را پر کنید.';
        if ($sslId > 0 && $panelId <= 0) {
            $msg = 'سرور SSL انتخاب‌شده به پنل X-UI لینک نیست — از منوی بکاپ SSL ویرایش کنید.';
        }
        Session::set('flash_admin', $msg);
        Response::redirect('/admin/migration');
    }
    try {
        $identity = \App\Services\MigrationSwitch::identity($_POST);
        if (!hash_equals($identity['token'],(string)($_POST['target_approval'] ?? ''))) {
            throw new RuntimeException('تایید هویت مقصد لازم است');
        }
        $host = $identity['ip'];
    } catch (\Throwable $e) {
        Session::set('flash_admin','تایید کلید مقصد ناموفق بود. دوباره بررسی کنید.');
        Response::redirect('/admin/migration');
    }
    $jobId = bin2hex(random_bytes(16));
    $job = [
        'id' => $jobId,
        'status' => 'queued',
        'current_step' => '',
        'panel_id' => $panelId,
        'source_ssl_server_id' => $sslId,
        'target_host' => $host,
        'target_key' => $identity['key'],
        'source_revision' => \App\Services\MigrationSwitch::revision($sslRow),
        'target_port' => max(1, min(65535, (int) ($_POST['target_port'] ?? 22))),
        'target_user' => trim((string) ($_POST['target_user'] ?? 'root')),
        'target_auth_type' => ($_POST['target_auth_type'] ?? '') === 'key' ? 'key' : 'password',
        'target_secret_encrypted' => app_encryption($config)->encrypt($secret),
        'target_cert_path' => trim((string) ($_POST['target_cert_path'] ?? '/root/cert')),
        'xui_install_mode' => PanelMigrationService::normalizeInstallMode((string) ($_POST['xui_install_mode'] ?? 'online')),
        'confirm_target_overwrite' => isset($_POST['confirm_target_overwrite']) && (string) $_POST['confirm_target_overwrite'] === '1',
        'steps' => PanelMigrationService::defaultSteps(),
        'log' => [],
        'created_at' => date('c'),
        'updated_at' => date('c'),
    ];
    MigrationJobStore::save($config, $job);
    app_spawn_migration_runner($config, $jobId);

    Response::redirect('/admin/migration?job=' . rawurlencode($jobId));
}

if ($uri === '/admin/settings' && $method === 'GET') {
    requireAdmin();
    adminPage('تنظیمات', 'settings', Layout::adminSettingsPage());
}

// API JSON
if ($uri === '/api/customer/dashboard' && $method === 'GET') {
    requireCustomer();
    $cid = AuthService::customerId();
    $sub = CustomerService::activeSubscription($cid);
    if (!$sub) {
        Response::json(['error' => 'no subscription'], 404);
    }
    $traffic = customerTrafficUsage($cid);
    $total = $traffic['total'];
    Response::json([
        'upload_bytes' => $traffic['upload'],
        'download_bytes' => $traffic['download'],
        'total_bytes' => $total,
        'quota_bytes' => (int) $sub['quota_bytes'],
        'percent' => Format::percent($total, (int) $sub['quota_bytes']),
    ]);
}

if ($uri === '/admin/routing' && $method === 'GET') {
    requireAdmin();
    adminPage('مسیریابی', 'routing', Layout::adminRoutingPage(Csrf::token()));
}

if ($uri === '/admin/routing/api/panels' && $method === 'GET') {
    requireAdmin();
    Response::json([
        'ok' => true,
        'panels' => PanelRoutingService::listPanelsSummary($config),
        'swap_enabled' => \App\Services\RoutingSaveGuard::fleetSwapEnabled($config),
        'swap_panel_ids' => \App\Services\RoutingSaveGuard::fleetPanelIds($config),
    ]);
}

if (preg_match('#^/admin/routing/api/panel/(\d+)/rules$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    session_write_close();
    $pid = (int) $m[1];
    $encryption = app_encryption($config);
    $state = PanelRoutingService::fetchPanelRouting($pid, $encryption, $config);
    Response::json($state, ($state['ok'] ?? false) ? 200 : 502);
}

if (preg_match('#^/admin/routing/api/panel/(\d+)/rules$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    $pid = (int) $m[1];
    $payload = requireCsrfJson();
    $rules = $payload['rules'] ?? [];
    if (!is_array($rules)) {
        Response::json(['ok' => false, 'error' => 'rules باید آرایه باشد'], 400);
    }
    $editable = [];
    foreach ($rules as $item) {
        if (is_array($item)) {
            $editable[] = $item;
        }
    }
    $encryption = app_encryption($config);
    $result = PanelRoutingService::saveEditableRules(
        $pid,
        $editable,
        $encryption,
        $config,
        AuthService::adminId(),
    );
    Response::json($result, ($result['ok'] ?? false) ? 200 : 502);
}

if (preg_match('#^/admin/routing/api/panel/(\d+)/rules/save$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    if (!is_array($payload['draft'] ?? null) || !is_string($payload['revision'] ?? null)) {
        Response::json(['ok'=>false,'error'=>'درخواست نامعتبر'],400);
    }
    $result = PanelRoutingService::saveDraft((int)$m[1], $payload['draft'], $payload['revision'], app_encryption($config), $config, AuthService::adminId());
    Response::json($result, ($result['ok'] ?? false) ? 200 : 409);
}

if ($uri === '/admin/routing/api/selected/rules/save' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    if (!is_array($payload['draft'] ?? null) || !is_array($payload['targets'] ?? null)) {
        Response::json(['ok'=>false,'error'=>'درخواست نامعتبر'],400);
    }
    $result = PanelRoutingService::saveSelectedDraft($payload['targets'], $payload['draft'], app_encryption($config), $config, AuthService::adminId());
    Response::json($result, ($result['ok'] ?? false) ? 200 : 409);
}

if ($uri === '/admin/routing/api/bulk/swap-5-6/preview' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    session_write_close();
    $panelIds = $payload['panel_ids'] ?? [];
    if (!is_array($panelIds)) {
        Response::json(['ok' => false, 'error' => 'panel_ids باید آرایه باشد'], 400);
    }
    $preview = \App\Services\RoutingPrioritySwapService::preview(
        $panelIds,
        app_encryption($config),
        $config,
    );
    Response::json(['ok' => true] + $preview);
}

if ($uri === '/admin/routing/api/bulk/swap-5-6/apply' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    $panelIds = $payload['panel_ids'] ?? [];
    if (!is_array($panelIds)) {
        Response::json(['ok' => false, 'error' => 'panel_ids باید آرایه باشد'], 400);
    }
    try {
        $applied = \App\Services\RoutingPrioritySwapService::apply(
            $panelIds,
            app_encryption($config),
            $config,
            AuthService::adminId(),
        );
    } catch (\RuntimeException $e) {
        Response::json(['ok' => false, 'error' => $e->getMessage()], 403);
    }
    Response::json(['ok' => true] + $applied);
}

if ($uri === '/admin/routing/api/bulk/preview' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    session_write_close();
    $panelIds = $payload['panel_ids'] ?? [];
    if (!is_array($panelIds) || $panelIds === []) {
        Response::json(['ok' => false, 'error' => 'حداقل یک پنل انتخاب کنید'], 400);
    }
    $operation = (string) ($payload['operation'] ?? '');
    $encryption = app_encryption($config);
    $preview = BulkRoutingService::preview(
        $operation,
        $panelIds,
        $encryption,
        $config,
        is_array($payload['rule'] ?? null) ? $payload['rule'] : null,
        is_array($payload['match'] ?? null) ? $payload['match'] : null,
        isset($payload['direction']) ? (string) $payload['direction'] : null,
    );
    Response::json(['ok' => true] + $preview);
}

if ($uri === '/admin/routing/api/bulk/apply' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    $panelIds = $payload['panel_ids'] ?? [];
    if (!is_array($panelIds) || $panelIds === []) {
        Response::json(['ok' => false, 'error' => 'حداقل یک پنل انتخاب کنید'], 400);
    }
    $operation = (string) ($payload['operation'] ?? '');
    $encryption = app_encryption($config);
    $applied = BulkRoutingService::apply(
        $operation,
        $panelIds,
        $encryption,
        $config,
        AuthService::adminId(),
        is_array($payload['rule'] ?? null) ? $payload['rule'] : null,
        is_array($payload['match'] ?? null) ? $payload['match'] : null,
        isset($payload['direction']) ? (string) $payload['direction'] : null,
    );
    Response::json(['ok' => true] + $applied);
}

if ($uri === '/admin/outbounds' && $method === 'GET') {
    requireAdmin();
    adminPage('اوتباند', 'outbounds', Layout::adminOutboundsPage(Csrf::token()));
}

if ($uri === '/admin/outbounds/api/panels' && $method === 'GET') {
    requireAdmin();
    Response::json([
        'ok' => true,
        'panels' => PanelRoutingService::listPanelsSummary($config),
        'persist_enabled' => \App\Services\OutboundSaveGuard::isEnabled($config),
        'save_mode' => \App\Services\OutboundSaveGuard::mode($config),
        'canary_panel_id' => \App\Services\OutboundSaveGuard::canaryPanelId($config),
        'allowed_panel_ids' => \App\Services\OutboundSaveGuard::allowedPanelIds($config),
    ]);
}

if (preg_match('#^/admin/outbounds/api/panel/(\d+)/outbounds$#', $uri, $m) && $method === 'GET') {
    requireAdmin();
    session_write_close();
    $pid = (int) $m[1];
    $encryption = app_encryption($config);
    $state = PanelOutboundService::fetchPanelOutbounds($pid, $encryption, $config);
    Response::json($state, ($state['ok'] ?? false) ? 200 : 502);
}

if (preg_match('#^/admin/outbounds/api/panel/(\d+)/outbounds$#', $uri, $m) && $method === 'POST') {
    requireAdmin();
    $pid = (int) $m[1];
    $payload = requireCsrfJson();
    $outboundJson = $payload['outbound_json'] ?? null;
    if (!is_string($outboundJson) && is_string($payload['outbound'] ?? null)) {
        $outboundJson = $payload['outbound'];
    }
    try {
        $outbound = PanelOutboundService::parseOutboundJsonInput($outboundJson);
    } catch (\InvalidArgumentException $e) {
        Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
        exit;
    }
    $encryption = app_encryption($config);
    try {
        $result = PanelOutboundService::addOutbound(
            $pid,
            $outbound,
            $encryption,
            $config,
            AuthService::adminId(),
        );
    } catch (\RuntimeException $e) {
        Response::json(['ok' => false, 'error' => $e->getMessage()], 403);
    }
    Response::json($result, ($result['ok'] ?? false) ? 200 : 502);
}

if ($uri === '/admin/outbounds/api/bulk/preview' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    session_write_close();
    $sourceId = (int) ($payload['source_panel_id'] ?? 0);
    $tag = (string) ($payload['source_tag'] ?? '');
    $panelIds = $payload['panel_ids'] ?? [];
    if ($sourceId <= 0 || $tag === '' || !is_array($panelIds) || $panelIds === []) {
        Response::json(['ok' => false, 'error' => 'source_panel_id، source_tag و panel_ids الزامی است'], 400);
    }
    $encryption = app_encryption($config);
    $preview = BulkOutboundService::previewCopy($sourceId, $panelIds, $tag, $encryption, $config);
    Response::json(['ok' => true] + $preview);
}

if ($uri === '/admin/outbounds/api/bulk/apply' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    $sourceId = (int) ($payload['source_panel_id'] ?? 0);
    $tag = (string) ($payload['source_tag'] ?? '');
    $panelIds = $payload['panel_ids'] ?? [];
    if ($sourceId <= 0 || $tag === '' || !is_array($panelIds) || $panelIds === []) {
        Response::json(['ok' => false, 'error' => 'source_panel_id، source_tag و panel_ids الزامی است'], 400);
    }
    $encryption = app_encryption($config);
    try {
        $applied = BulkOutboundService::applyCopy(
            $sourceId,
            $panelIds,
            $tag,
            $encryption,
            $config,
            AuthService::adminId(),
        );
    } catch (\RuntimeException $e) {
        Response::json(['ok' => false, 'error' => $e->getMessage()], 403);
    }
    Response::json(['ok' => true] + $applied);
}

if ($uri === '/admin/outbounds/api/bulk/preview-json' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    session_write_close();
    $panelIds = $payload['panel_ids'] ?? [];
    if (!is_array($panelIds) || $panelIds === []) {
        Response::json(['ok' => false, 'error' => 'panel_ids الزامی است'], 400);
    }
    try {
        $outbound = PanelOutboundService::parseOutboundJsonInput($payload['outbound_json'] ?? null);
    } catch (\InvalidArgumentException $e) {
        Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
        exit;
    }
    $encryption = app_encryption($config);
    $preview = BulkOutboundService::previewApplyJson($panelIds, $outbound, $encryption);
    Response::json(['ok' => true] + $preview);
}

if ($uri === '/admin/outbounds/api/bulk/apply-json' && $method === 'POST') {
    requireAdmin();
    $payload = requireCsrfJson();
    $panelIds = $payload['panel_ids'] ?? [];
    if (!is_array($panelIds) || $panelIds === []) {
        Response::json(['ok' => false, 'error' => 'panel_ids الزامی است'], 400);
    }
    try {
        $outbound = PanelOutboundService::parseOutboundJsonInput($payload['outbound_json'] ?? null);
    } catch (\InvalidArgumentException $e) {
        Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
        exit;
    }
    $encryption = app_encryption($config);
    try {
        $applied = BulkOutboundService::applyJson($panelIds, $outbound, $encryption, $config, AuthService::adminId());
    } catch (\RuntimeException $e) {
        Response::json(['ok' => false, 'error' => $e->getMessage()], 403);
    }
    Response::json(['ok' => true] + $applied);
}

if ($uri === '/' && $method === 'GET') {
    if (AuthService::customerId()) {
        Response::redirect('/dashboard');
    }
    Response::html(Layout::publicHomePage());
}

http_response_code(404);
echo 'صفحه یافت نشد';
