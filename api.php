<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/mailer.php';
const SYSTEM_OWNER_EMAIL = 'rohrerz090844339@gmail.com';
const CAMPUS_NAME = 'Cebu Technological University, Daanbantayan Campus';
const CAMPUS_ADDRESS = 'Cebu Technological University, Daanbantayan Campus, Agujo, Daanbantayan, Cebu';
const RENTAL_STATIONS = [
    'CODETECH office',
    'SSG office',
    'Kalambuan Gymnatorium',
    'University Library',
    'Tmf Office',
    'Smart Room',
    'Student Lounge',
    'Canteen',
    'ROTC building',
    'Education building',
    'COTE building',
    'Administration Building',
];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors', '0');

$secureCookie = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'httponly' => true,
    'secure' => $secureCookie,
    'samesite' => 'Lax',
]);
session_start();

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function hub_time_minutes(string $value): ?int
{
    if (!preg_match('/^(\d{1,2}):([0-5]\d)\s*(AM|PM)$/i', trim($value), $matches)) {
        return null;
    }
    $hour = (int)$matches[1];
    if ($hour < 1 || $hour > 12) {
        return null;
    }
    return (($hour % 12) + (strtoupper($matches[3]) === 'PM' ? 12 : 0)) * 60 + (int)$matches[2];
}

function require_hub_open(PDO $db): void
{
    $settings = $db->query(
        'SELECT hub_open_time, hub_close_time FROM system_settings WHERE id = 1'
    )->fetch();
    $openLabel = trim((string)($settings['hub_open_time'] ?? ''));
    $closeLabel = trim((string)($settings['hub_close_time'] ?? ''));
    $openMinutes = hub_time_minutes($openLabel);
    $closeMinutes = hub_time_minutes($closeLabel);
    if ($openMinutes === null || $closeMinutes === null || $closeMinutes <= $openMinutes) {
        error_log('Rental ordering blocked: invalid Daanbantayan Campus hub hours.');
        respond(503, ['error' => 'The campus hub hours are invalid. Please contact an administrator.']);
    }

    $nowMinutes = (int)date('G') * 60 + (int)date('i');
    if ($nowMinutes < $openMinutes || $nowMinutes >= $closeMinutes) {
        respond(409, [
            'error' => 'Rental ordering is closed right now. Orders are accepted from ' .
                $openLabel . ' to ' . $closeLabel . ' Philippine Time. Please try again during hub hours.',
        ]);
    }
}

function database(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $server = getenv('CTU_DB_HOST') ?: (getenv('MYSQLHOST') ?: '127.0.0.1');
    $dbname = getenv('CTU_DB_NAME') ?: (getenv('MYSQLDATABASE') ?: 'ctu_bsit_rentals');
    $username = getenv('CTU_DB_USER') ?: (getenv('MYSQLUSER') ?: 'root');
    $password = getenv('CTU_DB_PASSWORD');
    if ($password === false) {
        $password = getenv('MYSQLPASSWORD');
    }
    $port = getenv('CTU_DB_PORT') ?: (getenv('MYSQLPORT') ?: '3306');
    if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
        error_log('Database connection failed: invalid CTU_DB_PORT.');
        respond(503, ['error' => 'Database configuration is invalid. Check CTU_DB_PORT.']);
    }

    try {
        $connection = new PDO(
            'mysql:host=' . $server . ';port=' . $port . ';dbname=' . $dbname . ';charset=utf8mb4',
            $username,
            $password === false ? '' : $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $connection->exec("SET time_zone = '+08:00'");
    } catch (PDOException $exception) {
        error_log('Database connection failed: ' . $exception->getMessage());
        respond(503, [
            'error' => 'Database connection failed. Check the CTU_DB_* variables and MySQL service.',
        ]);
    }

    return $connection;
}

function request_data(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        respond(400, ['error' => 'Request body must be valid JSON.']);
    }
    return $data;
}

function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        respond(405, ['error' => 'Method not allowed.']);
    }
}

function current_user(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user']) ? $_SESSION['user'] : null;
}

function require_user(): array
{
    $user = current_user();
    if ($user === null) {
        respond(401, ['error' => 'Please log in to continue.']);
    }
    return $user;
}

function current_admin(): ?array
{
    if (!isset($_SESSION['admin']) || !is_array($_SESSION['admin'])) {
        return null;
    }
    $sessionAdmin = $_SESSION['admin'];
    $statement = database()->prepare(
        'SELECT id, username, full_name, email FROM admin_users
         WHERE id = :id AND is_active = 1 LIMIT 1'
    );
    $statement->execute(['id' => $sessionAdmin['id'] ?? 0]);
    $admin = $statement->fetch();
    if (!$admin) {
        unset($_SESSION['admin']);
        if (isset($_SESSION['user']) && is_array($_SESSION['user']) &&
            strcasecmp((string)($_SESSION['user']['email'] ?? ''), (string)($sessionAdmin['email'] ?? '')) === 0) {
            unset($_SESSION['user']);
        }
        return null;
    }
    return [
        'id' => (int)$admin['id'],
        'username' => $admin['username'],
        'name' => $admin['full_name'],
        'email' => $admin['email'],
        'role' => 'admin',
        'isOwner' => is_system_owner($admin),
        'linkedUserId' => admin_owner_user_id(database(), $admin),
    ];
}

function is_system_owner(array $admin): bool
{
    return strcasecmp((string)($admin['email'] ?? ''), SYSTEM_OWNER_EMAIL) === 0;
}

function require_system_owner(): array
{
    $admin = require_admin();
    if (!is_system_owner($admin)) {
        respond(403, ['error' => 'Only the system owner can access Help & Marketplace.']);
    }
    return $admin;
}

function admin_owner_user_id(PDO $db, array $admin): int
{
    $stmt = $db->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
    $stmt->execute(['email' => (string)($admin['email'] ?? '')]);
    return (int)($stmt->fetchColumn() ?: 0);
}

function can_admin_manage_item(PDO $db, array $admin, $itemOwnerUserId): bool
{
    if (is_system_owner($admin)) {
        return true;
    }
    $ownerUserId = admin_owner_user_id($db, $admin);
    return $ownerUserId > 0 && $itemOwnerUserId !== null && (int)$itemOwnerUserId === $ownerUserId;
}

function require_admin(): array
{
    $admin = current_admin();
    if ($admin === null) {
        respond(403, ['error' => 'Administrator access is required.']);
    }
    $statement = database()->prepare(
        'SELECT id, username, full_name, email FROM admin_users
         WHERE id = :id AND is_active = 1 LIMIT 1'
    );
    $statement->execute(['id' => $admin['id']]);
    $fresh = $statement->fetch();
    if (!$fresh) {
        unset($_SESSION['admin']);
        respond(403, ['error' => 'Administrator account not found.']);
    }
    return [
        'id' => (int)$fresh['id'],
        'username' => $fresh['username'],
        'name' => $fresh['full_name'],
        'email' => $fresh['email'],
        'role' => 'admin',
        'isOwner' => is_system_owner($fresh),
        'linkedUserId' => admin_owner_user_id(database(), $fresh),
    ];
}

function inventory_rows(PDO $db, ?int $ownerUserId = null): array
{
    $sql = "SELECT i.id, i.name, i.category, i.category_label AS catLabel,
                i.description AS `desc`, i.specs, i.daily_rate AS dailyRate,
                i.deposit, i.stock_total AS total, i.item_condition AS `condition`,
                i.owner_user_id AS ownerUserId,
                CAST(i.stock_total AS SIGNED) - CAST(COUNT(r.id) AS SIGNED) AS available
         FROM inventory i
         LEFT JOIN rentals r ON r.inventory_id = i.id
          AND (r.status = 'active' OR
               (r.status = 'approved' AND r.start_date <= CURDATE() AND r.due_date > CURDATE()))
         WHERE i.is_active = 1";
    $params = [];
    if ($ownerUserId !== null) {
        $sql .= ' AND i.owner_user_id = :owner_user_id';
        $params['owner_user_id'] = $ownerUserId;
    }
    $sql .= ' GROUP BY i.id ORDER BY i.name';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $items = $statement->fetchAll();
    foreach ($items as &$item) {
        $item['id'] = (string)$item['id'];
        $item['dailyRate'] = (float)$item['dailyRate'];
        $item['deposit'] = (float)$item['deposit'];
        $item['total'] = (int)$item['total'];
        $item['rented'] = $item['total'] - (int)$item['available'];
        $item['specs'] = json_decode((string)$item['specs'], true) ?: [];
    }
    unset($item);
    return $items;
}

function sync_overdue_records(PDO $db): void
{
    $db->exec(
        "INSERT INTO overdue_records (rental_id, detected_at, days_overdue, status)
         SELECT id, NOW(), DATEDIFF(CURDATE(), due_date), 'open'
         FROM rentals
         WHERE status = 'active' AND due_date < CURDATE()
         ON DUPLICATE KEY UPDATE
           days_overdue = VALUES(days_overdue),
           status = 'open',
           resolved_at = NULL"
    );
}

function reject_expired_rental_requests(PDO $db): int
{
    $db->beginTransaction();
    $expiredQuery = $db->prepare(
        "SELECT id, user_id
         FROM rentals
         WHERE status = 'pending'
           AND created_at <= NOW() - INTERVAL 24 HOUR
         FOR UPDATE"
    );
    $expiredQuery->execute();
    $expiredRequests = $expiredQuery->fetchAll();

    if (!$expiredRequests) {
        $db->commit();
        return 0;
    }

    $update = $db->prepare(
        "UPDATE rentals
         SET status = 'rejected'
         WHERE id = :id AND status = 'pending'"
    );
    $notify = $db->prepare(
        'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
         VALUES (:user_id, :rental_id, :subject, :message, NULL)'
    );

    foreach ($expiredRequests as $request) {
        $rentalId = (int)$request['id'];
        $update->execute(['id' => $rentalId]);
        if ($update->rowCount() !== 1) {
            continue;
        }
        $notify->execute([
            'user_id' => (int)$request['user_id'],
            'rental_id' => $rentalId,
            'subject' => 'Rental request automatically rejected',
            'message' => 'Your rental request (LN-' . $rentalId . ') was automatically rejected because it was not approved or rejected within 24 hours.',
        ]);
    }

    $db->commit();
    return count($expiredRequests);
}

function ensure_overdue_assessment_columns(PDO $db): void
{
    $columns = [
        'assessed_amount' => 'DECIMAL(10,2) UNSIGNED NULL DEFAULT NULL',
        'assessed_by' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'assessed_at' => 'TIMESTAMP NULL DEFAULT NULL',
    ];
    foreach ($columns as $name => $definition) {
        $statement = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name'
        );
        $statement->execute(['table_name' => 'overdue_records', 'column_name' => $name]);
        if ((int)$statement->fetchColumn() === 0) {
            $db->exec('ALTER TABLE overdue_records ADD COLUMN `' . $name . '` ' . $definition);
        }
    }
}

function ensure_rental_contact_station_columns(PDO $db): void
{
    $columns = [
        'rentals' => [
            'contact_phone' => "VARCHAR(30) NOT NULL DEFAULT ''",
            'pickup_station' => 'VARCHAR(100) NULL DEFAULT NULL',
        ],
        'rental_returns' => [
            'return_station' => 'VARCHAR(100) NULL DEFAULT NULL',
        ],
    ];
    $statement = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name'
    );
    foreach ($columns as $tableName => $tableColumns) {
        foreach ($tableColumns as $name => $definition) {
            $statement->execute(['table_name' => $tableName, 'column_name' => $name]);
            if ((int)$statement->fetchColumn() === 0) {
                $db->exec('ALTER TABLE `' . $tableName . '` ADD COLUMN `' . $name . '` ' . $definition);
            }
        }
    }
}

function ensure_used_listing_contact_column(PDO $db): void
{
    $statement = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name'
    );
    $statement->execute(['table_name' => 'used_item_listings', 'column_name' => 'contact_phone']);
    if ((int)$statement->fetchColumn() === 0) {
        $db->exec("ALTER TABLE used_item_listings ADD COLUMN contact_phone VARCHAR(30) NOT NULL DEFAULT ''");
    }
}

function ensure_campus_verifications_table(PDO $db): void
{
    $db->exec(
        "CREATE TABLE IF NOT EXISTS campus_verifications (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL UNIQUE,
            student_id_photo VARCHAR(100) NULL DEFAULT NULL,
            status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
            review_note VARCHAR(500) NULL,
            reviewed_by BIGINT UNSIGNED NULL DEFAULT NULL,
            reviewed_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT campus_verifications_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT campus_verifications_admin_fk FOREIGN KEY (reviewed_by) REFERENCES admin_users(id),
            INDEX campus_verifications_status_created_idx (status, created_at)
        ) ENGINE=InnoDB"
    );
    $db->exec(
        "INSERT INTO campus_verifications (user_id, status)
         SELECT u.id, 'approved'
         FROM users u LEFT JOIN campus_verifications v ON v.user_id = u.id
         WHERE v.user_id IS NULL"
    );
}

function rental_financial_status(PDO $db, int $rentalId, float $rentalDeposit): array
{
    $payments = $db->prepare(
        "SELECT
           COALESCE(SUM(CASE WHEN payment_type = 'deposit' THEN amount ELSE 0 END), 0) AS deposits,
           COALESCE(SUM(CASE WHEN payment_type = 'refund' THEN amount ELSE 0 END), 0) AS refunds,
           COALESCE(SUM(CASE WHEN payment_type = 'fine' THEN amount ELSE 0 END), 0) AS fines
         FROM payment_records WHERE rental_id = :rental_id AND voided_at IS NULL"
    );
    $payments->execute(['rental_id' => $rentalId]);
    $paymentTotals = $payments->fetch();
    $overdue = $db->prepare(
        'SELECT COALESCE(SUM(assessed_amount), 0) FROM overdue_records WHERE rental_id = :rental_id'
    );
    $overdue->execute(['rental_id' => $rentalId]);
    $overdueAssessed = (float)$overdue->fetchColumn();
    $reportsQuery = $db->prepare(
        'SELECT assessed_cost, status FROM damage_reports WHERE rental_id = :rental_id'
    );
    $reportsQuery->execute(['rental_id' => $rentalId]);
    $reports = $reportsQuery->fetchAll();
    $allDamageAssessed = true;
    $allDamageResolved = true;
    $damageCost = 0.0;
    foreach ($reports as $report) {
        if ($report['assessed_cost'] === null) {
            $allDamageAssessed = false;
        } else {
            $damageCost += (float)$report['assessed_cost'];
        }
        if ($report['status'] !== 'resolved') {
            $allDamageResolved = false;
        }
    }

    $depositPaid = min($rentalDeposit, (float)$paymentTotals['deposits']);
    $refunds = (float)$paymentTotals['refunds'];
    $finePaid = (float)$paymentTotals['fines'];
    $expectedRefund = max(0, $depositPaid - $damageCost);
    $depositRetained = max(0, $depositPaid - $refunds);
    $damageShortfall = max(0, $damageCost - $depositRetained);
    $requiredFine = $overdueAssessed + $damageShortfall;
    $refundRemaining = max(0, $expectedRefund - $refunds);
    $fineRemaining = max(0, $requiredFine - $finePaid);
    $fineSettled = $fineRemaining <= 0.009;
    $hasDamage = count($reports) > 0;

    return [
        'hasDamage' => $hasDamage,
        'allDamageAssessed' => $allDamageAssessed,
        'damageCost' => $damageCost,
        'depositPaid' => $depositPaid,
        'expectedRefund' => $expectedRefund,
        'refundRemaining' => $refundRemaining,
        'damageResolutionReady' => !$hasDamage || ($allDamageAssessed && $fineSettled),
        'overdueAssessed' => $overdueAssessed,
        'damageShortfall' => $damageShortfall,
        'requiredFine' => $requiredFine,
        'finePaid' => $finePaid,
        'fineRemaining' => $fineRemaining,
        'fineSettled' => $fineSettled,
        'allDamageAssessed' => $allDamageAssessed,
        'damageSettled' => !$hasDamage ||
            ($allDamageAssessed && $allDamageResolved && $fineSettled),
    ];
}

function sync_damage_report_settlement(PDO $db, int $rentalId): void
{
    $rentalQuery = $db->prepare(
        'SELECT id, user_id, deposit FROM rentals WHERE id = :id LIMIT 1'
    );
    $rentalQuery->execute(['id' => $rentalId]);
    $rental = $rentalQuery->fetch();
    if (!$rental) {
        return;
    }

    $financialStatus = rental_financial_status($db, $rentalId, (float)$rental['deposit']);
    if (!$financialStatus['hasDamage']) {
        return;
    }
    if (!$financialStatus['damageResolutionReady']) {
        $db->prepare(
            "UPDATE damage_reports SET status = CASE
               WHEN assessed_cost IS NULL THEN 'reported' ELSE 'under_review' END
             WHERE rental_id = :rental_id"
        )->execute(['rental_id' => $rentalId]);
        return;
    }

    $db->prepare(
        "UPDATE damage_reports SET status = 'under_review'
         WHERE rental_id = :rental_id AND status <> 'resolved'"
    )->execute(['rental_id' => $rentalId]);
}

function rental_eligibility(PDO $db, int $userId): array
{
    $reasons = [];
    $overdue = $db->prepare(
        "SELECT COUNT(*) FROM rentals
         WHERE user_id = :user_id AND status = 'active' AND due_date < CURDATE()"
    );
    $overdue->execute(['user_id' => $userId]);
    if ((int)$overdue->fetchColumn() > 0) {
        $reasons[] = 'Return all overdue items before requesting another rental.';
    }

    $accountRentals = $db->prepare(
        'SELECT r.id, r.deposit FROM rentals r
         WHERE r.user_id = :user_id AND (
           EXISTS (SELECT 1 FROM overdue_records o WHERE o.rental_id = r.id AND o.assessed_amount IS NOT NULL) OR
           EXISTS (SELECT 1 FROM damage_reports d WHERE d.rental_id = r.id)
         )'
    );
    $accountRentals->execute(['user_id' => $userId]);
    $hasOutstandingOverdueFine = false;
    $hasUnsettledDamage = false;
    foreach ($accountRentals->fetchAll() as $rental) {
        $financialStatus = rental_financial_status($db, (int)$rental['id'], (float)$rental['deposit']);
        if (!$financialStatus['fineSettled']) {
            $hasOutstandingOverdueFine = true;
        }
        if ($financialStatus['hasDamage'] && !$financialStatus['damageSettled']) {
            $hasUnsettledDamage = true;
        }
    }
    if ($hasOutstandingOverdueFine) {
        $reasons[] = 'Pay all assessed overdue charges and damage/loss shortfalls.';
    }
    if ($hasUnsettledDamage) {
        $reasons[] = 'Wait for staff to assess damage/loss reports, settle any fines, and mark all cases Done.';
    }

    return ['eligible' => count($reasons) === 0, 'reasons' => $reasons];
}

function required_string(array $data, string $key, int $maxLength): string
{
    $value = trim((string)($data[$key] ?? ''));
    $characterCount = preg_match_all('/./us', $value);
    if ($value === '' || $characterCount === false || $characterCount > $maxLength) {
        respond(422, ['error' => 'Please provide a valid ' . str_replace('_', ' ', $key) . '.']);
    }
    return $value;
}

function valid_contact_phone(string $phone): bool
{
    $digits = preg_replace('/\D/', '', $phone);
    return preg_match('/^\+?[0-9][0-9\s().-]*$/', $phone) === 1 &&
        is_string($digits) && strlen($digits) >= 7 && strlen($digits) <= 15;
}

function ensure_password_reset_table(PDO $db): void
{
    $db->exec(
        "CREATE TABLE IF NOT EXISTS password_reset_codes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            ip_hash CHAR(64) NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL,
            verified_at DATETIME NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT password_reset_codes_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX password_reset_user_created_idx (user_id, created_at),
            INDEX password_reset_ip_created_idx (ip_hash, created_at)
        ) ENGINE=InnoDB"
    );
}

function valid_category(string $category): bool
{
    return in_array($category, ['microcontroller', 'prototyping', 'iot', 'cables', 'stationery'], true);
}

function valid_iso_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function available_units_for_period(PDO $db, int $itemId, string $startDate, string $dueDate, int $excludeRentalId = 0): int
{
    $statement = $db->prepare(
        "SELECT CAST(i.stock_total AS SIGNED) - CAST(COUNT(r.id) AS SIGNED)
         FROM inventory i
         LEFT JOIN rentals r
           ON r.inventory_id = i.id
          AND r.status IN ('approved', 'active')
          AND r.start_date < :due_date
          AND (r.status = 'active' OR r.due_date > :start_date)
          AND r.id <> :exclude_id
         WHERE i.id = :item_id AND i.is_active = 1
         GROUP BY i.id"
    );
    $statement->execute([
        'due_date' => $dueDate,
        'start_date' => $startDate,
        'exclude_id' => $excludeRentalId,
        'item_id' => $itemId,
    ]);
    $available = $statement->fetchColumn();
    return $available === false ? 0 : max(0, (int)$available);
}

$action = (string)($_GET['action'] ?? '');
$db = database();

try {
    reject_expired_rental_requests($db);

    if ($action === 'inventory' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $ownerFilter = null;
        if (($_GET['scope'] ?? '') === 'admin') {
            $admin = require_admin();
            if (!is_system_owner($admin)) {
                $ownerFilter = admin_owner_user_id($db, $admin);
            }
        }
        respond(200, ['items' => inventory_rows($db, $ownerFilter)]);
    }

    if ($action === 'availability' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        require_hub_open($db);
        $itemId = filter_var($_GET['itemId'] ?? null, FILTER_VALIDATE_INT);
        $days = filter_var($_GET['days'] ?? null, FILTER_VALIDATE_INT);
        $startDate = (string)($_GET['startDate'] ?? '');
        $settings = $db->query('SELECT max_duration_days FROM system_settings WHERE id = 1')->fetch();
        if (!$settings) {
            throw new RuntimeException('System settings row is missing.');
        }
        $maxDur = (int)$settings['max_duration_days'];
        if ($days && $days > $maxDur) {
            respond(422, ['error' => 'Rental duration of ' . $days . ' days exceeds the campus limit of ' . $maxDur . ' days. Maximum allowed is ' . $maxDur . ' days.']);
        }
        if (!$itemId || !$days || $days < 1 || !valid_iso_date($startDate)) {
            respond(422, ['error' => 'Choose a valid future start date and rental duration (1 to ' . $maxDur . ' days).']);
        }
        if ($startDate < date('Y-m-d')) {
            respond(422, ['error' => 'The selected rental start date has passed. Choose today or a future date using Philippine Time.']);
        }
        $dueDate = (new DateTimeImmutable($startDate))->modify('+' . $days . ' days')->format('Y-m-d');
        $available = available_units_for_period($db, $itemId, $startDate, $dueDate);
        respond(200, ['available' => $available, 'isAvailable' => $available > 0]);
    }

    if ($action === 'register') {
        require_method('POST');
        ensure_campus_verifications_table($db);
        $data = request_data();
        $name = required_string($data, 'name', 140);
        $studentId = required_string($data, 'studentId', 40);
        $email = filter_var(trim((string)($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $phone = required_string($data, 'phone', 30);
        $school = CAMPUS_NAME;
        $program = required_string($data, 'program', 190);
        $password = (string)($data['password'] ?? '');
        $photoData = (string)($data['campusIdPhoto'] ?? '');
        if (($data['campusConfirmed'] ?? false) !== true) {
            respond(422, ['error' => 'Confirm that you are enrolled at CTU Daanbantayan Campus and that this is your valid student ID.']);
        }
        if (($data['termsAccepted'] ?? false) !== true) {
            respond(422, ['error' => 'You must read and agree to the PALDO Terms and Conditions to create an account.']);
        }
        if ($email === false || strlen($password) < 8 || strlen($password) > 200) {
            respond(422, ['error' => 'Enter a valid email and a password of at least 8 characters.']);
        }

        if (!preg_match('/^data:image\\/(jpeg|png|webp);base64,([A-Za-z0-9+\\/=]+)$/', $photoData, $photoMatch)) {
            respond(422, ['error' => 'Upload a clear JPEG, PNG, or WebP image of your CTU Daanbantayan Campus student ID.']);
        }
        $imageBytes = base64_decode($photoMatch[2], true);
        if ($imageBytes === false || strlen($imageBytes) === 0 || strlen($imageBytes) > 4 * 1024 * 1024) {
            respond(422, ['error' => 'Student ID images must be no larger than 4 MB.']);
        }
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->buffer($imageBytes);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extensions[$mimeType])) {
            respond(422, ['error' => 'The uploaded file is not a supported image.']);
        }

        $uploadDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'private_uploads';
        if (!is_dir($uploadDirectory) &&
            !mkdir($uploadDirectory, 0700, true) && !is_dir($uploadDirectory)) {
            throw new RuntimeException('Could not create private campus ID storage.');
        }
        $photoFile = bin2hex(random_bytes(32)) . '.' . $extensions[$mimeType];
        $photoPath = $uploadDirectory . DIRECTORY_SEPARATOR . $photoFile;
        $bytesWritten = file_put_contents($photoPath, $imageBytes, LOCK_EX);
        if ($bytesWritten !== strlen($imageBytes)) {
            if (is_file($photoPath)) {
                unlink($photoPath);
            }
            throw new RuntimeException('Could not save uploaded campus ID image.');
        }

        try {
            $db->beginTransaction();
            // A rejected signup must not block the same student from applying again:
            // remove the rejected account (its verification row cascades) so the ID/email are free.
            $rejected = $db->prepare(
                "SELECT u.id, v.student_id_photo FROM users u
                 JOIN campus_verifications v ON v.user_id = u.id
                 WHERE v.status = 'rejected' AND u.role = 'student'
                   AND (LOWER(u.student_id) = LOWER(:student_id) OR LOWER(u.email) = LOWER(:email))
                 FOR UPDATE"
            );
            $rejected->execute(['student_id' => $studentId, 'email' => $email]);
            $oldPhotos = [];
            foreach ($rejected->fetchAll() as $old) {
                $db->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $old['id']]);
                $oldPhotos[] = (string)$old['student_id_photo'];
            }
            $statement = $db->prepare(
                'INSERT INTO users (student_id, full_name, email, phone, school, program, password_hash)
                 VALUES (:student_id, :full_name, :email, :phone, :school, :program, :password_hash)'
            );
            $statement->execute([
                'student_id' => $studentId,
                'full_name' => $name,
                'email' => $email,
                'phone' => $phone,
                'school' => $school,
                'program' => $program,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
            $verification = $db->prepare(
                "INSERT INTO campus_verifications (user_id, student_id_photo, status)
                 VALUES (:user_id, :photo, 'pending')"
            );
            $verification->execute([
                'user_id' => (int)$db->lastInsertId(),
                'photo' => $photoFile,
            ]);
            $db->commit();
            foreach ($oldPhotos as $oldPhoto) {
                $oldPath = $uploadDirectory . DIRECTORY_SEPARATOR . $oldPhoto;
                if (preg_match('/^[a-f0-9]{64}\\.(jpg|png|webp)$/', $oldPhoto) && is_file($oldPath)) {
                    unlink($oldPath);
                }
            }
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (is_file($photoPath)) {
                unlink($photoPath);
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                respond(409, ['error' => 'That student ID or email is already registered.']);
            }
            throw $exception;
        }
        respond(201, [
            'ok' => true,
            'status' => 'pending',
            'message' => 'Signup received. A campus administrator must verify your student ID before you can log in.',
        ]);
    }

    if ($action === 'password-reset-request') {
        require_method('POST');
        ensure_password_reset_table($db);
        unset($_SESSION['password_reset_authorized']);
        $data = request_data();
        $studentId = required_string($data, 'studentId', 40);
        $genericMessage = 'If that School ID matches an account, check its registered email for a verification code.';
        $ipAddress = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $ipHash = hash('sha256', $ipAddress !== '' ? $ipAddress : 'unknown');

        $db->exec("DELETE FROM password_reset_codes WHERE created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
        $db->beginTransaction();
        $userStatement = $db->prepare(
            'SELECT id, student_id, full_name, email FROM users
             WHERE LOWER(student_id) = LOWER(:student_id) LIMIT 1 FOR UPDATE'
        );
        $userStatement->execute(['student_id' => $studentId]);
        $user = $userStatement->fetch();
        if (!$user) {
            $db->commit();
            respond(200, ['message' => $genericMessage]);
        }

        $userCountStatement = $db->prepare(
            'SELECT COUNT(*) FROM password_reset_codes
             WHERE user_id = :user_id AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)'
        );
        $userCountStatement->execute(['user_id' => $user['id']]);
        $ipCountStatement = $db->prepare(
            'SELECT COUNT(*) FROM password_reset_codes
             WHERE ip_hash = :ip_hash AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)'
        );
        $ipCountStatement->execute(['ip_hash' => $ipHash]);
        $recentStatement = $db->prepare(
            'SELECT COUNT(*) FROM password_reset_codes
             WHERE user_id = :user_id AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)'
        );
        $recentStatement->execute(['user_id' => $user['id']]);
        if ((int)$userCountStatement->fetchColumn() >= 5 ||
            (int)$ipCountStatement->fetchColumn() >= 10 ||
            (int)$recentStatement->fetchColumn() >= 1) {
            $db->commit();
            respond(200, ['message' => $genericMessage]);
        }

        $code = (string)random_int(100000, 999999);
        $codeHash = password_hash($code, PASSWORD_DEFAULT);
        $db->prepare(
            'UPDATE password_reset_codes SET expires_at = NOW()
             WHERE user_id = :user_id AND verified_at IS NULL AND expires_at > NOW()'
        )->execute(['user_id' => $user['id']]);
        $insertStatement = $db->prepare(
            'INSERT INTO password_reset_codes (user_id, ip_hash, code_hash, expires_at)
             VALUES (:user_id, :ip_hash, :code_hash, DATE_ADD(NOW(), INTERVAL 10 MINUTE))'
        );
        $insertStatement->execute([
            'user_id' => $user['id'],
            'ip_hash' => $ipHash,
            'code_hash' => $codeHash,
        ]);
        $resetId = (int)$db->lastInsertId();
        $db->commit();

        $safeName = htmlspecialchars((string)$user['full_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $emailBody = '<!doctype html><html><body style="font-family:Arial,sans-serif;color:#172b45">' .
            '<h2>Reset your ₱aldo password</h2><p>Hello ' . $safeName . ',</p>' .
            '<p>Enter this verification code in ₱aldo to reset your password:</p>' .
            '<p style="font-size:28px;font-weight:bold;letter-spacing:6px">' . $safeCode . '</p>' .
            '<p>This code expires in 10 minutes and can only be used once. If you did not request a reset, ignore this email.</p>' .
            '</body></html>';
        if (!send_gmail((string)$user['email'], (string)$user['full_name'], 'Your ₱aldo password reset code', $emailBody)) {
            $db->prepare('UPDATE password_reset_codes SET expires_at = NOW() WHERE id = :id')
                ->execute(['id' => $resetId]);
        }

        respond(200, ['message' => $genericMessage]);
    }

    if ($action === 'password-reset-verify') {
        require_method('POST');
        ensure_password_reset_table($db);
        $data = request_data();
        $studentId = required_string($data, 'studentId', 40);
        $code = trim((string)($data['code'] ?? ''));
        if (!preg_match('/^\d{6}$/', $code)) {
            respond(422, ['error' => 'The code is invalid or has expired. Request a new code and try again.']);
        }

        $db->beginTransaction();
        $statement = $db->prepare(
            'SELECT pr.id, pr.user_id, pr.code_hash, pr.attempts
             FROM password_reset_codes pr
             INNER JOIN users u ON u.id = pr.user_id
             WHERE LOWER(u.student_id) = LOWER(:student_id)
               AND pr.expires_at > NOW() AND pr.verified_at IS NULL
             ORDER BY pr.id DESC LIMIT 1 FOR UPDATE'
        );
        $statement->execute(['student_id' => $studentId]);
        $reset = $statement->fetch();
        if (!$reset || (int)$reset['attempts'] >= 5) {
            $db->rollBack();
            respond(422, ['error' => 'The code is invalid or has expired. Request a new code and try again.']);
        }

        if (!password_verify($code, (string)$reset['code_hash'])) {
            $attempts = (int)$reset['attempts'] + 1;
            $updateStatement = $db->prepare(
                'UPDATE password_reset_codes SET attempts = :attempts,
                     expires_at = IF(:expire_attempts >= 5, NOW(), expires_at) WHERE id = :id'
            );
            $updateStatement->execute([
                'attempts' => $attempts,
                'expire_attempts' => $attempts,
                'id' => $reset['id'],
            ]);
            $db->commit();
            respond(422, ['error' => 'The code is invalid or has expired. Request a new code and try again.']);
        }

        $db->prepare('UPDATE password_reset_codes SET verified_at = NOW(), expires_at = NOW() WHERE id = :id')
            ->execute(['id' => $reset['id']]);
        $db->commit();
        session_regenerate_id(true);
        unset($_SESSION['user'], $_SESSION['admin']);
        $_SESSION['password_reset_authorized'] = [
            'user_id' => (int)$reset['user_id'],
            'reset_id' => (int)$reset['id'],
            'expires_at' => time() + 600,
        ];
        respond(200, ['message' => 'Code verified. You can now choose a new password.']);
    }

    if ($action === 'password-reset-complete') {
        require_method('POST');
        ensure_password_reset_table($db);
        $authorized = $_SESSION['password_reset_authorized'] ?? null;
        if (!is_array($authorized) || (int)($authorized['expires_at'] ?? 0) < time()) {
            unset($_SESSION['password_reset_authorized']);
            respond(401, ['error' => 'Password reset verification expired. Request a new code.']);
        }

        $data = request_data();
        $password = (string)($data['password'] ?? '');
        $confirmPassword = (string)($data['confirmPassword'] ?? '');
        if (strlen($password) < 8 || strlen($password) > 200) {
            respond(422, ['error' => 'Choose a password between 8 and 200 characters.']);
        }
        if ($password !== trim($password)) {
            respond(422, ['error' => 'The new password cannot begin or end with spaces.']);
        }
        if (!hash_equals($password, $confirmPassword)) {
            respond(422, ['error' => 'The passwords do not match.']);
        }

        $db->beginTransaction();
        $resetStatement = $db->prepare(
            'SELECT id FROM password_reset_codes
             WHERE id = :id AND user_id = :user_id AND verified_at IS NOT NULL
               AND verified_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
             LIMIT 1 FOR UPDATE'
        );
        $resetStatement->execute([
            'id' => (int)($authorized['reset_id'] ?? 0),
            'user_id' => (int)($authorized['user_id'] ?? 0),
        ]);
        $reset = $resetStatement->fetch();
        $userStatement = $db->prepare(
            'SELECT student_id, email FROM users WHERE id = :id LIMIT 1 FOR UPDATE'
        );
        $userStatement->execute(['id' => (int)($authorized['user_id'] ?? 0)]);
        $user = $userStatement->fetch();
        if (!$reset || !$user) {
            $db->rollBack();
            unset($_SESSION['password_reset_authorized']);
            respond(401, ['error' => 'Password reset verification expired. Request a new code.']);
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $db->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id')
            ->execute(['password_hash' => $passwordHash, 'id' => (int)$authorized['user_id']]);
        $db->prepare(
            'UPDATE admin_users SET password_hash = :password_hash
             WHERE LOWER(email) = LOWER(:email) OR LOWER(username) = LOWER(:student_id)'
        )->execute([
            'password_hash' => $passwordHash,
            'email' => $user['email'],
            'student_id' => $user['student_id'],
        ]);
        $db->prepare('DELETE FROM password_reset_codes WHERE user_id = :user_id')
            ->execute(['user_id' => (int)$authorized['user_id']]);
        $db->commit();

        unset($_SESSION['password_reset_authorized'], $_SESSION['user'], $_SESSION['admin']);
        session_regenerate_id(true);
        respond(200, ['message' => 'Your password has been reset. Log in using your new password.']);
    }

    if ($action === 'login') {
        require_method('POST');
        ensure_campus_verifications_table($db);
        $data = request_data();
        $identity = trim(required_string($data, 'identity', 190));
        $password = trim((string)($data['password'] ?? ''));

        $statement = $db->prepare('SELECT * FROM users WHERE LOWER(email) = LOWER(:identity) OR LOWER(student_id) = LOWER(:student_id) LIMIT 1');
        $statement->execute(['identity' => $identity, 'student_id' => $identity]);
        $user = $statement->fetch();
        if ($user && password_verify($password, $user['password_hash'])) {
            $verificationQuery = $db->prepare(
                'SELECT status, review_note FROM campus_verifications WHERE user_id = :user_id LIMIT 1'
            );
            $verificationQuery->execute(['user_id' => $user['id']]);
            $verification = $verificationQuery->fetch();
            if (!$verification || $verification['status'] !== 'approved') {
                if ($verification && $verification['status'] === 'rejected') {
                    $error = 'Your campus ID verification was not approved. Contact the CTU Daanbantayan administrator for next steps.';
                    if (!empty($verification['review_note'])) {
                        $error .= ' Review note: ' . $verification['review_note'];
                    }
                    respond(403, ['error' => $error]);
                }
                respond(403, ['error' => 'Your account is pending CTU Daanbantayan Campus ID verification. You can log in after an administrator approves it.']);
            }
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id' => (int)$user['id'],
                'student_id' => $user['student_id'],
                'name' => $user['full_name'],
                'email' => $user['email'],
                'phone' => $user['phone'],
                'school' => $user['school'],
                'program' => $user['program'],
                'role' => 'student',
            ];
            respond(200, ['user' => $_SESSION['user']]);
        }

        $adminStmt = $db->prepare(
            'SELECT * FROM admin_users
             WHERE is_active = 1 AND (LOWER(email) = LOWER(:identity) OR LOWER(username) = LOWER(:username))
             LIMIT 1'
        );
        $adminStmt->execute(['identity' => $identity, 'username' => $identity]);
        $admin = $adminStmt->fetch();
        if ($admin && password_verify($password, $admin['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin'] = [
                'id' => (int)$admin['id'],
                'username' => $admin['username'],
                'name' => $admin['full_name'],
                'email' => $admin['email'],
                'role' => 'admin',
                'isOwner' => is_system_owner($admin),
                'linkedUserId' => admin_owner_user_id($db, $admin),
            ];
            $_SESSION['user'] = [
                'id' => (int)$admin['id'],
                'student_id' => $admin['username'],
                'name' => $admin['full_name'],
                'email' => $admin['email'],
                'phone' => '',
                'school' => CAMPUS_ADDRESS,
                'program' => 'Administrator',
                'role' => 'admin',
            ];
            respond(200, ['admin' => $_SESSION['admin'], 'user' => $_SESSION['user']]);
        }

        respond(401, ['error' => 'Invalid student email/ID or password.']);
    }

    if ($action === 'admin-login') {
        require_method('POST');
        $data = request_data();
        $identity = trim(required_string($data, 'identity', 190));
        $password = trim((string)($data['password'] ?? ''));

        $statement = $db->prepare(
            'SELECT * FROM admin_users
             WHERE is_active = 1 AND (LOWER(email) = LOWER(:identity) OR LOWER(username) = LOWER(:username))
             LIMIT 1'
        );
        $statement->execute(['identity' => $identity, 'username' => $identity]);
        $admin = $statement->fetch();

        if ($admin && password_verify($password, $admin['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin'] = [
                'id' => (int)$admin['id'],
                'username' => $admin['username'],
                'name' => $admin['full_name'],
                'email' => $admin['email'],
                'role' => 'admin',
                'isOwner' => is_system_owner($admin),
                'linkedUserId' => admin_owner_user_id($db, $admin),
            ];
            respond(200, ['admin' => $_SESSION['admin']]);
        }

        respond(401, ['error' => 'Invalid administrator username/email or password.']);
    }

    if ($action === 'me' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $user = current_user();
        $admin = current_admin();
        if ($user !== null && ($user['role'] ?? '') !== 'admin') {
            $statement = $db->prepare(
                'SELECT id, student_id, full_name AS name, email, phone, school, program, role
                 FROM users WHERE id = :id LIMIT 1'
            );
            $statement->execute(['id' => $user['id']]);
            $freshUser = $statement->fetch();
            if ($freshUser) {
                $user = $freshUser;
                $_SESSION['user'] = $freshUser;
            }
        }
        respond(200, ['user' => $user, 'admin' => $admin]);
    }

    if ($action === 'admin-me' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $admin = current_admin();
        respond(200, ['admin' => $admin]);
    }

    if ($action === 'profile' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $user = require_user();
        if (($user['role'] ?? '') === 'admin') {
            respond(403, ['error' => 'Administrator profile settings are managed separately.']);
        }
        $data = request_data();
        $name = required_string($data, 'name', 140);
        $email = filter_var(trim((string)($data['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $phone = required_string($data, 'phone', 30);
        $school = CAMPUS_NAME;
        $program = required_string($data, 'program', 190);
        $password = (string)($data['password'] ?? '');
        if ($email === false) {
            respond(422, ['error' => 'Enter a valid email address.']);
        }
        if ($password !== '' && (strlen($password) < 8 || strlen($password) > 200)) {
            respond(422, ['error' => 'The new password must be at least 8 characters.']);
        }

        try {
            if ($password === '') {
                $statement = $db->prepare(
                    'UPDATE users SET full_name = :name, email = :email, phone = :phone,
                                     school = :school, program = :program
                     WHERE id = :id'
                );
                $statement->execute([
                    'name' => $name, 'email' => $email, 'phone' => $phone,
                    'school' => $school, 'program' => $program, 'id' => $user['id']
                ]);
            } else {
                $statement = $db->prepare(
                    'UPDATE users SET full_name = :name, email = :email, phone = :phone,
                                     school = :school, program = :program, password_hash = :password_hash
                     WHERE id = :id'
                );
                $statement->execute([
                    'name' => $name, 'email' => $email, 'phone' => $phone,
                    'school' => $school, 'program' => $program,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'id' => $user['id']
                ]);
            }
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                respond(409, ['error' => 'That email is already used by another account.']);
            }
            throw $exception;
        }

        $updated = $db->prepare(
            'SELECT id, student_id, full_name AS name, email, phone, school, program, role
             FROM users WHERE id = :id LIMIT 1'
        );
        $updated->execute(['id' => $user['id']]);
        $freshUser = $updated->fetch();
        $_SESSION['user'] = $freshUser;
        respond(200, ['user' => $freshUser]);
    }

    if ($action === 'logout') {
        require_method('POST');
        unset($_SESSION['user']);
        respond(200, ['ok' => true]);
    }

    if ($action === 'admin-logout') {
        require_method('POST');
        unset($_SESSION['admin']);
        respond(200, ['ok' => true]);
    }

    if ($action === 'settings') {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $settings = $db->query(
                'SELECT overdue_rate AS overdueRate, max_duration_days AS maxDuration,
                        deposit_percent AS depositPercent, hub_open_time AS hubOpenTime,
                        hub_close_time AS hubCloseTime
                 FROM system_settings WHERE id = 1'
            )->fetch();
            if (!$settings) {
                throw new RuntimeException('System settings row is missing.');
            }
            $settings['overdueRate'] = (float)$settings['overdueRate'];
            $settings['maxDuration'] = (int)$settings['maxDuration'];
            $settings['depositPercent'] = (float)$settings['depositPercent'];
            $settings['hubOpenTime'] = (string)($settings['hubOpenTime'] ?? '08:00 AM');
            $settings['hubCloseTime'] = (string)($settings['hubCloseTime'] ?? '05:00 PM');
            respond(200, ['settings' => $settings]);
        }

        if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
            $admin = require_admin();
            if (!is_system_owner($admin)) {
                respond(403, ['error' => 'Only the system owner can change System Settings.']);
            }
            $data = request_data();
            $overdueRate = filter_var($data['overdueRate'] ?? null, FILTER_VALIDATE_FLOAT);
            $maxDuration = filter_var($data['maxDuration'] ?? null, FILTER_VALIDATE_INT);
            $depositPercent = filter_var($data['depositPercent'] ?? null, FILTER_VALIDATE_FLOAT);
            $hubOpenTime = trim((string)($data['hubOpenTime'] ?? '08:00 AM'));
            if (empty($hubOpenTime)) $hubOpenTime = '08:00 AM';
            $hubCloseTime = trim((string)($data['hubCloseTime'] ?? '05:00 PM'));
            if (empty($hubCloseTime)) $hubCloseTime = '05:00 PM';
            if ($overdueRate === false || $overdueRate < 0 || $overdueRate > 99999999.99 ||
                $maxDuration === false || $maxDuration < 1 || $maxDuration > 365 ||
                $depositPercent === false || $depositPercent < 0 || $depositPercent > 100) {
                respond(422, ['error' => 'Enter an overdue rate from 0 to 99,999,999.99, a maximum duration from 1 to 365 days, and a deposit percentage from 0 to 100.']);
            }
            $update = $db->prepare(
                'UPDATE system_settings
                 SET overdue_rate = :overdue_rate, max_duration_days = :max_duration,
                     deposit_percent = :deposit_percent, hub_open_time = :hub_open_time,
                     hub_close_time = :hub_close_time, updated_by = :updated_by
                 WHERE id = 1'
            );
            $update->execute([
                'overdue_rate' => $overdueRate,
                'max_duration' => $maxDuration,
                'deposit_percent' => $depositPercent,
                'hub_open_time' => $hubOpenTime,
                'hub_close_time' => $hubCloseTime,
                'updated_by' => $admin['id'],
            ]);
            respond(200, ['ok' => true]);
        }
        header('Allow: GET, PUT');
        respond(405, ['error' => 'Method not allowed.']);
    }

    if ($action === 'rentals' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        ensure_rental_contact_station_columns($db);
        ensure_overdue_assessment_columns($db);
        sync_overdue_records($db);
        $admin = current_admin();
        if ($admin !== null) {
            $sql = 'SELECT r.id, u.full_name AS student, u.student_id AS studentId,
                        COALESCE(NULLIF(r.contact_phone, \'\'), u.phone) AS studentPhone,
                        i.name AS itemName, r.start_date AS startDate, r.due_date AS dueDate,
                        r.pickup_station AS pickupStation,
                        r.pickup_time AS pickupTime, r.return_time AS returnTime, r.picked_up_at AS pickedUpAt,
                        r.daily_rate AS dailyRate, r.deposit, r.payment_method AS paymentMethod, r.status,
                        CAST(i.stock_total AS SIGNED) - CAST((SELECT COUNT(*)
                            FROM rentals booked
                            WHERE booked.inventory_id = r.inventory_id
                              AND booked.id <> r.id
                              AND booked.status IN (\'approved\', \'active\')
                              AND booked.start_date < r.due_date
                              AND (booked.status = \'active\' OR booked.due_date > r.start_date)) AS SIGNED) AS availableAtDates,
                        rr.returned_at AS returnDate, rr.return_station AS returnStation, rr.condition_on_return AS returnCondition,
                        rr.notes AS returnNotes
                 FROM rentals r JOIN users u ON u.id = r.user_id
                 JOIN inventory i ON i.id = r.inventory_id
                 LEFT JOIN rental_returns rr ON rr.rental_id = r.id';
            $params = [];
            if (!is_system_owner($admin)) {
                $sql .= ' WHERE i.owner_user_id = :owner_user_id';
                $params['owner_user_id'] = admin_owner_user_id($db, $admin);
            }
            $sql .= ' ORDER BY r.created_at DESC, r.id DESC';
            $statement = $db->prepare($sql);
            $statement->execute($params);
            respond(200, ['rentals' => $statement->fetchAll()]);
        }
        $user = require_user();
        $statement = $db->prepare(
            'SELECT r.id, i.name AS itemName, r.start_date AS startDate, r.due_date AS dueDate,
                    r.pickup_station AS pickupStation,
                    r.pickup_time AS pickupTime, r.return_time AS returnTime, r.picked_up_at AS pickedUpAt,
                    r.daily_rate AS dailyRate, r.deposit, r.payment_method AS paymentMethod, r.status,
                    r.student_confirmed_at AS studentConfirmedAt,
                    rr.returned_at AS returnDate, rr.return_station AS returnStation, rr.condition_on_return AS returnCondition,
                    rr.notes AS returnNotes
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             LEFT JOIN rental_returns rr ON rr.rental_id = r.id
             WHERE r.user_id = :user_id ORDER BY r.created_at DESC, r.id DESC'
        );
        $statement->execute(['user_id' => $user['id']]);
        respond(200, [
            'rentals' => $statement->fetchAll(),
            'rentalEligibility' => rental_eligibility($db, (int)$user['id']),
        ]);
    }

    if ($action === 'overdue' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        sync_overdue_records($db);
        $sql = "SELECT o.id, o.rental_id AS rentalId, o.detected_at AS detectedAt,
                    o.days_overdue AS daysOverdue, o.assessed_amount AS assessedAmount,
                    o.assessed_at AS assessedAt, r.due_date AS dueDate, r.deposit,
                    COALESCE((SELECT SUM(p.amount) FROM payment_records p
                              WHERE p.rental_id = r.id AND p.payment_type = 'fine' AND p.voided_at IS NULL), 0) AS finePaid,
                    u.full_name AS student, u.student_id AS studentId, i.name AS item
             FROM overdue_records o
             JOIN rentals r ON r.id = o.rental_id
             JOIN users u ON u.id = r.user_id
             JOIN inventory i ON i.id = r.inventory_id
             WHERE ((o.status = 'open' AND r.status = 'active')
                OR (o.assessed_amount IS NOT NULL AND o.assessed_amount >
                    COALESCE((SELECT SUM(p.amount) FROM payment_records p
                              WHERE p.rental_id = r.id AND p.payment_type = 'fine' AND p.voided_at IS NULL), 0)))";
        $params = [];
        if (!is_system_owner($admin)) {
            $sql .= ' AND i.owner_user_id = :owner_user_id';
            $params['owner_user_id'] = admin_owner_user_id($db, $admin);
        }
        $sql .= ' ORDER BY o.days_overdue DESC, r.due_date';
        $statement = $db->prepare($sql);
        $statement->execute($params);
        respond(200, ['overdue' => $statement->fetchAll()]);
    }

    if ($action === 'overdue-assess' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        $data = request_data();
        $rentalId = filter_var($data['rentalId'] ?? null, FILTER_VALIDATE_INT);
        $assessedAmount = filter_var($data['assessedAmount'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!$rentalId || $assessedAmount === false || $assessedAmount < 0 ||
            $assessedAmount > 99999999.99) {
            respond(422, ['error' => 'Enter a valid non-negative overdue fine assessment.']);
        }

        $db->beginTransaction();
        $query = $db->prepare(
            'SELECT o.id, r.user_id, r.due_date, i.owner_user_id
             FROM overdue_records o
             JOIN rentals r ON r.id = o.rental_id
             JOIN inventory i ON i.id = r.inventory_id
             WHERE o.rental_id = :rental_id FOR UPDATE'
        );
        $query->execute(['rental_id' => $rentalId]);
        $record = $query->fetch();
        if (!$record) {
            $db->rollBack();
            respond(404, ['error' => 'Overdue rental record not found.']);
        }
        if (!can_admin_manage_item($db, $admin, $record['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only assess overdue charges for your own items.']);
        }
        if ((string)$record['due_date'] >= date('Y-m-d')) {
            $db->rollBack();
            respond(409, ['error' => 'An overdue charge can only be assessed after the rental due date.']);
        }

        $db->prepare(
            'UPDATE overdue_records
             SET assessed_amount = :amount, assessed_by = :admin_id, assessed_at = NOW()
             WHERE id = :id'
        )->execute([
            'amount' => $assessedAmount,
            'admin_id' => $admin['id'],
            'id' => $record['id'],
        ]);
        $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        )->execute([
            'user_id' => $record['user_id'],
            'rental_id' => $rentalId,
            'subject' => 'Overdue charge assessed',
            'message' => 'Staff assessed an overdue charge of ₱' . number_format((float)$assessedAmount, 2) .
                ' for rental LN-' . $rentalId . '. Return the item and pay any assessed balance before requesting another rental.',
            'created_by' => $admin['id'],
        ]);
        sync_damage_report_settlement($db, (int)$rentalId);
        $db->commit();
        respond(200, ['ok' => true]);
    }

    if ($action === 'damage-report-done' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        $data = request_data();
        $reportId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$reportId) {
            respond(422, ['error' => 'A valid damage/loss report is required.']);
        }

        $db->beginTransaction();
        $reportQuery = $db->prepare(
            'SELECT dr.id, dr.rental_id, r.user_id, r.deposit, i.owner_user_id
             FROM damage_reports dr
             JOIN rentals r ON r.id = dr.rental_id
             JOIN inventory i ON i.id = r.inventory_id
             WHERE dr.id = :id FOR UPDATE'
        );
        $reportQuery->execute(['id' => $reportId]);
        $report = $reportQuery->fetch();
        if (!$report) {
            $db->rollBack();
            respond(404, ['error' => 'Damage/loss report not found.']);
        }
        if (!can_admin_manage_item($db, $admin, $report['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only complete damage/loss reports for your own items.']);
        }
        $reportsLock = $db->prepare(
            'SELECT id FROM damage_reports WHERE rental_id = :rental_id FOR UPDATE'
        );
        $reportsLock->execute(['rental_id' => $report['rental_id']]);
        $reportsLock->fetchAll();
        $financialStatus = rental_financial_status(
            $db,
            (int)$report['rental_id'],
            (float)$report['deposit']
        );
        if (!$financialStatus['allDamageAssessed'] || !$financialStatus['fineSettled']) {
            $pending = [];
            if (!$financialStatus['allDamageAssessed']) {
                $pending[] = 'finish assessing every damage/loss report';
            }
            if (!$financialStatus['fineSettled']) {
                $pending[] = 'record the remaining fine payment of ₱' .
                    number_format($financialStatus['fineRemaining'], 2);
            }
            $db->rollBack();
            respond(409, [
                'error' => 'Cannot mark Done yet. Please ' . implode(' and ', $pending) . '.',
            ]);
        }

        $unresolved = $db->prepare(
            "SELECT COUNT(*) FROM damage_reports WHERE rental_id = :rental_id AND status <> 'resolved'"
        );
        $unresolved->execute(['rental_id' => $report['rental_id']]);
        if ((int)$unresolved->fetchColumn() === 0) {
            $eligibility = rental_eligibility($db, (int)$report['user_id']);
            $db->commit();
            respond(200, [
                'ok' => true,
                'alreadyDone' => true,
                'rentalEligibility' => $eligibility,
            ]);
        }
        $db->prepare(
            "UPDATE damage_reports SET status = 'resolved' WHERE rental_id = :rental_id"
        )->execute(['rental_id' => $report['rental_id']]);
        $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        )->execute([
            'user_id' => $report['user_id'],
            'rental_id' => $report['rental_id'],
            'subject' => 'Damage/loss case marked Done',
            'message' => 'Staff marked the damage/loss case for rental LN-' . $report['rental_id'] .
                ' Done after completing the assessment and settling any required fine. Any remaining deposit refund will be recorded separately when actually issued and does not keep your account on hold. You may now submit another rental request if no other account hold applies.',
            'created_by' => $admin['id'],
        ]);
        $eligibility = rental_eligibility($db, (int)$report['user_id']);
        $db->commit();
        respond(200, ['ok' => true, 'rentalEligibility' => $eligibility]);
    }

    if ($action === 'damage-reports' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $admin = current_admin();
        if ($admin !== null) {
            ensure_overdue_assessment_columns($db);
            $sql = 'SELECT dr.id, dr.rental_id AS rentalId, dr.incident_type AS type,
                        dr.description, dr.estimated_cost AS estimatedCost,
                        dr.assessed_cost AS assessedCost, dr.assessment_notes AS assessmentNotes, dr.status,
                        DATE(dr.created_at) AS date, u.full_name AS student,
                        u.student_id AS studentId, i.name AS item, r.deposit AS rentalDeposit,
                        r.status AS rentalStatus
                 FROM damage_reports dr
                 JOIN rentals r ON r.id = dr.rental_id
                 JOIN users u ON u.id = r.user_id
                 JOIN inventory i ON i.id = r.inventory_id';
            $params = [];
            if (!is_system_owner($admin)) {
                $sql .= ' WHERE i.owner_user_id = :owner_user_id';
                $params['owner_user_id'] = admin_owner_user_id($db, $admin);
            }
            $sql .= ' ORDER BY dr.created_at DESC';
            $statement = $db->prepare($sql);
            $statement->execute($params);
            $reports = $statement->fetchAll();
            $settlementByRental = [];
            foreach ($reports as &$report) {
                $rentalId = (int)$report['rentalId'];
                if (!isset($settlementByRental[$rentalId])) {
                    $settlementByRental[$rentalId] = rental_financial_status(
                        $db,
                        $rentalId,
                        (float)$report['rentalDeposit']
                    );
                }
                $financialStatus = $settlementByRental[$rentalId];
                $report['allDamageAssessed'] = $financialStatus['allDamageAssessed'];
                $report['canMarkDone'] = $financialStatus['damageResolutionReady'] &&
                    $report['status'] !== 'resolved';
                $report['refundRemaining'] = $financialStatus['refundRemaining'];
                $report['fineRemaining'] = $financialStatus['fineRemaining'];
                unset($report['rentalDeposit']);
            }
            unset($report);
            respond(200, ['reports' => $reports]);
        }
        $user = require_user();
        $statement = $db->prepare(
            'SELECT dr.id, dr.rental_id AS rentalId, dr.incident_type AS type,
                    dr.description, dr.estimated_cost AS estimatedCost,
                    dr.assessed_cost AS assessedCost, dr.assessment_notes AS assessmentNotes, dr.status,
                    DATE(dr.created_at) AS date, u.full_name AS student,
                    u.student_id AS studentId, i.name AS item
             FROM damage_reports dr
             JOIN rentals r ON r.id = dr.rental_id
             JOIN users u ON u.id = r.user_id
             JOIN inventory i ON i.id = r.inventory_id
             WHERE r.user_id = :user_id
             ORDER BY dr.created_at DESC'
        );
        $statement->execute(['user_id' => $user['id']]);
        respond(200, ['reports' => $statement->fetchAll()]);
    }

    if ($action === 'damage-reports' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = current_admin();
        $user = current_user();
        if ($admin === null && $user === null) {
            respond(401, ['error' => 'Please log in to continue.']);
        }
        $data = request_data();
        $rentalId = filter_var($data['rentalId'] ?? null, FILTER_VALIDATE_INT);
        $type = (string)($data['type'] ?? '');
        $description = required_string($data, 'description', 2000);
        $estimatedCost = null;
        if (isset($data['estimatedCost']) && $data['estimatedCost'] !== '') {
            $estimatedCost = filter_var($data['estimatedCost'], FILTER_VALIDATE_FLOAT);
        }
        if (!$rentalId || !in_array($type, ['damaged', 'lost'], true) ||
            (isset($data['estimatedCost']) && $data['estimatedCost'] !== '' &&
             ($estimatedCost === false || $estimatedCost < 0))) {
            respond(422, ['error' => 'Choose a rental and incident type, and enter a valid non-negative estimated cost if known.']);
        }
        $rentalQuery = $db->prepare(
            'SELECT r.id, r.user_id, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id'
        );
        $rentalQuery->execute(['id' => $rentalId]);
        $rental = $rentalQuery->fetch();
        if (!$rental) {
            respond(404, ['error' => 'The selected rental could not be found.']);
        }
        if ($admin !== null && !can_admin_manage_item($db, $admin, $rental['owner_user_id'])) {
            respond(403, ['error' => 'You can only log incidents for your own inventory items.']);
        }
        if ($admin === null && (int)$rental['user_id'] !== (int)$user['id']) {
            respond(403, ['error' => 'You can only report an issue for your own rental.']);
        }
        $reportedBy = $user !== null ? (int)$user['id'] : (int)$rental['user_id'];
        $db->beginTransaction();
        $rentalLock = $db->prepare('SELECT id FROM rentals WHERE id = :id FOR UPDATE');
        $rentalLock->execute(['id' => $rentalId]);
        if (!$rentalLock->fetchColumn()) {
            $db->rollBack();
            respond(404, ['error' => 'The selected rental could not be found.']);
        }
        $insert = $db->prepare(
            "INSERT INTO damage_reports (rental_id, reported_by, incident_type, description, estimated_cost)
             VALUES (:rental_id, :reported_by, :incident_type, :description, :estimated_cost)"
        );
        $insert->execute([
            'rental_id' => $rentalId,
            'reported_by' => $reportedBy,
            'incident_type' => $type,
            'description' => $description,
            'estimated_cost' => $estimatedCost,
        ]);
        $reportId = (int)$db->lastInsertId();
        $notification = $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        );
        $notification->execute([
            'user_id' => $rental['user_id'],
            'rental_id' => $rentalId,
            'subject' => 'Damage/loss report received',
            'message' => 'Your ' . $type . ' report for rental LN-' . $rentalId .
                ' was received and is awaiting staff assessment. No fine or deposit deduction has been made. ' .
                'You will receive another notification when staff records the assessment.',
            'created_by' => $admin !== null ? $admin['id'] : null,
        ]);
        $db->commit();
        respond(201, ['id' => (string)$reportId]);
    }

    if ($action === 'damage-report-assess' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        $data = request_data();
        $reportId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $assessedCost = filter_var($data['assessedCost'] ?? null, FILTER_VALIDATE_FLOAT);
        $notes = required_string($data, 'notes', 500);
        if (!$reportId || $assessedCost === false || $assessedCost < 0 || $assessedCost > 99999999.99) {
            respond(422, ['error' => 'Enter a valid non-negative repair or replacement cost and assessment note.']);
        }
        $db->beginTransaction();
        $reportQuery = $db->prepare(
            'SELECT dr.id, dr.rental_id, dr.incident_type, r.user_id, i.name AS item_name, i.owner_user_id
             FROM damage_reports dr JOIN rentals r ON r.id = dr.rental_id
             JOIN inventory i ON i.id = r.inventory_id
             WHERE dr.id = :id FOR UPDATE'
        );
        $reportQuery->execute(['id' => $reportId]);
        $report = $reportQuery->fetch();
        if (!$report) {
            $db->rollBack();
            respond(404, ['error' => 'Damage report not found.']);
        }
        if (!can_admin_manage_item($db, $admin, $report['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only assess damage reports for your own items.']);
        }
        $update = $db->prepare(
            "UPDATE damage_reports SET assessed_cost = :cost, assessment_notes = :notes,
             assessed_by = :admin_id, assessed_at = NOW(), status = 'under_review' WHERE id = :id"
        );
        $update->execute([
            'cost' => $assessedCost,
            'notes' => $notes,
            'admin_id' => $admin['id'],
            'id' => $reportId,
        ]);
        $notify = $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        );
        $notify->execute([
            'user_id' => $report['user_id'],
            'rental_id' => $report['rental_id'],
            'subject' => 'Damage/loss assessment updated',
            'message' => 'Staff assessed your ' . $report['incident_type'] . ' report for ' .
                $report['item_name'] . ' at ₱' . number_format((float)$assessedCost, 2) .
                '. This assessment is not collected automatically. Staff will record the remaining deposit refund, if any, and record a paid fine for any amount above the deposit. After settlement, staff must mark the case Done before your rental hold clears. Assessment: ' . $notes,
            'created_by' => $admin['id'],
        ]);
        sync_damage_report_settlement($db, (int)$report['rental_id']);
        $db->commit();
        respond(200, ['ok' => true]);
    }

    if ($action === 'users' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        require_admin();
        ensure_campus_verifications_table($db);
        $statement = $db->query(
            "SELECT u.id, u.student_id AS studentId, u.full_name AS name, u.school, u.program, u.email,
                    COUNT(CASE WHEN r.status = 'active' THEN 1 END) AS activeRentals
             FROM users u LEFT JOIN rentals r ON r.user_id = u.id
             LEFT JOIN campus_verifications cv ON cv.user_id = u.id
             WHERE u.role = 'student' AND (cv.status IS NULL OR cv.status <> 'rejected')
             GROUP BY u.id ORDER BY u.full_name"
        );
        respond(200, ['users' => $statement->fetchAll()]);
    }

    if ($action === 'admin-users' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        require_admin();
        ensure_campus_verifications_table($db);
        $statement = $db->query(
            "SELECT u.id, u.student_id AS studentId, u.full_name AS name, u.email,
                    u.role, u.school, u.program,
                    LOWER(u.email) = LOWER('" . SYSTEM_OWNER_EMAIL . "') AS isOwner,
                    COUNT(CASE WHEN r.status = 'active' THEN 1 END) AS activeRentals
             FROM users u LEFT JOIN rentals r ON r.user_id = u.id
             LEFT JOIN campus_verifications cv ON cv.user_id = u.id
             WHERE cv.status IS NULL OR cv.status <> 'rejected'
             GROUP BY u.id ORDER BY u.full_name"
        );
        respond(200, ['users' => $statement->fetchAll()]);
    }

    if ($action === 'admin-role' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        $data = request_data();
        $userId = filter_var($data['userId'] ?? null, FILTER_VALIDATE_INT);
        $role = (string)($data['role'] ?? '');
        if (!$userId || !in_array($role, ['student', 'admin'], true)) {
            respond(422, ['error' => 'Choose a valid account and role.']);
        }
        $db->beginTransaction();
        $target = $db->prepare(
            'SELECT id, student_id AS username, full_name AS name, email, password_hash AS passwordHash, role
             FROM users WHERE id = :id FOR UPDATE'
        );
        $target->execute(['id' => $userId]);
        $targetUser = $target->fetch();
        if (!$targetUser) {
            $db->rollBack();
            respond(404, ['error' => 'Account not found.']);
        }
        if ($role === 'student') {
            if ($targetUser['role'] === 'admin') {
                if (!is_system_owner($admin)) {
                    $db->rollBack();
                    respond(403, ['error' => 'Only the system owner can revoke administrator access.']);
                }
                if (strcasecmp($targetUser['email'], SYSTEM_OWNER_EMAIL) === 0) {
                    $db->rollBack();
                    respond(409, ['error' => 'The system owner account cannot be demoted.']);
                }
                $demote = $db->prepare("UPDATE users SET role = 'student' WHERE id = :id");
                $demote->execute(['id' => $userId]);
                $removeAdmin = $db->prepare(
                    'UPDATE admin_users SET is_active = 0 WHERE LOWER(email) = LOWER(:email)'
                );
                $removeAdmin->execute(['email' => $targetUser['email']]);
                $db->prepare(
                    "UPDATE rental_provider_applications SET status = 'rejected', review_note = :note
                     WHERE user_id = :id AND status = 'approved'"
                )->execute(['note' => 'Your rental provider account has been revoked.', 'id' => $userId]);
                $db->commit();
                respond(200, ['ok' => true, 'role' => 'student']);
            }
            $db->commit();
            respond(200, ['ok' => true]);
        }
        if (!is_system_owner($admin)) {
            $db->rollBack();
            respond(403, ['error' => 'Only the system owner can grant or revoke administrator access.']);
        }
        if ($targetUser['role'] === 'admin') {
            $db->commit();
            respond(200, ['ok' => true]);
        }
        $existingAdmin = $db->prepare(
            'SELECT id, username, email, is_active FROM admin_users
             WHERE LOWER(email) = LOWER(:email) OR LOWER(username) = LOWER(:username) LIMIT 1'
        );
        $existingAdmin->execute([
            'email' => $targetUser['email'],
            'username' => $targetUser['username'],
        ]);
        $existing = $existingAdmin->fetch();
        if ($existing && (strcasecmp($existing['email'], $targetUser['email']) !== 0 ||
            strcasecmp($existing['username'], $targetUser['username']) !== 0)) {
            $db->rollBack();
            respond(409, ['error' => 'This student email or ID conflicts with another administrator account.']);
        }
        if ($existing && !(int)$existing['is_active']) {
            $activateAdmin = $db->prepare(
                'UPDATE admin_users SET is_active = 1, full_name = :name, password_hash = :password_hash
                 WHERE id = :id'
            );
            $activateAdmin->execute([
                'name' => $targetUser['name'],
                'password_hash' => $targetUser['passwordHash'],
                'id' => $existing['id'],
            ]);
        } elseif (!$existing) {
            $createAdmin = $db->prepare(
                'INSERT INTO admin_users (username, full_name, email, password_hash)
                 VALUES (:username, :name, :email, :password_hash)'
            );
            $createAdmin->execute([
                'username' => $targetUser['username'],
                'name' => $targetUser['name'],
                'email' => $targetUser['email'],
                'password_hash' => $targetUser['passwordHash'],
            ]);
        }
        $promote = $db->prepare("UPDATE users SET role = 'admin' WHERE id = :id");
        $promote->execute(['id' => $userId]);
        $db->commit();
        respond(200, ['ok' => true]);
    }

    if ($action === 'suppliers' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        require_admin();
        $statement = $db->query(
            "SELECT id, name, contact_name AS contact, email, supplied_items AS items,
                    rating, status FROM suppliers ORDER BY name"
        );
        respond(200, ['suppliers' => $statement->fetchAll()]);
    }

    if ($action === 'suppliers' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        $data = request_data();
        $name = required_string($data, 'name', 190);
        $contact = required_string($data, 'contact', 140);
        $email = trim((string)($data['email'] ?? ''));
        $items = trim((string)($data['items'] ?? ''));
        $rating = isset($data['rating']) && $data['rating'] !== ''
            ? filter_var($data['rating'], FILTER_VALIDATE_INT)
            : null;
        if (strlen($email) > 190 || ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) ||
            strlen($items) > 500 || ($rating !== null && ($rating === false || $rating < 1 || $rating > 5))) {
            respond(422, ['error' => 'Enter a valid supplier email, supplied items, and a rating from 1 to 5.']);
        }
        $insert = $db->prepare(
            "INSERT INTO suppliers (name, contact_name, email, supplied_items, rating, created_by)
             VALUES (:name, :contact, :email, :items, :rating, :created_by)"
        );
        $insert->execute([
            'name' => $name,
            'contact' => $contact,
            'email' => $email === '' ? null : $email,
            'items' => $items,
            'rating' => $rating,
            'created_by' => $admin['id'],
        ]);
        respond(201, ['id' => (string)$db->lastInsertId()]);
    }

    if ($action === 'support' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $admin = current_admin();
        if ($admin !== null) {
            if (!is_system_owner($admin)) {
                respond(200, ['tickets' => []]);
            }
            $statement = $db->query(
                'SELECT t.id, t.user_id AS userId, t.subject, t.message, t.status,
                        t.admin_reply AS adminReply, t.created_at AS createdAt,
                        u.full_name AS student, u.student_id AS studentId
                 FROM support_tickets t JOIN users u ON u.id = t.user_id
                 ORDER BY t.created_at DESC'
            );
            respond(200, ['tickets' => $statement->fetchAll()]);
        }
        $user = require_user();
        $statement = $db->prepare(
            'SELECT id, subject, message, status, admin_reply AS adminReply,
                    created_at AS createdAt
             FROM support_tickets WHERE user_id = :user_id ORDER BY created_at DESC'
        );
        $statement->execute(['user_id' => $user['id']]);
        respond(200, ['tickets' => $statement->fetchAll()]);
    }

    if ($action === 'support' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $user = require_user();
        $data = request_data();
        $subject = required_string($data, 'subject', 190);
        $message = required_string($data, 'message', 4000);
        $insert = $db->prepare(
            'INSERT INTO support_tickets (user_id, subject, message)
             VALUES (:user_id, :subject, :message)'
        );
        $insert->execute(['user_id' => $user['id'], 'subject' => $subject, 'message' => $message]);
        respond(201, ['id' => (string)$db->lastInsertId()]);
    }

    if ($action === 'chat-messages' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $as = (string)($_GET['as'] ?? '');
        $admin = $as === 'student' ? null : current_admin();
        if ($admin !== null) {
            if (!is_system_owner($admin)) {
                respond(403, ['error' => 'Only the system owner can access Help & Marketplace.']);
            }
            $threadsStmt = $db->query(
                'SELECT u.id AS userId, u.full_name AS studentName, u.student_id AS studentId,
                        m.message AS lastMessage, m.sender_role AS lastSender, m.created_at AS lastAt
                 FROM support_messages m
                 JOIN users u ON u.id = m.user_id
                 JOIN (
                   SELECT user_id, MAX(id) AS max_id FROM support_messages GROUP BY user_id
                 ) latest ON latest.max_id = m.id
                 ORDER BY m.created_at DESC, m.id DESC'
            );
            $threads = $threadsStmt->fetchAll();
            $targetUserId = filter_var($_GET['userId'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetUserId && !empty($threads)) {
                $targetUserId = (int)$threads[0]['userId'];
            }
            $messages = [];
            if ($targetUserId) {
                $msgStmt = $db->prepare(
                    'SELECT id, user_id AS userId, sender_role AS senderRole, sender_name AS senderName,
                            message, DATE_FORMAT(created_at, "%b %d, %h:%i %p") AS createdAt
                     FROM support_messages WHERE user_id = :user_id ORDER BY id ASC'
                );
                $msgStmt->execute(['user_id' => $targetUserId]);
                $messages = $msgStmt->fetchAll();
            }
            respond(200, ['threads' => $threads, 'activeUserId' => $targetUserId ?: null, 'messages' => $messages]);
        }
        $user = require_user();
        $timedOut = false;
        $lastStudentStmt = $db->prepare(
            "SELECT id, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS mins_ago
             FROM support_messages
             WHERE user_id = :user_id AND sender_role = 'student'
             ORDER BY id DESC LIMIT 1"
        );
        $lastStudentStmt->execute(['user_id' => $user['id']]);
        $lastStudent = $lastStudentStmt->fetch();
        if ($lastStudent && (int)$lastStudent['mins_ago'] >= 30) {
            $adminAfterStmt = $db->prepare(
                "SELECT COUNT(*) FROM support_messages
                 WHERE user_id = :user_id AND sender_role = 'admin' AND id > :last_id"
            );
            $adminAfterStmt->execute(['user_id' => $user['id'], 'last_id' => $lastStudent['id']]);
            if ((int)$adminAfterStmt->fetchColumn() === 0) {
                $db->prepare('DELETE FROM support_messages WHERE user_id = :user_id')->execute(['user_id' => $user['id']]);
                $db->prepare(
                    "INSERT INTO support_messages (user_id, sender_role, sender_name, message)
                     VALUES (:user_id, 'admin', '₱aldo Support', :message)"
                )->execute([
                    'user_id' => $user['id'],
                    'message' => 'There is no active agent right now. Please try again. Welcome to ₱aldo! Please wait for an agent to assess your problem.',
                ]);
                $timedOut = true;
            }
        }
        $msgStmt = $db->prepare(
            'SELECT id, user_id AS userId, sender_role AS senderRole, sender_name AS senderName,
                    message, DATE_FORMAT(created_at, "%b %d, %h:%i %p") AS createdAt
             FROM support_messages WHERE user_id = :user_id ORDER BY id ASC'
        );
        $msgStmt->execute(['user_id' => $user['id']]);
        respond(200, ['messages' => $msgStmt->fetchAll(), 'timedOut' => $timedOut]);
    }

    if ($action === 'chat-messages' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $data = request_data();
        $as = (string)($data['as'] ?? '');
        $admin = $as === 'student' ? null : current_admin();
        $message = required_string($data, 'message', 2000);
        if ($admin !== null) {
            if (!is_system_owner($admin)) {
                respond(403, ['error' => 'Only the system owner can access Help & Marketplace.']);
            }
            $targetUserId = filter_var($data['userId'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetUserId) {
                respond(422, ['error' => 'Select a student conversation first.']);
            }
            $ins = $db->prepare(
                "INSERT INTO support_messages (user_id, sender_role, sender_name, message)
                 VALUES (:user_id, 'admin', :sender_name, :message)"
            );
            $ins->execute([
                'user_id' => $targetUserId,
                'sender_name' => $admin['name'] ?: 'Administrator',
                'message' => $message,
            ]);
            respond(201, ['id' => (string)$db->lastInsertId()]);
        }
        $user = require_user();
        $countStmt = $db->prepare('SELECT COUNT(*) FROM support_messages WHERE user_id = :user_id');
        $countStmt->execute(['user_id' => $user['id']]);
        $isFirstMessage = ((int)$countStmt->fetchColumn() === 0);
        if ($isFirstMessage) {
            $db->prepare(
                "INSERT INTO support_messages (user_id, sender_role, sender_name, message)
                 VALUES (:user_id, 'admin', '₱aldo Virtual Agent', :message)"
            )->execute([
                'user_id' => $user['id'],
                'message' => "Hi, I'm the ₱aldo Virtual Agent. By using chat, you agree to ₱aldo recording and using it for support and rental assistance. Please wait for an agent to assess your problem.",
            ]);
        }
        $ins = $db->prepare(
            "INSERT INTO support_messages (user_id, sender_role, sender_name, message)
             VALUES (:user_id, 'student', :sender_name, :message)"
        );
        $ins->execute([
            'user_id' => $user['id'],
            'sender_name' => $user['name'] ?: 'Student',
            'message' => $message,
        ]);
        respond(201, ['id' => (string)$db->lastInsertId()]);
    }

    if ($action === 'chat-messages' && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
        require_method('DELETE');
        $data = request_data();
        $as = (string)($_GET['as'] ?? ($data['as'] ?? ''));
        $admin = $as === 'student' ? null : current_admin();
        if ($admin !== null) {
            if (!is_system_owner($admin)) {
                respond(403, ['error' => 'Only the system owner can access Help & Marketplace.']);
            }
            $targetUserId = filter_var($data['userId'] ?? ($_GET['userId'] ?? null), FILTER_VALIDATE_INT);
            if (!$targetUserId) {
                respond(422, ['error' => 'Select a student chat to delete.']);
            }
            $db->prepare('DELETE FROM support_messages WHERE user_id = :user_id')->execute(['user_id' => $targetUserId]);
            respond(200, ['ok' => true]);
        }
        $user = require_user();
        $db->prepare('DELETE FROM support_messages WHERE user_id = :user_id')->execute(['user_id' => $user['id']]);
        respond(200, ['ok' => true]);
    }

    if ($action === 'chat-feedback' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        require_system_owner();
        $rows = $db->query(
            'SELECT f.id, f.user_id AS userId, f.rating, f.resolved, f.ease, f.remarks,
                    DATE_FORMAT(f.created_at, "%b %d, %Y %h:%i %p") AS createdAt,
                    u.full_name AS studentName, u.student_id AS studentId
             FROM chat_feedback f
             JOIN users u ON u.id = f.user_id
             ORDER BY f.id DESC LIMIT 50'
        )->fetchAll();
        respond(200, ['feedback' => $rows]);
    }

    if ($action === 'chat-feedback' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $user = require_user();
        $data = request_data();
        $rating = filter_var($data['rating'] ?? null, FILTER_VALIDATE_INT);
        $ease = isset($data['ease']) && $data['ease'] !== '' && $data['ease'] !== null
            ? filter_var($data['ease'], FILTER_VALIDATE_INT) : null;
        $resolved = trim((string)($data['resolved'] ?? ''));
        $remarks = trim((string)($data['remarks'] ?? ''));
        if (!$rating || $rating < 1 || $rating > 5 || strlen($resolved) > 60 || strlen($remarks) > 1000) {
            respond(422, ['error' => 'Select a service rating from 1 to 5.']);
        }
        $stmt = $db->prepare(
            'INSERT INTO chat_feedback (user_id, rating, resolved, ease, remarks)
             VALUES (:user_id, :rating, :resolved, :ease, :remarks)'
        );
        $stmt->execute([
            'user_id' => $user['id'],
            'rating' => $rating,
            'resolved' => $resolved,
            'ease' => $ease,
            'remarks' => $remarks === '' ? null : $remarks,
        ]);
        respond(201, ['id' => (string)$db->lastInsertId()]);
    }

    if ($action === 'chat-feedback' && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
        require_method('DELETE');
        require_system_owner();
        $data = request_data();
        $fid = filter_var($data['id'] ?? ($_GET['id'] ?? null), FILTER_VALIDATE_INT);
        if (!$fid) {
            respond(422, ['error' => 'A valid feedback ID is required.']);
        }
        $db->prepare('DELETE FROM chat_feedback WHERE id = :id')->execute(['id' => $fid]);
        respond(200, ['ok' => true]);
    }

    if ($action === 'support-ticket' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_system_owner();
        $data = request_data();
        $ticketId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $reply = trim((string)($data['reply'] ?? ''));
        $status = (string)($data['status'] ?? 'in_progress');
        if (!$ticketId || !in_array($status, ['open', 'pending', 'in_progress', 'resolved', 'closed'], true) || strlen($reply) > 4000) {
            respond(422, ['error' => 'Choose a valid ticket and status.']);
        }
        $db->beginTransaction();
        $ticketQuery = $db->prepare('SELECT id, user_id, admin_reply FROM support_tickets WHERE id = :id FOR UPDATE');
        $ticketQuery->execute(['id' => $ticketId]);
        $ticket = $ticketQuery->fetch();
        if (!$ticket) {
            $db->rollBack();
            respond(404, ['error' => 'Support request not found.']);
        }
        $finalReply = $reply !== '' ? $reply : ($ticket['admin_reply'] ?? null);
        $update = $db->prepare(
            'UPDATE support_tickets
             SET admin_reply = :reply, status = :status, replied_by = :admin_id, replied_at = NOW()
             WHERE id = :id'
        );
        $update->execute([
            'reply' => $finalReply,
            'status' => $status,
            'admin_id' => $admin['id'],
            'id' => $ticketId,
        ]);
        $statusLabel = ucwords(str_replace('_', ' ', $status));
        $notifMsg = $reply !== ''
            ? 'An administrator replied to your support request #' . $ticketId . ' (' . $statusLabel . '): ' . $reply
            : 'Your support request #' . $ticketId . ' status was updated to: ' . $statusLabel . '.';
        $notify = $db->prepare(
            'INSERT INTO notifications (user_id, subject, message, created_by)
             VALUES (:user_id, :subject, :message, :created_by)'
        );
        $notify->execute([
            'user_id' => $ticket['user_id'],
            'subject' => 'Support request updated (' . $statusLabel . ')',
            'message' => $notifMsg,
            'created_by' => $admin['id'],
        ]);
        $db->commit();
        respond(200, ['ok' => true]);
    }

    if ($action === 'support-ticket' && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
        require_method('DELETE');
        require_system_owner();
        $data = request_data();
        $ticketId = filter_var($data['id'] ?? ($_GET['id'] ?? null), FILTER_VALIDATE_INT);
        if (!$ticketId) {
            respond(422, ['error' => 'A valid support request ID is required.']);
        }
        $delete = $db->prepare('DELETE FROM support_tickets WHERE id = :id');
        $delete->execute(['id' => $ticketId]);
        if (!$delete->rowCount()) {
            respond(404, ['error' => 'Support request not found.']);
        }
        respond(200, ['ok' => true]);
    }

    if ($action === 'campus-verifications' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $admin = require_admin();
        ensure_campus_verifications_table($db);
        if (!is_system_owner($admin)) {
            respond(200, ['verifications' => [], 'isOwner' => false]);
        }
        $statement = $db->query(
            "SELECT v.user_id AS userId, v.status, v.created_at AS createdAt,
                    u.student_id AS studentId, u.full_name AS name, u.email, u.phone,
                    u.program, u.school,
                    CONCAT('api.php?action=campus-verification-photo&id=', v.user_id) AS photoUrl
             FROM campus_verifications v
             JOIN users u ON u.id = v.user_id
             WHERE v.status = 'pending'
             ORDER BY v.created_at ASC"
        );
        respond(200, ['verifications' => $statement->fetchAll(), 'isOwner' => true]);
    }

    if ($action === 'campus-verification-review' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_system_owner();
        ensure_campus_verifications_table($db);
        $data = request_data();
        $userId = filter_var($data['userId'] ?? null, FILTER_VALIDATE_INT);
        $decision = (string)($data['decision'] ?? '');
        $note = trim((string)($data['note'] ?? ''));
        if (!$userId || !in_array($decision, ['approved', 'rejected'], true) ||
            strlen($note) > 500 || ($decision === 'rejected' && $note === '')) {
            respond(422, ['error' => 'Choose approve or reject and provide a rejection reason of no more than 500 characters.']);
        }
        $db->beginTransaction();
        $verificationQuery = $db->prepare(
            "SELECT status FROM campus_verifications WHERE user_id = :user_id FOR UPDATE"
        );
        $verificationQuery->execute(['user_id' => $userId]);
        $verification = $verificationQuery->fetch();
        if (!$verification || $verification['status'] !== 'pending') {
            $db->rollBack();
            respond(409, ['error' => 'This campus ID verification is no longer pending review. Refresh the list.']);
        }
        $update = $db->prepare(
            'UPDATE campus_verifications
             SET status = :status, review_note = :note, reviewed_by = :reviewed_by, reviewed_at = NOW()
             WHERE user_id = :user_id AND status = \'pending\''
        );
        $update->execute([
            'status' => $decision,
            'note' => $note === '' ? null : $note,
            'reviewed_by' => $admin['id'],
            'user_id' => $userId,
        ]);
        if ($update->rowCount() !== 1) {
            $db->rollBack();
            respond(409, ['error' => 'This campus ID verification changed during review. Refresh the list.']);
        }
        $db->commit();
        respond(200, ['ok' => true, 'status' => $decision]);
    }

    if ($action === 'campus-verification-photo' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        require_system_owner();
        ensure_campus_verifications_table($db);
        $userId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$userId) {
            respond(422, ['error' => 'A valid student account is required.']);
        }
        $statement = $db->prepare(
            'SELECT student_id_photo FROM campus_verifications WHERE user_id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);
        $photoFile = $statement->fetchColumn();
        if (!$photoFile || !preg_match('/^[a-f0-9]{64}\\.(jpg|png|webp)$/', $photoFile)) {
            respond(404, ['error' => 'Student ID image not found.']);
        }
        $imagePath = __DIR__ . DIRECTORY_SEPARATOR . 'private_uploads' .
            DIRECTORY_SEPARATOR . $photoFile;
        if (!is_file($imagePath)) {
            respond(404, ['error' => 'Student ID image file is missing.']);
        }
        $mimeTypes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        header('Content-Type: ' . $mimeTypes[pathinfo($imagePath, PATHINFO_EXTENSION)]);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($imagePath);
        exit;
    }

    if ($action === 'rental-provider-applications' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $admin = current_admin();
        if ($admin !== null) {
            if (!is_system_owner($admin)) {
                respond(200, ['applications' => [], 'isOwner' => false]);
            }
            $admin = require_admin();
            $statement = $db->query(
                'SELECT a.id, a.user_id AS userId, a.year_level AS yearLevel, a.section,
                        a.status, a.review_note AS reviewNote, a.created_at AS createdAt,
                        a.enrollment_confirmed AS enrollmentConfirmed,
                        a.email_confirmed AS emailConfirmed,
                        a.terms_accepted AS termsAccepted,
                        a.rental_policy_accepted AS rentalPolicyAccepted,
                        a.deposit_policy_accepted AS depositPolicyAccepted,
                        COALESCE(NULLIF(a.full_name, \'\'), u.full_name) AS name,
                        COALESCE(NULLIF(a.student_id_number, \'\'), u.student_id) AS studentId,
                        u.email, u.phone, u.school, u.program,
                        CONCAT(\'api.php?action=rental-provider-photo&id=\', a.id) AS photoUrl
                 FROM rental_provider_applications a
                 JOIN users u ON u.id = a.user_id
                 ORDER BY CASE WHEN a.status = \'pending\' THEN 0 ELSE 1 END, a.created_at DESC'
            );
            respond(200, ['applications' => $statement->fetchAll(), 'isOwner' => is_system_owner($admin)]);
        }
        $user = require_user();
        // An approved application whose owner is no longer an admin was revoked: reopen it for reapplication.
        $db->prepare(
            "UPDATE rental_provider_applications a JOIN users u ON u.id = a.user_id
             SET a.status = 'rejected', a.review_note = :note
             WHERE a.user_id = :user_id AND a.status = 'approved' AND u.role <> 'admin'"
        )->execute(['note' => 'Your rental provider account has been revoked.', 'user_id' => $user['id']]);
        $statement = $db->prepare(
            'SELECT a.id, a.year_level AS yearLevel, a.status, a.review_note AS reviewNote,
                    a.created_at AS createdAt, u.role AS userRole
             FROM rental_provider_applications a
             JOIN users u ON u.id = a.user_id
             WHERE a.user_id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $user['id']]);
        respond(200, ['application' => $statement->fetch() ?: null]);
    }

    if ($action === 'rental-provider-applications' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $user = require_user();
        $data = request_data();
        $fullName = required_string($data, 'fullName', 190);
        $studentIdNumber = required_string($data, 'studentIdNumber', 60);
        $yearLevel = required_string($data, 'yearLevel', 40);
        $section = required_string($data, 'section', 80);
        $photoData = (string)($data['studentIdPhoto'] ?? '');
        if (($data['enrollmentConfirmed'] ?? false) !== true ||
            ($data['emailConfirmed'] ?? false) !== true ||
            ($data['termsAccepted'] ?? false) !== true ||
            ($data['rentalPolicyAccepted'] ?? false) !== true ||
            ($data['depositPolicyAccepted'] ?? false) !== true) {
            respond(422, ['error' => 'Complete every student eligibility, Terms and Conditions, rental policy, and security-deposit confirmation.']);
        }

        $profile = $db->prepare(
            'SELECT full_name, student_id, email, phone, school, program
             FROM users WHERE id = :id LIMIT 1'
        );
        $profile->execute(['id' => $user['id']]);
        $student = $profile->fetch();
        if (!$student || trim($student['full_name']) === '' || trim($student['student_id']) === '' ||
            trim($student['phone']) === '' || trim($student['program']) === '' ||
            filter_var($student['email'], FILTER_VALIDATE_EMAIL) === false) {
            respond(422, ['error' => 'Complete your account with your university-registered name, student ID, active email, course/program, and contact number before applying.']);
        }

        $rentalBalances = $db->prepare(
            "SELECT r.id, r.daily_rate, r.deposit, r.start_date, r.due_date,
                    COALESCE(SUM(CASE WHEN p.payment_type = 'rental_fee' THEN p.amount ELSE 0 END), 0) AS feesPaid,
                    COALESCE(SUM(CASE WHEN p.payment_type = 'deposit' THEN p.amount ELSE 0 END), 0) AS depositPaid
             FROM rentals r
             LEFT JOIN payment_records p ON p.rental_id = r.id AND p.voided_at IS NULL
             WHERE r.user_id = :user_id AND r.status IN ('approved', 'active', 'returned')
             GROUP BY r.id"
        );
        $rentalBalances->execute(['user_id' => $user['id']]);
        foreach ($rentalBalances->fetchAll() as $balance) {
            $duration = max(1, (int)(new DateTimeImmutable($balance['start_date']))->diff(
                new DateTimeImmutable($balance['due_date'])
            )->days);
            $feesOwed = round((float)$balance['daily_rate'] * $duration, 2);
            if ((float)$balance['feesPaid'] + 0.001 < $feesOwed ||
                (float)$balance['depositPaid'] + 0.001 < (float)$balance['deposit']) {
                respond(409, ['error' => 'Your account has unpaid rental fees or security deposits. Please clear them before applying.']);
            }
        }
        $unresolved = $db->prepare(
            "SELECT
               (SELECT COUNT(*) FROM overdue_records o
                JOIN rentals r ON r.id = o.rental_id
                WHERE r.user_id = :overdue_user AND o.status = 'open') +
               (SELECT COUNT(*) FROM damage_reports d
                JOIN rentals r ON r.id = d.rental_id
                WHERE r.user_id = :damage_user AND d.status <> 'resolved')"
        );
        $unresolved->execute([
            'overdue_user' => $user['id'],
            'damage_user' => $user['id'],
        ]);
        if ((int)$unresolved->fetchColumn() > 0) {
            respond(409, ['error' => 'Resolve outstanding overdue fees or item penalties before applying.']);
        }
        $unreturned = $db->prepare(
            "SELECT COUNT(*) FROM rentals
             WHERE user_id = :user_id AND status IN ('approved', 'active')"
        );
        $unreturned->execute(['user_id' => $user['id']]);
        if ((int)$unreturned->fetchColumn() > 0) {
            respond(409, ['error' => 'Return previously rented items in good condition before applying.']);
        }
        $badReturn = $db->prepare(
            "SELECT COUNT(*) FROM rental_returns rr
             JOIN rentals r ON r.id = rr.rental_id
             WHERE r.user_id = :user_id AND rr.condition_on_return = 'Damaged'"
        );
        $badReturn->execute(['user_id' => $user['id']]);
        if ((int)$badReturn->fetchColumn() > 0) {
            respond(409, ['error' => 'Previously rented items must be returned in good condition before applying.']);
        }

        if (!preg_match('/^data:image\\/(jpeg|png|webp);base64,([A-Za-z0-9+\\/=]+)$/', $photoData, $photoMatch)) {
            respond(422, ['error' => 'Upload a clear JPEG, PNG, or WebP image of your valid student ID.']);
        }
        $imageBytes = base64_decode($photoMatch[2], true);
        if ($imageBytes === false || strlen($imageBytes) === 0 || strlen($imageBytes) > 4 * 1024 * 1024) {
            respond(422, ['error' => 'Student ID images must be no larger than 4 MB.']);
        }
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->buffer($imageBytes);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extensions[$mimeType])) {
            respond(422, ['error' => 'The uploaded file is not a supported image.']);
        }

        $existing = $db->prepare(
            'SELECT id, student_id_photo, status FROM rental_provider_applications
             WHERE user_id = :user_id FOR UPDATE'
        );
        $db->beginTransaction();
        $existing->execute(['user_id' => $user['id']]);
        $application = $existing->fetch();
        if ($application && $application['status'] !== 'rejected') {
            $db->rollBack();
            respond(409, ['error' => $application['status'] === 'approved'
                ? 'Your account is already an approved rental provider.'
                : 'Your rental provider application is awaiting review.']);
        }

        $uploadDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'private_uploads';
        if (!is_dir($uploadDirectory) &&
            !mkdir($uploadDirectory, 0700, true) && !is_dir($uploadDirectory)) {
            $db->rollBack();
            throw new RuntimeException('Could not create private student ID storage.');
        }
        $photoFile = bin2hex(random_bytes(32)) . '.' . $extensions[$mimeType];
        $photoPath = $uploadDirectory . DIRECTORY_SEPARATOR . $photoFile;
        if (file_put_contents($photoPath, $imageBytes, LOCK_EX) === false) {
            $db->rollBack();
            throw new RuntimeException('Could not save uploaded student ID image.');
        }
        if ($application) {
            $saveApplication = $db->prepare(
                "UPDATE rental_provider_applications
                 SET full_name = :full_name, student_id_number = :student_id_number,
                     year_level = :year_level, section = :section, student_id_photo = :photo,
                     enrollment_confirmed = 1, email_confirmed = 1,
                     terms_accepted = 1, rental_policy_accepted = 1,
                     deposit_policy_accepted = 1, status = 'pending', review_note = NULL,
                     reviewed_by = NULL, reviewed_at = NULL, created_at = NOW()
                 WHERE id = :id"
            );
            $saveApplication->execute([
                'full_name' => $fullName,
                'student_id_number' => $studentIdNumber,
                'year_level' => $yearLevel,
                'section' => $section,
                'photo' => $photoFile,
                'id' => $application['id'],
            ]);
        } else {
            $saveApplication = $db->prepare(
                'INSERT INTO rental_provider_applications
                 (user_id, full_name, student_id_number, year_level, section, student_id_photo,
                  enrollment_confirmed, email_confirmed, terms_accepted, rental_policy_accepted, deposit_policy_accepted)
                 VALUES (:user_id, :full_name, :student_id_number, :year_level, :section, :photo, 1, 1, 1, 1, 1)'
            );
            $saveApplication->execute([
                'user_id' => $user['id'],
                'full_name' => $fullName,
                'student_id_number' => $studentIdNumber,
                'year_level' => $yearLevel,
                'section' => $section,
                'photo' => $photoFile,
            ]);
        }
        $db->commit();
        if ($application && $application['student_id_photo'] !== '') {
            $oldPhoto = $uploadDirectory . DIRECTORY_SEPARATOR . basename($application['student_id_photo']);
            if (is_file($oldPhoto)) unlink($oldPhoto);
        }
        respond(201, ['ok' => true, 'status' => 'pending']);
    }

    if ($action === 'rental-provider-application-review' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_system_owner();
        $data = request_data();
        $applicationId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $decision = (string)($data['decision'] ?? '');
        $note = trim((string)($data['note'] ?? ''));
        if (!$applicationId || !in_array($decision, ['approved', 'rejected', 'pending'], true) || strlen($note) > 500) {
            respond(422, ['error' => 'Choose an application decision and a note no longer than 500 characters.']);
        }
        $db->beginTransaction();
        $applicationQuery = $db->prepare(
            'SELECT id, user_id, status FROM rental_provider_applications
             WHERE id = :id FOR UPDATE'
        );
        $applicationQuery->execute(['id' => $applicationId]);
        $application = $applicationQuery->fetch();
        if (!$application) {
            $db->rollBack();
            respond(404, ['error' => 'Application not found.']);
        }
        if ($decision === 'pending') {
            if ($application['status'] === 'pending') {
                $db->rollBack();
                respond(409, ['error' => 'This application is already pending review.']);
            }
            if ($application['status'] === 'approved') {
                $uStmt = $db->prepare('SELECT email FROM users WHERE id = :id');
                $uStmt->execute(['id' => $application['user_id']]);
                $uEmail = (string)($uStmt->fetchColumn() ?: '');
                if ($uEmail !== '' && strcasecmp($uEmail, SYSTEM_OWNER_EMAIL) !== 0) {
                    $db->prepare("UPDATE users SET role = 'student' WHERE id = :id")->execute(['id' => $application['user_id']]);
                    $db->prepare('UPDATE admin_users SET is_active = 0 WHERE LOWER(email) = LOWER(:email)')->execute(['email' => $uEmail]);
                }
            }
            $undoApplication = $db->prepare(
                "UPDATE rental_provider_applications
                 SET status = 'pending', review_note = NULL, reviewed_by = NULL, reviewed_at = NULL
                 WHERE id = :id"
            );
            $undoApplication->execute(['id' => $applicationId]);
            $db->commit();
            respond(200, ['ok' => true, 'status' => 'pending']);
        }
        if ($application['status'] !== 'pending') {
            $db->rollBack();
            respond(409, ['error' => 'This application is no longer pending review. Refresh the list.']);
        }
        $updateApplication = $db->prepare(
            'UPDATE rental_provider_applications
             SET status = :status, review_note = :note, reviewed_by = :admin_id, reviewed_at = NOW()
             WHERE id = :id'
        );
        $updateApplication->execute([
            'status' => $decision,
            'note' => $note === '' ? null : $note,
            'admin_id' => $admin['id'],
            'id' => $applicationId,
        ]);
        if ($decision === 'approved') {
            $uStmt = $db->prepare('SELECT id, student_id, full_name, email, password_hash FROM users WHERE id = :id FOR UPDATE');
            $uStmt->execute(['id' => $application['user_id']]);
            $applicantUser = $uStmt->fetch();
            if ($applicantUser) {
                $db->prepare("UPDATE users SET role = 'admin' WHERE id = :id")->execute(['id' => $applicantUser['id']]);
                $admCheck = $db->prepare('SELECT id FROM admin_users WHERE LOWER(email) = LOWER(:email) OR LOWER(username) = LOWER(:username) LIMIT 1 FOR UPDATE');
                $admCheck->execute(['email' => $applicantUser['email'], 'username' => $applicantUser['student_id']]);
                $existingAdmId = $admCheck->fetchColumn();
                if ($existingAdmId) {
                    $db->prepare('UPDATE admin_users SET username = :username, full_name = :name, email = :email, password_hash = :hash, is_active = 1 WHERE id = :id')
                        ->execute([
                            'username' => $applicantUser['student_id'],
                            'name' => $applicantUser['full_name'],
                            'email' => $applicantUser['email'],
                            'hash' => $applicantUser['password_hash'],
                            'id' => $existingAdmId,
                        ]);
                } else {
                    $db->prepare('INSERT INTO admin_users (username, full_name, email, password_hash) VALUES (:username, :name, :email, :hash)')
                        ->execute([
                            'username' => $applicantUser['student_id'],
                            'name' => $applicantUser['full_name'],
                            'email' => $applicantUser['email'],
                            'hash' => $applicantUser['password_hash'],
                        ]);
                }
            }
        }
        $notify = $db->prepare(
            'INSERT INTO notifications (user_id, subject, message, created_by)
             VALUES (:user_id, :subject, :message, :created_by)'
        );
        $notify->execute([
            'user_id' => $application['user_id'],
            'subject' => 'Rental provider application ' . $decision,
            'message' => $decision === 'approved'
                ? 'Your rental provider application was approved and you have been granted Admin access! To open the Admin Panel: log out to the main landing page, click the ₱ logo at the top-left of the navbar, and sign in with the SAME email/Student ID and password as your user account.'
                : 'Your rental provider application was not approved.' .
                    ($note !== '' ? ' Administrator note: ' . $note : ''),
            'created_by' => $admin['id'],
        ]);
        $db->commit();
        respond(200, ['ok' => true, 'status' => $decision]);
    }

    if ($action === 'rental-provider-application' && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
        require_method('DELETE');
        require_system_owner();
        $data = request_data();
        $applicationId = filter_var($data['id'] ?? ($_GET['id'] ?? null), FILTER_VALIDATE_INT);
        if (!$applicationId) {
            respond(422, ['error' => 'A valid application ID is required.']);
        }
        $stmt = $db->prepare('SELECT student_id_photo FROM rental_provider_applications WHERE id = :id');
        $stmt->execute(['id' => $applicationId]);
        $row = $stmt->fetch();
        if (!$row) {
            respond(404, ['error' => 'Rental provider application not found.']);
        }
        $del = $db->prepare('DELETE FROM rental_provider_applications WHERE id = :id');
        $del->execute(['id' => $applicationId]);
        if (!empty($row['student_id_photo'])) {
            $photoPath = __DIR__ . DIRECTORY_SEPARATOR . 'private_uploads' . DIRECTORY_SEPARATOR . basename($row['student_id_photo']);
            if (is_file($photoPath)) {
                @unlink($photoPath);
            }
        }
        respond(200, ['ok' => true]);
    }

    if ($action === 'rental-provider-photo' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $applicationId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$applicationId) {
            respond(422, ['error' => 'A valid application is required.']);
        }
        $photoQuery = $db->prepare(
            'SELECT user_id, student_id_photo FROM rental_provider_applications WHERE id = :id'
        );
        $photoQuery->execute(['id' => $applicationId]);
        $photo = $photoQuery->fetch();
        if (!$photo) {
            respond(404, ['error' => 'Student ID image not found.']);
        }
        $admin = current_admin();
        $user = current_user();
        if ($admin !== null) {
            require_admin();
        } elseif ($user === null || (int)$user['id'] !== (int)$photo['user_id']) {
            respond(403, ['error' => 'You cannot view this student ID image.']);
        }
        if (!preg_match('/^[a-f0-9]{64}\\.(jpg|png|webp)$/', $photo['student_id_photo'])) {
            respond(404, ['error' => 'Student ID image not found.']);
        }
        $imagePath = __DIR__ . DIRECTORY_SEPARATOR . 'private_uploads' .
            DIRECTORY_SEPARATOR . $photo['student_id_photo'];
        if (!is_file($imagePath)) {
            respond(404, ['error' => 'Student ID image file is missing.']);
        }
        $mimeTypes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        header('Content-Type: ' . $mimeTypes[pathinfo($imagePath, PATHINFO_EXTENSION)]);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($imagePath);
        exit;
    }

    if ($action === 'used-listings' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        ensure_used_listing_contact_column($db);
        $admin = current_admin();
        if ($admin !== null) {
            if (!is_system_owner($admin)) {
                respond(200, ['listings' => []]);
            }
            $statement = $db->query(
                'SELECT l.id, l.seller_id AS sellerId, l.listing_type AS listingType,
                        l.title, l.description, l.asking_price AS askingPrice,
                        l.daily_rate AS dailyRate, l.deposit, l.stock_total AS total,
                        l.category, l.item_condition AS `condition`, l.meetup_location AS meetupLocation,
                        l.meetup_date AS meetupDate, l.meetup_time AS meetupTime,
                        l.status, l.admin_note AS adminNote, DATE(l.created_at) AS date,
                        u.full_name AS seller, u.student_id AS studentId, u.email AS sellerEmail,
                        COALESCE(NULLIF(l.contact_phone, \'\'), u.phone) AS sellerPhone
                 FROM used_item_listings l JOIN users u ON u.id = l.seller_id
                 ORDER BY l.created_at DESC'
            );
            respond(200, ['listings' => $statement->fetchAll()]);
        }
        $user = require_user();
        $statement = $db->prepare(
            "SELECT l.id, l.seller_id AS sellerId, l.listing_type AS listingType,
                    l.title, l.description, l.asking_price AS askingPrice,
                    l.daily_rate AS dailyRate, l.deposit, l.stock_total AS total,
                    l.category, l.item_condition AS `condition`, l.meetup_location AS meetupLocation,
                    l.meetup_date AS meetupDate, l.meetup_time AS meetupTime,
                    l.status, l.admin_note AS adminNote, DATE(l.created_at) AS date,
                    u.full_name AS seller, u.student_id AS studentId,
                    CASE WHEN l.listing_type = 'sale' AND l.status = 'approved'
                              AND l.contact_consent_at IS NOT NULL
                         THEN u.email ELSE NULL END AS sellerEmail,
                    l.seller_id = :owner_id AS isMine
             FROM used_item_listings l JOIN users u ON u.id = l.seller_id
             WHERE l.status = 'approved' OR l.seller_id = :seller_check
             ORDER BY l.created_at DESC"
        );
        $statement->execute([
            'owner_id' => $user['id'],
            'seller_check' => $user['id'],
        ]);
        respond(200, ['listings' => $statement->fetchAll()]);
    }

    if ($action === 'used-listings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $user = require_user();
        ensure_used_listing_contact_column($db);
        $data = request_data();
        $listingType = (string)($data['listingType'] ?? '');
        $title = required_string($data, 'title', 190);
        $description = required_string($data, 'description', 2000);
        $condition = (string)($data['condition'] ?? '');
        if (!in_array($listingType, ['sale', 'rent'], true) ||
            !in_array($condition, ['Excellent', 'Good', 'Fair'], true)) {
            respond(422, ['error' => 'Choose whether to sell or rent the item and provide a valid condition.']);
        }
        $price = null;
        $dailyRate = null;
        $deposit = null;
        $total = null;
        $category = null;
        $contactPhone = '';
        if ($listingType === 'sale') {
            $price = filter_var($data['askingPrice'] ?? null, FILTER_VALIDATE_FLOAT);
            $contactPhone = required_string($data, 'contactPhone', 30);
            if (($data['contactConsent'] ?? false) !== true ||
                !valid_contact_phone($contactPhone) ||
                $price === false || $price < 0 || $price > 99999999.99) {
                respond(422, ['error' => 'Enter a valid contact number and asking price, and consent to share your contact email for approved sale listings.']);
            }
        } else {
            $provider = $db->prepare(
                "SELECT status FROM rental_provider_applications
                 WHERE user_id = :user_id AND status = 'approved' LIMIT 1"
            );
            $provider->execute(['user_id' => $user['id']]);
            if (!$provider->fetchColumn()) {
                respond(403, ['error' => 'Apply for and receive rental-provider approval before submitting a rental item.']);
            }
            $category = (string)($data['category'] ?? '');
            $dailyRate = filter_var($data['dailyRate'] ?? null, FILTER_VALIDATE_FLOAT);
            $deposit = filter_var($data['deposit'] ?? null, FILTER_VALIDATE_FLOAT);
            $total = filter_var($data['total'] ?? null, FILTER_VALIDATE_INT);
            if (!valid_category($category) || $dailyRate === false || $dailyRate <= 0 ||
                $dailyRate > 99999999.99 || $deposit === false || $deposit < 0 ||
                $deposit > 99999999.99 || $total === false || $total < 1 || $total > 10000) {
                respond(422, ['error' => 'For rental listings, enter a valid category, daily rate, deposit, and stock quantity.']);
            }
        }
        $meetupLocation = trim((string)($data['meetupLocation'] ?? ''));
        $meetupDate = trim((string)($data['meetupDate'] ?? ''));
        $meetupTime = trim((string)($data['meetupTime'] ?? ''));
        if (strlen($meetupLocation) > 255 || strlen($meetupTime) > 60) {
            respond(422, ['error' => 'Meetup location and pickup time are too long.']);
        }
        if ($meetupDate !== '' && !valid_iso_date($meetupDate)) {
            respond(422, ['error' => 'Enter a valid pickup date (YYYY-MM-DD).']);
        }
        if ($meetupDate !== '' && $meetupDate < date('Y-m-d')) {
            respond(422, ['error' => 'Pickup date cannot be in the past (Philippine time).']);
        }
        if ($listingType === 'sale' && !in_array($meetupLocation, RENTAL_STATIONS, true)) {
            respond(422, ['error' => 'Choose a campus meetup station from the list.']);
        }
        $insert = $db->prepare(
            'INSERT INTO used_item_listings
             (seller_id, listing_type, title, description, asking_price, daily_rate, deposit,
              stock_total, category, item_condition, meetup_location, meetup_date, meetup_time, contact_phone, contact_consent_at)
             VALUES (:seller_id, :listing_type, :title, :description, :price, :daily_rate, :deposit,
              :stock_total, :category, :condition, :meetup_location, :meetup_date, :meetup_time, :contact_phone, :contact_consent_at)'
        );
        $insert->execute([
            'seller_id' => $user['id'],
            'listing_type' => $listingType,
            'title' => $title,
            'description' => $description,
            'price' => $price,
            'daily_rate' => $dailyRate,
            'deposit' => $deposit,
            'stock_total' => $total,
            'category' => $category,
            'condition' => $condition,
            'meetup_location' => $meetupLocation === '' ? null : $meetupLocation,
            'meetup_date' => $meetupDate === '' ? null : $meetupDate,
            'meetup_time' => $meetupTime === '' ? null : $meetupTime,
            'contact_phone' => $contactPhone,
            'contact_consent_at' => $listingType === 'sale' ? date('Y-m-d H:i:s') : null,
        ]);
        respond(201, ['id' => (string)$db->lastInsertId()]);
    }

    if ($action === 'used-listing' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $data = request_data();
        $listingId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $status = (string)($data['status'] ?? '');
        $admin = current_admin();
        if ($admin === null) {
            $user = require_user();
            if (!$listingId || $status !== 'sold') {
                respond(422, ['error' => 'A valid approved listing is required.']);
            }
            $markSold = $db->prepare(
                "UPDATE used_item_listings SET status = 'sold'
                 WHERE id = :id AND seller_id = :seller_id
                   AND listing_type = 'sale' AND status = 'approved'"
            );
            $markSold->execute(['id' => $listingId, 'seller_id' => $user['id']]);
            if (!$markSold->rowCount()) {
                respond(409, ['error' => 'Only your own approved sale listing can be marked sold.']);
            }
            respond(200, ['ok' => true]);
        }
        if (!is_system_owner($admin)) {
            respond(403, ['error' => 'Only the system owner can review Help & Marketplace listings.']);
        }
        $note = trim((string)($data['note'] ?? ''));
        $meetupLocation = trim((string)($data['meetupLocation'] ?? ''));
        $meetupDate = trim((string)($data['meetupDate'] ?? ''));
        $meetupTime = trim((string)($data['meetupTime'] ?? ''));
        if (!$listingId || !in_array($status, ['approved', 'rejected'], true) || strlen($note) > 500 || strlen($meetupLocation) > 255 || strlen($meetupTime) > 60 || ($meetupDate !== '' && !valid_iso_date($meetupDate))) {
            respond(422, ['error' => 'Choose a valid listing decision, pickup date, and note of no more than 500 characters.']);
        }
        $db->beginTransaction();
        $listingQuery = $db->prepare(
            'SELECT seller_id, listing_type, title, description, category, daily_rate,
                    deposit, stock_total, item_condition, meetup_location, meetup_date, meetup_time
             FROM used_item_listings WHERE id = :id AND status = \'pending\' FOR UPDATE'
        );
        $listingQuery->execute(['id' => $listingId]);
        $listing = $listingQuery->fetch();
        if (!$listing) {
            $db->rollBack();
            respond(409, ['error' => 'This listing is no longer pending review. Refresh the list.']);
        }
        $finalMeetup = $meetupLocation !== '' ? $meetupLocation : ($listing['meetup_location'] ?? null);
        $finalMeetupDate = $meetupDate !== '' ? $meetupDate : ($listing['meetup_date'] ?? null);
        $finalMeetupTime = $meetupTime !== '' ? $meetupTime : ($listing['meetup_time'] ?? null);
        if ($status === 'approved' && $listing['listing_type'] === 'sale' &&
            !in_array($finalMeetup, RENTAL_STATIONS, true)) {
            $db->rollBack();
            respond(422, ['error' => 'Choose one of the listed campus meetup stations before approving this sale.']);
        }
        $update = $db->prepare(
            "UPDATE used_item_listings
             SET status = :status, admin_note = :note, meetup_location = :meetup_location,
                 meetup_date = :meetup_date, meetup_time = :meetup_time,
                 reviewed_by = :admin_id, reviewed_at = NOW()
             WHERE id = :id AND status = 'pending'"
        );
        $update->execute([
            'status' => $status,
            'note' => $note === '' ? null : $note,
            'meetup_location' => $finalMeetup,
            'meetup_date' => $finalMeetupDate,
            'meetup_time' => $finalMeetupTime,
            'admin_id' => $admin['id'],
            'id' => $listingId,
        ]);
        if (!$update->rowCount()) {
            $db->rollBack();
            respond(409, ['error' => 'This listing is no longer pending review. Refresh the list.']);
        }
        if ($status === 'approved' && $listing['listing_type'] === 'rent') {
            $categoryLabels = [
                'microcontroller' => 'Microcontroller',
                'prototyping' => 'Prototyping',
                'iot' => 'IoT',
                'cables' => 'Cables',
                'stationery' => 'Stationery',
            ];
            $addInventory = $db->prepare(
                'INSERT INTO inventory
                 (name, category, category_label, description, specs, daily_rate, deposit,
                  stock_total, item_condition, owner_user_id, source_listing_id)
                 VALUES (:name, :category, :category_label, :description, :specs, :daily_rate,
                  :deposit, :stock_total, :item_condition, :owner_user_id, :source_listing_id)'
            );
            $addInventory->execute([
                'name' => $listing['title'],
                'category' => $listing['category'],
                'category_label' => $categoryLabels[$listing['category']],
                'description' => $listing['description'],
                'specs' => json_encode([], JSON_UNESCAPED_UNICODE),
                'daily_rate' => $listing['daily_rate'],
                'deposit' => $listing['deposit'],
                'stock_total' => $listing['stock_total'],
                'item_condition' => $listing['item_condition'],
                'owner_user_id' => $listing['seller_id'],
                'source_listing_id' => $listingId,
            ]);
        }
        $notify = $db->prepare(
            'INSERT INTO notifications (user_id, subject, message, created_by)
             VALUES (:user_id, :subject, :message, :created_by)'
        );
        $notify->execute([
            'user_id' => $listing['seller_id'],
            'subject' => 'Item listing ' . $status,
            'message' => 'Your ' . $listing['listing_type'] . ' listing #' . $listingId . ' was ' . $status .
                ($status === 'approved' && $listing['listing_type'] === 'rent'
                    ? ' It is now available in the rental catalog for students.'
                    : '') .
                ($note !== '' ? '. Administrator note: ' . $note : '.'),
            'created_by' => $admin['id'],
        ]);
        $db->commit();
        respond(200, ['ok' => true]);
    }

    if ($action === 'used-listing' && $_SERVER['REQUEST_METHOD'] === 'DELETE') {
        require_method('DELETE');
        require_system_owner();
        $data = request_data();
        $listingId = filter_var($data['id'] ?? ($_GET['id'] ?? null), FILTER_VALIDATE_INT);
        if (!$listingId) {
            respond(422, ['error' => 'A valid item listing ID is required.']);
        }
        $db->beginTransaction();
        $clearInventoryLink = $db->prepare('UPDATE inventory SET source_listing_id = NULL WHERE source_listing_id = :id');
        $clearInventoryLink->execute(['id' => $listingId]);
        $delete = $db->prepare('DELETE FROM used_item_listings WHERE id = :id');
        $delete->execute(['id' => $listingId]);
        if (!$delete->rowCount()) {
            $db->rollBack();
            respond(404, ['error' => 'Student item listing not found.']);
        }
        $db->commit();
        respond(200, ['ok' => true]);
    }

    if ($action === 'payments' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $admin = require_admin();
        $sql = 'SELECT p.id, p.rental_id AS rentalId, p.payment_type AS type, p.amount,
                    p.method, p.reference, DATE(p.created_at) AS date,
                    p.void_reason AS voidReason, p.voided_at AS voidedAt,
                    a.full_name AS voidedBy,
                    u.full_name AS student, i.name AS item
             FROM payment_records p
             JOIN rentals r ON r.id = p.rental_id
             JOIN users u ON u.id = r.user_id
             JOIN inventory i ON i.id = r.inventory_id
             LEFT JOIN admin_users a ON a.id = p.voided_by';
        $params = [];
        if (!is_system_owner($admin)) {
            $sql .= ' WHERE i.owner_user_id = :owner_user_id';
            $params['owner_user_id'] = admin_owner_user_id($db, $admin);
        }
        $sql .= ' ORDER BY p.created_at DESC';
        $statement = $db->prepare($sql);
        $statement->execute($params);
        respond(200, ['payments' => $statement->fetchAll()]);
    }

    if ($action === 'rental-payment-bundle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        $data = request_data();
        $rentalId = filter_var($data['rentalId'] ?? null, FILTER_VALIDATE_INT);
        $method = (string)($data['method'] ?? '');
        $reference = trim((string)($data['reference'] ?? ''));
        if (!$rentalId || !in_array($method, ['Cash', 'GCash', 'Maya', 'Other'], true) ||
            strlen($reference) > 120 || ($data['receivedConfirmed'] ?? false) !== true) {
            respond(422, [
                'error' => 'Choose a rental and payment method, confirm both payments were received, and enter a valid reference.',
            ]);
        }

        $db->beginTransaction();
        $rentalQuery = $db->prepare(
            'SELECT r.id, r.deposit, r.daily_rate, r.start_date, r.due_date, r.status, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id FOR UPDATE'
        );
        $rentalQuery->execute(['id' => $rentalId]);
        $rental = $rentalQuery->fetch();
        if (!$rental) {
            $db->rollBack();
            respond(404, ['error' => 'The selected rental could not be found.']);
        }
        if (!can_admin_manage_item($db, $admin, $rental['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only record payments for your own items.']);
        }
        if ($rental['status'] !== 'approved') {
            $db->rollBack();
            respond(409, ['error' => 'Combined rental fee and deposit payments can only be recorded for an approved rental.']);
        }

        $totalsQuery = $db->prepare(
            "SELECT
               COALESCE(SUM(CASE WHEN payment_type = 'rental_fee' THEN amount ELSE 0 END), 0) AS rentalFees,
               COALESCE(SUM(CASE WHEN payment_type = 'deposit' THEN amount ELSE 0 END), 0) AS deposits
             FROM payment_records WHERE rental_id = :rental_id AND voided_at IS NULL"
        );
        $totalsQuery->execute(['rental_id' => $rentalId]);
        $totals = $totalsQuery->fetch();
        $duration = max(1, (int)(new DateTimeImmutable($rental['start_date']))->diff(
            new DateTimeImmutable($rental['due_date'])
        )->days);
        $feeTotal = round((float)$rental['daily_rate'] * $duration, 2);
        $feeRemaining = max(0, round($feeTotal - (float)$totals['rentalFees'], 2));
        $depositRemaining = max(0, round((float)$rental['deposit'] - (float)$totals['deposits'], 2));
        if ($feeRemaining <= 0.009 && $depositRemaining <= 0.009) {
            $db->rollBack();
            respond(409, ['error' => 'The rental fee and security deposit are already fully recorded.']);
        }

        if ($reference !== '') {
            $duplicateReference = $db->prepare(
                "SELECT id FROM payment_records
                 WHERE rental_id = :rental_id
                   AND payment_type IN ('rental_fee', 'deposit')
                   AND reference = :reference AND voided_at IS NULL LIMIT 1"
            );
            $duplicateReference->execute([
                'rental_id' => $rentalId,
                'reference' => $reference,
            ]);
            if ($duplicateReference->fetchColumn()) {
                $db->rollBack();
                respond(409, ['error' => 'This transaction reference is already recorded for this rental.']);
            }
        }

        $insertPayment = $db->prepare(
            'INSERT INTO payment_records (rental_id, recorded_by, payment_type, amount, method, reference)
             VALUES (:rental_id, :recorded_by, :payment_type, :amount, :method, :reference)'
        );
        foreach ([
            'rental_fee' => $feeRemaining,
            'deposit' => $depositRemaining,
        ] as $type => $amount) {
            if ($amount <= 0.009) {
                continue;
            }
            $insertPayment->execute([
                'rental_id' => $rentalId,
                'recorded_by' => $admin['id'],
                'payment_type' => $type,
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference === '' ? null : $reference,
            ]);
        }
        $db->commit();
        respond(201, [
            'ok' => true,
            'rentalId' => (int)$rentalId,
            'rentalFeeAmount' => $feeRemaining,
            'depositAmount' => $depositRemaining,
        ]);
    }

    if ($action === 'payment-void' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        $data = request_data();
        $paymentId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $reason = required_string($data, 'reason', 500);
        if (!$paymentId) {
            respond(422, ['error' => 'A valid payment record is required.']);
        }
        $db->beginTransaction();
        $paymentQuery = $db->prepare(
            'SELECT id, rental_id AS rentalId, payment_type AS type, amount
             FROM payment_records WHERE id = :id AND voided_at IS NULL FOR UPDATE'
        );
        $paymentQuery->execute(['id' => $paymentId]);
        $payment = $paymentQuery->fetch();
        if (!$payment) {
            $db->rollBack();
            respond(409, ['error' => 'This payment is already voided or does not exist.']);
        }
        $rentalLock = $db->prepare(
            'SELECT r.id, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id FOR UPDATE'
        );
        $rentalLock->execute(['id' => $payment['rentalId']]);
        $rentalOwnerRow = $rentalLock->fetch();
        if (!$rentalOwnerRow) {
            $db->rollBack();
            respond(404, ['error' => 'The payment rental could not be found.']);
        }
        if (!can_admin_manage_item($db, $admin, $rentalOwnerRow['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only cancel payments for your own items.']);
        }
        if ($payment['type'] === 'deposit') {
            $depositState = $db->prepare(
                "SELECT r.deposit,
                   COALESCE(SUM(CASE WHEN p.payment_type = 'deposit' AND p.id <> :payment_id THEN p.amount ELSE 0 END), 0) AS remaining_deposits,
                   COALESCE(SUM(CASE WHEN p.payment_type = 'refund' THEN p.amount ELSE 0 END), 0) AS refunds
                 FROM rentals r LEFT JOIN payment_records p ON p.rental_id = r.id AND p.voided_at IS NULL
                 WHERE r.id = :rental_id GROUP BY r.id"
            );
            $depositState->execute([
                'payment_id' => $paymentId,
                'rental_id' => $payment['rentalId'],
            ]);
            $depositBalance = $depositState->fetch();
            if ($depositBalance && (float)$depositBalance['refunds'] >
                min((float)$depositBalance['deposit'], (float)$depositBalance['remaining_deposits'])) {
                $db->rollBack();
                respond(409, ['error' => 'This deposit record cannot be voided because a refund has already been issued against it.']);
            }
        }
        $update = $db->prepare(
            'UPDATE payment_records
             SET void_reason = :reason, voided_by = :admin_id, voided_at = NOW()
             WHERE id = :id AND voided_at IS NULL'
        );
        $update->execute(['reason' => $reason, 'admin_id' => $admin['id'], 'id' => $paymentId]);
        if (!$update->rowCount()) {
            $db->rollBack();
            respond(409, ['error' => 'This payment is already voided or does not exist.']);
        }
        sync_damage_report_settlement($db, (int)$payment['rentalId']);
        $db->commit();
        respond(200, ['ok' => true]);
    }

    if ($action === 'payments' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        $data = request_data();
        $rentalId = filter_var($data['rentalId'] ?? null, FILTER_VALIDATE_INT);
        $type = (string)($data['type'] ?? '');
        $amount = filter_var($data['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        $method = (string)($data['method'] ?? '');
        $reference = trim((string)($data['reference'] ?? ''));
        if (!$rentalId || !in_array($type, ['rental_fee', 'deposit', 'refund', 'fine'], true) ||
            $amount === false || $amount <= 0 || $amount > 99999999.99 ||
            !in_array($method, ['Cash', 'GCash', 'Maya', 'Other'], true) || strlen($reference) > 120) {
            respond(422, ['error' => 'Choose a rental and payment type, enter a positive amount, and select a valid payment method.']);
        }
        $db->beginTransaction();
        $rental = $db->prepare(
            'SELECT r.id, r.user_id, r.deposit, r.daily_rate, r.start_date, r.due_date, r.status, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id FOR UPDATE'
        );
        $rental->execute(['id' => $rentalId]);
        $rentalRow = $rental->fetch();
        if (!$rentalRow) {
            $db->rollBack();
            respond(404, ['error' => 'The selected rental could not be found.']);
        }
        if (!can_admin_manage_item($db, $admin, $rentalRow['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only record payments for your own items.']);
        }
        if ($type === 'rental_fee' || $type === 'deposit') {
            $expected = (float)$rentalRow['deposit'];
            if ($type === 'rental_fee') {
                $duration = max(1, (int)(new DateTimeImmutable($rentalRow['start_date']))->diff(
                    new DateTimeImmutable($rentalRow['due_date'])
                )->days);
                $expected = round((float)$rentalRow['daily_rate'] * $duration, 2);
            }
            $paidQuery = $db->prepare(
                'SELECT COALESCE(SUM(amount), 0) FROM payment_records
                 WHERE rental_id = :id AND payment_type = :type AND voided_at IS NULL'
            );
            $paidQuery->execute(['id' => $rentalId, 'type' => $type]);
            $remaining = max(0, $expected - (float)$paidQuery->fetchColumn());
            if ($amount > $remaining) {
                $db->rollBack();
                respond(422, ['error' => 'This amount exceeds the remaining ' .
                    ($type === 'rental_fee' ? 'rental fee' : 'deposit') . ' balance of ₱' .
                    number_format($remaining, 2) . '.']);
            }
        }
        if ($type === 'refund') {
            if ($rentalRow['status'] !== 'returned') {
                $db->rollBack();
                respond(409, ['error' => 'A deposit refund can only be recorded after the rental has been returned and inspected.']);
            }
            $balances = $db->prepare(
                "SELECT
                   COALESCE(SUM(CASE WHEN payment_type = 'deposit' THEN amount ELSE 0 END), 0) AS deposits,
                   COALESCE(SUM(CASE WHEN payment_type = 'refund' THEN amount ELSE 0 END), 0) AS refunds
                 FROM payment_records WHERE rental_id = :id AND voided_at IS NULL"
            );
            $balances->execute(['id' => $rentalId]);
            $balance = $balances->fetch();
            $returnQuery = $db->prepare(
                'SELECT condition_on_return FROM rental_returns WHERE rental_id = :id'
            );
            $returnQuery->execute(['id' => $rentalId]);
            $returnCondition = $returnQuery->fetchColumn();
            if (!in_array($returnCondition, ['Excellent', 'Good', 'Fair', 'Damaged'], true)) {
                $db->rollBack();
                respond(409, ['error' => 'A completed return inspection is required before recording a deposit refund.']);
            }
            $damageQuery = $db->prepare(
                'SELECT COUNT(*) AS report_count,
                        SUM(CASE WHEN assessed_cost IS NULL THEN 1 ELSE 0 END) AS unassessed_count,
                        COALESCE(SUM(assessed_cost), 0) AS assessed_total
                 FROM damage_reports WHERE rental_id = :id'
            );
            $damageQuery->execute(['id' => $rentalId]);
            $damageBalance = $damageQuery->fetch();
            if ((int)$damageBalance['unassessed_count'] > 0) {
                $db->rollBack();
                respond(409, ['error' => 'Assess all damage/loss reports before recording the deposit refund.']);
            }
            $depositCredit = min((float)$rentalRow['deposit'], (float)$balance['deposits']);
            $expectedRefund = max(0, $depositCredit - (float)$damageBalance['assessed_total']);
            $remainingRefund = $expectedRefund - (float)$balance['refunds'];
            if ($remainingRefund <= 0 || abs($amount - $remainingRefund) > 0.009) {
                $db->rollBack();
                respond(422, ['error' => 'Record the remaining deposit refund of ₱' .
                    number_format(max(0, $remainingRefund), 2) . ' after damage/loss assessment.']);
            }
        }
        if ($reference !== '') {
            $duplicate = $db->prepare(
                'SELECT id FROM payment_records
                 WHERE rental_id = :rental_id AND payment_type = :payment_type
                   AND reference = :reference AND voided_at IS NULL LIMIT 1'
            );
            $duplicate->execute([
                'rental_id' => $rentalId,
                'payment_type' => $type,
                'reference' => $reference,
            ]);
            if ($duplicate->fetchColumn()) {
                $db->rollBack();
                respond(409, ['error' => 'This transaction reference is already recorded for this rental and payment type.']);
            }
        }
        $insert = $db->prepare(
            'INSERT INTO payment_records (rental_id, recorded_by, payment_type, amount, method, reference)
             VALUES (:rental_id, :recorded_by, :payment_type, :amount, :method, :reference)'
        );
        $insert->execute([
            'rental_id' => $rentalId,
            'recorded_by' => $admin['id'],
            'payment_type' => $type,
            'amount' => $amount,
            'method' => $method,
            'reference' => $reference === '' ? null : $reference,
        ]);
        if ($type === 'deposit' || $type === 'fine' || $type === 'refund') {
            sync_damage_report_settlement($db, (int)$rentalId);
        }
        if ($type === 'fine') {
            $eligibility = rental_eligibility($db, (int)$rentalRow['user_id']);
            $db->prepare(
                'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
                 VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
            )->execute([
                'user_id' => $rentalRow['user_id'],
                'rental_id' => $rentalId,
                'subject' => 'Fine payment recorded',
                'message' => 'A fine payment of ₱' . number_format((float)$amount, 2) .
                    ' was recorded for rental LN-' . $rentalId . '. ' .
                    ($eligibility['eligible']
                        ? 'Your account has no remaining rental holds.'
                        : 'Your account remains on hold: ' . implode(' ', $eligibility['reasons'])),
                'created_by' => $admin['id'],
            ]);
        }
        $db->commit();
        respond(201, ['id' => (string)$db->lastInsertId()]);
    }

    if ($action === 'overdue-broadcast' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        sync_overdue_records($db);
        $overdueSql = "SELECT r.id, r.user_id AS userId, r.due_date AS dueDate,
                    u.full_name AS student, i.name AS item
             FROM overdue_records o
             JOIN rentals r ON r.id = o.rental_id
             JOIN users u ON u.id = r.user_id
             JOIN inventory i ON i.id = r.inventory_id
             WHERE o.status = 'open' AND r.status = 'active'";
        $overdueParams = [];
        if (!is_system_owner($admin)) {
            $overdueSql .= ' AND i.owner_user_id = :owner_user_id';
            $overdueParams['owner_user_id'] = admin_owner_user_id($db, $admin);
        }
        $overdueSql .= ' ORDER BY r.user_id, r.due_date';
        $overdueStmt = $db->prepare($overdueSql);
        $overdueStmt->execute($overdueParams);
        $overdue = $overdueStmt->fetchAll();
        $byUser = [];
        foreach ($overdue as $rental) {
            $userId = (int)$rental['userId'];
            if (!isset($byUser[$userId])) {
                $byUser[$userId] = ['student' => $rental['student'], 'rentals' => []];
            }
            $byUser[$userId]['rentals'][] = $rental;
        }
        if (!$byUser) {
            respond(200, ['sent' => 0, 'message' => 'There are no overdue rentals to notify.']);
        }
        $insert = $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        );
        $db->beginTransaction();
        foreach ($byUser as $userId => $recipient) {
            foreach ($recipient['rentals'] as $rental) {
                $insert->execute([
                    'user_id' => $userId,
                    'rental_id' => $rental['id'],
                    'subject' => 'Overdue rental reminder',
                    'message' => 'Your rental of ' . $rental['item'] . ' (LN-' . $rental['id'] .
                        ') was due on ' . $rental['dueDate'] . '. Please contact rental staff to arrange its return.',
                    'created_by' => $admin['id'],
                ]);
            }
        }
        $db->commit();
        $emailsSent = 0;
        foreach ($byUser as $userId => $recipient) {
            $userRow = $db->prepare("SELECT email, full_name FROM users WHERE id = :id");
            $userRow->execute(['id' => $userId]);
            $userInfo = $userRow->fetch();
            if ($userInfo && !empty($userInfo['email'])) {
                $items = implode(', ', array_map(fn($r) => $r['item'] . ' (LN-' . $r['id'] . ')', $recipient['rentals']));
                $msg = 'Your rental(s) are OVERDUE: ' . $items . '. Please return them immediately to avoid further penalties.';
                $html = build_email_html($userInfo['full_name'], 'Overdue Rental Reminder', $msg);
                if (send_gmail($userInfo['email'], $userInfo['full_name'], '⚠ Overdue Rental Reminder — ₱aldo', $html)) {
                    $emailsSent++;
                }
            }
        }
        respond(201, [
            'sent'        => count($overdue),
            'recipients'  => count($byUser),
            'emails_sent' => $emailsSent,
            'email_configured' => GMAIL_USER !== '' && GMAIL_APP_PASSWORD !== '',
        ]);
    }

    if ($action === 'due-today-broadcast' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        $dueSql = "SELECT r.id, r.user_id AS userId, r.due_date AS dueDate,
                    u.full_name AS student, i.name AS item
             FROM rentals r
             JOIN users u ON u.id = r.user_id
             JOIN inventory i ON i.id = r.inventory_id
             WHERE r.status = 'active' AND r.due_date = CURDATE()";
        $dueParams = [];
        if (!is_system_owner($admin)) {
            $dueSql .= ' AND i.owner_user_id = :owner_user_id';
            $dueParams['owner_user_id'] = admin_owner_user_id($db, $admin);
        }
        $dueSql .= ' ORDER BY r.user_id, r.due_date';
        $dueStmt = $db->prepare($dueSql);
        $dueStmt->execute($dueParams);
        $dueToday = $dueStmt->fetchAll();
        $byUser = [];
        foreach ($dueToday as $rental) {
            $userId = (int)$rental['userId'];
            if (!isset($byUser[$userId])) {
                $byUser[$userId] = ['student' => $rental['student'], 'rentals' => []];
            }
            $byUser[$userId]['rentals'][] = $rental;
        }
        if (!$byUser) {
            respond(200, ['sent' => 0, 'recipients' => 0, 'message' => 'There are no active rentals due today to notify.']);
        }
        $insert = $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        );
        $db->beginTransaction();
        foreach ($byUser as $userId => $recipient) {
            foreach ($recipient['rentals'] as $rental) {
                $insert->execute([
                    'user_id' => $userId,
                    'rental_id' => $rental['id'],
                    'subject' => 'Due Today Reminder',
                    'message' => 'Friendly reminder: Your rental of ' . $rental['item'] . ' (LN-' . $rental['id'] .
                        ') is due today (' . $rental['dueDate'] . '). Please return equipment to the designated rental location at CTU Daanbantayan Campus on time.',
                    'created_by' => $admin['id'],
                ]);
            }
        }
        $db->commit();
        $emailsSent2 = 0;
        foreach ($byUser as $userId2 => $recipient2) {
            $userRow2 = $db->prepare("SELECT email, full_name FROM users WHERE id = :id");
            $userRow2->execute(['id' => $userId2]);
            $userInfo2 = $userRow2->fetch();
            if ($userInfo2 && !empty($userInfo2['email'])) {
                $items2 = implode(', ', array_map(fn($r) => $r['item'] . ' (LN-' . $r['id'] . ')', $recipient2['rentals']));
                $msg2 = 'Your rental(s) are due TODAY: ' . $items2 . '. Please return them before the end of day.';
                $html2 = build_email_html($userInfo2['full_name'], 'Return Due Today', $msg2);
                if (send_gmail($userInfo2['email'], $userInfo2['full_name'], '📅 Rental Due Today — ₱aldo', $html2)) {
                    $emailsSent2++;
                }
            }
        }
        respond(201, [
            'sent'        => count($dueToday),
            'recipients'  => count($byUser),
            'emails_sent' => $emailsSent2,
            'email_configured' => GMAIL_USER !== '' && GMAIL_APP_PASSWORD !== '',
        ]);
    }

    if ($action === 'deposit-refund-broadcast' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        $refundSql = "SELECT r.id, r.user_id AS userId, r.deposit AS deposit,
                    u.full_name AS student, i.name AS item, rr.condition_on_return AS returnCondition,
                    COALESCE(refunds.total, 0) AS refundAmount
             FROM rentals r
             JOIN users u ON u.id = r.user_id
             JOIN inventory i ON i.id = r.inventory_id
             JOIN rental_returns rr ON rr.rental_id = r.id
             JOIN (
               SELECT rental_id, SUM(amount) AS total FROM payment_records
               WHERE payment_type = 'refund' AND voided_at IS NULL GROUP BY rental_id
             ) refunds ON refunds.rental_id = r.id
             WHERE r.status = 'returned'
               AND NOT EXISTS (
                 SELECT 1 FROM notifications n
                 WHERE n.rental_id = r.id AND n.subject = 'Deposit Refund Receipt'
               )";
        $refundParams = [];
        if (!is_system_owner($admin)) {
            $refundSql .= ' AND i.owner_user_id = :owner_user_id';
            $refundParams['owner_user_id'] = admin_owner_user_id($db, $admin);
        }
        $refundSql .= ' ORDER BY r.returned_at DESC LIMIT 50';
        $refundStmt = $db->prepare($refundSql);
        $refundStmt->execute($refundParams);
        $returnedRentals = $refundStmt->fetchAll();
        $byUser = [];
        foreach ($returnedRentals as $rental) {
            $userId = (int)$rental['userId'];
            if (!isset($byUser[$userId])) {
                $byUser[$userId] = ['student' => $rental['student'], 'rentals' => []];
            }
            $byUser[$userId]['rentals'][] = $rental;
        }
        if (!$byUser) {
            respond(200, ['sent' => 0, 'recipients' => 0, 'message' => 'There are no unnotified, recorded deposit refunds to notify.']);
        }
        $insert = $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        );
        $db->beginTransaction();
        $count = 0;
        foreach ($byUser as $userId => $recipient) {
            foreach ($recipient['rentals'] as $rental) {
                $refundAmt = number_format((float)$rental['refundAmount'], 2);
                $insert->execute([
                    'user_id' => $userId,
                    'rental_id' => $rental['id'],
                    'subject' => 'Deposit Refund Receipt',
                    'message' => 'A refund of ₱' . $refundAmt . ' for ' . $rental['item'] . ' (LN-' . $rental['id'] .
                        ') was recorded by rental staff after return inspection (' . $rental['returnCondition'] . '). Contact staff if you have questions.',
                    'created_by' => $admin['id'],
                ]);
                $count++;
            }
        }
        $db->commit();
        $emailsSentRefund = 0;
        foreach ($byUser as $userId => $recipient) {
            $userQuery = $db->prepare('SELECT email, full_name FROM users WHERE id = :id');
            $userQuery->execute(['id' => $userId]);
            $userInfo = $userQuery->fetch();
            if (!$userInfo || empty($userInfo['email'])) continue;
            $refundSummary = implode('; ', array_map(function ($rental) {
                return $rental['item'] . ' (LN-' . $rental['id'] . '): ₱' .
                    number_format((float)$rental['refundAmount'], 2);
            }, $recipient['rentals']));
            $html = build_email_html(
                $userInfo['full_name'],
                'Deposit refund recorded',
                'Your rental staff recorded these deposit refunds: ' . $refundSummary . '.'
            );
            if (send_gmail($userInfo['email'], $userInfo['full_name'], 'Deposit refund recorded — ₱aldo', $html)) {
                $emailsSentRefund++;
            }
        }
        respond(201, [
            'sent' => $count,
            'recipients' => count($byUser),
            'emails_sent' => $emailsSentRefund,
            'email_configured' => GMAIL_USER !== '' && GMAIL_APP_PASSWORD !== '',
        ]);
    }

    if ($action === 'custom-notification' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        $data = request_data();
        $recipient = trim((string)($data['recipient'] ?? ''));
        $subject = required_string($data, 'subject', 190);
        $message = required_string($data, 'message', 2000);

        if ($recipient === '' || strtolower($recipient) === 'all') {
            $userRows = $db->query(
                "SELECT id, full_name, email FROM users WHERE role = 'student'"
            )->fetchAll();
        } else {
            $findUser = $db->prepare("SELECT id, full_name, email FROM users WHERE LOWER(student_id) = LOWER(:rec_id) OR LOWER(email) = LOWER(:rec_email) LIMIT 1");
            $findUser->execute(['rec_id' => $recipient, 'rec_email' => $recipient]);
            $singleUser = $findUser->fetch();
            if (!$singleUser) {
                respond(404, ['error' => 'No student found with Student ID or email: ' . $recipient]);
            }
            $userRows = [$singleUser];
        }

        if (!$userRows) {
            respond(404, ['error' => 'No student accounts found.']);
        }

        $insert = $db->prepare(
            'INSERT INTO notifications (user_id, subject, message, created_by)
             VALUES (:user_id, :subject, :message, :created_by)'
        );
        $db->beginTransaction();
        foreach ($userRows as $u) {
            $insert->execute([
                'user_id' => (int)$u['id'],
                'subject' => $subject,
                'message' => $message,
                'created_by' => $admin['id'],
            ]);
        }
        $db->commit();

        $emailsSent = 0;
        foreach ($userRows as $u) {
            if (!empty($u['email'])) {
                $html = build_email_html($u['full_name'], $subject, $message);
                if (send_gmail($u['email'], $u['full_name'], $subject . ' — ₱aldo', $html)) {
                    $emailsSent++;
                }
            }
        }

        respond(201, [
            'sent' => count($userRows),
            'emails_sent' => $emailsSent,
            'email_configured' => GMAIL_USER !== '' && GMAIL_APP_PASSWORD !== '',
            'message' => 'In-app notice saved for ' . count($userRows) . ' student(s). Gmail accepted: ' .
                $emailsSent . '.'
        ]);
    }

    if ($action === 'notifications' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $user = require_user();
        $statement = $db->prepare(
            'SELECT id, subject, message, DATE_FORMAT(created_at, "%Y-%m-%d %H:%i") AS date,
                    read_at IS NULL AS unread
             FROM notifications WHERE user_id = :user_id ORDER BY created_at DESC LIMIT 100'
        );
        $statement->execute(['user_id' => $user['id']]);
        respond(200, ['notifications' => $statement->fetchAll()]);
    }

    if ($action === 'notifications-read' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $user = require_user();
        $statement = $db->prepare(
            'UPDATE notifications SET read_at = NOW() WHERE user_id = :user_id AND read_at IS NULL'
        );
        $statement->execute(['user_id' => $user['id']]);
        respond(200, ['updated' => $statement->rowCount()]);
    }

    if ($action === 'rentals' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $user = current_user();
        if ($user === null) {
            respond(401, ['error' => 'Please log in to continue.']);
        }
        require_hub_open($db);
        ensure_rental_contact_station_columns($db);
        ensure_overdue_assessment_columns($db);
        sync_overdue_records($db);
        $data = request_data();
        $targetUserId = (int)$user['id'];
        $itemId = filter_var($data['itemId'] ?? null, FILTER_VALIDATE_INT);
        $days = filter_var($data['days'] ?? null, FILTER_VALIDATE_INT);
        $paymentMethod = (string)($data['paymentMethod'] ?? '');
        $startDate = (string)($data['startDate'] ?? '');
        $contactPhone = required_string($data, 'contactPhone', 30);
        $pickupStation = required_string($data, 'pickupStation', 100);
        $settings = $db->query(
            'SELECT max_duration_days, deposit_percent FROM system_settings WHERE id = 1'
        )->fetch();
        if (!$settings) {
            throw new RuntimeException('System settings row is missing.');
        }
        $maxDuration = (int)$settings['max_duration_days'];
        if ($days > $maxDuration) {
            respond(422, ['error' => 'Rental duration of ' . $days . ' days exceeds the campus limit of ' . $maxDuration . ' days. Maximum allowed is ' . $maxDuration . ' days.']);
        }
        if (!$itemId || !$days || $days < 1 ||
            !valid_iso_date($startDate) ||
            !in_array($paymentMethod, ['Cash', 'GCash', 'Maya'], true)) {
            respond(422, ['error' => 'Choose an item, a valid start date, a duration from 1 to ' . $maxDuration . ' days, and a valid payment method.']);
        }
        if (!valid_contact_phone($contactPhone) ||
            !in_array($pickupStation, RENTAL_STATIONS, true)) {
            respond(422, ['error' => 'Enter a valid contact number and choose a pickup station from the list.']);
        }
        if ($startDate < date('Y-m-d')) {
            respond(422, ['error' => 'The selected rental start date has passed. Choose today or a future date using Philippine Time.']);
        }
        if ($startDate === date('Y-m-d') &&
            preg_match('/-\s*(\d{1,2}):(\d{2})\s*(AM|PM)\s*$/i', (string)($data['pickupTime'] ?? ''), $slotEnd)) {
            $endHour = ((int)$slotEnd[1] % 12) + (strtoupper($slotEnd[3]) === 'PM' ? 12 : 0);
            if ($endHour * 60 + (int)$slotEnd[2] <= (int)date('G') * 60 + (int)date('i')) {
                respond(422, ['error' => 'That pickup time slot has already ended today. Choose a later slot or a future date.']);
            }
        }
        $dueDate = (new DateTimeImmutable($startDate))->modify('+' . $days . ' days')->format('Y-m-d');
        $db->beginTransaction();
        $userLock = $db->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE');
        $userLock->execute(['id' => $targetUserId]);
        if (!$userLock->fetchColumn()) {
            $db->rollBack();
            respond(401, ['error' => 'Your account could not be verified. Please log in again.']);
        }
        $eligibility = rental_eligibility($db, $targetUserId);
        if (!$eligibility['eligible']) {
            $db->rollBack();
            respond(409, [
                'error' => 'You cannot request another rental yet: ' . implode(' ', $eligibility['reasons']),
            ]);
        }
        $itemQuery = $db->prepare('SELECT id, daily_rate FROM inventory WHERE id = :id AND is_active = 1 FOR UPDATE');
        $itemQuery->execute(['id' => $itemId]);
        $item = $itemQuery->fetch();
        if (!$item) {
            $db->rollBack();
            respond(404, ['error' => 'The selected item no longer exists.']);
        }
        if (available_units_for_period($db, (int)$itemId, $startDate, $dueDate) < 1) {
            $db->rollBack();
            respond(409, ['error' => 'This item is unavailable for the selected dates. Choose another date or item.']);
        }
        $depositAmount = round(
            (float)$item['daily_rate'] * $days * ((float)$settings['deposit_percent'] / 100),
            2
        );
        $pickupTime = trim((string)($data['pickupTime'] ?? '09:00 AM'));
        if (empty($pickupTime)) $pickupTime = '09:00 AM';
        $returnTime = trim((string)($data['returnTime'] ?? '05:00 PM'));
        if (empty($returnTime)) $returnTime = '05:00 PM';

        $insert = $db->prepare(
            "INSERT INTO rentals (user_id, inventory_id, start_date, due_date, contact_phone, pickup_station, pickup_time, return_time, daily_rate, deposit, payment_method, status)
             VALUES (:user_id, :inventory_id, :start_date, :due_date, :contact_phone, :pickup_station, :pickup_time, :return_time, :daily_rate, :deposit, :payment_method, :status)"
        );
        $insert->bindValue(':user_id', $targetUserId, PDO::PARAM_INT);
        $insert->bindValue(':inventory_id', $itemId, PDO::PARAM_INT);
        $insert->bindValue(':start_date', $startDate);
        $insert->bindValue(':due_date', $dueDate);
        $insert->bindValue(':contact_phone', $contactPhone);
        $insert->bindValue(':pickup_station', $pickupStation);
        $insert->bindValue(':pickup_time', $pickupTime);
        $insert->bindValue(':return_time', $returnTime);
        $insert->bindValue(':daily_rate', $item['daily_rate']);
        $insert->bindValue(':deposit', $depositAmount);
        $insert->bindValue(':payment_method', $paymentMethod);
        $insert->bindValue(':status', 'pending');
        $insert->execute();
        $rentalId = (int)$db->lastInsertId();

        $db->commit();
        respond(201, [
            'rentalId' => $rentalId,
            'status' => 'pending',
            'startDate' => $startDate,
            'dueDate' => $dueDate,
            'rentalFee' => round((float)$item['daily_rate'] * $days, 2),
            'deposit' => $depositAmount,
        ]);
    }

    if ($action === 'rental-request' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        $data = request_data();
        $rentalId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $decision = (string)($data['decision'] ?? '');
        if (!$rentalId || !in_array($decision, ['approve', 'reject'], true)) {
            respond(422, ['error' => 'Choose a valid rental request and approval decision.']);
        }
        $db->beginTransaction();
        $requestQuery = $db->prepare(
            'SELECT r.id, r.user_id, r.inventory_id, r.start_date, r.due_date, r.status, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id FOR UPDATE'
        );
        $requestQuery->execute(['id' => $rentalId]);
        $request = $requestQuery->fetch();
        if (!$request || $request['status'] !== 'pending') {
            $db->rollBack();
            respond(409, ['error' => 'This request is no longer pending review. Refresh the rental list.']);
        }
        if (!can_admin_manage_item($db, $admin, $request['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only approve or reject requests for your own items.']);
        }
        if ($decision === 'approve') {
            $eligibility = rental_eligibility($db, (int)$request['user_id']);
            if (!$eligibility['eligible']) {
                $db->rollBack();
                respond(409, [
                    'error' => 'This student has a rental hold: ' . implode(' ', $eligibility['reasons']),
                ]);
            }
            if ($request['start_date'] < date('Y-m-d')) {
                $db->rollBack();
                respond(409, ['error' => 'The requested start date has passed. Ask the student to submit a new request with a future date.']);
            }
            $inventoryLock = $db->prepare('SELECT id FROM inventory WHERE id = :id FOR UPDATE');
            $inventoryLock->execute(['id' => $request['inventory_id']]);
            if (available_units_for_period(
                $db,
                (int)$request['inventory_id'],
                (string)$request['start_date'],
                (string)$request['due_date'],
                (int)$request['id']
            ) < 1) {
                $db->rollBack();
                respond(409, ['error' => 'No units are available for this request’s dates. Reject the request or contact the student.']);
            }
        }
        $nextStatus = $decision === 'approve' ? 'approved' : 'rejected';
        $update = $db->prepare('UPDATE rentals SET status = :status WHERE id = :id AND status = \'pending\'');
        $update->execute(['status' => $nextStatus, 'id' => $rentalId]);
        $subject = $decision === 'approve' ? 'Rental request approved' : 'Rental request rejected';
        $message = $decision === 'approve'
            ? 'Your rental request has been approved. Please coordinate payment and item pickup with the administrator.'
            : 'Your rental request was reviewed and rejected. Please contact the administrator if you need more information.';
        $notify = $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        );
        $notify->execute([
            'user_id' => $request['user_id'],
            'rental_id' => $rentalId,
            'subject' => $subject,
            'message' => $message,
            'created_by' => $admin['id'],
        ]);
        $db->commit();
        respond(200, ['ok' => true, 'status' => $nextStatus]);
    }

    if ($action === 'rental-cancel' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        $admin = require_admin();
        $data = request_data();
        $rentalId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$rentalId) {
            respond(422, ['error' => 'Choose a valid rental.']);
        }
        $db->beginTransaction();
        $q = $db->prepare(
            'SELECT r.id, r.user_id, r.status, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id FOR UPDATE'
        );
        $q->execute(['id' => $rentalId]);
        $rental = $q->fetch();
        if (!$rental || $rental['status'] !== 'approved') {
            $db->rollBack();
            respond(409, ['error' => 'Only approved rentals that have not been picked up can be cancelled. Refresh the rental list.']);
        }
        if (!can_admin_manage_item($db, $admin, $rental['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only cancel rentals for your own items.']);
        }
        $db->prepare("UPDATE rentals SET status = 'rejected' WHERE id = :id AND status = 'approved'")
            ->execute(['id' => $rentalId]);
        $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        )->execute([
            'user_id' => $rental['user_id'],
            'rental_id' => $rentalId,
            'subject' => 'Rental cancelled',
            'message' => 'Your approved rental (LN-' . $rentalId . ') was cancelled by the administrator. Please contact the administrator if you need more information.',
            'created_by' => $admin['id'],
        ]);
        $db->commit();
        respond(200, ['ok' => true, 'status' => 'rejected']);
    }

    if ($action === 'rental-confirm' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $user = require_user();
        $data = request_data();
        $rentalId = filter_var($data['id'] ?? ($_GET['id'] ?? null), FILTER_VALIDATE_INT);
        if (!$rentalId) {
            respond(422, ['error' => 'A valid rental request ID is required.']);
        }
        $stmt = $db->prepare('SELECT id, user_id, status FROM rentals WHERE id = :id');
        $stmt->execute(['id' => $rentalId]);
        $rental = $stmt->fetch();
        if (!$rental || (int)$rental['user_id'] !== (int)$user['id']) {
            respond(404, ['error' => 'Rental request not found.']);
        }
        if (!in_array($rental['status'], ['returned', 'rejected'], true)) {
            respond(409, ['error' => 'Only returned or rejected rentals can be confirmed.']);
        }
        $update = $db->prepare('UPDATE rentals SET student_confirmed_at = NOW() WHERE id = :id AND user_id = :user_id');
        $update->execute(['id' => $rentalId, 'user_id' => $user['id']]);
        respond(200, ['ok' => true]);
    }

    if ($action === 'rental-pickup' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        ensure_overdue_assessment_columns($db);
        sync_overdue_records($db);
        $data = request_data();
        $rentalId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$rentalId) {
            respond(422, ['error' => 'A valid approved rental is required.']);
        }
        $db->beginTransaction();
        $rentalQuery = $db->prepare(
            'SELECT r.id, r.user_id, r.start_date, r.due_date, r.daily_rate, r.deposit, r.payment_method, r.status, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id FOR UPDATE'
        );
        $rentalQuery->execute(['id' => $rentalId]);
        $rental = $rentalQuery->fetch();
        if (!$rental || $rental['status'] !== 'approved') {
            $db->rollBack();
            respond(409, ['error' => 'Only approved rentals can be marked as picked up.']);
        }
        if (!can_admin_manage_item($db, $admin, $rental['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only manage pickups for your own items.']);
        }
        if ($rental['start_date'] > date('Y-m-d')) {
            $db->rollBack();
            respond(409, ['error' => 'Pickup can only be recorded on or after the approved rental start date.']);
        }
        $duration = max(1, (int)(new DateTimeImmutable($rental['start_date']))->diff(
            new DateTimeImmutable($rental['due_date'])
        )->days);
        $requiredFee = round((float)$rental['daily_rate'] * $duration, 2);
        $paymentsQuery = $db->prepare(
            "SELECT payment_type, COALESCE(SUM(amount), 0) AS total
             FROM payment_records WHERE rental_id = :id AND voided_at IS NULL
               AND payment_type IN ('rental_fee', 'deposit')
             GROUP BY payment_type"
        );
        $paymentsQuery->execute(['id' => $rentalId]);
        $paid = ['rental_fee' => 0.0, 'deposit' => 0.0];
        foreach ($paymentsQuery->fetchAll() as $payment) {
            $paid[$payment['payment_type']] = (float)$payment['total'];
        }
        if ($paid['rental_fee'] < $requiredFee || $paid['deposit'] < (float)$rental['deposit']) {
            $db->rollBack();
            respond(409, ['error' => 'Record and verify the full rental fee and security deposit in Payment Management before pickup.']);
        }
        $update = $db->prepare('UPDATE rentals SET status = \'active\', picked_up_at = NOW() WHERE id = :id AND status = \'approved\'');
        $update->execute(['id' => $rentalId]);
        $db->commit();
        respond(200, ['ok' => true, 'status' => 'active']);
    }

    if ($action === 'rental-time-override' && $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        require_method('PATCH');
        $admin = require_admin();
        $data = request_data();
        $rentalId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $pickupTime = trim((string)($data['pickupTime'] ?? ''));
        $returnTime = trim((string)($data['returnTime'] ?? ''));
        $dueDate = trim((string)($data['dueDate'] ?? ''));
        if (!$rentalId) {
            respond(422, ['error' => 'A valid rental ID is required.']);
        }
        $fields = [];
        $params = ['id' => $rentalId];
        if (!empty($pickupTime)) {
            $fields[] = 'pickup_time = :pickup_time';
            $params['pickup_time'] = $pickupTime;
        }
        if (!empty($returnTime)) {
            $fields[] = 'return_time = :return_time';
            $params['return_time'] = $returnTime;
        }
        if (!empty($dueDate) && valid_iso_date($dueDate)) {
            $fields[] = 'due_date = :due_date';
            $params['due_date'] = $dueDate;
        }
        if (empty($fields)) {
            respond(422, ['error' => 'No valid changes were provided.']);
        }
        $ownerCheck = $db->prepare(
            'SELECT i.owner_user_id FROM rentals r JOIN inventory i ON i.id = r.inventory_id WHERE r.id = :id'
        );
        $ownerCheck->execute(['id' => $rentalId]);
        $ownerRow = $ownerCheck->fetch();
        if (!$ownerRow) {
            respond(404, ['error' => 'Rental not found.']);
        }
        if (!can_admin_manage_item($db, $admin, $ownerRow['owner_user_id'])) {
            respond(403, ['error' => 'You can only adjust schedule times for your own items.']);
        }
        $sql = 'UPDATE rentals SET ' . implode(', ', $fields) . ' WHERE id = :id';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        sync_overdue_records($db);
        respond(200, ['ok' => true]);
    }

    if ($action === 'inventory' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        require_method('POST');
        $admin = require_admin();
        $ownerUserId = null;
        if (!is_system_owner($admin)) {
            $ownerUserId = admin_owner_user_id($db, $admin);
            if ($ownerUserId <= 0) {
                respond(403, ['error' => 'Linked user account not found for this administrator.']);
            }
        }
        $data = request_data();
        $name = required_string($data, 'name', 190);
        $category = required_string($data, 'category', 30);
        $description = required_string($data, 'desc', 2000);
        $categoryLabel = required_string($data, 'catLabel', 100);
        $condition = (string)($data['condition'] ?? 'Good');
        $specs = $data['specs'] ?? [];
        $dailyRate = filter_var($data['dailyRate'] ?? null, FILTER_VALIDATE_FLOAT);
        $deposit = filter_var($data['deposit'] ?? null, FILTER_VALIDATE_FLOAT);
        $total = filter_var($data['total'] ?? null, FILTER_VALIDATE_INT);
        if (!valid_category($category) || !in_array($condition, ['Excellent', 'Good', 'Fair'], true) ||
            !is_array($specs) || $dailyRate === false || $dailyRate < 0 || $deposit === false || $deposit < 0 ||
            $total === false || $total < 1) {
            respond(422, ['error' => 'Check the category, condition, rate, deposit, stock, and item specifications.']);
        }
        $statement = $db->prepare(
            'INSERT INTO inventory (name, category, category_label, description, specs, daily_rate, deposit, stock_total, item_condition, owner_user_id)
             VALUES (:name, :category, :category_label, :description, :specs, :daily_rate, :deposit, :stock_total, :item_condition, :owner_user_id)'
        );
        $statement->execute([
            'name' => $name, 'category' => $category, 'category_label' => $categoryLabel,
            'description' => $description, 'specs' => json_encode(array_values($specs), JSON_UNESCAPED_UNICODE),
            'daily_rate' => $dailyRate, 'deposit' => $deposit, 'stock_total' => $total,
            'item_condition' => $condition, 'owner_user_id' => $ownerUserId,
        ]);
        respond(201, ['id' => (string)$db->lastInsertId()]);
    }

    if (in_array($action, ['inventory-update', 'inventory-delete'], true)) {
        $admin = require_admin();
        $itemId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$itemId) {
            respond(422, ['error' => 'A valid item ID is required.']);
        }
        $itemOwnerStmt = $db->prepare('SELECT owner_user_id FROM inventory WHERE id = :id AND is_active = 1');
        $itemOwnerStmt->execute(['id' => $itemId]);
        $itemOwnerRow = $itemOwnerStmt->fetch();
        if (!$itemOwnerRow) {
            respond(404, ['error' => 'Item not found.']);
        }
        if (!can_admin_manage_item($db, $admin, $itemOwnerRow['owner_user_id'])) {
            respond(403, ['error' => 'You can only manage your own inventory items.']);
        }
        if ($action === 'inventory-delete') {
            require_method('DELETE');
            $reserved = $db->prepare("SELECT COUNT(*) FROM rentals WHERE inventory_id = :id AND status IN ('pending', 'approved', 'active')");
            $reserved->execute(['id' => $itemId]);
            if ((int)$reserved->fetchColumn() > 0) {
                respond(409, ['error' => 'Items with pending requests or unreturned rentals cannot be deleted.']);
            }
            $statement = $db->prepare('UPDATE inventory SET is_active = 0 WHERE id = :id AND is_active = 1');
            $statement->execute(['id' => $itemId]);
            if (!$statement->rowCount()) {
                respond(404, ['error' => 'Item not found.']);
            }
            respond(200, ['ok' => true]);
        }
        require_method('PUT');
        $data = request_data();
        $name = required_string($data, 'name', 190);
        $category = required_string($data, 'category', 30);
        $description = required_string($data, 'desc', 2000);
        $categoryLabel = required_string($data, 'catLabel', 100);
        $condition = (string)($data['condition'] ?? 'Good');
        $specs = $data['specs'] ?? [];
        $dailyRate = filter_var($data['dailyRate'] ?? null, FILTER_VALIDATE_FLOAT);
        $deposit = filter_var($data['deposit'] ?? null, FILTER_VALIDATE_FLOAT);
        $total = filter_var($data['total'] ?? null, FILTER_VALIDATE_INT);
        if (!valid_category($category) || !in_array($condition, ['Excellent', 'Good', 'Fair'], true) ||
            !is_array($specs) || $dailyRate === false || $dailyRate < 0 || $deposit === false || $deposit < 0 ||
            $total === false || $total < 1) {
            respond(422, ['error' => 'Check the category, condition, rate, deposit, stock, and item specifications.']);
        }
        $active = $db->prepare("SELECT COUNT(*) FROM rentals WHERE inventory_id = :id AND status = 'active'");
        $active->execute(['id' => $itemId]);
        if ($total < (int)$active->fetchColumn()) {
            respond(409, ['error' => 'Stock cannot be lower than the number of active rentals.']);
        }
        $statement = $db->prepare(
            'UPDATE inventory SET name=:name, category=:category, category_label=:category_label,
             description=:description, specs=:specs, daily_rate=:daily_rate, deposit=:deposit,
             stock_total=:stock_total, item_condition=:item_condition WHERE id=:id AND is_active=1'
        );
        $statement->execute([
            'id' => $itemId, 'name' => $name, 'category' => $category, 'category_label' => $categoryLabel,
            'description' => $description, 'specs' => json_encode(array_values($specs), JSON_UNESCAPED_UNICODE),
            'daily_rate' => $dailyRate, 'deposit' => $deposit, 'stock_total' => $total, 'item_condition' => $condition,
        ]);
        respond(200, ['ok' => true]);
    }

    if ($action === 'rental-return') {
        require_method('PATCH');
        $admin = require_admin();
        ensure_rental_contact_station_columns($db);
        ensure_overdue_assessment_columns($db);
        $data = request_data();
        $rentalId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $condition = (string)($data['condition'] ?? 'Good');
        $notes = trim((string)($data['notes'] ?? ''));
        $returnStation = trim((string)($data['returnStation'] ?? ''));
        if (!$rentalId || !in_array($condition, ['Excellent', 'Good', 'Fair', 'Damaged'], true) ||
            strlen($notes) > 2000 || !in_array($returnStation, RENTAL_STATIONS, true)) {
            respond(422, ['error' => 'Choose a valid rental, return station, return condition, and note of no more than 2,000 characters.']);
        }
        $db->beginTransaction();
        $rentalQuery = $db->prepare(
            'SELECT r.id, r.user_id, r.inventory_id, r.due_date, r.status, r.deposit, i.name AS item_name, i.owner_user_id
             FROM rentals r JOIN inventory i ON i.id = r.inventory_id
             WHERE r.id = :id FOR UPDATE'
        );
        $rentalQuery->execute(['id' => $rentalId]);
        $rental = $rentalQuery->fetch();
        if (!$rental || $rental['status'] !== 'active') {
            $db->rollBack();
            respond(404, ['error' => 'Active rental not found.']);
        }
        if (!can_admin_manage_item($db, $admin, $rental['owner_user_id'])) {
            $db->rollBack();
            respond(403, ['error' => 'You can only process returns for your own items.']);
        }
        $overdueInsert = $db->prepare(
            "INSERT INTO overdue_records (rental_id, days_overdue, status)
             SELECT id, DATEDIFF(CURDATE(), due_date), 'open'
             FROM rentals WHERE id = :rental_id AND due_date < CURDATE()
             ON DUPLICATE KEY UPDATE days_overdue = VALUES(days_overdue), status = 'open', resolved_at = NULL"
        );
        $overdueInsert->execute(['rental_id' => $rentalId]);
        $returnInsert = $db->prepare(
            'INSERT INTO rental_returns (rental_id, processed_by, return_station, condition_on_return, notes)
             VALUES (:rental_id, :processed_by, :return_station, :condition, :notes)'
        );
        $returnInsert->execute([
            'rental_id' => $rentalId,
            'processed_by' => $admin['id'],
            'return_station' => $returnStation,
            'condition' => $condition,
            'notes' => $notes === '' ? null : $notes,
        ]);
        $statement = $db->prepare(
            "UPDATE rentals SET status = 'returned', returned_at = NOW()
             WHERE id = :id AND status = 'active'"
        );
        $statement->execute(['id' => $rentalId]);
        $resolveOverdue = $db->prepare(
            "UPDATE overdue_records SET status = 'resolved', resolved_at = NOW()
             WHERE rental_id = :rental_id AND status = 'open'"
        );
        $resolveOverdue->execute(['rental_id' => $rentalId]);

        if ($condition === 'Damaged') {
            $damageInsert = $db->prepare(
                'INSERT INTO damage_reports (rental_id, reported_by, incident_type, description, status)
                 VALUES (:rental_id, :reported_by, "damaged", :description, "reported")'
            );
            $damageInsert->execute([
                'rental_id' => $rentalId,
                'reported_by' => $rental['user_id'],
                'description' => 'Returned in DAMAGED condition during hub check-in. Notes: ' . ($notes !== '' ? $notes : 'No extra notes provided.')
            ]);
        }

        $invCondition = $condition === 'Damaged' ? 'Fair' : $condition;
        if ($condition === 'Damaged') {
            $updateInv = $db->prepare(
                'UPDATE inventory SET item_condition = :cond, stock_total = GREATEST(stock_total - 1, 0)
                 WHERE id = :inv_id'
            );
        } else {
            $updateInv = $db->prepare('UPDATE inventory SET item_condition = :cond WHERE id = :inv_id');
        }
        $updateInv->execute(['cond' => $invCondition, 'inv_id' => $rental['inventory_id']]);

        $returnMessage = $condition === 'Damaged'
            ? 'Your return of ' . $rental['item_name'] . ' (LN-' . $rentalId .
                ') was recorded as Damaged. Staff will document repair/replacement cost and confirm any deposit refund or amount due. No charge or deposit deduction is automatic.'
            : 'Your return of ' . $rental['item_name'] . ' (LN-' . $rentalId . ') was recorded as ' . $condition .
                '. Your full deposit of ₱' . number_format((float)$rental['deposit'], 2) .
                ' is refundable. Staff will record the refund when it is actually issued.';
        $notify = $db->prepare(
            'INSERT INTO notifications (user_id, rental_id, subject, message, created_by)
             VALUES (:user_id, :rental_id, :subject, :message, :created_by)'
        );
        $notify->execute([
            'user_id' => $rental['user_id'],
            'rental_id' => $rentalId,
            'subject' => 'Rental return processed',
            'message' => $returnMessage,
            'created_by' => $admin['id'],
        ]);
        if ($condition === 'Damaged') {
            sync_damage_report_settlement($db, (int)$rentalId);
        }
        $db->commit();
        respond(200, ['ok' => true]);
    }

    respond(404, ['error' => 'Unknown API action.']);
} catch (Throwable $exception) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('API request failed: ' . $exception->getMessage());
    respond(500, ['error' => 'The request could not be completed. Check the PHP error log for details.']);
}
