<?php

require_once __DIR__ . '/../root/config.php';
require_once __DIR__ . '/../includes/quotation-status.php';

function apiResponse($status, $message, $data = [])
{
    http_response_code($status);
    echo json_encode([
        'status'  => $status === 200,
        'message' => $message,
        'data'    => $data
    ]);
    exit;
}

/**
 * Format currency without decimal points (e.g. ₹4,990)
 */
function formatCurrency($amount)
{
    return '₹' . number_format((float)$amount, 0);
}

function validatePasswordPolicy($password)
{
    if (empty($password)) {
        return 'Password is required.';
    }
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'Password must contain at least 1 number.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'Password must contain at least 1 uppercase letter.';
    }
    if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
        return 'Password must contain at least 1 special character.';
    }
    return '';
}

function getApiInput()
{
    // If $_POST is populated (e.g. multipart/form-data or form-urlencoded in POST), use it
    if (!empty($_POST)) {
        return $_POST;
    }

    $raw = file_get_contents('php://input');
    if (!empty($raw)) {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        $isJsonHeader = (stripos($contentType, 'application/json') !== false);
        $trimmed = trim($raw);
        $looksLikeJson = ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '['));

        if ($isJsonHeader || $looksLikeJson) {
            $input = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_SYNTAX) {
                // Try cleaning trailing commas
                $cleaned = preg_replace('/,\s*([\]}])/m', '$1', $raw);
                $input = json_decode($cleaned, true);
            }
            if (is_array($input)) {
                return $input;
            }
            if ($isJsonHeader) {
                apiResponse(400, 'Invalid JSON format in request body: ' . json_last_error_msg());
            }
        }
    }

    return is_array($_POST) ? $_POST : [];
}

/**
 * Extract pagination parameters from GET or POST payload
 * Returns [$page, $limit, $offset, $isPaginated]
 */
function getApiPaginationParams($input = [], $defaultLimit = 10)
{
    // Check page parameter: accept 'page' or 'current_page'
    $rawPage = $_GET['page'] ?? ($input['page'] ?? ($_GET['current_page'] ?? ($input['current_page'] ?? 1)));
    $page = intval($rawPage);
    if ($page < 1) {
        $page = 1;
    }

    // Check per_page / limit parameter: accept 'per_page' or 'limit'
    $rawLimit = $_GET['per_page'] ?? ($input['per_page'] ?? ($_GET['limit'] ?? ($input['limit'] ?? null)));
    if ($rawLimit === 'all' || $rawLimit === '-1') {
        $limit = 0;
    } elseif ($rawLimit !== null) {
        $limit = intval($rawLimit);
        if ($limit < 0) {
            $limit = 0;
        }
    } else {
        $limit = $defaultLimit;
    }

    $offset = ($page - 1) * max(0, $limit);
    $isPaginated = ($limit > 0);

    return [$page, $limit, $offset, $isPaginated];
}

/**
 * Build standardized pagination metadata block
 */
function buildApiPaginationData($page, $limit, $totalRecords)
{
    $perPage = ($limit > 0) ? (int)$limit : (int)$totalRecords;
    $totalPages = ($perPage > 0 && $totalRecords > 0) ? (int)ceil($totalRecords / $perPage) : 1;
    return [
        'current_page'  => (int)$page,
        'per_page'      => (int)$perPage,
        'total_records' => (int)$totalRecords,
        'total_pages'   => (int)$totalPages,
        'has_next_page' => ($limit > 0 && $page < $totalPages),
        'has_prev_page' => ($page > 1)
    ];
}

/**
 * Get temp state file path used to persist per-list name sort toggle direction across calls.
 */
function getApiSortToggleFilePath($stateKey)
{
    $baseDir = rtrim((string)sys_get_temp_dir(), "\\/");
    if ($baseDir === '' || !is_writable($baseDir)) {
        $baseDir = __DIR__ . '/../uploads';
    }
    $dir = $baseDir . DIRECTORY_SEPARATOR . 'oc_gst_sort_state';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return $dir . DIRECTORY_SEPARATOR . md5($stateKey) . '.txt';
}

/**
 * Resolve SQL ORDER BY clause from `filter` / `sort_by` and direction (`order`, `sort_order`, `sort`, etc.).
 * When `$toggleStateKey` is supplied and `filter=name` is called repeatedly without an explicit direction on page 1,
 * it alternates ASC -> DESC -> ASC, and resets when another filter/default is used.
 */
function resolveListSortOrderBy($input, $alias = 'q', $partyNameCol = 'q.party_name', $allowAmount = true, $toggleStateKey = '', $page = 1)
{
    $sortFilter = '';
    foreach ([$input['filter'] ?? null, $_GET['filter'] ?? null, $input['sort_by'] ?? null, $_GET['sort_by'] ?? null] as $cand) {
        $val = strtolower(trim((string)$cand));
        if ($val !== '') {
            $sortFilter = $val;
            break;
        }
    }

    $sortDir = 'ASC';
    $hasExplicitDir = false;
    $dirCandidates = [
        $input['order'] ?? null,
        $input['sort_order'] ?? null,
        $input['order_by'] ?? null,
        $input['sort'] ?? null,
        $input['direction'] ?? null,
        $input['dir'] ?? null,
        $_GET['order'] ?? null,
        $_GET['sort_order'] ?? null,
        $_GET['order_by'] ?? null,
        $_GET['sort'] ?? null,
        $_GET['direction'] ?? null,
        $_GET['dir'] ?? null,
    ];
    foreach ($dirCandidates as $cand) {
        $val = strtoupper(trim((string)$cand));
        if ($val === 'ASC' || $val === 'DESC') {
            $sortDir = $val;
            $hasExplicitDir = true;
            break;
        }
    }

    $stateFile = ($toggleStateKey !== '') ? getApiSortToggleFilePath($toggleStateKey) : '';

    if ($allowAmount && in_array($sortFilter, ['highest'], true)) {
        if ($stateFile !== '' && $page <= 1 && file_exists($stateFile)) {
            @unlink($stateFile);
        }
        return "ORDER BY {$alias}.grand_total DESC, {$alias}.id DESC";
    }
    if ($allowAmount && in_array($sortFilter, ['lowest'], true)) {
        if ($stateFile !== '' && $page <= 1 && file_exists($stateFile)) {
            @unlink($stateFile);
        }
        return "ORDER BY {$alias}.grand_total ASC, {$alias}.id ASC";
    }
    if (in_array($sortFilter, ['oldest'], true)) {
        if ($stateFile !== '' && $page <= 1 && file_exists($stateFile)) {
            @unlink($stateFile);
        }
        return "ORDER BY {$alias}.id ASC";
    }
    if (in_array($sortFilter, ['latest'], true)) {
        if ($stateFile !== '' && $page <= 1 && file_exists($stateFile)) {
            @unlink($stateFile);
        }
        return "ORDER BY {$alias}.id DESC";
    }

    $nameExpr = "TRIM({$partyNameCol})";
    if (in_array($sortFilter, ['name', 'party_name', 'a_to_z', 'az'], true)) {
        if ($stateFile !== '') {
            $lastDir = file_exists($stateFile) ? strtoupper(trim((string)@file_get_contents($stateFile))) : '';
            if (!$hasExplicitDir) {
                if ($page <= 1) {
                    $sortDir = ($lastDir === 'ASC') ? 'DESC' : 'ASC';
                    @file_put_contents($stateFile, $sortDir, LOCK_EX);
                } else {
                    $sortDir = ($lastDir === 'DESC') ? 'DESC' : 'ASC';
                }
            } elseif ($page <= 1) {
                @file_put_contents($stateFile, $sortDir, LOCK_EX);
            }
        }
        return "ORDER BY LOWER({$nameExpr}) {$sortDir}, {$nameExpr} {$sortDir}, {$alias}.id DESC";
    }
    if (in_array($sortFilter, ['name_asc', 'name-asc', 'name asc', 'asc'], true)) {
        if ($stateFile !== '' && $page <= 1) {
            @file_put_contents($stateFile, 'ASC', LOCK_EX);
        }
        return "ORDER BY LOWER({$nameExpr}) ASC, {$nameExpr} ASC, {$alias}.id DESC";
    }
    if (in_array($sortFilter, ['name_desc', 'name-desc', 'name desc', 'z_to_a', 'za', 'desc'], true)) {
        if ($stateFile !== '' && $page <= 1) {
            @file_put_contents($stateFile, 'DESC', LOCK_EX);
        }
        return "ORDER BY LOWER({$nameExpr}) DESC, {$nameExpr} DESC, {$alias}.id DESC";
    }

    if ($stateFile !== '' && $page <= 1 && file_exists($stateFile)) {
        @unlink($stateFile);
    }

    return "ORDER BY {$alias}.id DESC";
}


function authenticateCompany($input = [], $includeLocation = false)
{
    global $ai_conn, $ai_db;

    // 1. Extract Bearer token from Authorization header if available
    $token = '';
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $authHeader = $headers['Authorization'] ?? ($headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (!empty($authHeader) && preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
        $token = trim($matches[1]);
    }

    // 2. Also accept token from body or query parameters
    if (empty($token)) {
        $token = trim($input['api_token'] ?? ($input['token'] ?? ($_GET['api_token'] ?? ($_GET['token'] ?? ''))));
    }

    $companyId = (int)($input['company_id'] ?? ($input['id'] ?? ($_GET['company_id'] ?? ($_GET['id'] ?? 0))));
    $companyName = trim($input['company_name'] ?? ($_GET['company_name'] ?? ''));

    $company = null;
    $compSelect = $includeLocation
        ? "SELECT c.*, s.state_name, ct.city_name FROM tbl_company c LEFT JOIN tbl_state s ON c.state_id = s.id LEFT JOIN tbl_city ct ON c.city_id = ct.id"
        : "SELECT * FROM tbl_company";

    $wherePrefix = $includeLocation ? "c." : "";

    if (!empty($token)) {
        $safeToken = mysqli_real_escape_string($ai_conn, $token);
        $res = $ai_db->aiGetQuery("{$compSelect} WHERE {$wherePrefix}api_token='{$safeToken}' LIMIT 1");
        if (!empty($res)) {
            $matchedComp = $res[0];
            // Check if token has expired (3 days expiry)
            if (!empty($matchedComp['token_expires_at']) && strtotime($matchedComp['token_expires_at']) < time()) {
                apiResponse(401, 'Token has expired. Please login again.');
            }
            $company = $matchedComp;
        }
    } elseif ($companyId > 0) {
        $res = $ai_db->aiGetQuery("{$compSelect} WHERE {$wherePrefix}id={$companyId} LIMIT 1");
        if (!empty($res)) {
            $company = $res[0];
        }
    } elseif (!empty($companyName)) {
        $safeCompName = mysqli_real_escape_string($ai_conn, $companyName);
        $res = $ai_db->aiGetQuery("{$compSelect} WHERE LOWER({$wherePrefix}company_name) = '" . strtolower($safeCompName) . "' LIMIT 1");
        if (!empty($res)) {
            $company = $res[0];
        }
    }

    if (!$company) {
        apiResponse(401, 'Unauthorized or Company not found.');
    }

    return $company;
}

/**
 * Validate template_id:
 * - Checks if template exists and is active.
 * - If is_premium == 1, rejects with 400 error.
 * Returns valid template_id (int).
 */
function validateApiTemplateId($templateIdInput, $companyDefaultId = 1)
{
    global $ai_db;
    if ($templateIdInput === null || $templateIdInput === '') {
        $finalId = (int)$companyDefaultId;
        if ($finalId <= 0) $finalId = 1;
        return $finalId;
    }

    $tplId = (int)$templateIdInput;
    if ($tplId <= 0) {
        apiResponse(400, 'Invalid template_id. Please provide a valid template ID.');
    }

    $tplRows = $ai_db->aiGetQueryObj("SELECT id, template_name, is_premium, status FROM tbl_invoice_templates WHERE id = {$tplId} LIMIT 1");
    if (empty($tplRows)) {
        apiResponse(400, "Invalid template_id: Template with ID {$tplId} does not exist.");
    }

    $tpl = $tplRows[0];
    if (isset($tpl->status) && $tpl->status !== 'active') {
        apiResponse(400, "Template '{$tpl->template_name}' is inactive and cannot be used.");
    }

    if (!empty($tpl->is_premium) && (int)$tpl->is_premium === 1) {
        apiResponse(400, "Template '{$tpl->template_name}' is a Premium template and cannot be used.");
    }

    return $tplId;
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

if ($action === 'register') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $raw = file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    // Input fields mapping
    $name = trim($input['name'] ?? ($input['username'] ?? ''));
    $email = trim($input['email'] ?? '');
    $mobileNo = trim($input['mobile_no'] ?? ($input['mobile'] ?? ''));
    $password = $input['password'] ?? '';

    // Validation
    if ($name === '') {
        apiResponse(400, 'Name is required.');
    }

    if ($email === '') {
        apiResponse(400, 'Email is required.');
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiResponse(400, 'Please enter a valid email address.');
    }

    if ($mobileNo === '') {
        apiResponse(400, 'Mobile number is required.');
    } elseif (!preg_match('/^[0-9]{10}$/', $mobileNo)) {
        apiResponse(400, 'Mobile number must be exactly 10 digits.');
    }

    $passErr = validatePasswordPolicy($password);
    if (!empty($passErr)) {
        apiResponse(400, $passErr);
    }

    // Escape values
    $safeUsername = mysqli_real_escape_string($ai_conn, $name);
    $safeEmail = mysqli_real_escape_string($ai_conn, $email);
    $safeMobile = mysqli_real_escape_string($ai_conn, $mobileNo);
    $hashedPassword = md5($password);
    $apiToken = bin2hex(random_bytes(32));
    $safeToken = mysqli_real_escape_string($ai_conn, $apiToken);

    // Duplicate check in tbl_company
    $dupCheckQry = "SELECT id, email, mobile_no, username FROM tbl_company 
                    WHERE LOWER(email) = '" . strtolower($safeEmail) . "' 
                       OR mobile_no = '" . $safeMobile . "' 
                       OR LOWER(username) = '" . strtolower($safeUsername) . "' 
                    LIMIT 1";

    $existing = $ai_db->aiGetQueryObj($dupCheckQry);
    if (!empty($existing)) {
        $row = $existing[0];
        if (strtolower($row->username) === strtolower($name)) {
            apiResponse(409, 'Name/Username is already registered.');
        } elseif (strtolower($row->email) === strtolower($email)) {
            apiResponse(409, 'Email address is already registered.');
        } elseif ($row->mobile_no === $mobileNo) {
            apiResponse(409, 'Mobile number is already registered.');
        } else {
            apiResponse(409, 'Account already exists with provided details.');
        }
    }

    // Insert into tbl_company with api_token
    $tokenExpiresAt = date('Y-m-d H:i:s', strtotime('+3 days'));
    $insertQry = "INSERT INTO tbl_company (username, email, mobile_no, password, api_token, token_expires_at, status, created_at) 
                  VALUES ('{$safeUsername}', '{$safeEmail}', '{$safeMobile}', '{$hashedPassword}', '{$safeToken}', '{$tokenExpiresAt}', 'active', NOW())";

    $result = mysqli_query($ai_conn, $insertQry);
    if (!$result) {
        apiResponse(500, 'Failed to register company. ' . mysqli_error($ai_conn));
    }

    $companyId = mysqli_insert_id($ai_conn);

    apiResponse(200, 'Registration successful.', [
        'api_token'     => $apiToken,
        'id'            => $companyId,
        'username'      => $name,
        'email'         => $email,
        'mobile_no'     => $mobileNo,
        'status'        => 'active'
    ]);
}

if ($action === 'login') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $raw = file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $login = '';
    foreach ([$input['username'] ?? null, $input['login'] ?? null, $input['email'] ?? null, $input['mobile_no'] ?? null, $input['mobile'] ?? null] as $cand) {
        $val = trim((string)$cand);
        if ($val !== '') {
            $login = $val;
            break;
        }
    }
    $password = $input['password'] ?? '';

    if ($login === '' || $password === '') {
        apiResponse(400, 'Username/Mobile No/Email and password are required.');
    }

    $loginUname = mysqli_real_escape_string($ai_conn, $login);
    $loginPassword = md5($password);

    $mobileMatchCond = "mobile_no='" . $loginUname . "'";
    $digitsOnly = preg_replace('/\D+/', '', $login);
    if (strlen($digitsOnly) >= 10 && preg_match('/^[0-9+\s()-]+$/', $login)) {
        $last10 = mysqli_real_escape_string($ai_conn, substr($digitsOnly, -10));
        if ($last10 !== $loginUname) {
            $mobileMatchCond = "(mobile_no='" . $loginUname . "' OR mobile_no='" . $last10 . "')";
        }
    }

    // ===== Company Login Query (username OR email OR mobile_no) =====
    $qry = "SELECT * FROM tbl_company 
            WHERE username='" . $loginUname . "' 
               OR email='" . $loginUname . "' 
               OR {$mobileMatchCond}";
    $row = $ai_db->aiGetQuery($qry);

    if (empty($row) || !is_array($row) || count($row) === 0) {
        apiResponse(401, 'Wrong Username/Mobile No/Email');
    }

    $company = null;
    foreach ($row as $comp) {
        if ($loginPassword === $comp['password']) {
            $company = $comp;
            break;
        }
    }

    if (!$company) {
        apiResponse(401, 'Wrong Password!');
    }

    if (isset($company['status']) && $company['status'] !== 'active') {
        apiResponse(403, 'Your company account is not active. Please contact administrator.');
    }

    // Generate API token and update in tbl_company and tbl_api_tokens with 3-day expiry
    $token = bin2hex(random_bytes(32));
    $safeToken = mysqli_real_escape_string($ai_conn, $token);
    $companyId = (int)$company['id'];
    $expiresAt = date('Y-m-d H:i:s', strtotime('+3 days'));

    mysqli_query($ai_conn, "UPDATE tbl_company SET api_token='{$safeToken}', token_expires_at='{$expiresAt}' WHERE id={$companyId}");

    // Also record in tbl_api_tokens if table exists
    mysqli_query($ai_conn, "INSERT INTO tbl_api_tokens (user_id, user_type, token, expires_at, created_at) 
                           VALUES ({$companyId}, 'company', '{$safeToken}', '{$expiresAt}', NOW()) 
                           ON DUPLICATE KEY UPDATE token='{$safeToken}', expires_at='{$expiresAt}'");

    unset($company['password']);
    $company['api_token'] = $token;
    $company['token_expires_at'] = $expiresAt;

    apiResponse(200, 'Login successful.', [
        'company'          => $company,
        'token'            => $token,
        'expires_at'       => $expiresAt,
        'expires_in_days'  => 3
    ]);
}

if ($action === 'logout') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);

    $cId = (int)$company['id'];
    // Invalidate the token in database
    mysqli_query($ai_conn, "UPDATE tbl_company SET api_token=NULL, token_expires_at=NULL WHERE id={$cId}");
    mysqli_query($ai_conn, "DELETE FROM tbl_api_tokens WHERE user_id={$cId} AND user_type='company'");

    apiResponse(200, 'Logged out successfully.');
}

if ($action === 'change-password') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);

    $oldPassword = $input['old_password'] ?? '';
    $newPassword = $input['new_password'] ?? '';
    $confirmPassword = $input['confirm_password'] ?? ($input['new_password_confirmation'] ?? '');

    if ($oldPassword === '') {
        apiResponse(400, 'Old password is required.');
    }

    if ($newPassword === '') {
        apiResponse(400, 'New password is required.');
    }

    $passErr = validatePasswordPolicy($newPassword);
    if (!empty($passErr)) {
        apiResponse(400, $passErr);
    }

    if (!empty($confirmPassword) && $newPassword !== $confirmPassword) {
        apiResponse(400, 'New password and confirm password do not match.');
    }

    if (md5($oldPassword) !== $company['password']) {
        apiResponse(400, 'Old password is incorrect.');
    }
    if (md5($newPassword) === $company['password']) {
        apiResponse(400, 'New password cannot be the same as old password.');
    }

    $newHashedPassword = md5($newPassword);
    $cId = (int)$company['id'];
    $updateQry = "UPDATE tbl_company SET password='{$newHashedPassword}', modified_at=NOW() WHERE id={$cId}";

    if (mysqli_query($ai_conn, $updateQry)) {
        apiResponse(200, 'Password changed successfully.');
    } else {
        apiResponse(500, 'Failed to update password. ' . mysqli_error($ai_conn));
    }
}

/**
 * Ensure `otp` and `otp_expires_at` columns exist in `tbl_company`.
 */
function ensureCompanyOtpColumns($ai_db, $ai_conn)
{
    $otpColCheck = $ai_db->aiGetQueryObj("SHOW COLUMNS FROM tbl_company LIKE 'otp'");
    if (empty($otpColCheck)) {
        @mysqli_query($ai_conn, "ALTER TABLE `tbl_company` ADD COLUMN `otp` VARCHAR(10) NULL DEFAULT NULL AFTER `token_expires_at`");
    }
    $otpExpColCheck = $ai_db->aiGetQueryObj("SHOW COLUMNS FROM tbl_company LIKE 'otp_expires_at'");
    if (empty($otpExpColCheck)) {
        @mysqli_query($ai_conn, "ALTER TABLE `tbl_company` ADD COLUMN `otp_expires_at` DATETIME NULL DEFAULT NULL AFTER `otp`");
    }
}

if ($action === 'forgot-password') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $email = trim((string)($input['email'] ?? ($input['email_address'] ?? ($_GET['email'] ?? ''))));

    if ($email === '') {
        apiResponse(400, 'Email address is required.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiResponse(400, 'Please enter a valid Email Address.');
    }

    ensureCompanyOtpColumns($ai_db, $ai_conn);

    $safeEmailLower = mysqli_real_escape_string($ai_conn, strtolower($email));
    $compRows = $ai_db->aiGetQueryObj("SELECT id, company_name, email, status FROM tbl_company WHERE LOWER(email) = '{$safeEmailLower}' LIMIT 1");

    if (empty($compRows)) {
        apiResponse(404, 'No company account found with this email address.');
    }

    $comp = $compRows[0];
    if (isset($comp->status) && $comp->status !== 'active') {
        apiResponse(403, 'Your company account is not active. Please contact administrator.');
    }

    $companyId   = (int)$comp->id;
    $companyName = (string)($comp->company_name ?? '');
    $targetEmail = (string)($comp->email ?? $email);

    // Generate 6-digit OTP and store in tbl_company (valid for 1 minute)
    $otp = (string)random_int(100000, 999999);
    $otpExpiresAt = date('Y-m-d H:i:s', strtotime('+1 minute'));

    $updOtp = mysqli_query(
        $ai_conn,
        "UPDATE tbl_company SET otp = '{$otp}', otp_expires_at = '{$otpExpiresAt}', modified_at = NOW() WHERE id = {$companyId}"
    );
    if (!$updOtp) {
        apiResponse(500, 'Failed to store OTP: ' . mysqli_error($ai_conn));
    }

    // Send OTP email via PHPMailer using configured SMTP credentials
    $smtpConfig = [
        'host'       => 'smtpout.secureserver.net',
        'port'       => 587,
        'username'   => 'info@oceaninfotech.co.in',
        'password'   => 'Ocean@15892',
        'encryption' => 'tls',
        'from_email' => 'info@oceaninfotech.co.in',
        'from_name'  => 'Ocean Infotech',
        'reply_to'   => 'info@oceaninfotech.co.in',
    ];

    $settingsMap = function_exists('getApiSettingsMap') ? getApiSettingsMap($ai_db) : [];
    $appName = trim((string)($settingsMap['app_name'] ?? 'OC-GST Invoice'));

    $subject = $appName . ' - Password Reset OTP';
    $safeCompanyHtml = htmlspecialchars($companyName !== '' ? $companyName : 'User', ENT_QUOTES, 'UTF-8');
    $safeAppHtml     = htmlspecialchars($appName, ENT_QUOTES, 'UTF-8');
    $bodyHtml = "
        <div style='font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; border: 1px solid #e2e8f0; border-radius: 8px; padding: 24px; color: #1e293b;'>
            <h2 style='margin-top: 0; color: #2563eb;'>{$safeAppHtml} - Password Reset OTP</h2>
            <p>Hello <strong>{$safeCompanyHtml}</strong>,</p>
            <p>We received a request to reset your account password. Use the 6-digit OTP below to proceed:</p>
            <div style='background: #f1f5f9; border-radius: 6px; padding: 16px; text-align: center; margin: 20px 0;'>
                <span style='font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #0f172a;'>{$otp}</span>
            </div>
            <p style='font-size: 13px; color: #475569;'>This OTP is valid for 1 minute (until {$otpExpiresAt}). If you did not request a password reset, please ignore this email.</p>
        </div>
    ";

    $emailSent = false;
    $mailError = '';
    try {
        if (!class_exists('SMTP') && file_exists(__DIR__ . '/../root/include/class.smtp.php')) {
            require_once __DIR__ . '/../root/include/class.smtp.php';
        }
        if (class_exists('PHPMailer')) {
            $mail = new PHPMailer(true);
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP();
            $mail->Host       = $smtpConfig['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtpConfig['username'];
            $mail->Password   = $smtpConfig['password'];
            $mail->SMTPSecure = $smtpConfig['encryption'];
            $mail->Port       = (int)$smtpConfig['port'];
            $mail->Timeout    = 20;
            $mail->setFrom($smtpConfig['from_email'], $smtpConfig['from_name']);
            $mail->addReplyTo($smtpConfig['reply_to'], $smtpConfig['from_name']);
            $mail->addAddress($targetEmail, $companyName);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $bodyHtml;
            $mail->AltBody = "Your {$appName} password reset OTP is: {$otp}. Valid until {$otpExpiresAt}.";
            $emailSent = (bool)$mail->send();
        } else {
            $headers  = "MIME-Version: 1.0\r\n";
            $headers .= "Content-type: text/html; charset=UTF-8\r\n";
            $headers .= "From: {$smtpConfig['from_name']} <{$smtpConfig['from_email']}>\r\n";
            $headers .= "Reply-To: {$smtpConfig['reply_to']}\r\n";
            $emailSent = @mail($targetEmail, $subject, $bodyHtml, $headers);
        }
    } catch (\Throwable $e) {
        $mailError = $e->getMessage();
        $emailSent = false;
    }

    $respMsg = $emailSent
        ? 'OTP has been sent to your registered email address.'
        : 'OTP generated and stored successfully. (Email delivery unavailable on current server configuration.)';

    $respData = [
        'company_id'     => $companyId,
        'company_name'   => $companyName,
        'email'          => $targetEmail,
        'otp_expires_at' => $otpExpiresAt,
        'email_sent'     => $emailSent
    ];
    if (!$emailSent && $mailError !== '') {
        $respData['mail_error'] = $mailError;
    }

    apiResponse(200, $respMsg, $respData);
}

if ($action === 'verify-otp') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $email = trim((string)($input['email'] ?? ($input['email_address'] ?? ($_GET['email'] ?? ''))));
    $otpInput = trim((string)($input['otp'] ?? ($_GET['otp'] ?? '')));

    if ($email === '') {
        apiResponse(400, 'Email address is required.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiResponse(400, 'Please enter a valid Email Address.');
    }
    if ($otpInput === '' || !preg_match('/^[0-9]{6}$/', $otpInput)) {
        apiResponse(400, 'Please enter a valid 6-digit OTP.');
    }

    ensureCompanyOtpColumns($ai_db, $ai_conn);

    $safeEmailLower = mysqli_real_escape_string($ai_conn, strtolower($email));
    $compRows = $ai_db->aiGetQueryObj("SELECT id, company_name, email, status, otp, otp_expires_at FROM tbl_company WHERE LOWER(email) = '{$safeEmailLower}' LIMIT 1");

    if (empty($compRows)) {
        apiResponse(404, 'No company account found with this email address.');
    }

    $comp = $compRows[0];
    if (isset($comp->status) && $comp->status !== 'active') {
        apiResponse(403, 'Your company account is not active. Please contact administrator.');
    }

    $companyId   = (int)$comp->id;
    $companyName = (string)($comp->company_name ?? '');
    $targetEmail = (string)($comp->email ?? $email);
    $storedOtp   = trim((string)($comp->otp ?? ''));
    $expiresAt   = (string)($comp->otp_expires_at ?? '');

    if ($storedOtp === '' || $storedOtp === 'VERIFIED') {
        apiResponse(400, 'No active OTP found. Please request a new OTP.');
    }

    if ($expiresAt !== '' && strtotime($expiresAt) < time()) {
        mysqli_query($ai_conn, "UPDATE tbl_company SET otp = NULL, otp_expires_at = NULL WHERE id = {$companyId}");
        apiResponse(400, 'OTP has expired. Please request a new OTP.');
    }

    if (!hash_equals($storedOtp, $otpInput)) {
        apiResponse(400, 'Invalid OTP. Please enter the correct 6-digit OTP.');
    }

    // Mark OTP as verified and allow 2 minutes to complete reset-password
    $resetExpiresAt = date('Y-m-d H:i:s', strtotime('+2 minutes'));
    mysqli_query($ai_conn, "UPDATE tbl_company SET otp = 'VERIFIED', otp_expires_at = '{$resetExpiresAt}', modified_at = NOW() WHERE id = {$companyId}");

    apiResponse(200, 'OTP verified successfully.', [
        'company_id'       => $companyId,
        'company_name'     => $companyName,
        'email'            => $targetEmail,
        'verified'         => true,
        'reset_expires_at' => $resetExpiresAt
    ]);
}

if ($action === 'reset-password') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $email           = trim((string)($input['email'] ?? ($input['email_address'] ?? ($_GET['email'] ?? ''))));
    $newPassword     = (string)($input['new_password'] ?? '');
    $confirmPassword = (string)($input['confirm_password'] ?? ($input['new_password_confirmation'] ?? ''));

    if ($email === '') {
        apiResponse(400, 'Email address is required.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiResponse(400, 'Please enter a valid Email Address.');
    }
    if ($newPassword === '') {
        apiResponse(400, 'New password is required.');
    }
    if ($confirmPassword === '') {
        apiResponse(400, 'Confirm password is required.');
    }

    $passErr = validatePasswordPolicy($newPassword);
    if (!empty($passErr)) {
        apiResponse(400, $passErr);
    }

    if ($newPassword !== $confirmPassword) {
        apiResponse(400, 'New password and confirm password do not match.');
    }

    ensureCompanyOtpColumns($ai_db, $ai_conn);

    $safeEmailLower = mysqli_real_escape_string($ai_conn, strtolower($email));
    $compRows = $ai_db->aiGetQueryObj("SELECT id, company_name, email, password, status, otp, otp_expires_at FROM tbl_company WHERE LOWER(email) = '{$safeEmailLower}' LIMIT 1");

    if (empty($compRows)) {
        apiResponse(404, 'No company account found with this email address.');
    }

    $comp = $compRows[0];
    if (isset($comp->status) && $comp->status !== 'active') {
        apiResponse(403, 'Your company account is not active. Please contact administrator.');
    }

    $companyId = (int)$comp->id;
    $storedOtpState = trim((string)($comp->otp ?? ''));
    $resetExpiresAt = (string)($comp->otp_expires_at ?? '');

    if ($storedOtpState !== 'VERIFIED') {
        apiResponse(400, 'OTP verification is required. Please start from forgot password.');
    }

    if ($resetExpiresAt === '' || strtotime($resetExpiresAt) < time()) {
        mysqli_query($ai_conn, "UPDATE tbl_company SET otp = NULL, otp_expires_at = NULL WHERE id = {$companyId}");
        apiResponse(400, 'Reset password session has expired. Please start from forgot password again.');
    }

    $newHashedPassword = md5($newPassword);

    if (!empty($comp->password) && $newHashedPassword === $comp->password) {
        apiResponse(400, 'New password cannot be the same as your current password.');
    }

    $updSql = "UPDATE tbl_company SET password = '{$newHashedPassword}', otp = NULL, otp_expires_at = NULL, modified_at = NOW() WHERE id = {$companyId}";
    if (!mysqli_query($ai_conn, $updSql)) {
        apiResponse(500, 'Failed to update password: ' . mysqli_error($ai_conn));
    }

    apiResponse(200, 'Password reset successfully.', [
        'company_id'   => $companyId,
        'company_name' => (string)($comp->company_name ?? ''),
        'email'        => (string)($comp->email ?? $email)
    ]);
}

if ($action === 'profile') {
    require_once __DIR__ . '/../includes/company-logo-migrate.php';
    require_once __DIR__ . '/../includes/image-transparent-helper.php';

    $input = getApiInput();
    $company = authenticateCompany($input, true);
    $cId = (int)$company['id'];
    if ($method === 'GET') {
        $logoPath = trim($company['logo'] ?? '');
        $logoUrl = !empty($logoPath) ? SITE_URL . ltrim($logoPath, '/') : '';

        $signPath = trim($company['signature'] ?? '');
        $signUrl = !empty($signPath) ? SITE_URL . ltrim($signPath, '/') : '';

        apiResponse(200, 'Profile retrieved successfully.', [
            'id'                   => (int)$company['id'],
            'company_name'         => $company['company_name'] ?? '',
            'gst_applicable'       => (int)($company['gst_applicable'] ?? 0),
            'owner_name'           => $company['owner_name'] ?? '',
            'mobile_no'            => $company['mobile_no'] ?? '',
            'email'                => $company['email'] ?? '',
            'username'             => $company['username'] ?? '',
            'gst_no'               => $company['gst_no'] ?? '',
            'pan_no'               => $company['pan_no'] ?? '',
            'state_id'             => (int)($company['state_id'] ?? 0),
            'state_name'           => $company['state_name'] ?? '',
            'city_id'              => (int)($company['city_id'] ?? 0),
            'city_name'            => $company['city_name'] ?? '',
            'pincode'              => $company['pincode'] ?? '',
            'address'              => $company['address'] ?? '',
            'logo'                 => $logoPath,
            'logo_url'             => $logoUrl,
            'signature'            => $signPath,
            'signature_url'        => $signUrl,
            'status'               => $company['status'] ?? 'active'
        ]);
    }

    if ($method === 'POST' || $method === 'PUT') {
        $company_name       = trim($input['company_name'] ?? ($company['company_name'] ?? ''));
        $owner_name         = trim($input['owner_name'] ?? ($company['owner_name'] ?? ''));
        $mobile_no          = trim($input['mobile_no'] ?? ($company['mobile_no'] ?? ''));
        $email              = trim($input['email'] ?? ($company['email'] ?? ''));
        $username           = trim($input['username'] ?? ($company['username'] ?? ''));
        $gst_applicable     = isset($input['gst_applicable']) ? (int)$input['gst_applicable'] : (int)($company['gst_applicable'] ?? 0);
        $gst_no             = ($gst_applicable === 1) ? trim($input['gst_no'] ?? ($company['gst_no'] ?? '')) : '';
        $pan_no             = strtoupper(trim($input['pan_no'] ?? ($company['pan_no'] ?? '')));
        $state_id           = isset($input['state_id']) ? (int)$input['state_id'] : (int)($company['state_id'] ?? 0);
        $city_id            = isset($input['city_id']) ? (int)$input['city_id'] : (int)($company['city_id'] ?? 0);
        $pincode            = trim($input['pincode'] ?? ($company['pincode'] ?? ''));
        $address            = trim($input['address'] ?? ($company['address'] ?? ''));

        if ($company_name === '') {
            apiResponse(400, 'Business name is required.');
        }

        if ($gst_applicable === 1) {
            if ($gst_no === '') {
                apiResponse(400, 'GST Number is required when GST is Applicable.');
            } elseif (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
                apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
            }
        }

        if ($pan_no !== '' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/', $pan_no)) {
            apiResponse(400, 'PAN Number must be valid 10-character alphanumeric (e.g. ABCDE1234F).');
        }

        if ($pincode !== '' && !preg_match('/^[0-9]{6}$/', $pincode)) {
            apiResponse(400, 'Pincode must be exactly 6 digits.');
        }

        if ($email === '') {
            apiResponse(400, 'Email is required.');
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            apiResponse(400, 'Please enter a valid email address.');
        }

        if ($mobile_no === '') {
            apiResponse(400, 'Mobile number is required.');
        } elseif (!preg_match('/^[0-9]{10}$/', $mobile_no)) {
            apiResponse(400, 'Mobile number must be exactly 10 digits.');
        }

        $safeCompany       = mysqli_real_escape_string($ai_conn, $company_name);
        $safeOwner         = mysqli_real_escape_string($ai_conn, $owner_name);
        $safeMobile        = mysqli_real_escape_string($ai_conn, $mobile_no);
        $safeEmail         = mysqli_real_escape_string($ai_conn, $email);
        $safeUname         = mysqli_real_escape_string($ai_conn, $username);
        $safeGst           = mysqli_real_escape_string($ai_conn, $gst_no);
        $safePan           = mysqli_real_escape_string($ai_conn, $pan_no);
        $safePincode       = mysqli_real_escape_string($ai_conn, $pincode);
        $safeAddress       = mysqli_real_escape_string($ai_conn, $address);

        $dupConds = [];
        if (!empty($safeEmail)) $dupConds[] = "LOWER(email) = '" . strtolower($safeEmail) . "'";
        if (!empty($safeMobile)) $dupConds[] = "mobile_no = '{$safeMobile}'";
        if (!empty($safeUname)) $dupConds[] = "LOWER(username) = '" . strtolower($safeUname) . "'";
        if (!empty($safeGst)) $dupConds[] = "LOWER(gst_no) = '" . strtolower($safeGst) . "'";

        if (!empty($dupConds)) {
            $dupQry = "SELECT id, email, mobile_no, username, gst_no FROM tbl_company 
                       WHERE id != {$cId} AND (" . implode(" OR ", $dupConds) . ") LIMIT 1";
            $dupRes = $ai_db->aiGetQueryObj($dupQry);
        } else {
            $dupRes = [];
        }
        if (!empty($dupRes)) {
            $row = $dupRes[0];
            if (!empty($safeUname) && strtolower($row->username) === strtolower($username)) {
                apiResponse(409, 'Username is already taken by another company.');
            } elseif (strtolower($row->email) === strtolower($email)) {
                apiResponse(409, 'Email address is already in use by another company.');
            } elseif ($row->mobile_no === $mobile_no) {
                apiResponse(409, 'Mobile number is already in use by another company.');
            } elseif (!empty($gst_no) && !empty($row->gst_no) && strtolower($row->gst_no) === strtolower($gst_no)) {
                apiResponse(409, "GST Number '{$gst_no}' is already in use by another company.");
            } else {
                apiResponse(409, 'Another company with these details already exists.');
            }
        }

        // Handle file uploads (Logo & Signature)
        $uploadDir = dirname(__DIR__) . '/uploads/company/';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0777, true);
        }

        $logoSql = "";
        $updatedLogoPath = $company['logo'] ?? '';

        // 1. Logo upload via multipart/form-data $_FILES['logo']
        if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'webp'])) {
                $newLogoFile = 'logo_' . time() . '_' . rand(100, 999) . '.' . $ext;
                if (move_uploaded_file($_FILES['logo']['tmp_name'], $uploadDir . $newLogoFile)) {
                    $updatedLogoPath = 'uploads/company/' . $newLogoFile;
                    $safeLogoPath = mysqli_real_escape_string($ai_conn, $updatedLogoPath);
                    $logoSql = ", logo = '{$safeLogoPath}'";
                }
            } else {
                apiResponse(400, 'Invalid logo format. Allowed formats: jpg, jpeg, png, svg, webp.');
            }
        }
        // 2. Logo upload via Base64 string in JSON / POST (e.g. "data:image/png;base64,...")
        elseif (!empty($input['logo_base64']) || !empty($input['logo'])) {
            $rawLogoData = $input['logo_base64'] ?? $input['logo'];
            if (is_string($rawLogoData) && preg_match('/^data:image\/(\w+);base64,/', $rawLogoData, $typeMatches)) {
                $ext = strtolower($typeMatches[1]);
                if ($ext === 'jpeg') $ext = 'jpg';
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'webp'])) {
                    $base64Str = substr($rawLogoData, strpos($rawLogoData, ',') + 1);
                    $decodedData = base64_decode($base64Str);
                    if ($decodedData !== false) {
                        $newLogoFile = 'logo_' . time() . '_' . rand(100, 999) . '.' . $ext;
                        if (file_put_contents($uploadDir . $newLogoFile, $decodedData)) {
                            $updatedLogoPath = 'uploads/company/' . $newLogoFile;
                            $safeLogoPath = mysqli_real_escape_string($ai_conn, $updatedLogoPath);
                            $logoSql = ", logo = '{$safeLogoPath}'";
                        }
                    }
                }
            }
        }

        $signSql = "";
        $updatedSignPath = $company['signature'] ?? '';

        // 1. Signature upload via multipart/form-data $_FILES['signature']
        if (isset($_FILES['signature']) && $_FILES['signature']['error'] === UPLOAD_ERR_OK) {
            $newSignFile = 'sign_' . time() . '_' . rand(100, 999) . '.png';
            $destSignPath = $uploadDir . $newSignFile;
            $tmpPath = $_FILES['signature']['tmp_name'];
            if (function_exists('makeSignatureTransparent') && makeSignatureTransparent($tmpPath, $destSignPath)) {
                $updatedSignPath = 'uploads/company/' . $newSignFile;
                $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
                $signSql = ", signature = '{$safeSignPath}'";
            } elseif (move_uploaded_file($tmpPath, $destSignPath)) {
                $updatedSignPath = 'uploads/company/' . $newSignFile;
                $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
                $signSql = ", signature = '{$safeSignPath}'";
            }
        }
        // 2. Signature upload via Base64 string in JSON / POST
        elseif (!empty($input['signature_base64']) || !empty($input['signature'])) {
            $rawSignData = $input['signature_base64'] ?? $input['signature'];
            if (is_string($rawSignData) && preg_match('/^data:image\/(\w+);base64,/', $rawSignData, $typeMatches)) {
                $base64Str = substr($rawSignData, strpos($rawSignData, ',') + 1);
                $decodedData = base64_decode($base64Str);
                if ($decodedData !== false) {
                    $tmpSignFile = $uploadDir . 'temp_sign_' . time() . '_' . rand(100, 999) . '.png';
                    file_put_contents($tmpSignFile, $decodedData);
                    $newSignFile = 'sign_' . time() . '_' . rand(100, 999) . '.png';
                    $destSignPath = $uploadDir . $newSignFile;

                    if (function_exists('makeSignatureTransparent') && makeSignatureTransparent($tmpSignFile, $destSignPath)) {
                        @unlink($tmpSignFile);
                        $updatedSignPath = 'uploads/company/' . $newSignFile;
                        $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
                        $signSql = ", signature = '{$safeSignPath}'";
                    } else {
                        rename($tmpSignFile, $destSignPath);
                        $updatedSignPath = 'uploads/company/' . $newSignFile;
                        $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
                        $signSql = ", signature = '{$safeSignPath}'";
                    }
                }
            }
        }

        // Track exact time when gst_applicable transitions from 0 to 1
        $prevGstApp = (int)($company['gst_applicable'] ?? 0);
        $prevGstAt  = $company['gst_enabled_at'] ?? null;
        $gstEnabledSql = "";
        if ($gst_applicable === 1) {
            if ($prevGstApp !== 1 || empty($prevGstAt)) {
                $gstEnabledSql = ", gst_enabled_at = NOW()";
            }
        } else {
            $gstEnabledSql = ", gst_enabled_at = NULL";
        }

        $updateQry = "UPDATE tbl_company SET 
                      company_name       = '{$safeCompany}',
                      gst_applicable     = {$gst_applicable}
                      {$gstEnabledSql},
                      owner_name         = '{$safeOwner}',
                      mobile_no          = '{$safeMobile}',
                      email              = '{$safeEmail}',
                      username           = '{$safeUname}',
                      gst_no             = '{$safeGst}',
                      pan_no             = '{$safePan}',
                      state_id           = {$state_id},
                      city_id            = {$city_id},
                      pincode            = '{$safePincode}',
                      address            = '{$safeAddress}'
                      {$logoSql}
                      {$signSql},
                      modified_at        = NOW() 
                      WHERE id = {$cId}";

        if (!mysqli_query($ai_conn, $updateQry)) {
            apiResponse(500, 'Failed to update profile: ' . mysqli_error($ai_conn));
        }

        $stateRow        = $state_id > 0 ? $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id={$state_id} LIMIT 1") : [];
        $cityRow         = $city_id > 0 ? $ai_db->aiGetQueryObj("SELECT city_name FROM tbl_city WHERE id={$city_id} LIMIT 1") : [];

        $logoUrl = !empty($updatedLogoPath) ? SITE_URL . ltrim($updatedLogoPath, '/') : '';
        $signUrl = !empty($updatedSignPath) ? SITE_URL . ltrim($updatedSignPath, '/') : '';

        apiResponse(200, 'Profile updated successfully.', [
            'id'                   => $cId,
            'company_name'         => $company_name,
            'gst_applicable'       => $gst_applicable,
            'owner_name'           => $owner_name,
            'mobile_no'            => $mobile_no,
            'email'                => $email,
            'username'             => $username,
            'gst_no'               => $gst_no,
            'pan_no'               => $pan_no,
            'state_id'             => $state_id,
            'state_name'           => !empty($stateRow) ? $stateRow[0]->state_name : '',
            'city_id'              => $city_id,
            'city_name'            => !empty($cityRow) ? $cityRow[0]->city_name : '',
            'pincode'              => $pincode,
            'address'              => $address,
            'logo'                 => $updatedLogoPath,
            'logo_url'             => $logoUrl,
            'signature'            => $updatedSignPath,
            'signature_url'        => $signUrl,
            'status'               => $company['status'] ?? 'active'
        ]);
    }

    apiResponse(405, 'Method not allowed. Use GET or POST.');
}

if ($action === 'state-list') {
    if ($method !== 'GET') {
        apiResponse(405, 'Only GET method is allowed.');
    }

    $states = $ai_db->aiGetQueryObj("SELECT id, state_name, state_code, status FROM tbl_state WHERE status='active' ORDER BY order_no ASC, state_name ASC");

    $list = [];
    if (!empty($states)) {
        foreach ($states as $st) {
            $list[] = [
                'id'         => (int)$st->id,
                'state_name' => $st->state_name,
                'state_code' => $st->state_code,
                'status'     => $st->status
            ];
        }
    }

    apiResponse(200, 'States retrieved successfully.', [
        'total'  => count($list),
        'states' => $list
    ]);
}

if ($action === 'city-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $raw = file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $stateId = intval($input['state_id'] ?? ($_GET['state_id'] ?? 0));

    if ($stateId <= 0) {
        apiResponse(400, 'state_id is required.');
    }

    $stateCheck = $ai_db->aiGetQueryObj("SELECT id, state_name FROM tbl_state WHERE id = {$stateId} LIMIT 1");
    if (empty($stateCheck)) {
        apiResponse(404, 'State not found.');
    }

    $stateInfo = $stateCheck[0];

    $cities = $ai_db->aiGetQueryObj("SELECT id, state_id, city_name, status 
                                     FROM tbl_city 
                                     WHERE state_id = {$stateId} AND status = 'active' 
                                     ORDER BY order_no ASC, city_name ASC");

    $list = [];
    if (!empty($cities)) {
        foreach ($cities as $ct) {
            $list[] = [
                'id'        => (int)$ct->id,
                'state_id'  => (int)$ct->state_id,
                'city_name' => $ct->city_name,
                'status'    => $ct->status
            ];
        }
    }

    apiResponse(200, 'Cities retrieved successfully.', [
        'state_id'   => (int)$stateInfo->id,
        'state_name' => $stateInfo->state_name,
        'total'      => count($list),
        'cities'     => $list
    ]);
}

if ($action === 'customer-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $cId = (int)$company['id'];

    $filterStatus = trim($input['status'] ?? ($_GET['status'] ?? ''));
    $statusCond = "";
    if ($filterStatus === 'active' || $filterStatus === 'deactive') {
        $statusCond = " AND p.status = '{$filterStatus}'";
    } elseif ($filterStatus === 'all') {
        $statusCond = "";
    } else {
        $statusCond = " AND p.status = 'active'";
    }

    // Filter by Party Status / Type: 'Sales' (Customer) or 'Purchase' (Supplier/Vendor)
    // Check party_status, type, or filter/sort_by if set to sales or purchase
    $filterPartyStatus = trim((string)($input['party_status'] ?? $_GET['party_status'] ?? ''));
    $generalFilter = strtolower(trim((string)($input['filter'] ?? $_GET['filter'] ?? '')));

    if (empty($filterPartyStatus)) {
        if (in_array($generalFilter, ['sales', 'customer', 'customers'], true)) {
            $filterPartyStatus = 'Sales';
        } elseif (in_array($generalFilter, ['purchase', 'vendor', 'supplier', 'suppliers'], true)) {
            $filterPartyStatus = 'Purchase';
        }
    }

    $partyStatusCond = "";
    if (strcasecmp($filterPartyStatus, 'Sales') === 0) {
        $partyStatusCond = " AND p.party_status = 'Sales'";
    } elseif (strcasecmp($filterPartyStatus, 'Purchase') === 0) {
        $partyStatusCond = " AND p.party_status = 'Purchase'";
    }

    $search = trim($input['search'] ?? ($_GET['search'] ?? ''));
    $searchCond = "";
    if ($search !== '') {
        $safeSearch = mysqli_real_escape_string($ai_conn, $search);
        $searchCond = " AND (p.party_name LIKE '%{$safeSearch}%' OR p.mobile_no LIKE '%{$safeSearch}%' OR p.email LIKE '%{$safeSearch}%' OR p.gst_no LIKE '%{$safeSearch}%')";
    }

    list($page, $limit, $offset, $isPaginated) = getApiPaginationParams($input, 10);

    // Sort Filter: default p.id DESC; repeated `filter=name` on page 1 toggles party_name ASC -> DESC -> ASC
    $toggleStateKey = 'customer_list_' . $cId . '_' . ($filterPartyStatus !== '' ? strtolower($filterPartyStatus) : 'all');
    $orderBy = resolveListSortOrderBy($input, 'p', 'p.party_name', false, $toggleStateKey, $page);

    // Get total filtered count for pagination
    $countQry = "SELECT COUNT(p.id) AS cnt FROM tbl_party p WHERE p.company_id = {$cId} {$statusCond} {$partyStatusCond} {$searchCond}";
    $countRes = $ai_db->aiGetQueryObj($countQry);
    $totalFilteredRecords = (int)($countRes[0]->cnt ?? 0);

    $limitSql = ($limit > 0) ? " LIMIT {$offset}, {$limit}" : "";

    $todayDate = date('Y-m-d');

    $partyQry = "SELECT p.id, p.company_id, p.party_name, p.address, 
                        p.state_id, s.state_name, 
                        p.city_id, ct.city_name, 
                        p.pincode, p.shipping_pincode, 
                        p.shipping_address, p.shipping_state_id, ss.state_name AS shipping_state_name,
                        p.shipping_city_id, sc.city_name AS shipping_city_name,
                        p.mobile_no, p.email, p.gst_no, p.pan_no, 
                        p.party_status, p.business_type, p.opening_balance, 
                        p.balance_type, p.outstanding, p.remark,
                        p.status, p.created_at,
                        COALESCE(inv_overdue.overdue_amount, 0) AS overdue_amount,
                        COALESCE(inv_overdue.overdue_invoices_count, 0) AS overdue_invoices_count
                 FROM tbl_party p
                 LEFT JOIN tbl_state s ON p.state_id = s.id
                 LEFT JOIN tbl_city ct ON p.city_id = ct.id
                 LEFT JOIN tbl_state ss ON p.shipping_state_id = ss.id
                 LEFT JOIN tbl_city sc ON p.shipping_city_id = sc.id
                 LEFT JOIN (
                     SELECT party_id, 
                            SUM(grand_total - paid_amount) AS overdue_amount,
                            COUNT(id) AS overdue_invoices_count
                     FROM tbl_invoice 
                     WHERE company_id = {$cId}
                       AND status = 'active' 
                       AND payment_status != 'Paid' 
                       AND due_date IS NOT NULL 
                       AND due_date < '{$todayDate}'
                     GROUP BY party_id
                 ) inv_overdue ON inv_overdue.party_id = p.id
                 WHERE p.company_id = {$cId} {$statusCond} {$partyStatusCond} {$searchCond}
                 {$orderBy}{$limitSql}";

    $parties = $ai_db->aiGetQueryObj($partyQry);

    // Summary (Default company-wide totals across ALL active parties, unaffected by party_status filter)
    $currentYear = date('Y');
    $summaryQry = "SELECT 
                        COUNT(CASE WHEN YEAR(created_at) = '{$currentYear}' THEN 1 END) AS current_year_customers,
                        COUNT(id) AS total_customers,
                        COALESCE(SUM(CASE WHEN outstanding > 0 THEN outstanding ELSE 0 END), 0) AS total_receivable,
                        COUNT(CASE WHEN outstanding > 0 THEN 1 END) AS receivable_clients_count
                   FROM tbl_party 
                   WHERE company_id = {$cId} AND status = 'active'";
    $summaryRes = $ai_db->aiGetQueryObj($summaryQry);
    $sumData = !empty($summaryRes) ? $summaryRes[0] : null;

    $totalCustomers = (int)($sumData->current_year_customers ?? 0);
    $allTimeCustomers = (int)($sumData->total_customers ?? count($parties ?? []));
    $receivableAmt = (float)($sumData->total_receivable ?? 0);
    $receivableClients = (int)($sumData->receivable_clients_count ?? 0);

    // Compute company-level total overdue amount and count of parties with overdue invoices
    $overdueSummaryQry = "SELECT 
                            COALESCE(SUM(grand_total - paid_amount), 0) AS total_overdue_amt,
                            COUNT(DISTINCT party_id) AS overdue_parties_count
                          FROM tbl_invoice 
                          WHERE company_id = {$cId} 
                            AND status = 'active' 
                            AND payment_status != 'Paid' 
                            AND due_date IS NOT NULL 
                            AND due_date < '{$todayDate}'";
    $overdueSummaryRes = $ai_db->aiGetQueryObj($overdueSummaryQry);
    $totalOverdueAmt = (float)($overdueSummaryRes[0]->total_overdue_amt ?? 0);
    $overduePartiesCount = (int)($overdueSummaryRes[0]->overdue_parties_count ?? 0);

    $list = [];
    if (!empty($parties)) {
        foreach ($parties as $pty) {
            $name = trim($pty->party_name ?? '');
            $words = preg_split('/\s+/', $name);
            $initials = '';
            if (count($words) >= 2) {
                $initials = strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
            } elseif (count($words) === 1 && mb_strlen($words[0]) > 0) {
                $initials = strtoupper(mb_substr($words[0], 0, 1));
            }

            $outstandingVal = (float)($pty->outstanding ?? 0);
            $overdueVal     = (float)($pty->overdue_amount ?? 0);
            $overdueCount   = (int)($pty->overdue_invoices_count ?? 0);

            $list[] = [
                'id'                     => (int)$pty->id,
                'customer_code'          => 'CUST-' . str_pad($pty->id, 3, '0', STR_PAD_LEFT),
                'company_id'             => (int)$pty->company_id,
                'customer_name'          => $name,
                'initials'               => $initials,
                'mobile_no'              => $pty->mobile_no ?? '',
                'email'                  => $pty->email ?? '',
                'gst_no'                 => $pty->gst_no ?? '',
                'pan_no'                 => $pty->pan_no ?? '',
                'address'                => $pty->address ?? '',
                'state_id'               => (int)($pty->state_id ?? 0),
                'state_name'             => $pty->state_name ?? '',
                'city_id'                => (int)($pty->city_id ?? 0),
                'city_name'              => $pty->city_name ?? '',
                'pincode'                => $pty->pincode ?? '',
                'shipping_address'       => $pty->shipping_address ?? '',
                'shipping_state_id'      => (int)($pty->shipping_state_id ?? 0),
                'shipping_state_name'    => $pty->shipping_state_name ?? '',
                'shipping_city_id'       => (int)($pty->shipping_city_id ?? 0),
                'shipping_city_name'     => $pty->shipping_city_name ?? '',
                'shipping_pincode'       => $pty->shipping_pincode ?? '',
                'party_status'           => $pty->party_status ?? 'Sales',
                'business_type'          => $pty->business_type ?? 'Individual',
                'opening_balance'        => round((float)($pty->opening_balance ?? 0)),
                'balance_type'           => $pty->balance_type ?? 'Debit',
                'outstanding'            => round($outstandingVal),
                'outstanding_formatted'  => '₹' . number_format(round($outstandingVal), 0),
                'overdue_amount'         => round($overdueVal),
                'overdue_formatted'      => '₹' . number_format(round($overdueVal), 0),
                'overdue_invoices_count' => $overdueCount,
                'has_overdue'            => ($overdueVal > 0),
                'remark'                 => $pty->remark ?? '',
                'status'                 => $pty->status ?? 'active',
                'created_at'             => $pty->created_at ?? ''
            ];
        }
    }

    apiResponse(200, 'Customer list retrieved successfully.', [
        'company_id'   => $cId,
        'company_name' => $company['company_name'] ?? '',
        'total'        => count($list),
        'pagination'   => buildApiPaginationData($page, $limit, $totalFilteredRecords),
        'summary'      => [
            'total_customers'             => $totalCustomers,
            'total_customers_formatted'   => (string)$totalCustomers,
            'total_customers_sub_text'    => '+12 month',
            'all_time_customers'          => $allTimeCustomers,
            'receivable_amount'           => round($receivableAmt),
            'receivable_amount_formatted' => '₹' . number_format(round($receivableAmt), 0),
            'receivable_clients_count'    => $receivableClients,
            'receivable_sub_text'         => $receivableClients . ' clients',
            'overdue_amount'              => round($totalOverdueAmt),
            'overdue_amount_formatted'    => '₹' . number_format(round($totalOverdueAmt), 0),
            'overdue_clients_count'       => $overduePartiesCount,
            'overdue_sub_text'            => $overduePartiesCount . ' clients overdue'
        ],
        'receivable'   => round($receivableAmt),
        'overdue'      => round($totalOverdueAmt),
        'customers'    => $list
    ]);
}

if ($action === 'customer-add') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];

    $party_name         = trim($input['customer_name'] ?? ($input['party_name'] ?? ''));
    $mobile_no          = trim($input['mobile_no'] ?? ($input['mobile'] ?? ''));
    $email              = trim($input['email'] ?? ($input['email_address'] ?? ''));
    $gst_no             = trim($input['gst_no'] ?? ($input['gst_in_no'] ?? ''));
    $pan_no             = strtoupper(trim($input['pan_no'] ?? ''));
    $party_status       = trim($input['party_status'] ?? 'Sales');
    $business_type      = in_array($input['business_type'] ?? '', ['Individual', 'Business']) ? $input['business_type'] : 'Business';
    $opening_balance    = (float)($input['opening_balance'] ?? 0);
    $balance_type       = in_array($input['balance_type'] ?? '', ['Credit', 'Debit']) ? $input['balance_type'] : 'Debit';
    $outstanding        = (float)($input['outstanding'] ?? 0);
    $remark             = trim($input['remark'] ?? '');
    $status             = trim($input['status'] ?? 'active');

    $address            = trim($input['billing_address'] ?? ($input['address'] ?? ''));
    $state_id           = (int)($input['billing_state_id'] ?? ($input['state_id'] ?? 0));
    $city_id            = (int)($input['billing_city_id'] ?? ($input['city_id'] ?? 0));
    $pincode            = trim($input['billing_pincode'] ?? ($input['pincode'] ?? ''));

    $sameAsBilling = !empty($input['same_as_billing']) && ($input['same_as_billing'] === true || $input['same_as_billing'] === 'true' || $input['same_as_billing'] === 1 || $input['same_as_billing'] === '1');
    if ($sameAsBilling) {
        $shipping_address   = $address;
        $shipping_state_id  = $state_id;
        $shipping_city_id   = $city_id;
        $shipping_pincode   = $pincode;
    } else {
        $shipping_address   = trim($input['shipping_address'] ?? '');
        $shipping_state_id  = (int)($input['shipping_state_id'] ?? 0);
        $shipping_city_id   = (int)($input['shipping_city_id'] ?? 0);
        $shipping_pincode   = trim($input['shipping_pincode'] ?? '');
    }

    if (!in_array(strtolower($status), ['active', 'deactive'])) {
        $status = 'active';
    }
    if (!in_array($party_status, ['Sales', 'Purchase'])) {
        $party_status = 'Sales';
    }

    if ($party_name === '') {
        apiResponse(400, 'Customer Name is required.');
    }
    if ($mobile_no !== '' && !preg_match('/^[0-9]{10}$/', $mobile_no)) {
        apiResponse(400, 'Mobile Number must be exactly 10 digits.');
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiResponse(400, 'Please enter a valid Email Address.');
    }

    if ($pan_no !== '' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/', $pan_no)) {
        apiResponse(400, 'PAN Number must be valid 10-character alphanumeric (e.g. ABCDE1234F).');
    }

    if ($gst_no !== '' && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    if ($pincode !== '' && !preg_match('/^[0-9]{6}$/', $pincode)) {
        apiResponse(400, 'Pincode must be exactly 6 digits.');
    }

    if ($shipping_pincode !== '' && !preg_match('/^[0-9]{6}$/', $shipping_pincode)) {
        apiResponse(400, 'Shipping Pincode must be exactly 6 digits.');
    }

    if ($state_id > 0) {
        $stateCheck = $ai_db->aiGetQueryObj("SELECT id, state_name FROM tbl_state WHERE id = {$state_id} LIMIT 1");
        if (empty($stateCheck)) {
            apiResponse(400, 'Invalid State ID provided.');
        }
    }
    if ($city_id > 0) {
        $cityCheck = $ai_db->aiGetQueryObj("SELECT id, city_name FROM tbl_city WHERE id = {$city_id} LIMIT 1");
        if (empty($cityCheck)) {
            apiResponse(400, 'Invalid City ID provided.');
        }
    }

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $checkDup = $ai_db->aiGetQueryObj("SELECT id, party_name, gst_no FROM tbl_party WHERE company_id = {$company_id} AND LOWER(party_name) = '" . strtolower($safePartyName) . "' LIMIT 1");
    if (!empty($checkDup)) {
        apiResponse(409, "Customer Name '{$party_name}' already exists for your company.");
    }

    if (!empty($gst_no)) {
        $safeGstCheck = mysqli_real_escape_string($ai_conn, $gst_no);
        $checkGstDup = $ai_db->aiGetQueryObj("SELECT id, party_name, gst_no FROM tbl_party WHERE company_id = {$company_id} AND LOWER(gst_no) = '" . strtolower($safeGstCheck) . "' LIMIT 1");
        if (!empty($checkGstDup)) {
            apiResponse(409, "GST Number '{$gst_no}' already exists for another party in your company.");
        }
    }

    $safeAddress        = mysqli_real_escape_string($ai_conn, $address);
    $safePincode        = mysqli_real_escape_string($ai_conn, $pincode);
    $safeShippingAddress = mysqli_real_escape_string($ai_conn, $shipping_address);
    $safeShippingPincode = mysqli_real_escape_string($ai_conn, $shipping_pincode);
    $safeMobileNo       = mysqli_real_escape_string($ai_conn, $mobile_no);
    $safeEmail          = mysqli_real_escape_string($ai_conn, $email);
    $safeGstNo          = mysqli_real_escape_string($ai_conn, $gst_no);
    $safePanNo          = mysqli_real_escape_string($ai_conn, $pan_no);
    $safePartyStatus    = mysqli_real_escape_string($ai_conn, $party_status);
    $safeBusinessType   = mysqli_real_escape_string($ai_conn, $business_type);
    $safeBalanceType    = mysqli_real_escape_string($ai_conn, $balance_type);
    $safeRemark         = mysqli_real_escape_string($ai_conn, $remark);
    $safeStatus         = mysqli_real_escape_string($ai_conn, $status);

    $insertQry = "INSERT INTO tbl_party SET 
                  company_id        = {$company_id},
                  party_name        = '{$safePartyName}',
                  address           = '{$safeAddress}',
                  state_id          = {$state_id},
                  city_id           = {$city_id},
                  pincode           = '{$safePincode}',
                  shipping_address  = '{$safeShippingAddress}',
                  shipping_state_id = {$shipping_state_id},
                  shipping_city_id  = {$shipping_city_id},
                  shipping_pincode  = '{$safeShippingPincode}',
                  mobile_no         = '{$safeMobileNo}',
                  email             = '{$safeEmail}',
                  gst_no            = '{$safeGstNo}',
                  pan_no            = '{$safePanNo}',
                  party_status      = '{$safePartyStatus}',
                  business_type     = '{$safeBusinessType}',
                  opening_balance   = {$opening_balance},
                  balance_type      = '{$safeBalanceType}',
                  outstanding       = {$outstanding},
                  remark            = '{$safeRemark}',
                  status            = '{$safeStatus}',
                  created_at        = NOW()";

    $res = mysqli_query($ai_conn, $insertQry);
    if (!$res) {
        apiResponse(500, 'Failed to add party: ' . mysqli_error($ai_conn));
    }

    $newPartyId = mysqli_insert_id($ai_conn);

    $stateRow     = $state_id > 0 ? $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id = {$state_id} LIMIT 1") : [];
    $cityRow      = $city_id > 0 ? $ai_db->aiGetQueryObj("SELECT city_name FROM tbl_city WHERE id = {$city_id} LIMIT 1") : [];
    $shipStateRow = $shipping_state_id > 0 ? $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id = {$shipping_state_id} LIMIT 1") : [];
    $shipCityRow  = $shipping_city_id > 0 ? $ai_db->aiGetQueryObj("SELECT city_name FROM tbl_city WHERE id = {$shipping_city_id} LIMIT 1") : [];

    $successMsg = (strcasecmp($party_status, 'Purchase') === 0) ? 'Vendor added successfully.' : 'Customer added successfully.';

    apiResponse(200, $successMsg, [
        'id'                  => $newPartyId,
        'company_id'          => $company_id,
        'company_name'        => $company['company_name'] ?? '',
        'customer_name'       => $party_name,
        'address'             => $address,
        'state_id'            => $state_id,
        'state_name'          => !empty($stateRow) ? $stateRow[0]->state_name : '',
        'city_id'             => $city_id,
        'city_name'           => !empty($cityRow) ? $cityRow[0]->city_name : '',
        'pincode'             => $pincode,
        'shipping_address'    => $shipping_address,
        'shipping_state_id'   => $shipping_state_id,
        'shipping_state_name' => !empty($shipStateRow) ? $shipStateRow[0]->state_name : '',
        'shipping_city_id'    => $shipping_city_id,
        'shipping_city_name'  => !empty($shipCityRow) ? $shipCityRow[0]->city_name : '',
        'shipping_pincode'    => $shipping_pincode,
        'mobile_no'           => $mobile_no,
        'email'               => $email,
        'gst_no'              => $gst_no,
        'pan_no'              => $pan_no,
        'party_status'        => $party_status,
        'business_type'       => $business_type,
        'opening_balance'     => $opening_balance,
        'balance_type'        => $balance_type,
        'outstanding'         => $outstanding,
        'remark'              => $remark,
        'status'              => $status
    ]);
}

if ($action === 'customer-edit') {
    if ($method !== 'GET') {
        apiResponse(405, 'Only GET method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $customerId = (int)($_GET['id'] ?? ($_GET['customer_id'] ?? 0));

    if ($customerId <= 0) {
        apiResponse(400, 'Customer id is required.');
    }

    $customerQry = "SELECT p.*, s.state_name, ct.city_name,
                           ss.state_name AS shipping_state_name, sc.city_name AS shipping_city_name 
                    FROM tbl_party p 
                    LEFT JOIN tbl_state s ON p.state_id = s.id 
                    LEFT JOIN tbl_city ct ON p.city_id = ct.id 
                    LEFT JOIN tbl_state ss ON p.shipping_state_id = ss.id
                    LEFT JOIN tbl_city sc ON p.shipping_city_id = sc.id
                    WHERE p.id = {$customerId} AND p.company_id = {$company_id} 
                    LIMIT 1";

    $customerRes = $ai_db->aiGetQueryObj($customerQry);
    if (empty($customerRes)) {
        apiResponse(404, 'Customer not found.');
    }

    $cust = $customerRes[0];

    // Compute customer's overdue from unpaid invoices past due date
    $todayDate = date('Y-m-d');
    $custOverdueRes = $ai_db->aiGetQueryObj("SELECT 
        COALESCE(SUM(grand_total - paid_amount), 0) AS overdue_amount,
        COUNT(id) AS overdue_invoices_count
    FROM tbl_invoice 
    WHERE company_id = {$company_id} 
      AND party_id = {$customerId} 
      AND status = 'active' 
      AND payment_status != 'Paid' 
      AND due_date IS NOT NULL 
      AND due_date < '{$todayDate}'");
    $custOverdueAmt = (float)($custOverdueRes[0]->overdue_amount ?? 0);
    $custOverdueCount = (int)($custOverdueRes[0]->overdue_invoices_count ?? 0);

    // Total generated bills amount & count based on party_status ('Sales' -> tbl_invoice, 'Purchase' -> tbl_purchase)
    $partyStatusVal = $cust->party_status ?? 'Sales';
    $billTable = (strcasecmp($partyStatusVal, 'Purchase') === 0) ? 'tbl_purchase' : 'tbl_invoice';
    $billSummaryRes = $ai_db->aiGetQueryObj("SELECT 
        COALESCE(SUM(grand_total), 0) AS total_bill,
        COUNT(id) AS total_bill_count
    FROM {$billTable}
    WHERE company_id = {$company_id} AND party_id = {$customerId} AND status = 'active'");
    $totalBillAmt = !empty($billSummaryRes) ? round((float)$billSummaryRes[0]->total_bill, 2) : 0.00;
    $totalBillCount = !empty($billSummaryRes) ? (int)$billSummaryRes[0]->total_bill_count : 0;

    $invoiceHistoryRows = $ai_db->aiGetQueryObj("
        SELECT id, invoice_no, invoice_date, grand_total, payment_status
        FROM tbl_invoice
        WHERE company_id = {$company_id} AND party_id = {$customerId}
        ORDER BY invoice_date DESC, id DESC
    ");
    $invoiceHistory = [];
    if (!empty($invoiceHistoryRows)) {
        foreach ($invoiceHistoryRows as $invoiceRow) {
            $invoiceHistory[] = [
                'invoice_id' => (int)$invoiceRow->id,
                'invoice_no' => $invoiceRow->invoice_no ?? '',
                'invoice_date' => $invoiceRow->invoice_date ?? '',
                'invoice_date_formatted' => !empty($invoiceRow->invoice_date) ? date('d-m-Y', strtotime($invoiceRow->invoice_date)) : '',
                'amount' => (float)($invoiceRow->grand_total ?? 0),
                'amount_formatted' => '₹' . number_format((float)($invoiceRow->grand_total ?? 0), 2),
                'payment_status' => $invoiceRow->payment_status ?? 'Pending'
            ];
        }
    }

    $purchaseHistory = [];
    if (strcasecmp($partyStatusVal, 'Purchase') === 0) {
        $purchaseHistoryRows = $ai_db->aiGetQueryObj("
            SELECT id, purchase_no, purchase_date, grand_total, payment_status
            FROM tbl_purchase
            WHERE company_id = {$company_id} AND party_id = {$customerId}
            ORDER BY purchase_date DESC, id DESC
        ");
        if (!empty($purchaseHistoryRows)) {
            foreach ($purchaseHistoryRows as $purchaseRow) {
                $purchaseHistory[] = [
                    'purchase_id'             => (int)$purchaseRow->id,
                    'purchase_no'             => $purchaseRow->purchase_no ?? '',
                    'purchase_date'           => $purchaseRow->purchase_date ?? '',
                    'purchase_date_formatted' => !empty($purchaseRow->purchase_date) ? date('d-m-Y', strtotime($purchaseRow->purchase_date)) : '',
                    'amount'                  => (float)($purchaseRow->grand_total ?? 0),
                    'amount_formatted'        => '₹' . number_format((float)($purchaseRow->grand_total ?? 0), 2),
                    'payment_status'          => $purchaseRow->payment_status ?? 'Pending'
                ];
            }
        }
    }

    $formatPartyPaymentRows = function ($rows, $isPurchase) {
        $result = [];
        if (empty($rows)) {
            return $result;
        }
        $idKey            = $isPurchase ? 'purchase_id' : 'invoice_id';
        $noKey            = $isPurchase ? 'purchase_no' : 'invoice_no';
        $dateKey          = $isPurchase ? 'purchase_date' : 'invoice_date';
        $dateFormattedKey = $isPurchase ? 'purchase_date_formatted' : 'invoice_date_formatted';

        foreach ($rows as $paymentRow) {
            $docDate = $paymentRow->doc_date ?? '';
            $payDate = $paymentRow->payment_date ?? '';
            $rawMode = $paymentRow->payment_mode ?? '';
            $payAmt  = (float)($paymentRow->amount ?? 0);

            $result[] = [
                'payment_id'             => (int)$paymentRow->id,
                $idKey                   => (int)$paymentRow->doc_id,
                $noKey                   => $paymentRow->doc_no ?? '',
                $dateKey                 => $docDate,
                $dateFormattedKey        => !empty($docDate) ? date('d-m-Y', strtotime($docDate)) : '',
                'payment_date'           => $payDate,
                'payment_date_formatted' => !empty($payDate) ? date('d-m-Y', strtotime($payDate)) : '',
                'payment_mode_id'        => (int)(function_exists('getPaymentModeId') ? getPaymentModeId($rawMode) : ($rawMode ?: 0)),
                'payment_mode'           => function_exists('getPaymentModeName') ? getPaymentModeName($rawMode) : $rawMode,
                'amount'                 => $payAmt,
                'amount_formatted'       => '₹' . number_format($payAmt, 2)
            ];
        }
        return $result;
    };

    $invoicePaymentRows = $ai_db->aiGetQueryObj("
        SELECT ip.id, ip.invoice_id AS doc_id, ip.payment_date, ip.payment_mode, ip.amount,
               inv.invoice_no AS doc_no, inv.invoice_date AS doc_date
        FROM tbl_invoice_payments ip
        INNER JOIN tbl_invoice inv ON inv.id = ip.invoice_id
        WHERE ip.company_id = {$company_id} AND ip.party_id = {$customerId}
        ORDER BY ip.payment_date DESC, ip.id DESC
    ");
    $paymentHistory = $formatPartyPaymentRows($invoicePaymentRows, false);

    $purchasePaymentHistory = [];
    if (strcasecmp($partyStatusVal, 'Purchase') === 0) {
        $purchasePaymentRows = $ai_db->aiGetQueryObj("
            SELECT pp.id, pp.purchase_id AS doc_id, pp.payment_date, pp.payment_mode, pp.amount,
                   pur.purchase_no AS doc_no, pur.purchase_date AS doc_date
            FROM tbl_purchase_payments pp
            INNER JOIN tbl_purchase pur ON pur.id = pp.purchase_id
            WHERE pp.company_id = {$company_id} AND pp.party_id = {$customerId}
            ORDER BY pp.payment_date DESC, pp.id DESC
        ");
        $purchasePaymentHistory = $formatPartyPaymentRows($purchasePaymentRows, true);
    }

    $sameAsBilling = (!empty($cust->address) && $cust->address === $cust->shipping_address)
        && ((int)$cust->state_id === (int)$cust->shipping_state_id)
        && ((int)$cust->city_id === (int)$cust->shipping_city_id)
        && (!empty($cust->pincode) && $cust->pincode === $cust->shipping_pincode);

    $customerCode = 'CUST-' . str_pad($cust->id, 3, '0', STR_PAD_LEFT);

    apiResponse(200, 'Customer details retrieved successfully.', [
        'id'                  => (int)$cust->id,
        'customer_code'       => $customerCode,
        'client_code'         => $customerCode,
        'is_customer_code_readonly' => true,
        'is_client_code_readonly'   => true,
        'company_id'          => (int)$cust->company_id,
        'company_name'        => $company['company_name'] ?? '',
        'party_name'          => $cust->party_name ?? '',
        'customer_name'       => $cust->party_name ?? '',
        'mobile_no'           => $cust->mobile_no ?? '',
        'email'               => $cust->email ?? '',
        'gst_no'              => $cust->gst_no ?? '',
        'pan_no'              => $cust->pan_no ?? '',
        'party_status'        => $cust->party_status ?? 'Sales',
        'business_type'       => $cust->business_type ?? 'Business',
        'opening_balance'     => (float)($cust->opening_balance ?? 0),
        'balance_type'        => $cust->balance_type ?? 'Debit',
        'outstanding'         => (float)($cust->outstanding ?? 0),
        'outstanding_formatted' => '₹' . number_format((float)($cust->outstanding ?? 0), 2),
        'total_bill'          => $totalBillAmt,
        'total_bill_formatted' => '₹' . number_format($totalBillAmt, 2),
        'total_bill_count'    => $totalBillCount,
        'overdue_amount'      => $custOverdueAmt,
        'overdue_formatted'   => '₹' . number_format($custOverdueAmt, 2),
        'overdue_invoices_count' => $custOverdueCount,
        'has_overdue'         => ($custOverdueAmt > 0),
        'status'              => $cust->status ?? 'active',
        'remark'              => $cust->remark ?? '',

        'address'             => $cust->address ?? '',
        'billing_address'     => $cust->address ?? '',
        'state_id'            => (int)($cust->state_id ?? 0),
        'billing_state_id'    => (int)($cust->state_id ?? 0),
        'state_name'          => $cust->state_name ?? '',
        'billing_state_name'  => $cust->state_name ?? '',
        'city_id'             => (int)($cust->city_id ?? 0),
        'billing_city_id'     => (int)($cust->city_id ?? 0),
        'city_name'           => $cust->city_name ?? '',
        'billing_city_name'   => $cust->city_name ?? '',
        'pincode'             => $cust->pincode ?? '',
        'billing_pincode'     => $cust->pincode ?? '',

        'same_as_billing'     => $sameAsBilling,
        'shipping_address'    => $cust->shipping_address ?? '',
        'shipping_state_id'   => (int)($cust->shipping_state_id ?? 0),
        'shipping_state_name' => $cust->shipping_state_name ?? '',
        'shipping_city_id'    => (int)($cust->shipping_city_id ?? 0),
        'shipping_city_name'  => $cust->shipping_city_name ?? '',
        'shipping_pincode'    => $cust->shipping_pincode ?? '',
        'invoice_history'          => $invoiceHistory,
        'purchase_history'         => $purchaseHistory,
        'payment_history'          => $paymentHistory,
        'purchase_payment_history' => $purchasePaymentHistory,
        'created_at'          => $cust->created_at ?? ''
    ]);
}

if ($action === 'customer-update') {
    if ($method !== 'POST' && $method !== 'PUT') {
        apiResponse(405, 'Method not allowed. Use POST or PUT.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $customerId = (int)($input['id'] ?? ($input['customer_id'] ?? ($_GET['id'] ?? 0)));

    if ($customerId <= 0) {
        apiResponse(400, 'Customer id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT * FROM tbl_party WHERE id = {$customerId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Customer not found.');
    }
    $currentCust = $existing[0];

    $party_name   = trim($input['customer_name'] ?? ($input['party_name'] ?? ($currentCust->party_name ?? '')));
    $mobile_no          = trim($input['mobile_no'] ?? ($input['mobile'] ?? ($currentCust->mobile_no ?? '')));
    $email              = trim($input['email'] ?? ($input['email_address'] ?? ($currentCust->email ?? '')));
    $gst_no             = trim($input['gst_no'] ?? ($input['gst_in_no'] ?? ($currentCust->gst_no ?? '')));
    $pan_no             = strtoupper(trim($input['pan_no'] ?? ($currentCust->pan_no ?? '')));
    $party_status       = trim($input['party_status'] ?? ($currentCust->party_status ?? 'Sales'));
    $business_type      = in_array($input['business_type'] ?? ($currentCust->business_type ?? ''), ['Individual', 'Business']) ? ($input['business_type'] ?? ($currentCust->business_type ?? 'Business')) : 'Business';
    $opening_balance    = isset($input['opening_balance']) ? (float)$input['opening_balance'] : (float)($currentCust->opening_balance ?? 0);
    $balance_type       = in_array($input['balance_type'] ?? ($currentCust->balance_type ?? ''), ['Credit', 'Debit']) ? ($input['balance_type'] ?? ($currentCust->balance_type ?? 'Debit')) : 'Debit';
    $outstanding        = isset($input['outstanding']) ? (float)$input['outstanding'] : (float)($currentCust->outstanding ?? 0);
    $remark             = trim($input['remark'] ?? ($currentCust->remark ?? ''));
    $status             = trim($input['status'] ?? ($currentCust->status ?? 'active'));

    $address            = trim($input['billing_address'] ?? ($input['address'] ?? ($currentCust->address ?? '')));
    $state_id           = isset($input['billing_state_id']) ? (int)$input['billing_state_id'] : (isset($input['state_id']) ? (int)$input['state_id'] : (int)($currentCust->state_id ?? 0));
    $city_id            = isset($input['billing_city_id']) ? (int)$input['billing_city_id'] : (isset($input['city_id']) ? (int)$input['city_id'] : (int)($currentCust->city_id ?? 0));
    $pincode            = trim($input['billing_pincode'] ?? ($input['pincode'] ?? ($currentCust->pincode ?? '')));

    $sameAsBilling = !empty($input['same_as_billing']) && ($input['same_as_billing'] === true || $input['same_as_billing'] === 'true' || $input['same_as_billing'] === 1 || $input['same_as_billing'] === '1');
    if ($sameAsBilling) {
        $shipping_address   = $address;
        $shipping_state_id  = $state_id;
        $shipping_city_id   = $city_id;
        $shipping_pincode   = $pincode;
    } else {
        $shipping_address   = trim($input['shipping_address'] ?? ($currentCust->shipping_address ?? ''));
        $shipping_state_id  = isset($input['shipping_state_id']) ? (int)$input['shipping_state_id'] : (int)($currentCust->shipping_state_id ?? 0);
        $shipping_city_id   = isset($input['shipping_city_id']) ? (int)$input['shipping_city_id'] : (int)($currentCust->shipping_city_id ?? 0);
        $shipping_pincode   = trim($input['shipping_pincode'] ?? ($currentCust->shipping_pincode ?? ''));
    }

    if (!in_array(strtolower($status), ['active', 'deactive'])) {
        $status = $currentCust->status ?? 'active';
    }
    if (!in_array($party_status, ['Sales', 'Purchase'])) {
        $party_status = $currentCust->party_status ?? 'Sales';
    }

    if ($party_name === '') {
        apiResponse(400, 'Customer Name is required.');
    }

    if ($mobile_no !== '' && !preg_match('/^[0-9]{10}$/', $mobile_no)) {
        apiResponse(400, 'Mobile Number must be exactly 10 digits.');
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        apiResponse(400, 'Please enter a valid Email Address.');
    }

    if ($pan_no !== '' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/', $pan_no)) {
        apiResponse(400, 'PAN Number must be valid 10-character alphanumeric (e.g. ABCDE1234F).');
    }

    if ($gst_no !== '' && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    if ($pincode !== '' && !preg_match('/^[0-9]{6}$/', $pincode)) {
        apiResponse(400, 'Pincode must be exactly 6 digits.');
    }

    if ($shipping_pincode !== '' && !preg_match('/^[0-9]{6}$/', $shipping_pincode)) {
        apiResponse(400, 'Shipping Pincode must be exactly 6 digits.');
    }

    if ($state_id > 0) {
        $stateCheck = $ai_db->aiGetQueryObj("SELECT id FROM tbl_state WHERE id = {$state_id} LIMIT 1");
        if (empty($stateCheck)) {
            apiResponse(400, 'Invalid State ID provided.');
        }
    }
    if ($city_id > 0) {
        $cityCheck = $ai_db->aiGetQueryObj("SELECT id FROM tbl_city WHERE id = {$city_id} LIMIT 1");
        if (empty($cityCheck)) {
            apiResponse(400, 'Invalid City ID provided.');
        }
    }

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $checkDup = $ai_db->aiGetQueryObj("SELECT id, party_name, gst_no FROM tbl_party WHERE company_id = {$company_id} AND LOWER(party_name) = '" . strtolower($safePartyName) . "' AND id != {$customerId} LIMIT 1");
    if (!empty($checkDup)) {
        apiResponse(409, "Customer Name '{$party_name}' already exists for your company.");
    }

    if (!empty($gst_no)) {
        $safeGstCheck = mysqli_real_escape_string($ai_conn, $gst_no);
        $checkGstDup = $ai_db->aiGetQueryObj("SELECT id, party_name, gst_no FROM tbl_party WHERE company_id = {$company_id} AND LOWER(gst_no) = '" . strtolower($safeGstCheck) . "' AND id != {$customerId} LIMIT 1");
        if (!empty($checkGstDup)) {
            apiResponse(409, "GST Number '{$gst_no}' already exists for another party in your company.");
        }
    }

    $safeAddress        = mysqli_real_escape_string($ai_conn, $address);
    $safePincode        = mysqli_real_escape_string($ai_conn, $pincode);
    $safeShippingAddress = mysqli_real_escape_string($ai_conn, $shipping_address);
    $safeShippingPincode = mysqli_real_escape_string($ai_conn, $shipping_pincode);
    $safeMobileNo       = mysqli_real_escape_string($ai_conn, $mobile_no);
    $safeEmail          = mysqli_real_escape_string($ai_conn, $email);
    $safeGstNo          = mysqli_real_escape_string($ai_conn, $gst_no);
    $safePanNo          = mysqli_real_escape_string($ai_conn, $pan_no);
    $safePartyStatus    = mysqli_real_escape_string($ai_conn, $party_status);
    $safeBusinessType   = mysqli_real_escape_string($ai_conn, $business_type);
    $safeBalanceType    = mysqli_real_escape_string($ai_conn, $balance_type);
    $safeRemark         = mysqli_real_escape_string($ai_conn, $remark);
    $safeStatus         = mysqli_real_escape_string($ai_conn, $status);

    $updateQry = "UPDATE tbl_party SET 
                  party_name        = '{$safePartyName}',
                  address           = '{$safeAddress}',
                  state_id          = {$state_id},
                  city_id           = {$city_id},
                  pincode           = '{$safePincode}',
                  shipping_address  = '{$safeShippingAddress}',
                  shipping_state_id = {$shipping_state_id},
                  shipping_city_id  = {$shipping_city_id},
                  shipping_pincode  = '{$safeShippingPincode}',
                  mobile_no         = '{$safeMobileNo}',
                  email             = '{$safeEmail}',
                  gst_no            = '{$safeGstNo}',
                  pan_no            = '{$safePanNo}',
                  party_status      = '{$safePartyStatus}',
                  business_type     = '{$safeBusinessType}',
                  opening_balance   = {$opening_balance},
                  balance_type      = '{$safeBalanceType}',
                  outstanding       = {$outstanding},
                  remark            = '{$safeRemark}',
                  status            = '{$safeStatus}'
                  WHERE id = {$customerId} AND company_id = {$company_id}";

    $res = mysqli_query($ai_conn, $updateQry);
    if (!$res) {
        apiResponse(500, 'Failed to update customer: ' . mysqli_error($ai_conn));
    }

    $stateRow     = $state_id > 0 ? $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id = {$state_id} LIMIT 1") : [];
    $cityRow      = $city_id > 0 ? $ai_db->aiGetQueryObj("SELECT city_name FROM tbl_city WHERE id = {$city_id} LIMIT 1") : [];
    $shipStateRow = $shipping_state_id > 0 ? $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id = {$shipping_state_id} LIMIT 1") : [];
    $shipCityRow  = $shipping_city_id > 0 ? $ai_db->aiGetQueryObj("SELECT city_name FROM tbl_city WHERE id = {$shipping_city_id} LIMIT 1") : [];

    $updateSuccessMsg = (strcasecmp($party_status, 'Purchase') === 0) ? 'Vendor updated successfully.' : 'Customer updated successfully.';

    apiResponse(200, $updateSuccessMsg, [
        'id'                  => $customerId,
        'company_id'          => $company_id,
        'customer_name'       => $party_name,
        'address'             => $address,
        'state_id'            => $state_id,
        'state_name'          => !empty($stateRow) ? $stateRow[0]->state_name : '',
        'city_id'             => $city_id,
        'city_name'           => !empty($cityRow) ? $cityRow[0]->city_name : '',
        'pincode'             => $pincode,
        'shipping_address'    => $shipping_address,
        'shipping_state_id'   => $shipping_state_id,
        'shipping_state_name' => !empty($shipStateRow) ? $shipStateRow[0]->state_name : '',
        'shipping_city_id'    => $shipping_city_id,
        'shipping_city_name'  => !empty($shipCityRow) ? $shipCityRow[0]->city_name : '',
        'shipping_pincode'    => $shipping_pincode,
        'mobile_no'           => $mobile_no,
        'email'               => $email,
        'gst_no'              => $gst_no,
        'pan_no'              => $pan_no,
        'party_status'        => $party_status,
        'business_type'       => $business_type,
        'opening_balance'     => $opening_balance,
        'balance_type'        => $balance_type,
        'outstanding'         => $outstanding,
        'remark'              => $remark,
        'status'              => $status
    ]);
}

if ($action === 'customer-delete') {
    if ($method !== 'DELETE' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use DELETE or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $customerId = (int)($input['id'] ?? ($input['customer_id'] ?? ($_GET['id'] ?? 0)));

    if ($customerId <= 0) {
        apiResponse(400, 'Customer id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT id, party_name FROM tbl_party WHERE id = {$customerId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Customer not found.');
    }

    $custName = $existing[0]->party_name;

    $delQry = "DELETE FROM tbl_party WHERE id = {$customerId} AND company_id = {$company_id}";
    $res = mysqli_query($ai_conn, $delQry);

    if (!$res) {
        apiResponse(500, 'Failed to delete customer: ' . mysqli_error($ai_conn));
    }

    apiResponse(200, 'Customer deleted successfully.', [
        'id'            => $customerId,
        'customer_name' => $custName,
        'deleted'       => true
    ]);
}

if ($action === 'quotation-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $cId = (int)$company['id'];
    if (!ensureQuotationStatusSchema($ai_conn)) {
        apiResponse(500, 'Failed to prepare quotation status schema: ' . mysqli_error($ai_conn));
    }

    // Auto-update expired Draft/Sent quotations to Rejected (due_date < today)
    $todayYmd = date('Y-m-d');
    @mysqli_query($ai_conn, "UPDATE tbl_quotation SET quotation_status='Rejected' WHERE company_id={$cId} AND quotation_status IN ('Draft','Send') AND due_date IS NOT NULL AND due_date != '' AND due_date != '0000-00-00' AND due_date < '{$todayYmd}' AND (converted_invoice_id IS NULL OR converted_invoice_id = 0)");

    // Optional filter by quotation_status
    $filterQuotationStatus = trim($input['quotation_status'] ?? ($_GET['quotation_status'] ?? ''));
    $quoStatusCond = "";
    if (in_array($filterQuotationStatus, getQuotationStatuses(), true)) {
        $quoStatusCond = " AND q.quotation_status = '{$filterQuotationStatus}'";
    }

    $filterDue = trim($input['due_status'] ?? ($input['payment_status'] ?? ($_GET['due_status'] ?? ($_GET['payment_status'] ?? ''))));
    $dueCond = "";
    $todayStr = date('Y-m-d');
    if ($filterDue === 'Active' || $filterDue === 'active') {
        $dueCond = " AND (q.due_date IS NULL OR q.due_date = '' OR q.due_date = '0000-00-00' OR q.due_date >= '{$todayStr}')";
    } elseif ($filterDue === 'Expired' || $filterDue === 'expired' || $filterDue === 'Overdue') {
        $dueCond = " AND q.due_date IS NOT NULL AND q.due_date != '' AND q.due_date != '0000-00-00' AND q.due_date < '{$todayStr}'";
    }

    $filterStatus = trim($input['status'] ?? ($_GET['status'] ?? ''));
    $statusCond = "";
    if ($filterStatus === 'active' || $filterStatus === 'deactive') {
        $statusCond = " AND q.status = '{$filterStatus}'";
    }

    $partyId = (int)($input['party_id'] ?? ($_GET['party_id'] ?? 0));
    $partyCond = "";
    if ($partyId > 0) {
        $partyCond = " AND q.party_id = {$partyId}";
    }

    $search = trim($input['search'] ?? ($_GET['search'] ?? ''));
    $searchCond = "";
    if ($search !== '') {
        $safeSearch = mysqli_real_escape_string($ai_conn, $search);
        $searchCond = " AND (q.quotation_no LIKE '%{$safeSearch}%' OR q.party_name LIKE '%{$safeSearch}%' OR q.gst_no LIKE '%{$safeSearch}%')";
    }

    list($page, $limit, $offset, $isPaginated) = getApiPaginationParams($input, 10);

    // Sort Filter: latest (default), oldest, highest amt, lowest amt, name (party_name A-Z / Z-A)
    $orderBy = resolveListSortOrderBy($input, 'q', "COALESCE(NULLIF(TRIM(q.party_name), ''), p.party_name)", true, 'quotation_list_' . $cId, $page);

    // Total filtered records count for pagination
    $countQry = "SELECT COUNT(q.id) AS cnt FROM tbl_quotation q WHERE q.company_id = {$cId} {$dueCond} {$statusCond} {$quoStatusCond} {$partyCond} {$searchCond}";
    $countRes = $ai_db->aiGetQueryObj($countQry);
    $totalFilteredRecords = (int)($countRes[0]->cnt ?? 0);

    $limitSql = ($limit > 0) ? " LIMIT {$offset}, {$limit}" : "";

    $quotationQry = "SELECT q.*, c.company_name, p.mobile_no AS party_mobile, p.email AS party_email,
                            s.state_name, ct.city_name
                     FROM tbl_quotation q
                     LEFT JOIN tbl_company c ON q.company_id = c.id
                     LEFT JOIN tbl_party p ON q.party_id = p.id
                     LEFT JOIN tbl_state s ON q.state_id = s.id
                     LEFT JOIN tbl_city ct ON q.city_id = ct.id
                     WHERE q.company_id = {$cId} {$dueCond} {$statusCond} {$quoStatusCond} {$partyCond} {$searchCond}
                     {$orderBy}{$limitSql}";
    $quotations = $ai_db->aiGetQueryObj($quotationQry);

    $summaryQry = "SELECT 
                        COUNT(id) AS total_quotations,
                        COALESCE(SUM(grand_total), 0) AS total_amount,
                        COUNT(CASE WHEN quotation_status = 'Accepted' THEN 1 END) AS accepted_count,
                        COALESCE(SUM(CASE WHEN quotation_status = 'Accepted' THEN grand_total ELSE 0 END), 0) AS accepted_amount,
                        COUNT(CASE WHEN quotation_status = 'Send' THEN 1 END) AS sent_count,
                        COALESCE(SUM(CASE WHEN quotation_status = 'Send' THEN grand_total ELSE 0 END), 0) AS sent_amount,
                        COUNT(CASE WHEN quotation_status = 'Rejected' THEN 1 END) AS rejected_count,
                        COALESCE(SUM(CASE WHEN quotation_status = 'Rejected' THEN grand_total ELSE 0 END), 0) AS rejected_amount
                   FROM tbl_quotation
                   WHERE company_id = {$cId}";
    $sumRes = $ai_db->aiGetQueryObj($summaryQry);
    $sumData = !empty($sumRes) ? $sumRes[0] : null;

    $totalCount = (int)($sumData->total_quotations ?? 0);
    $allTotalAmount = (float)($sumData->total_amount ?? 0);
    $acceptedCount = (int)($sumData->accepted_count ?? 0);
    $acceptedAmount = (float)($sumData->accepted_amount ?? 0);
    $sentCount = (int)($sumData->sent_count ?? 0);
    $sentAmount = (float)($sumData->sent_amount ?? 0);
    $rejectedCount = (int)($sumData->rejected_count ?? 0);
    $rejectedAmount = (float)($sumData->rejected_amount ?? 0);

    $includeItems = !empty($input['include_items']) || !empty($_GET['include_items']);

    $list = [];
    if (!empty($quotations)) {
        $itemsByQuotation = [];
        if ($includeItems) {
            $qIds = array_map(function ($item) {
                return (int)$item->id;
            }, $quotations);
            if (!empty($qIds)) {
                $qIdsStr = implode(',', $qIds);
                $itemsRows = $ai_db->aiGetQueryObj("
                    SELECT qi.*, p.sku 
                    FROM tbl_quotation_items qi
                    LEFT JOIN tbl_product p ON qi.product_id = p.id
                    WHERE qi.quotation_id IN ({$qIdsStr})
                    ORDER BY qi.id ASC
                ");
                if (!empty($itemsRows)) {
                    foreach ($itemsRows as $iRow) {
                        $qid = (int)$iRow->quotation_id;
                        if (!isset($itemsByQuotation[$qid])) {
                            $itemsByQuotation[$qid] = [];
                        }
                        $itemsByQuotation[$qid][] = [
                            'id'              => (int)$iRow->id,
                            'product_id'      => (int)$iRow->product_id,
                            'description'     => $iRow->description ?? '',
                            'sku'             => $iRow->sku ?? '',
                            'hsn_code'        => $iRow->hsn_code ?? '',
                            'rate'            => (float)$iRow->rate,
                            'rate_formatted'  => '₹' . number_format((float)$iRow->rate, 2),
                            'gst_percent'     => (float)$iRow->gst_percent,
                            'discount_type'   => $iRow->discount_type ?? 'percentage',
                            'discount_value'  => (float)$iRow->discount_value,
                            'discount_amount' => (float)$iRow->discount_amount,
                            'qty'             => (float)$iRow->qty,
                            'net_amount'      => (float)$iRow->net_amount,
                            'tax_amount'      => (float)$iRow->tax_amount,
                            'total_amount'    => (float)$iRow->total_amount,
                            'total_formatted' => '₹' . number_format((float)$iRow->total_amount, 2)
                        ];
                    }
                }
            }
        }

        foreach ($quotations as $row) {
            $qid = (int)$row->id;
            $grandTotal = (float)$row->grand_total;
            $totalTaxable = (float)$row->total_amount;
            $taxAmount = (float)$row->tax_amount;
            $cgst = (float)$row->cgst_amount;
            $sgst = (float)$row->sgst_amount;
            $igst = (float)$row->igst_amount;
            $isExpired = (!empty($row->due_date) && $row->due_date < date('Y-m-d'));
            $isDueActive = !$isExpired;
            $isActive = ($row->status === 'active');

            $formattedQuoId = str_pad($qid, 2, '0', STR_PAD_LEFT);
            $cleanDocSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', $row->quotation_no ?? $qid);
            $computedPdfRel = 'uploads/quotation/quotation_' . $formattedQuoId . '_' . $cleanDocSlug . '.pdf';
            $diskPdfPath = __DIR__ . '/../' . $computedPdfRel;
            if (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500) {
                $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($computedPdfRel, '/');
            } else {
                $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=quotation&id=' . $qid;
            }

            $itemData = [
                'id'                     => $qid,
                'quotation_no'           => $row->quotation_no ?? '',
                'company_id'             => (int)$row->company_id,
                'template_id'            => (int)($company['invoice_template_id'] ?? 1),
                'company_name'           => $row->company_name ?? ($company['company_name'] ?? ''),
                'party_id'               => (int)$row->party_id,
                'party_name'             => $row->party_name ?? '',
                'party_mobile'           => $row->party_mobile ?? '',
                'party_email'            => $row->party_email ?? '',
                'gst_no'                 => $row->gst_no ?? '',
                'address'                => $row->address ?? '',
                'state_id'               => (int)($row->state_id ?? 0),
                'state_name'             => $row->state_name ?? '',
                'city_id'                => (int)($row->city_id ?? 0),
                'city_name'              => $row->city_name ?? '',
                'quotation_date'         => $row->quotation_date ?? '',
                'quotation_date_formatted' => !empty($row->quotation_date) ? date('d-m-Y', strtotime($row->quotation_date)) : '',
                'due_date'               => $row->due_date ?? null,
                'due_date_formatted'     => !empty($row->due_date) ? date('d-m-Y', strtotime($row->due_date)) : '',
                'gst_type'               => $row->gst_type ?? 'with_gst',
                'taxable_amount'         => round($totalTaxable),
                'taxable_formatted'      => '₹' . number_format(round($totalTaxable), 0),
                'cgst_amount'            => round($cgst),
                'sgst_amount'            => round($sgst),
                'igst_amount'            => round($igst),
                'tax_amount'             => round($taxAmount),
                'tax_amount_formatted'   => '₹' . number_format(round($taxAmount), 0),
                'grand_total'            => round($grandTotal),
                'grand_total_formatted'  => '₹' . number_format(round($grandTotal), 0),
                'quotation_status'       => $row->quotation_status ?? 'Draft',
                'status'                 => $row->status ?? 'active',
                'is_expired'             => $isExpired,
                'converted_invoice_id'   => (int)($row->converted_invoice_id ?? 0),
                'is_converted'           => (!empty($row->converted_invoice_id) && (int)$row->converted_invoice_id > 0),
                'is_locked'              => (!empty($row->converted_invoice_id) && (int)$row->converted_invoice_id > 0),
                'pdf_url'                => $fullPdfUrl,
                'created_at'             => $row->created_at ?? ''
            ];

            if ($includeItems) {
                $itemData['items'] = $itemsByQuotation[$qid] ?? [];
            }

            $list[] = $itemData;
        }
    }

    apiResponse(200, 'Quotation list retrieved successfully.', [
        'company_id'   => $cId,
        'company_name' => $company['company_name'] ?? '',
        'total'        => count($list),
        'pagination'   => buildApiPaginationData($page, $limit, $totalFilteredRecords),
        'summary'      => [
            'total_quotations'          => $totalCount,
            'total_amount'              => round($allTotalAmount),
            'total_amount_formatted'    => '₹' . number_format(round($allTotalAmount), 0),
            'accepted_count'            => $acceptedCount,
            'accepted_amount'           => round($acceptedAmount),
            'accepted_amount_formatted' => '₹' . number_format(round($acceptedAmount), 0),
            'sent_count'                => $sentCount,
            'sent_amount'               => round($sentAmount),
            'sent_amount_formatted'     => '₹' . number_format(round($sentAmount), 0),
            'rejected_count'            => $rejectedCount,
            'rejected_amount'           => round($rejectedAmount),
            'rejected_amount_formatted' => '₹' . number_format(round($rejectedAmount), 0)
        ],
        'quotations'   => $list
    ]);
}

if ($action === 'quotation-generate-no') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];

    $nextQuotationNo = generateQuotationNo($ai_db, $company_id);

    apiResponse(200, 'Next quotation number generated successfully.', [
        'company_id'   => $company_id,
        'quotation_no' => $nextQuotationNo
    ]);
}

if ($action === 'quotation-add') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $company_has_gst = (int)($company['gst_applicable'] ?? 0) === 1;
    if (!ensureQuotationStatusSchema($ai_conn)) {
        apiResponse(500, 'Failed to prepare quotation status schema: ' . mysqli_error($ai_conn));
    }

    $party_id = (int)($input['party_id'] ?? 0);
    $party_name = trim($input['party_name'] ?? '');
    $gst_no = trim($input['gst_no'] ?? '');
    $address = trim($input['address'] ?? '');
    $state_id = (int)($input['state_id'] ?? 0);
    $city_id = (int)($input['city_id'] ?? 0);
    $city_name = trim($input['city_name'] ?? '');

    if ($party_id > 0) {
        $partyRow = $ai_db->aiGetQueryObj("SELECT * FROM tbl_party WHERE id={$party_id} AND company_id={$company_id} LIMIT 1");
        if (empty($partyRow)) {
            apiResponse(404, 'Selected Customer/Party not found for this company.');
        }
        $pty = $partyRow[0];
        if (empty($party_name)) $party_name = $pty->party_name ?? '';
        if (empty($gst_no)) $gst_no = $pty->gst_no ?? '';
        if (empty($address)) $address = $pty->address ?? '';
        if ($state_id <= 0) $state_id = (int)($pty->state_id ?? 0);
        if ($city_id <= 0) $city_id = (int)($pty->city_id ?? 0);
    }

    if (empty($party_name)) {
        apiResponse(400, 'Party Name is required.');
    }

    if ($state_id <= 0) {
        apiResponse(400, 'State is required.');
    }

    $state_name = '';
    if ($state_id > 0) {
        $stObj = $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id={$state_id} LIMIT 1");
        if (!empty($stObj)) {
            $state_name = $stObj[0]->state_name ?? '';
        }
    }

    if (empty($city_name) && $city_id > 0) {
        $ctObj = $ai_db->aiGetQueryObj("SELECT city_name FROM tbl_city WHERE id={$city_id} LIMIT 1");
        if (!empty($ctObj)) {
            $city_name = $ctObj[0]->city_name ?? '';
        }
    }

    $quotation_no = trim($input['quotation_no'] ?? '');
    if (empty($quotation_no)) {
        $quotation_no = generateQuotationNo($ai_db, $company_id);
    } else {
        $safeQNo = mysqli_real_escape_string($ai_conn, $quotation_no);
        $checkDupQ = $ai_db->aiGetQueryObj("SELECT id FROM tbl_quotation WHERE quotation_no='{$safeQNo}' AND company_id={$company_id} LIMIT 1");
        if (!empty($checkDupQ)) {
            apiResponse(400, "Quotation Number '{$quotation_no}' already exists for this company.");
        }
    }
    $quotation_date = !empty($input['quotation_date']) ? date('Y-m-d', strtotime($input['quotation_date'])) : (!empty($input['date']) ? date('Y-m-d', strtotime($input['date'])) : date('Y-m-d'));

    $due_date = !empty($input['due_date']) ? date('Y-m-d', strtotime($input['due_date'])) : $quotation_date;
    if ($due_date < $quotation_date) {
        apiResponse(400, "Due Date cannot be earlier than Quotation Date ({$quotation_date}).");
    }
    $quotation_status = trim($input['quotation_status'] ?? 'Draft');
    if (!in_array($quotation_status, getQuotationStatuses(), true)) {
        apiResponse(400, "Invalid quotation status '{$quotation_status}'. Allowed values are: 'Draft', 'Send', 'Accepted', 'Rejected'.");
    }
    if ($due_date < date('Y-m-d') && in_array($quotation_status, ['Send', 'Accepted'], true)) {
        apiResponse(400, "Expired quotations cannot be marked '{$quotation_status}'. Only 'Rejected' is allowed.");
    }

    if (!$company_has_gst) {
        $gst_no = '';
    }

    if ($company_has_gst && !empty($gst_no) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    $status = (isset($input['status']) && strtolower(trim($input['status'])) === 'deactive') ? 'deactive' : 'active';

    $rawItems = $input['items'] ?? ($input['products'] ?? []);
    if (!is_array($rawItems) || count($rawItems) === 0) {
        apiResponse(400, 'At least one product item is required in items array.');
    }

    $processedItems = [];
    $totalTaxable = 0.00;
    $totalTax = 0.00;

    foreach ($rawItems as $idx => $it) {
        $desc = trim($it['description'] ?? ($it['product_name'] ?? ''));
        $prodId = (int)($it['product_id'] ?? 0);
        $hsn = trim($it['hsn_code'] ?? ($it['hsn'] ?? ''));

        if ($prodId <= 0) {
            $nameHint = !empty($desc) ? " for '{$desc}'" : "";
            apiResponse(400, "Item{$nameHint} (index {$idx}) must have a valid product_id.");
        }

        // Validate product exists, belongs to company, and is active
        $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, sales_price, gst_rate, status FROM tbl_product WHERE id={$prodId} AND company_id={$company_id} LIMIT 1");
        if (empty($pFind)) {
            $nameText = !empty($desc) ? " '{$desc}'" : "";
            apiResponse(404, "Product{$nameText} with ID {$prodId} (index {$idx}) does not exist for your company.");
        }
        if (strtolower($pFind[0]->status ?? '') !== 'active') {
            apiResponse(400, "Product '{$pFind[0]->product_name}' (ID {$prodId}) is deactivated. Only active products can be added to a quotation.");
        }

        if (empty($desc)) $desc = $pFind[0]->product_name ?? '';
        if (empty($hsn))  $hsn  = $pFind[0]->hsn_code ?? '';

        if (empty($desc)) {
            apiResponse(400, "Item at index {$idx} must have a valid description or product name.");
        }

        $rate = floatval($it['rate'] ?? ($it['price'] ?? 0));
        $qty = floatval($it['qty'] ?? ($it['quantity'] ?? 1));
        if ($qty <= 0) $qty = 1;
        $prodGstRate = floatval($pFind[0]->gst_rate ?? 18);
        $gstPct = $company_has_gst ? (isset($it['gst_percent']) ? floatval($it['gst_percent']) : (isset($it['gst_pct']) ? floatval($it['gst_pct']) : $prodGstRate)) : 0.00;

        $discType = in_array(strtolower(trim($it['discount_type'] ?? '')), ['fixed', 'percentage'], true) ? strtolower(trim($it['discount_type'])) : 'percentage';
        $discVal = floatval($it['discount_value'] ?? ($it['discount_val'] ?? 0));

        $baseAmt = $rate * $qty;
        $discAmt = 0.00;
        if ($discType === 'percentage') {
            $discAmt = ($baseAmt * $discVal) / 100.00;
        } else {
            $discAmt = min($baseAmt, $discVal);
        }
        if ($discAmt > $baseAmt) $discAmt = $baseAmt;

        $netAmt = $baseAmt - $discAmt;
        $itemTax = $company_has_gst ? (($netAmt * $gstPct) / 100.00) : 0.00;
        $itemTotal = $netAmt + $itemTax;

        $totalTaxable += $netAmt;
        $totalTax += $itemTax;

        $processedItems[] = [
            'product_id'      => $prodId,
            'description'     => $desc,
            'hsn_code'        => $hsn,
            'rate'            => $rate,
            'qty'             => $qty,
            'gst_percent'     => $gstPct,
            'discount_type'   => $discType,
            'discount_value'  => $discVal,
            'discount_amount' => $discAmt,
            'net_amount'      => $netAmt,
            'tax_amount'      => $itemTax,
            'total_amount'    => $itemTotal
        ];
    }

    $isGujarat = false;
    if (!empty($state_name) && stripos($state_name, 'gujarat') !== false) {
        $isGujarat = true;
    } elseif ($state_id === 7) {
        $isGujarat = true;
    }

    $cgst_amount = 0.00;
    $sgst_amount = 0.00;
    $igst_amount = 0.00;

    if ($company_has_gst) {
        if ($isGujarat) {
            $cgst_amount = $totalTax / 2.00;
            $sgst_amount = $totalTax / 2.00;
            $igst_amount = 0.00;
        } else {
            $cgst_amount = 0.00;
            $sgst_amount = 0.00;
            $igst_amount = $totalTax;
        }
    }

    $grand_total = round($totalTaxable + $totalTax);

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $safeGstNo = mysqli_real_escape_string($ai_conn, $gst_no);
    $safeQNo = mysqli_real_escape_string($ai_conn, $quotation_no);
    $safeAddress = mysqli_real_escape_string($ai_conn, $address);
    $safeStateName = mysqli_real_escape_string($ai_conn, $state_name);
    $safeCityName = mysqli_real_escape_string($ai_conn, $city_name);
    $dueSql = $due_date ? "'{$due_date}'" : "NULL";
    $dbGstType = $company_has_gst ? 'with_gst' : 'without_gst';
    $cleanQuoNo = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $quotation_no);
    $computed_pdf_url = 'uploads/quotation/quotation_' . $cleanQuoNo . '.pdf';

    $reqTemplateId = (int)($company['invoice_template_id'] ?? 1);
    $insertQuotationQry = "INSERT INTO tbl_quotation SET
        company_id = {$company_id},
        party_id = {$party_id},
        party_name = '{$safePartyName}',
        gst_no = '{$safeGstNo}',
        quotation_no = '{$safeQNo}',
        address = '{$safeAddress}',
        state_id = {$state_id},
        city_id = {$city_id},
        quotation_date = '{$quotation_date}',
        due_date = {$dueSql},
        gst_type = '{$dbGstType}',
        total_amount = {$totalTaxable},
        cgst_amount = {$cgst_amount},
        sgst_amount = {$sgst_amount},
        igst_amount = {$igst_amount},
        tax_amount = {$totalTax},
        grand_total = {$grand_total},
        quotation_status = '{$quotation_status}',
        pdf_url = '{$computed_pdf_url}',
        status = '{$status}'";

    $insRes = mysqli_query($ai_conn, $insertQuotationQry);
    if (!$insRes) {
        apiResponse(500, 'Failed to save quotation: ' . mysqli_error($ai_conn));
    }

    $newQuotationId = (int)mysqli_insert_id($ai_conn);
    $formattedQuoId = str_pad($newQuotationId, 2, '0', STR_PAD_LEFT);
    $cleanQuoNoNew = preg_replace('/[^a-zA-Z0-9_]/', '_', $quotation_no);
    $computed_pdf_url = 'uploads/quotation/quotation_' . $formattedQuoId . '_' . $cleanQuoNoNew . '.pdf';
    mysqli_query($ai_conn, "UPDATE tbl_quotation SET pdf_url='{$computed_pdf_url}' WHERE id={$newQuotationId}");

    foreach ($processedItems as $pItem) {
        $pDesc = mysqli_real_escape_string($ai_conn, $pItem['description']);
        $pHsn = mysqli_real_escape_string($ai_conn, $pItem['hsn_code']);

        $itemQry = "INSERT INTO tbl_quotation_items SET
            quotation_id = {$newQuotationId},
            product_id = {$pItem['product_id']},
            description = '{$pDesc}',
            hsn_code = '{$pHsn}',
            rate = {$pItem['rate']},
            gst_percent = {$pItem['gst_percent']},
            discount_type = '{$pItem['discount_type']}',
            discount_value = {$pItem['discount_value']},
            discount_amount = {$pItem['discount_amount']},
            qty = {$pItem['qty']},
            net_amount = {$pItem['net_amount']},
            tax_amount = {$pItem['tax_amount']},
            total_amount = {$pItem['total_amount']}";
        mysqli_query($ai_conn, $itemQry);
    }

    if ($party_id > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($party_id);
    }

    // Auto generate physical PDF file on server
    require_once __DIR__ . '/../includes/server-pdf-generator.php';
    $pdfSaved = generateDocumentPdfServerSide($newQuotationId, 'quotation');
    $actualRelPath = !empty($pdfSaved) ? $pdfSaved : $computed_pdf_url;
    $diskPdfPath = __DIR__ . '/../' . ltrim($actualRelPath, '/');
    if ($pdfSaved || (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500)) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($actualRelPath, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=quotation&id=' . $newQuotationId;
    }

    apiResponse(200, 'Quotation created successfully.', [
        'id'                     => $newQuotationId,
        'quotation_no'           => $quotation_no,
        'quotation_status'       => $quotation_status,
        'template_id'            => $reqTemplateId,
        'company_id'             => $company_id,
        'party_id'               => $party_id,
        'party_name'             => $party_name,
        'gst_no'                 => $gst_no,
        'quotation_date'         => $quotation_date,
        'quotation_date_formatted' => date('d-m-Y', strtotime($quotation_date)),
        'due_date'               => $due_date,
        'due_date_formatted'     => date('d-m-Y', strtotime($due_date)),
        'taxable_amount'         => round($totalTaxable, 2),
        'taxable_formatted'      => '₹' . number_format($totalTaxable, 2),
        'cgst_amount'            => round($cgst_amount, 2),
        'sgst_amount'            => round($sgst_amount, 2),
        'igst_amount'            => round($igst_amount, 2),
        'tax_amount'             => round($totalTax, 2),
        'tax_amount_formatted'   => '₹' . number_format($totalTax, 2),
        'grand_total'            => round($grand_total, 2),
        'grand_total_formatted'  => '₹' . number_format($grand_total, 2),
        'status'                 => $status,
        'items_count'            => count($processedItems),
        'pdf_url'                => $fullPdfUrl
    ]);
}

if ($action === 'quotation-edit') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $quotationId = (int)($input['id'] ?? ($input['quotation_id'] ?? ($_GET['id'] ?? ($_GET['quotation_id'] ?? 0))));

    if ($quotationId <= 0) {
        apiResponse(400, 'Quotation id is required.');
    }

    $quotationRes = $ai_db->aiGetQueryObj("
        SELECT q.*, c.company_name, 
               p.mobile_no AS party_mobile, p.email AS party_email,
               s.state_name, ct.city_name
        FROM tbl_quotation q
        LEFT JOIN tbl_company c ON q.company_id = c.id
        LEFT JOIN tbl_party p ON q.party_id = p.id
        LEFT JOIN tbl_state s ON q.state_id = s.id
        LEFT JOIN tbl_city ct ON q.city_id = ct.id
        WHERE q.id = {$quotationId} AND q.company_id = {$company_id}
        LIMIT 1
    ");

    if (empty($quotationRes)) {
        apiResponse(404, 'Quotation not found.');
    }

    $q = $quotationRes[0];

    // Fetch items with product information
    $itemsRows = $ai_db->aiGetQueryObj("
        SELECT qi.*, p.sku, p.product_name, p.status AS product_status
        FROM tbl_quotation_items qi
        LEFT JOIN tbl_product p ON qi.product_id = p.id
        WHERE qi.quotation_id = {$quotationId}
        ORDER BY qi.id ASC
    ");

    $items = [];
    if (!empty($itemsRows)) {
        foreach ($itemsRows as $iRow) {
            $items[] = [
                'id'              => (int)$iRow->id,
                'product_id'      => (int)$iRow->product_id,
                'product_name'    => $iRow->product_name ?? '',
                'product_status'  => $iRow->product_status ?? 'active',
                'description'     => $iRow->description ?? '',
                'sku'             => $iRow->sku ?? '',
                'hsn_code'        => $iRow->hsn_code ?? '',
                'rate'            => (float)$iRow->rate,
                'rate_formatted'  => '₹' . number_format((float)$iRow->rate, 2),
                'gst_percent'     => (float)$iRow->gst_percent,
                'discount_type'   => $iRow->discount_type ?? 'percentage',
                'discount_value'  => (float)$iRow->discount_value,
                'discount_amount' => (float)$iRow->discount_amount,
                'qty'             => (float)$iRow->qty,
                'net_amount'      => (float)$iRow->net_amount,
                'tax_amount'      => (float)$iRow->tax_amount,
                'total_amount'    => (float)$iRow->total_amount,
                'total_formatted' => '₹' . number_format((float)$iRow->total_amount, 2)
            ];
        }
    }

    $formattedQuoId = str_pad($quotationId, 2, '0', STR_PAD_LEFT);
    $cleanDocSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', $q->quotation_no ?? $quotationId);
    $computedPdfRel = 'uploads/quotation/quotation_' . $formattedQuoId . '_' . $cleanDocSlug . '.pdf';
    $diskPdfPath = __DIR__ . '/../' . $computedPdfRel;
    if (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($computedPdfRel, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=quotation&id=' . $quotationId;
    }

    $isExpired = (!empty($q->due_date) && $q->due_date < date('Y-m-d'));
    $isConverted = (!empty($q->converted_invoice_id) && (int)$q->converted_invoice_id > 0);

    apiResponse(200, 'Quotation details retrieved successfully.', [
        'id'                       => (int)$q->id,
        'quotation_no'             => $q->quotation_no ?? '',
        'template_id'              => (int)($company['invoice_template_id'] ?? 1),
        'company_id'               => (int)$q->company_id,
        'company_name'             => $q->company_name ?? ($company['company_name'] ?? ''),
        'party_id'                 => (int)$q->party_id,
        'party_name'               => $q->party_name ?? '',
        'party_mobile'             => $q->party_mobile ?? '',
        'party_email'              => $q->party_email ?? '',
        'gst_no'                   => $q->gst_no ?? '',
        'address'                  => $q->address ?? '',
        'state_id'                 => (int)($q->state_id ?? 0),
        'state_name'               => $q->state_name ?? '',
        'city_id'                  => (int)($q->city_id ?? 0),
        'city_name'                => $q->city_name ?? '',
        'quotation_date'           => $q->quotation_date ?? '',
        'quotation_date_formatted' => !empty($q->quotation_date) ? date('d-m-Y', strtotime($q->quotation_date)) : '',
        'due_date'                 => $q->due_date ?? null,
        'due_date_formatted'       => !empty($q->due_date) ? date('d-m-Y', strtotime($q->due_date)) : '',
        'gst_type'                 => $q->gst_type ?? 'with_gst',
        'taxable_amount'           => (float)($q->total_amount ?? 0),
        'taxable_formatted'        => '₹' . number_format((float)($q->total_amount ?? 0), 2),
        'cgst_amount'              => (float)($q->cgst_amount ?? 0),
        'sgst_amount'              => (float)($q->sgst_amount ?? 0),
        'igst_amount'              => (float)($q->igst_amount ?? 0),
        'tax_amount'               => (float)($q->tax_amount ?? 0),
        'tax_amount_formatted'     => '₹' . number_format((float)($q->tax_amount ?? 0), 2),
        'grand_total'              => (float)($q->grand_total ?? 0),
        'grand_total_formatted'    => '₹' . number_format((float)($q->grand_total ?? 0), 2),
        'quotation_status'         => $q->quotation_status ?? 'Draft',
        'status'                   => $q->status ?? 'active',
        'is_expired'               => $isExpired,
        'is_converted'             => $isConverted,
        'converted_invoice_id'     => (int)($q->converted_invoice_id ?? 0),
        'is_locked'                => $isConverted,
        'pdf_url'                  => $fullPdfUrl,
        'items'                    => $items,
        'created_at'               => $q->created_at ?? ''
    ]);
}

if ($action === 'quotation-update') {
    if ($method !== 'POST' && $method !== 'PUT') {
        apiResponse(405, 'Method not allowed. Use POST or PUT.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $company_has_gst = ((int)($company['gst_applicable'] ?? 0) === 1);
    if (!ensureQuotationStatusSchema($ai_conn)) {
        apiResponse(500, 'Failed to prepare quotation status schema: ' . mysqli_error($ai_conn));
    }

    $quotationId = (int)($input['id'] ?? ($input['quotation_id'] ?? ($_GET['id'] ?? ($_GET['quotation_id'] ?? 0))));
    if ($quotationId <= 0) {
        apiResponse(400, 'Quotation id is required.');
    }

    $existingQ = $ai_db->aiGetQueryObj("SELECT * FROM tbl_quotation WHERE id = {$quotationId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existingQ)) {
        apiResponse(404, 'Quotation not found.');
    }
    $currQ = $existingQ[0];
    $prevPartyId = (int)($currQ->party_id ?? 0);

    // If already converted to invoice, prevent modifying critical values
    if (!empty($currQ->converted_invoice_id) && (int)$currQ->converted_invoice_id > 0) {
        apiResponse(400, 'This quotation has already been converted to an invoice and cannot be modified.');
    }

    $party_id = isset($input['party_id']) ? (int)$input['party_id'] : (int)($currQ->party_id ?? 0);
    $party_name = trim($input['party_name'] ?? ($currQ->party_name ?? ''));
    $gst_no = trim($input['gst_no'] ?? ($currQ->gst_no ?? ''));
    $address = trim($input['address'] ?? ($currQ->address ?? ''));
    $state_id = isset($input['state_id']) ? (int)$input['state_id'] : (int)($currQ->state_id ?? 0);
    $city_id = isset($input['city_id']) ? (int)$input['city_id'] : (int)($currQ->city_id ?? 0);

    if ($party_id > 0) {
        $partyRow = $ai_db->aiGetQueryObj("SELECT * FROM tbl_party WHERE id={$party_id} AND company_id={$company_id} LIMIT 1");
        if (empty($partyRow)) {
            apiResponse(404, 'Selected Customer/Party not found for this company.');
        }
        $pty = $partyRow[0];
        if (empty($party_name)) $party_name = $pty->party_name ?? '';
        if (empty($gst_no)) $gst_no = $pty->gst_no ?? '';
        if (empty($address)) $address = $pty->address ?? '';
        if ($state_id <= 0) $state_id = (int)($pty->state_id ?? 0);
        if ($city_id <= 0) $city_id = (int)($pty->city_id ?? 0);
    }

    if (empty($party_name)) {
        apiResponse(400, 'Party Name is required.');
    }
    if ($state_id <= 0) {
        apiResponse(400, 'State is required.');
    }

    $state_name = '';
    if ($state_id > 0) {
        $stObj = $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id={$state_id} LIMIT 1");
        if (!empty($stObj)) {
            $state_name = $stObj[0]->state_name ?? '';
        }
    }

    $quotation_no = trim($input['quotation_no'] ?? ($currQ->quotation_no ?? ''));
    if (empty($quotation_no)) {
        $quotation_no = $currQ->quotation_no;
    } else {
        $safeQNo = mysqli_real_escape_string($ai_conn, $quotation_no);
        $checkDupQ = $ai_db->aiGetQueryObj("SELECT id FROM tbl_quotation WHERE quotation_no='{$safeQNo}' AND company_id={$company_id} AND id != {$quotationId} LIMIT 1");
        if (!empty($checkDupQ)) {
            apiResponse(400, "Quotation Number '{$quotation_no}' is already used by another quotation.");
        }
    }
    $quotation_date = !empty($input['quotation_date']) ? date('Y-m-d', strtotime($input['quotation_date'])) : ($currQ->quotation_date ?? date('Y-m-d'));
    $due_date = !empty($input['due_date']) ? date('Y-m-d', strtotime($input['due_date'])) : (!empty($currQ->due_date) ? $currQ->due_date : $quotation_date);
    if ($due_date < $quotation_date) {
        apiResponse(400, "Due Date cannot be earlier than Quotation Date ({$quotation_date}).");
    }
    $quotation_status = trim($input['quotation_status'] ?? ($currQ->quotation_status ?? 'Draft'));
    if (!in_array($quotation_status, getQuotationStatuses(), true)) {
        apiResponse(400, "Invalid quotation status '{$quotation_status}'. Allowed values are: 'Draft', 'Send', 'Accepted', 'Rejected'.");
    }
    if (isset($input['quotation_status']) && $due_date < date('Y-m-d') && in_array($quotation_status, ['Send', 'Accepted'], true)) {
        apiResponse(400, "Expired quotations cannot be marked '{$quotation_status}'. Only 'Rejected' is allowed.");
    }

    if (!$company_has_gst) {
        $gst_no = '';
    }
    if ($company_has_gst && !empty($gst_no) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    $payment_status = isset($input['payment_status']) ? ((strtolower(trim($input['payment_status'])) === 'paid') ? 'Paid' : 'Pending') : ($currQ->payment_status ?? 'Pending');
    $status = isset($input['status']) ? ((strtolower(trim($input['status'])) === 'deactive') ? 'deactive' : 'active') : ($currQ->status ?? 'active');

    $rawItems = $input['items'] ?? ($input['products'] ?? null);
    if ($rawItems !== null && (!is_array($rawItems) || count($rawItems) === 0)) {
        apiResponse(400, 'At least one product item is required.');
    }

    // Process items if provided; otherwise reuse existing items to calculate totals
    $processedItems = [];
    $totalTaxable = 0.00;
    $totalTax = 0.00;

    if ($rawItems !== null) {
        foreach ($rawItems as $idx => $it) {
            $desc = trim($it['description'] ?? ($it['product_name'] ?? ''));
            $prodId = (int)($it['product_id'] ?? 0);
            $hsn = trim($it['hsn_code'] ?? ($it['hsn'] ?? ''));

            if ($prodId <= 0) {
                $nameHint = !empty($desc) ? " for '{$desc}'" : "";
                apiResponse(400, "Item{$nameHint} (index {$idx}) must have a valid product_id.");
            }

            // Validate product exists, belongs to company, and is active
            $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, sales_price, gst_rate, status FROM tbl_product WHERE id={$prodId} AND company_id={$company_id} LIMIT 1");
            if (empty($pFind)) {
                $nameText = !empty($desc) ? " '{$desc}'" : "";
                apiResponse(404, "Product{$nameText} with ID {$prodId} (index {$idx}) does not exist for your company.");
            }
            if (strtolower($pFind[0]->status ?? '') !== 'active') {
                apiResponse(400, "Product '{$pFind[0]->product_name}' (ID {$prodId}) is deactivated. Only active products can be added to a quotation.");
            }

            if (empty($desc)) $desc = $pFind[0]->product_name ?? '';
            if (empty($hsn))  $hsn  = $pFind[0]->hsn_code ?? '';

            if (empty($desc)) {
                apiResponse(400, "Item at index {$idx} must have a valid description or product name.");
            }

            $rate = floatval($it['rate'] ?? ($it['price'] ?? 0));
            $qty = floatval($it['qty'] ?? ($it['quantity'] ?? 1));
            if ($qty <= 0) $qty = 1;
            $prodGstRate = floatval($pFind[0]->gst_rate ?? 18);
            $gstPct = $company_has_gst ? (isset($it['gst_percent']) ? floatval($it['gst_percent']) : (isset($it['gst_pct']) ? floatval($it['gst_pct']) : $prodGstRate)) : 0.00;

            $discType = in_array(strtolower(trim($it['discount_type'] ?? '')), ['fixed', 'percentage'], true) ? strtolower(trim($it['discount_type'])) : 'percentage';
            $discVal = floatval($it['discount_value'] ?? ($it['discount_val'] ?? 0));

            $baseAmt = $rate * $qty;
            $discAmt = 0.00;
            if ($discType === 'percentage') {
                $discAmt = ($baseAmt * $discVal) / 100.00;
            } else {
                $discAmt = min($baseAmt, $discVal);
            }
            if ($discAmt > $baseAmt) $discAmt = $baseAmt;

            $netAmt = $baseAmt - $discAmt;
            $itemTax = $company_has_gst ? (($netAmt * $gstPct) / 100.00) : 0.00;
            $itemTotal = $netAmt + $itemTax;

            $totalTaxable += $netAmt;
            $totalTax += $itemTax;

            $processedItems[] = [
                'product_id'      => $prodId,
                'description'     => $desc,
                'hsn_code'        => $hsn,
                'rate'            => $rate,
                'qty'             => $qty,
                'gst_percent'     => $gstPct,
                'discount_type'   => $discType,
                'discount_value'  => $discVal,
                'discount_amount' => $discAmt,
                'net_amount'      => $netAmt,
                'tax_amount'      => $itemTax,
                'total_amount'    => $itemTotal
            ];
        }
    } else {
        // Items array not provided in update payload: retain existing totals
        $totalTaxable = (float)($currQ->total_amount ?? 0);
        $totalTax = (float)($currQ->tax_amount ?? 0);
    }

    $isGujarat = false;
    if (!empty($state_name) && stripos($state_name, 'gujarat') !== false) {
        $isGujarat = true;
    } elseif ($state_id === 7) {
        $isGujarat = true;
    }

    $cgst_amount = 0.00;
    $sgst_amount = 0.00;
    $igst_amount = 0.00;

    if ($company_has_gst) {
        if ($isGujarat) {
            $cgst_amount = $totalTax / 2.00;
            $sgst_amount = $totalTax / 2.00;
            $igst_amount = 0.00;
        } else {
            $cgst_amount = 0.00;
            $sgst_amount = 0.00;
            $igst_amount = $totalTax;
        }
    }

    $grand_total = round($totalTaxable + $totalTax);

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $safeGstNo = mysqli_real_escape_string($ai_conn, $gst_no);
    $safeQNo = mysqli_real_escape_string($ai_conn, $quotation_no);
    $safeAddress = mysqli_real_escape_string($ai_conn, $address);
    $dueSql = $due_date ? "'{$due_date}'" : "NULL";
    $dbGstType = $company_has_gst ? 'with_gst' : 'without_gst';
    $cleanQuoNo = preg_replace('/[^a-zA-Z0-9_]/', '_', $quotation_no);
    $formattedQuoId = str_pad($quotationId, 2, '0', STR_PAD_LEFT);
    $computed_pdf_url = 'uploads/quotation/quotation_' . $formattedQuoId . '_' . $cleanQuoNo . '.pdf';

    $finalTemplateId = (int)($company['invoice_template_id'] ?? 1);
    $updateQuotationQry = "UPDATE tbl_quotation SET
        party_id = {$party_id},
        party_name = '{$safePartyName}',
        gst_no = '{$safeGstNo}',
        quotation_no = '{$safeQNo}',
        address = '{$safeAddress}',
        state_id = {$state_id},
        city_id = {$city_id},
        quotation_date = '{$quotation_date}',
        due_date = {$dueSql},
        gst_type = '{$dbGstType}',
        total_amount = {$totalTaxable},
        cgst_amount = {$cgst_amount},
        sgst_amount = {$sgst_amount},
        igst_amount = {$igst_amount},
        tax_amount = {$totalTax},
        grand_total = {$grand_total},
        quotation_status = '{$quotation_status}',
        pdf_url = '{$computed_pdf_url}',
        status = '{$status}'
        WHERE id = {$quotationId} AND company_id = {$company_id}";

    $updRes = mysqli_query($ai_conn, $updateQuotationQry);
    if (!$updRes) {
        apiResponse(500, 'Failed to update quotation: ' . mysqli_error($ai_conn));
    }

    // Re-insert items if new items array was supplied
    if ($rawItems !== null) {
        mysqli_query($ai_conn, "DELETE FROM tbl_quotation_items WHERE quotation_id = {$quotationId}");
        foreach ($processedItems as $pItem) {
            $pDesc = mysqli_real_escape_string($ai_conn, $pItem['description']);
            $pHsn = mysqli_real_escape_string($ai_conn, $pItem['hsn_code']);

            $itemQry = "INSERT INTO tbl_quotation_items SET
                quotation_id = {$quotationId},
                product_id = {$pItem['product_id']},
                description = '{$pDesc}',
                hsn_code = '{$pHsn}',
                rate = {$pItem['rate']},
                gst_percent = {$pItem['gst_percent']},
                discount_type = '{$pItem['discount_type']}',
                discount_value = {$pItem['discount_value']},
                discount_amount = {$pItem['discount_amount']},
                qty = {$pItem['qty']},
                net_amount = {$pItem['net_amount']},
                tax_amount = {$pItem['tax_amount']},
                total_amount = {$pItem['total_amount']}";
            mysqli_query($ai_conn, $itemQry);
        }
    }

    // Recalculate outstanding for parties
    if (function_exists('recalculatePartyOutstanding')) {
        if ($party_id > 0) recalculatePartyOutstanding($party_id);
        if ($prevPartyId > 0 && $prevPartyId !== $party_id) recalculatePartyOutstanding($prevPartyId);
    }

    // Auto generate physical PDF file on server
    require_once __DIR__ . '/../includes/server-pdf-generator.php';
    $pdfSaved = generateDocumentPdfServerSide($quotationId, 'quotation');
    $actualRelPath = !empty($pdfSaved) ? $pdfSaved : $computed_pdf_url;
    $diskPdfPath = __DIR__ . '/../' . ltrim($actualRelPath, '/');
    if ($pdfSaved || (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500)) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($actualRelPath, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=quotation&id=' . $quotationId;
    }

    apiResponse(200, 'Quotation updated successfully.', [
        'id'                       => $quotationId,
        'quotation_no'             => $quotation_no,
        'quotation_status'         => $quotation_status,
        'template_id'              => $finalTemplateId,
        'company_id'               => $company_id,
        'party_id'                 => $party_id,
        'party_name'               => $party_name,
        'gst_no'                   => $gst_no,
        'quotation_date'           => $quotation_date,
        'quotation_date_formatted' => date('d-m-Y', strtotime($quotation_date)),
        'due_date'                 => $due_date,
        'due_date_formatted'       => date('d-m-Y', strtotime($due_date)),
        'taxable_amount'           => round($totalTaxable, 2),
        'taxable_formatted'        => '₹' . number_format($totalTaxable, 2),
        'cgst_amount'              => round($cgst_amount, 2),
        'sgst_amount'              => round($sgst_amount, 2),
        'igst_amount'              => round($igst_amount, 2),
        'tax_amount'               => round($totalTax, 2),
        'tax_amount_formatted'     => '₹' . number_format($totalTax, 2),
        'grand_total'              => round($grand_total, 2),
        'grand_total_formatted'    => '₹' . number_format($grand_total, 2),
        'status'                   => $status,
        'items_count'              => ($rawItems !== null) ? count($processedItems) : count($ai_db->aiGetQueryObj("SELECT id FROM tbl_quotation_items WHERE quotation_id = {$quotationId}")),
        'pdf_url'                  => $fullPdfUrl
    ]);
}

if ($action === 'quotation-delete') {
    if ($method !== 'DELETE' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use DELETE or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $quotationId = (int)($input['id'] ?? ($input['quotation_id'] ?? ($_GET['id'] ?? ($_GET['quotation_id'] ?? 0))));

    if ($quotationId <= 0) {
        apiResponse(400, 'Quotation id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT id, quotation_no, party_id, converted_invoice_id FROM tbl_quotation WHERE id = {$quotationId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Quotation not found.');
    }

    $qRow = $existing[0];
    if (!empty($qRow->converted_invoice_id) && (int)$qRow->converted_invoice_id > 0) {
        apiResponse(400, "Quotation '{$qRow->quotation_no}' has already been converted to an invoice and cannot be deleted.");
    }

    $partyId = (int)($qRow->party_id ?? 0);
    $quotNo  = $qRow->quotation_no ?? '';

    // Delete quotation and associated items
    $delQry = "DELETE FROM tbl_quotation WHERE id = {$quotationId} AND company_id = {$company_id}";
    $res = mysqli_query($ai_conn, $delQry);

    if (!$res) {
        apiResponse(500, 'Failed to delete quotation: ' . mysqli_error($ai_conn));
    }

    mysqli_query($ai_conn, "DELETE FROM tbl_quotation_items WHERE quotation_id = {$quotationId}");

    if ($partyId > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($partyId);
    }

    apiResponse(200, 'Quotation deleted successfully.', [
        'id'           => $quotationId,
        'quotation_no' => $quotNo,
        'deleted'      => true
    ]);
}

if ($action === 'quotation-change-status') {
    if ($method !== 'POST' && $method !== 'PUT' && $method !== 'PATCH') {
        apiResponse(405, 'Method not allowed. Use POST, PUT, or PATCH.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    if (!ensureQuotationStatusSchema($ai_conn)) {
        apiResponse(500, 'Failed to prepare quotation status schema: ' . mysqli_error($ai_conn));
    }

    $quotationId = (int)($input['id'] ?? ($input['quotation_id'] ?? ($_GET['id'] ?? ($_GET['quotation_id'] ?? 0))));
    if ($quotationId <= 0) {
        apiResponse(400, 'Quotation id is required.');
    }

    $newStatus = trim($input['quotation_status'] ?? ($input['status'] ?? ($_GET['quotation_status'] ?? ($_GET['status'] ?? ''))));
    if (!in_array($newStatus, getQuotationStatuses(), true)) {
        apiResponse(400, "Invalid quotation status '{$newStatus}'. Allowed values are: 'Draft', 'Send', 'Accepted', 'Rejected'.");
    }

    $existing = $ai_db->aiGetQueryObj("SELECT id, quotation_no, due_date, quotation_status, converted_invoice_id FROM tbl_quotation WHERE id = {$quotationId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Quotation not found.');
    }

    $qRow = $existing[0];

    // Cannot change status if already converted to invoice
    if (!empty($qRow->converted_invoice_id) && (int)$qRow->converted_invoice_id > 0) {
        apiResponse(400, "Cannot change status because Quotation '{$qRow->quotation_no}' has already been converted to an invoice.");
    }

    // Send and Accepted require an unexpired due date; Accepted also requires a due date.
    $today = date('Y-m-d');
    $qDueDate = !empty($qRow->due_date) ? date('Y-m-d', strtotime($qRow->due_date)) : '';
    $isExpired = (!empty($qDueDate) && $qDueDate < $today);

    if ($newStatus === 'Accepted' && empty($qDueDate)) {
        apiResponse(400, "Quotation cannot be accepted because Due Date is not set.");
    }
    if (in_array($newStatus, ['Send', 'Accepted'], true)) {
        if ($isExpired) {
            $formattedDue = date('d-m-Y', strtotime($qDueDate));
            apiResponse(400, "Quotation cannot be marked '{$newStatus}' because its Due Date ({$formattedDue}) has already expired. Only 'Rejected' is allowed.");
        }
    }

    $safeStatus = mysqli_real_escape_string($ai_conn, $newStatus);
    $updQry = "UPDATE tbl_quotation SET quotation_status = '{$safeStatus}' WHERE id = {$quotationId} AND company_id = {$company_id}";
    $res = mysqli_query($ai_conn, $updQry);

    if (!$res) {
        apiResponse(500, 'Failed to update quotation status: ' . mysqli_error($ai_conn));
    }

    apiResponse(200, "Quotation status updated to '{$newStatus}' successfully.", [
        'id'               => $quotationId,
        'quotation_no'     => $qRow->quotation_no ?? '',
        'previous_status'  => $qRow->quotation_status ?? 'Draft',
        'quotation_status' => $newStatus,
        'due_date'         => $qRow->due_date ?? null,
        'is_expired'       => $isExpired
    ]);
}

if ($action === 'quotation-convert-to-invoice') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $quotationId = (int)($input['quotation_id'] ?? ($input['id'] ?? ($_GET['quotation_id'] ?? ($_GET['id'] ?? 0))));

    if ($quotationId <= 0) {
        apiResponse(400, 'Quotation id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT * FROM tbl_quotation WHERE id = {$quotationId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Quotation not found.');
    }

    $quot = $existing[0];

    // Check if already converted
    if (!empty($quot->converted_invoice_id) && (int)$quot->converted_invoice_id > 0) {
        $convInvId = (int)$quot->converted_invoice_id;
        $invCheck = $ai_db->aiGetQueryObj("SELECT invoice_no FROM tbl_invoice WHERE id = {$convInvId} LIMIT 1");
        $invNoStr = !empty($invCheck) ? $invCheck[0]->invoice_no : "#{$convInvId}";
        apiResponse(400, "Quotation '{$quot->quotation_no}' has already been converted to invoice {$invNoStr}.", [
            'already_converted'    => true,
            'quotation_id'         => $quotationId,
            'converted_invoice_id' => $convInvId,
            'invoice_no'           => !empty($invCheck) ? $invCheck[0]->invoice_no : ''
        ]);
    }

    // Fetch items
    $qItems = $ai_db->aiGetQueryObj("SELECT * FROM tbl_quotation_items WHERE quotation_id = {$quotationId} ORDER BY id ASC");
    if (empty($qItems)) {
        apiResponse(400, 'Quotation has no items to convert.');
    }

    // Check stock availability for all products in this quotation BEFORE creating invoice
    $outOfStockErrors = [];
    foreach ($qItems as $chkItem) {
        $pId = (int)($chkItem->product_id ?? 0);
        $reqQty = floatval($chkItem->qty ?? 0);
        $itemDesc = trim($chkItem->description ?? '');

        // Fallback product_id lookup by product_name if missing
        if ($pId <= 0 && !empty($itemDesc)) {
            $escDesc = mysqli_real_escape_string($ai_conn, $itemDesc);
            $pFind = $ai_db->aiGetQueryObj("SELECT id FROM tbl_product WHERE LOWER(TRIM(product_name)) = LOWER(TRIM('{$escDesc}')) AND company_id = {$company_id} LIMIT 1");
            if (!empty($pFind)) {
                $pId = (int)$pFind[0]->id;
            }
        }

        if ($pId > 0 && function_exists('checkProductStockAvailability')) {
            $avail = checkProductStockAvailability($pId, $reqQty);
            if (!empty($avail['track']) && !$avail['available']) {
                $pTitle = !empty($avail['product_name']) ? $avail['product_name'] : $itemDesc;
                $outOfStockErrors[] = [
                    'product_id'      => $pId,
                    'product_name'    => $pTitle,
                    'required_qty'    => $reqQty,
                    'available_stock' => floatval($avail['stock'] ?? 0)
                ];
            }
        }
    }

    if (!empty($outOfStockErrors)) {
        $errStrings = [];
        foreach ($outOfStockErrors as $err) {
            $errStrings[] = "• " . $err['product_name'] . " (Required: " . number_format($err['required_qty'], 2) . ", Available: " . number_format($err['available_stock'], 2) . ")";
        }
        apiResponse(400, "Cannot convert quotation to invoice due to insufficient stock:\n" . implode("\n", $errStrings), [
            'insufficient_stock' => true,
            'details'            => $outOfStockErrors
        ]);
    }

    // Generate Invoice Number (or accept custom invoice_no if passed in payload)
    $invNo = trim($input['invoice_no'] ?? '');
    if (empty($invNo)) {
        $invNo = generateInvoiceNo($ai_db, $company_id);
    }

    $safeInvNo = mysqli_real_escape_string($ai_conn, $invNo);
    $checkDup = $ai_db->aiGetQueryObj("SELECT id FROM tbl_invoice WHERE invoice_no = '{$safeInvNo}' AND company_id = {$company_id} LIMIT 1");
    if (!empty($checkDup)) {
        apiResponse(400, "Invoice Number '{$invNo}' already exists for this company.");
    }

    $today = date('Y-m-d');
    $invoiceDate = !empty($input['invoice_date']) ? date('Y-m-d', strtotime($input['invoice_date'])) : $today;
    $dueDate = !empty($input['due_date']) ? date('Y-m-d', strtotime($input['due_date'])) : (!empty($quot->due_date) ? $quot->due_date : $invoiceDate);
    $safePartyName = mysqli_real_escape_string($ai_conn, $quot->party_name ?? '');
    $company_has_gst = (int)($company['gst_applicable'] ?? 0) === 1;
    $safeGstNo = $company_has_gst ? mysqli_real_escape_string($ai_conn, $quot->gst_no ?? '') : '';
    $safeAddress = mysqli_real_escape_string($ai_conn, $quot->address ?? '');
    $dueSql = $dueDate ? "'{$dueDate}'" : "NULL";

    $invTotalAmount = floatval($quot->total_amount ?? 0);
    $invCgst = $company_has_gst ? floatval($quot->cgst_amount ?? 0) : 0.00;
    $invSgst = $company_has_gst ? floatval($quot->sgst_amount ?? 0) : 0.00;
    $invIgst = $company_has_gst ? floatval($quot->igst_amount ?? 0) : 0.00;
    $invTax = $company_has_gst ? floatval($quot->tax_amount ?? 0) : 0.00;
    $invGrandTotal = $company_has_gst ? floatval($quot->grand_total ?? 0) : $invTotalAmount;

    $insInvSql = "INSERT INTO tbl_invoice (
        quotation_id, company_id, party_id, party_name, gst_no, invoice_no, address,
        state_id, city_id, invoice_date, due_date,
        total_amount, cgst_amount, sgst_amount, igst_amount, tax_amount, grand_total,
        payment_status, status, created_at
    ) VALUES (
        {$quotationId},
        {$company_id},
        " . intval($quot->party_id ?? 0) . ",
        '{$safePartyName}',
        '{$safeGstNo}',
        '{$safeInvNo}',
                '{$safeAddress}',
        " . intval($quot->state_id ?? 0) . ",
        " . intval($quot->city_id ?? 0) . ",
        '{$invoiceDate}',
        {$dueSql},
        {$invTotalAmount},
        {$invCgst},
        {$invSgst},
        {$invIgst},
        {$invTax},
        {$invGrandTotal},
        'Pending',
        'active',
        NOW()
    )";

    $res = mysqli_query($ai_conn, $insInvSql);
    if (!$res) {
        apiResponse(500, 'Failed to create invoice from quotation: ' . mysqli_error($ai_conn));
    }

    $newInvoiceId = mysqli_insert_id($ai_conn);

    // Copy items to tbl_invoice_items and deduct product stock
    $copiedItems = [];
    foreach ($qItems as $item) {
        $pId = (int)($item->product_id ?? 0);
        $desc = mysqli_real_escape_string($ai_conn, $item->description ?? '');
        $hsn = mysqli_real_escape_string($ai_conn, $item->hsn_code ?? '');
        $rate = floatval($item->rate ?? 0);
        $gstP = $company_has_gst ? floatval($item->gst_percent ?? 0) : 0.00;
        $discType = in_array(strtolower(trim($item->discount_type ?? '')), ['fixed', 'percentage'], true) ? strtolower(trim($item->discount_type)) : 'percentage';
        $discVal = floatval($item->discount_value ?? 0);
        $discAmt = floatval($item->discount_amount ?? 0);
        $qty = floatval($item->qty ?? 1);
        $netAmt = floatval($item->net_amount ?? 0);
        $taxAmt = $company_has_gst ? floatval($item->tax_amount ?? 0) : 0.00;
        $totAmt = $company_has_gst ? floatval($item->total_amount ?? 0) : $netAmt;

        // Fallback product_id lookup if missing
        if ($pId <= 0 && !empty($item->description)) {
            $pFind = $ai_db->aiGetQueryObj("SELECT id FROM tbl_product WHERE LOWER(TRIM(product_name)) = LOWER(TRIM('{$desc}')) AND company_id = {$company_id} LIMIT 1");
            if (!empty($pFind)) {
                $pId = (int)$pFind[0]->id;
            }
        }

        $insItemSql = "INSERT INTO tbl_invoice_items (
            invoice_id, product_id, description, hsn_code, rate, gst_percent,
            discount_type, discount_value, discount_amount, qty, net_amount, tax_amount, total_amount
        ) VALUES (
            {$newInvoiceId}, {$pId}, '{$desc}', '{$hsn}', {$rate}, {$gstP},
            '{$discType}', {$discVal}, {$discAmt}, {$qty}, {$netAmt}, {$taxAmt}, {$totAmt}
        )";
        mysqli_query($ai_conn, $insItemSql);

        // Deduct stock for converted invoice item
        if ($pId > 0 && function_exists('deductProductStock')) {
            deductProductStock($pId, $qty);
        }

        $copiedItems[] = [
            'product_id'   => $pId,
            'description'  => $item->description ?? '',
            'qty'          => $qty,
            'rate'         => $rate,
            'total_amount' => $totAmt
        ];
    }

    // Mark quotation as converted
    mysqli_query($ai_conn, "UPDATE tbl_quotation SET converted_invoice_id = {$newInvoiceId} WHERE id = {$quotationId}");

    // Recalculate party outstanding
    $partyId = (int)($quot->party_id ?? 0);
    if ($partyId > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($partyId);
    }

    $printUrl = rtrim(ADMIN_URL, '/') . '/invoice-print.php?id=' . $newInvoiceId;

    apiResponse(200, "Quotation '{$quot->quotation_no}' successfully converted to Invoice '{$invNo}'.", [
        'quotation_id'          => $quotationId,
        'quotation_no'          => $quot->quotation_no,
        'invoice_id'            => $newInvoiceId,
        'invoice_no'            => $invNo,
        'company_id'            => $company_id,
        'party_id'              => $partyId,
        'party_name'            => $quot->party_name,
        'invoice_date'          => $invoiceDate,
        'invoice_date_formatted' => date('d-m-Y', strtotime($invoiceDate)),
        'due_date'              => $dueDate,
        'due_date_formatted'    => date('d-m-Y', strtotime($dueDate)),
        'grand_total'           => round($invGrandTotal, 2),
        'grand_total_formatted' => '₹' . number_format($invGrandTotal, 2),
        'items_count'           => count($copiedItems),
        'print_url'             => $printUrl,
        'download_url'          => $printUrl . '&download=1'
    ]);
}

if ($action === 'product-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $cId = (int)$company['id'];
    $filterStatus = trim($input['status'] ?? ($_GET['status'] ?? ''));
    if ($filterStatus === 'active' || $filterStatus === 'deactive') {
        $statusCond = " AND status = '{$filterStatus}'";
    } elseif ($filterStatus === 'all') {
        $statusCond = '';
    } else {
        $statusCond = " AND status = 'active'";
    }

    $search = trim($input['search'] ?? ($_GET['search'] ?? ''));
    $searchCond = '';
    if ($search !== '') {
        $safeSearch = mysqli_real_escape_string($ai_conn, $search);
        $searchCond = " AND (product_name LIKE '%{$safeSearch}%' OR sku LIKE '%{$safeSearch}%' OR hsn_code LIKE '%{$safeSearch}%')";
    }

    $orderBy = "ORDER BY p.id DESC";

    list($page, $limit, $offset, $isPaginated) = getApiPaginationParams($input, 10);

    // Count total products matching filters
    $countQry = "SELECT COUNT(p.id) AS cnt FROM tbl_product p WHERE p.company_id = {$cId}{$statusCond}{$searchCond}";
    $countRes = $ai_db->aiGetQueryObj($countQry);
    $totalFilteredRecords = (int)($countRes[0]->cnt ?? 0);

    $limitSql = ($limit > 0) ? " LIMIT {$offset}, {$limit}" : "";

    // Per-product sold quantity and sold revenue aggregated from tbl_invoice_items (active invoices)
    $productsQry = "
        SELECT p.id, p.company_id, p.product_name, p.sku, p.hsn_code, p.gst_rate, 
               p.purchase_price, p.sales_price, p.stock, p.min_stock_alert, p.track_stock, 
               p.status, p.created_at,
               COALESCE(inv_sales.sold_qty, 0) AS sold_qty,
               COALESCE(inv_sales.sold_amount, 0) AS sold_amount
        FROM tbl_product p
        LEFT JOIN (
            SELECT ii.product_id, 
                   SUM(ii.qty) AS sold_qty, 
                   SUM(ii.total_amount) AS sold_amount
            FROM tbl_invoice_items ii
            INNER JOIN tbl_invoice i ON ii.invoice_id = i.id
            WHERE i.company_id = {$cId} AND i.status = 'active'
            GROUP BY ii.product_id
        ) inv_sales ON inv_sales.product_id = p.id
        WHERE p.company_id = {$cId}{$statusCond}{$searchCond}
        {$orderBy}{$limitSql}
    ";
    $products = $ai_db->aiGetQueryObj($productsQry);

    // Summary calculations across all company products
    $summaryQry = "
        SELECT 
            COUNT(id) AS total_products,
            COUNT(CASE WHEN status = 'active' THEN 1 END) AS total_active_products,
            COUNT(CASE WHEN status = 'deactive' THEN 1 END) AS total_deactive_products,
            COUNT(CASE WHEN (track_stock = 1 OR track_stock IS NULL) AND stock <= min_stock_alert THEN 1 END) AS restock_needed_count,
            COUNT(CASE WHEN (track_stock = 1 OR track_stock IS NULL) AND stock <= 0 THEN 1 END) AS out_of_stock_count,
            COUNT(CASE WHEN (track_stock = 1 OR track_stock IS NULL) AND stock > 0 AND stock <= min_stock_alert THEN 1 END) AS low_stock_count
        FROM tbl_product
        WHERE company_id = {$cId}
    ";
    $summaryRes = $ai_db->aiGetQueryObj($summaryQry);
    $sumRow = !empty($summaryRes) ? $summaryRes[0] : null;

    $totalProducts        = (int)($sumRow->total_products ?? 0);
    $totalActiveProducts  = (int)($sumRow->total_active_products ?? 0);
    $totalDeactiveProducts = (int)($sumRow->total_deactive_products ?? 0);
    $restockNeededCount   = (int)($sumRow->restock_needed_count ?? 0);
    $outOfStockCount      = (int)($sumRow->out_of_stock_count ?? 0);
    $lowStockCount        = (int)($sumRow->low_stock_count ?? 0);

    // Sales metrics for company products from active invoices
    $salesSummaryQry = "
        SELECT 
            COALESCE(SUM(ii.qty), 0) AS total_sold_qty,
            COALESCE(SUM(ii.total_amount), 0) AS total_sold_amount
        FROM tbl_invoice_items ii
        INNER JOIN tbl_invoice i ON ii.invoice_id = i.id
        WHERE i.company_id = {$cId} AND i.status = 'active'
    ";
    $salesSummaryRes = $ai_db->aiGetQueryObj($salesSummaryQry);
    $salesRow = !empty($salesSummaryRes) ? $salesSummaryRes[0] : null;

    $totalSoldQty    = (float)($salesRow->total_sold_qty ?? 0);
    $totalSoldAmount = (float)($salesRow->total_sold_amount ?? 0);

    $list = [];
    if (!empty($products)) {
        foreach ($products as $product) {
            $curStock  = (float)($product->stock ?? 0);
            $minAlert  = (float)($product->min_stock_alert ?? 5.0);
            $isTracked = ((int)($product->track_stock ?? 1) === 1);
            $soldQty   = (float)($product->sold_qty ?? 0);
            $soldAmt   = (float)($product->sold_amount ?? 0);

            $needsRestock = false;
            $stockStatus = 'not_tracked';
            if ($isTracked) {
                if ($curStock <= 0) {
                    $stockStatus  = 'out_of_stock';
                    $needsRestock = true;
                } elseif ($curStock <= $minAlert) {
                    $stockStatus  = 'low_stock';
                    $needsRestock = true;
                } else {
                    $stockStatus  = 'in_stock';
                    $needsRestock = false;
                }
            }

            $list[] = [
                'id'                  => (int)$product->id,
                'company_id'          => (int)$product->company_id,
                'product_name'        => $product->product_name ?? '',
                'sku'                 => $product->sku ?? '',
                'hsn_code'            => $product->hsn_code ?? '',
                'gst_rate'            => ((int)($company['gst_applicable'] ?? 0) === 1) ? (float)($product->gst_rate ?? 18) : false,
                'purchase_price'      => round((float)$product->purchase_price),
                'purchase_formatted'  => '₹' . number_format(round((float)$product->purchase_price), 0),
                'sales_price'         => round((float)$product->sales_price),
                'sales_formatted'     => '₹' . number_format(round((float)$product->sales_price), 0),
                'stock'               => $curStock,
                'min_stock_alert'     => $minAlert,
                'track_stock'         => $isTracked ? 1 : 0,
                'stock_status'        => $stockStatus,
                'needs_restock'       => $needsRestock,
                'sold_count'          => $soldQty,
                'sold_amount'         => round($soldAmt),
                'sold_amount_formatted' => '₹' . number_format(round($soldAmt), 0),
                'status'              => $product->status ?? 'active',
                'created_at'          => $product->created_at ?? ''
            ];
        }
    }

    apiResponse(200, 'Product list retrieved successfully.', [
        'company_id'   => $cId,
        'company_name' => $company['company_name'] ?? '',
        'total'        => count($list),
        'pagination'   => buildApiPaginationData($page, $limit, $totalFilteredRecords),
        'summary'      => [
            'total_products'               => $totalProducts,
            'total_active_products'        => $totalActiveProducts,
            'total_deactive_products'      => $totalDeactiveProducts,
            'total_sold_count'             => $totalSoldQty,
            'total_sold_amount'            => round($totalSoldAmount),
            'total_sold_amount_formatted'  => '₹' . number_format(round($totalSoldAmount), 0),
            'restock_needed_count'         => $restockNeededCount,
            'out_of_stock_count'           => $outOfStockCount,
            'low_stock_count'              => $lowStockCount
        ],
        'products'     => $list
    ]);
}

if ($action === 'product-add') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $gst_applicable = (int)($company['gst_applicable'] ?? 0);

    $product_name    = trim($input['product_name'] ?? ($input['name'] ?? ''));
    $sku             = trim($input['sku'] ?? '');
    $hsn_code        = trim($input['hsn_code'] ?? ($input['hsn'] ?? ''));
    $purchase_price  = (float)($input['purchase_price'] ?? 0);
    $sales_price     = (float)($input['sales_price'] ?? ($input['price'] ?? 0));
    $stock           = (float)($input['stock'] ?? 0);
    $min_stock_alert = isset($input['min_stock_alert']) ? (float)$input['min_stock_alert'] : 5.0;
    $track_stock     = 1;
    $status          = trim($input['status'] ?? 'active');

    $gst_rate = 0;
    if ($gst_applicable === 1) {
        $allowedRates = [18, 12, 5, 28, 0];
        $passedRate = isset($input['gst_rate']) ? (int)$input['gst_rate'] : 18;
        $gst_rate = in_array($passedRate, $allowedRates, true) ? $passedRate : 18;
    }

    if (!in_array(strtolower($status), ['active', 'deactive'])) {
        $status = 'active';
    }
    if ($product_name === '') {
        apiResponse(400, 'Product Name is required.');
    }

    $safeProdName = mysqli_real_escape_string($ai_conn, $product_name);
    $dup_conds = ["LOWER(product_name) = '" . strtolower($safeProdName) . "'"];
    if (!empty($sku)) {
        $safeSku = mysqli_real_escape_string($ai_conn, $sku);
        $dup_conds[] = "LOWER(sku) = '" . strtolower($safeSku) . "'";
    }

    $checkDup = $ai_db->aiGetQueryObj("SELECT id, product_name, sku FROM tbl_product WHERE company_id = {$company_id} AND (" . implode(" OR ", $dup_conds) . ") LIMIT 1");
    if (!empty($checkDup)) {
        if (strtolower($checkDup[0]->product_name) === strtolower($product_name)) {
            apiResponse(409, "Product Name '{$product_name}' already exists for your company.");
        } elseif (!empty($sku) && strtolower($checkDup[0]->sku) === strtolower($sku)) {
            apiResponse(409, "SKU '{$sku}' already exists for your company.");
        } else {
            apiResponse(409, "Product already exists with given details.");
        }
    }

    $safeSku        = mysqli_real_escape_string($ai_conn, $sku);
    $safeHsn        = mysqli_real_escape_string($ai_conn, $hsn_code);
    $safeStatus     = mysqli_real_escape_string($ai_conn, $status);

    $insertQry = "INSERT INTO tbl_product SET 
                  company_id      = {$company_id},
                  product_name    = '{$safeProdName}',
                  sku             = '{$safeSku}',
                  hsn_code        = '{$safeHsn}',
                  gst_rate        = {$gst_rate},
                  purchase_price  = {$purchase_price},
                  sales_price     = {$sales_price},
                  stock           = {$stock},
                  min_stock_alert = {$min_stock_alert},
                  track_stock     = {$track_stock},
                  status          = '{$safeStatus}',
                  created_at      = NOW()";

    $res = mysqli_query($ai_conn, $insertQry);
    if (!$res) {
        apiResponse(500, 'Failed to add product: ' . mysqli_error($ai_conn));
    }

    $newProductId = mysqli_insert_id($ai_conn);

    apiResponse(200, 'Product added successfully.', [
        'id'              => (int)$newProductId,
        'company_id'      => $company_id,
        'company_name'    => $company['company_name'] ?? '',
        'product_name'    => $product_name,
        'sku'             => $sku,
        'hsn_code'        => $hsn_code,
        'gst_rate'        => (float)$gst_rate,
        'purchase_price'  => (float)$purchase_price,
        'sales_price'     => (float)$sales_price,
        'stock'           => (float)$stock,
        'min_stock_alert' => (float)$min_stock_alert,
        'track_stock'     => (int)$track_stock,
        'status'          => $status
    ]);
}

if ($action === 'product-edit') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $productId = (int)($input['id'] ?? ($input['product_id'] ?? ($_GET['id'] ?? ($_GET['product_id'] ?? 0))));

    if ($productId <= 0) {
        apiResponse(400, 'Product id is required.');
    }

    $productRes = $ai_db->aiGetQueryObj("SELECT * FROM tbl_product WHERE id = {$productId} AND company_id = {$company_id} LIMIT 1");
    if (empty($productRes)) {
        apiResponse(404, 'Product not found.');
    }

    $prod = $productRes[0];

    apiResponse(200, 'Product details retrieved successfully.', [
        'id'              => (int)$prod->id,
        'company_id'      => (int)$prod->company_id,
        'company_name'    => $company['company_name'] ?? '',
        'product_name'    => $prod->product_name ?? '',
        'sku'             => $prod->sku ?? '',
        'hsn_code'        => $prod->hsn_code ?? '',
        'gst_rate'        => (float)($prod->gst_rate ?? 0),
        'purchase_price'  => (float)($prod->purchase_price ?? 0),
        'sales_price'     => (float)($prod->sales_price ?? 0),
        'stock'           => (float)($prod->stock ?? 0),
        'min_stock_alert' => (float)($prod->min_stock_alert ?? 5),
        'track_stock'     => (int)($prod->track_stock ?? 1),
        'status'          => $prod->status ?? 'active',
        'created_at'      => $prod->created_at ?? ''
    ]);
}

if ($action === 'product-update') {
    if ($method !== 'POST' && $method !== 'PUT') {
        apiResponse(405, 'Method not allowed. Use POST or PUT.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $gst_applicable = (int)($company['gst_applicable'] ?? 0);
    $productId = (int)($input['id'] ?? ($input['product_id'] ?? ($_GET['id'] ?? ($_GET['product_id'] ?? 0))));

    if ($productId <= 0) {
        apiResponse(400, 'Product id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT * FROM tbl_product WHERE id = {$productId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Product not found.');
    }

    $currentProd = $existing[0];

    $product_name    = trim($input['product_name'] ?? ($input['name'] ?? ($currentProd->product_name ?? '')));
    $sku             = trim($input['sku'] ?? ($currentProd->sku ?? ''));
    $hsn_code        = trim($input['hsn_code'] ?? ($input['hsn'] ?? ($currentProd->hsn_code ?? '')));
    $purchase_price  = isset($input['purchase_price']) ? (float)$input['purchase_price'] : (float)($currentProd->purchase_price ?? 0);
    $sales_price     = isset($input['sales_price']) ? (float)$input['sales_price'] : (isset($input['price']) ? (float)$input['price'] : (float)($currentProd->sales_price ?? 0));
    $stock           = isset($input['stock']) ? (float)$input['stock'] : (float)($currentProd->stock ?? 0);
    $min_stock_alert = isset($input['min_stock_alert']) ? (float)$input['min_stock_alert'] : (float)($currentProd->min_stock_alert ?? 5);
    $track_stock     = 1;
    $status          = trim($input['status'] ?? ($currentProd->status ?? 'active'));

    $gst_rate = 0;
    if ($gst_applicable === 1) {
        $allowedRates = [18, 12, 5, 28, 0];
        $passedRate = isset($input['gst_rate']) ? (int)$input['gst_rate'] : (int)($currentProd->gst_rate ?? 18);
        $gst_rate = in_array($passedRate, $allowedRates, true) ? $passedRate : 18;
    }

    if (!in_array(strtolower($status), ['active', 'deactive'])) {
        $status = $currentProd->status ?? 'active';
    }

    if ($product_name === '') {
        apiResponse(400, 'Product Name is required.');
    }

    $safeProdName = mysqli_real_escape_string($ai_conn, $product_name);
    $dup_conds = ["LOWER(product_name) = '" . strtolower($safeProdName) . "'"];
    if (!empty($sku)) {
        $safeSku = mysqli_real_escape_string($ai_conn, $sku);
        $dup_conds[] = "LOWER(sku) = '" . strtolower($safeSku) . "'";
    }

    $checkDup = $ai_db->aiGetQueryObj("SELECT id, product_name, sku FROM tbl_product WHERE company_id = {$company_id} AND (" . implode(" OR ", $dup_conds) . ") AND id != {$productId} LIMIT 1");
    if (!empty($checkDup)) {
        if (strtolower($checkDup[0]->product_name) === strtolower($product_name)) {
            apiResponse(409, "Product Name '{$product_name}' already exists for your company.");
        } elseif (!empty($sku) && strtolower($checkDup[0]->sku) === strtolower($sku)) {
            apiResponse(409, "SKU '{$sku}' already exists for your company.");
        } else {
            apiResponse(409, "Product already exists with given details.");
        }
    }

    $safeSku        = mysqli_real_escape_string($ai_conn, $sku);
    $safeHsn        = mysqli_real_escape_string($ai_conn, $hsn_code);
    $safeStatus     = mysqli_real_escape_string($ai_conn, $status);

    $updateQry = "UPDATE tbl_product SET 
                  product_name    = '{$safeProdName}',
                  sku             = '{$safeSku}',
                  hsn_code        = '{$safeHsn}',
                  gst_rate        = {$gst_rate},
                  purchase_price  = {$purchase_price},
                  sales_price     = {$sales_price},
                  stock           = {$stock},
                  min_stock_alert = {$min_stock_alert},
                  track_stock     = {$track_stock},
                  status          = '{$safeStatus}'
                  WHERE id = {$productId} AND company_id = {$company_id}";

    $res = mysqli_query($ai_conn, $updateQry);
    if (!$res) {
        apiResponse(500, 'Failed to update product: ' . mysqli_error($ai_conn));
    }

    apiResponse(200, 'Product updated successfully.', [
        'id'              => $productId,
        'company_id'      => $company_id,
        'product_name'    => $product_name,
        'sku'             => $sku,
        'hsn_code'        => $hsn_code,
        'gst_rate'        => (float)$gst_rate,
        'purchase_price'  => (float)$purchase_price,
        'sales_price'     => (float)$sales_price,
        'stock'           => (float)$stock,
        'min_stock_alert' => (float)$min_stock_alert,
        'track_stock'     => (int)$track_stock,
        'status'          => $status
    ]);
}

if ($action === 'product-delete') {
    if ($method !== 'DELETE' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use DELETE or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $productId = (int)($input['id'] ?? ($input['product_id'] ?? ($_GET['id'] ?? ($_GET['product_id'] ?? 0))));

    if ($productId <= 0) {
        apiResponse(400, 'Product id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT id, product_name FROM tbl_product WHERE id = {$productId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Product not found.');
    }

    $prodName = $existing[0]->product_name;

    $delQry = "DELETE FROM tbl_product WHERE id = {$productId} AND company_id = {$company_id}";
    $res = mysqli_query($ai_conn, $delQry);

    if (!$res) {
        apiResponse(500, 'Failed to delete product: ' . mysqli_error($ai_conn));
    }

    apiResponse(200, 'Product deleted successfully.', [
        'id'           => $productId,
        'product_name' => $prodName,
        'deleted'      => true
    ]);
}

if ($action === 'invoice-generate-no') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];

    $nextInvoiceNo = generateInvoiceNo($ai_db, $company_id);

    apiResponse(200, 'Next invoice number generated successfully.', [
        'company_id' => $company_id,
        'invoice_no' => $nextInvoiceNo
    ]);
}

if ($action === 'invoice-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $cId = (int)$company['id'];

    $todayDate = date('Y-m-d');
    $filterPayment = trim($input['payment_status'] ?? ($_GET['payment_status'] ?? ''));
    $payCond = "";
    if (in_array($filterPayment, ['Pending', 'Partially Paid', 'Paid'], true)) {
        $payCond = " AND q.payment_status = '{$filterPayment}'";
    } elseif ($filterPayment === 'Overdue') {
        $payCond = " AND q.payment_status IN ('Pending','Partially Paid') AND q.due_date IS NOT NULL AND q.due_date < '{$todayDate}'";
    }

    $filterStatus = trim($input['status'] ?? ($_GET['status'] ?? ''));
    $statusCond = "";
    if ($filterStatus === 'active' || $filterStatus === 'deactive') {
        $statusCond = " AND q.status = '{$filterStatus}'";
    }

    $partyId = (int)($input['party_id'] ?? ($_GET['party_id'] ?? 0));
    $partyCond = ($partyId > 0) ? " AND q.party_id = {$partyId}" : "";

    // Date range filter (from_date / to_date or start_date / end_date)
    $fromDate = trim($_GET['from_date'] ?? '');
    $toDate = trim($_GET['to_date'] ?? '');

    $dateCond = "";
    if ($fromDate !== '') {
        $sDate = date('Y-m-d', strtotime($fromDate));
        $dateCond .= " AND q.invoice_date >= '{$sDate}'";
    }
    if ($toDate !== '') {
        $eDate = date('Y-m-d', strtotime($toDate));
        $dateCond .= " AND q.invoice_date <= '{$eDate}'";
    }

    $search = trim($input['search'] ?? ($_GET['search'] ?? ''));
    $searchCond = "";
    if ($search !== '') {
        $safeSearch = mysqli_real_escape_string($ai_conn, $search);
        $searchCond = " AND (q.invoice_no LIKE '%{$safeSearch}%' OR q.party_name LIKE '%{$safeSearch}%' OR q.gst_no LIKE '%{$safeSearch}%')";
    }

    list($page, $limit, $offset, $isPaginated) = getApiPaginationParams($input, 10);

    // Sort Filter: latest (default), oldest, highest amt, lowest amt, name (party_name A-Z / Z-A)
    $orderBy = resolveListSortOrderBy($input, 'q', "COALESCE(NULLIF(TRIM(q.party_name), ''), p.party_name)", true, 'invoice_list_' . $cId, $page);

    // Count total filtered invoices for pagination
    $countQry = "SELECT COUNT(q.id) AS cnt FROM tbl_invoice q WHERE q.company_id = {$cId} {$payCond} {$statusCond} {$partyCond} {$dateCond} {$searchCond}";
    $countRes = $ai_db->aiGetQueryObj($countQry);
    $totalFilteredRecords = (int)($countRes[0]->cnt ?? 0);

    $limitSql = ($limit > 0) ? " LIMIT {$offset}, {$limit}" : "";

    $invoiceQry = "SELECT q.*, c.company_name, p.mobile_no AS party_mobile, p.email AS party_email,
                          s.state_name, ct.city_name
                   FROM tbl_invoice q
                   LEFT JOIN tbl_company c ON q.company_id = c.id
                   LEFT JOIN tbl_party p ON q.party_id = p.id
                   LEFT JOIN tbl_state s ON q.state_id = s.id
                   LEFT JOIN tbl_city ct ON q.city_id = ct.id
                   WHERE q.company_id = {$cId} {$payCond} {$statusCond} {$partyCond} {$dateCond} {$searchCond}
                   {$orderBy}{$limitSql}";
    $invoices = $ai_db->aiGetQueryObj($invoiceQry);

    $summaryDateCond = "";
    if ($fromDate !== '') {
        $sDate = date('Y-m-d', strtotime($fromDate));
        $summaryDateCond .= " AND invoice_date >= '{$sDate}'";
    }
    if ($toDate !== '') {
        $eDate = date('Y-m-d', strtotime($toDate));
        $summaryDateCond .= " AND invoice_date <= '{$eDate}'";
    }

    $summaryQry = "SELECT 
                        COUNT(id) AS total_count,
                        COUNT(CASE WHEN payment_status = 'Paid' THEN 1 END) AS paid_count,
                        COUNT(CASE WHEN payment_status != 'Paid' THEN 1 END) AS unpaid_count,
                        COALESCE(SUM(grand_total), 0) AS total_invoice_amount,
                        COALESCE(SUM(paid_amount), 0) AS paid_invoice_amount
                   FROM tbl_invoice
                   WHERE company_id = {$cId} AND status = 'active' {$summaryDateCond}";
    $sumRes = $ai_db->aiGetQueryObj($summaryQry);
    $m = !empty($sumRes) ? $sumRes[0] : null;

    $statTotalCount = (int)($m->total_count ?? 0);
    $statPaidCount = (int)($m->paid_count ?? 0);
    $statUnpaidCount = (int)($m->unpaid_count ?? 0);
    $totInvoiceAmount = (float)($m->total_invoice_amount ?? 0);
    $paidInvoiceAmount = (float)($m->paid_invoice_amount ?? 0);
    $pendingInvoiceAmount = max(0, $totInvoiceAmount - $paidInvoiceAmount);

    $includeItems = !empty($input['include_items']) || !empty($_GET['include_items']);

    $list = [];
    if (!empty($invoices)) {
        $itemsByInvoice = [];
        if ($includeItems) {
            $invIds = array_map(function ($item) {
                return (int)$item->id;
            }, $invoices);
            if (!empty($invIds)) {
                $invIdsStr = implode(',', $invIds);
                $itemsRows = $ai_db->aiGetQueryObj("
                    SELECT ii.*, p.sku, p.stock AS current_stock
                    FROM tbl_invoice_items ii
                    LEFT JOIN tbl_product p ON ii.product_id = p.id
                    WHERE ii.invoice_id IN ({$invIdsStr})
                    ORDER BY ii.id ASC
                ");
                if (!empty($itemsRows)) {
                    foreach ($itemsRows as $iRow) {
                        $iid = (int)$iRow->invoice_id;
                        if (!isset($itemsByInvoice[$iid])) {
                            $itemsByInvoice[$iid] = [];
                        }
                        $itemsByInvoice[$iid][] = [
                            'id'              => (int)$iRow->id,
                            'product_id'      => (int)$iRow->product_id,
                            'description'     => $iRow->description ?? '',
                            'sku'             => $iRow->sku ?? '',
                            'hsn_code'        => $iRow->hsn_code ?? '',
                            'rate'            => (float)$iRow->rate,
                            'rate_formatted'  => '₹' . number_format((float)$iRow->rate, 2),
                            'gst_percent'     => (float)$iRow->gst_percent,
                            'discount_type'   => $iRow->discount_type ?? 'percentage',
                            'discount_value'  => (float)$iRow->discount_value,
                            'discount_amount' => (float)$iRow->discount_amount,
                            'qty'             => (float)$iRow->qty,
                            'net_amount'      => (float)$iRow->net_amount,
                            'tax_amount'      => (float)$iRow->tax_amount,
                            'total_amount'    => (float)$iRow->total_amount,
                            'total_formatted' => '₹' . number_format((float)$iRow->total_amount, 2)
                        ];
                    }
                }
            }
        }

        // Fetch last payment mode for each invoice (most recent payment)
        $allInvIds = array_map(function ($item) {
            return (int)$item->id;
        }, $invoices);
        $lastPaymentModeByInv = [];
        if (!empty($allInvIds)) {
            $allInvIdsStr = implode(',', $allInvIds);
            $lastPmRows = $ai_db->aiGetQueryObj("
                SELECT ip1.invoice_id, ip1.payment_mode, ip1.payment_date
                FROM tbl_invoice_payments ip1
                INNER JOIN (
                    SELECT invoice_id, MAX(id) AS max_id
                    FROM tbl_invoice_payments
                    WHERE invoice_id IN ({$allInvIdsStr})
                    GROUP BY invoice_id
                ) ip2 ON ip1.invoice_id = ip2.invoice_id AND ip1.id = ip2.max_id
            ");
            if (!empty($lastPmRows)) {
                foreach ($lastPmRows as $pmRow) {
                    $lastPaymentModeByInv[(int)$pmRow->invoice_id] = [
                        'raw'  => $pmRow->payment_mode,
                        'date' => $pmRow->payment_date
                    ];
                }
            }
        }

        foreach ($invoices as $row) {
            $iid = (int)$row->id;
            $grandTotal = (float)$row->grand_total;
            $paidAmt = (float)($row->paid_amount ?? 0);
            $pendingAmt = max(0, $grandTotal - $paidAmt);
            $totalTaxable = (float)$row->total_amount;
            $taxAmount = (float)$row->tax_amount;
            $cgst = (float)$row->cgst_amount;
            $sgst = (float)$row->sgst_amount;
            $igst = (float)$row->igst_amount;
            $payStatus = $row->payment_status ?? 'Pending';
            if ($grandTotal > 0 && $paidAmt >= $grandTotal) {
                $payStatus = 'Paid';
            } elseif ($paidAmt > 0) {
                $payStatus = 'Partially Paid';
            } else {
                $payStatus = 'Pending';
            }
            $isPaid = ($payStatus === 'Paid');

            // Resolve last payment mode for this invoice
            $lastPmRaw  = $lastPaymentModeByInv[$iid]['raw'] ?? '';
            $lastPmDate = $lastPaymentModeByInv[$iid]['date'] ?? '';
            $lastPmName = !empty($lastPmRaw) && function_exists('getPaymentModeName') ? getPaymentModeName($lastPmRaw) : ($lastPmRaw ?: 'Cash');
            $lastPmId   = !empty($lastPmRaw) && function_exists('getPaymentModeId')   ? getPaymentModeId($lastPmRaw)   : 1;

            // Build human-readable label e.g. "Paid Today Via Cash"
            $todayStr = date('Y-m-d');
            $pmDateLabel = '';
            if (!empty($lastPmDate)) {
                $pmDateLabel = (substr($lastPmDate, 0, 10) === $todayStr) ? 'Today' : date('d M Y', strtotime($lastPmDate));
            }
            if ($paidAmt > 0 && !empty($lastPmName)) {
                $lastPmLabel = 'Paid' . ($pmDateLabel ? ' ' . $pmDateLabel : '') . ' Via ' . $lastPmName;
            } else {
                $lastPmLabel = '';
            }

            $cleanInvSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', $row->invoice_no ?? $iid);
            $computedPdfRel = 'uploads/invoices/invoice_' . $iid . '_' . $cleanInvSlug . '.pdf';
            $diskPdfPath = __DIR__ . '/../' . $computedPdfRel;
            if (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500) {
                $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($computedPdfRel, '/');
            } else {
                $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=invoice&id=' . $iid;
            }

            $itemData = [
                'id'                     => $iid,
                'quotation_id'           => (int)($row->quotation_id ?? 0),
                'invoice_no'             => $row->invoice_no ?? '',
                'template_id'            => (int)($company['invoice_template_id'] ?? 1),
                'company_id'             => (int)$row->company_id,
                'company_name'           => $row->company_name ?? ($company['company_name'] ?? ''),
                'party_id'               => (int)$row->party_id,
                'party_name'             => $row->party_name ?? '',
                'party_mobile'           => $row->party_mobile ?? '',
                'party_email'            => $row->party_email ?? '',
                'gst_no'                 => $row->gst_no ?? '',
                'address'                => $row->address ?? '',
                'state_id'               => (int)($row->state_id ?? 0),
                'state_name'             => $row->state_name ?? '',
                'city_id'                => (int)($row->city_id ?? 0),
                'city_name'              => $row->city_name ?? '',
                'invoice_date'           => $row->invoice_date ?? '',
                'invoice_date_formatted' => !empty($row->invoice_date) ? date('d-m-Y', strtotime($row->invoice_date)) : '',
                'due_date'               => $row->due_date ?? null,
                'due_date_formatted'     => !empty($row->due_date) ? date('d-m-Y', strtotime($row->due_date)) : '',
                'taxable_amount'         => round($totalTaxable),
                'taxable_formatted'      => formatCurrency(round($totalTaxable)),
                'cgst_amount'            => round($cgst),
                'sgst_amount'            => round($sgst),
                'igst_amount'            => round($igst),
                'tax_amount'             => round($taxAmount),
                'tax_amount_formatted'   => formatCurrency(round($taxAmount)),
                'grand_total'            => round($grandTotal),
                'grand_total_formatted'  => formatCurrency(round($grandTotal)),
                'paid_amount'            => round($paidAmt),
                'paid_amount_formatted'  => formatCurrency(round($paidAmt)),
                'pending_amount'         => round($pendingAmt),
                'pending_amount_formatted' => formatCurrency(round($pendingAmt)),
                'payment_status'              => $payStatus,
                'last_payment_mode_label'     => $lastPmLabel,
                'status'                      => $row->status ?? 'active',
                'is_overdue'                  => ($payStatus !== 'Paid' && !empty($row->due_date) && $row->due_date < $todayDate),
                'is_locked'                   => $isPaid,
                'pdf_url'                     => $fullPdfUrl,
                'created_at'                  => $row->created_at ?? ''
            ];

            if ($includeItems) {
                $itemData['items'] = $itemsByInvoice[$iid] ?? [];
            }

            $list[] = $itemData;
        }
    }

    apiResponse(200, 'Invoice list retrieved successfully.', [
        'company_id'                   => $cId,
        'company_name'                 => $company['company_name'] ?? '',
        'total'                        => count($list),
        'pagination'                   => buildApiPaginationData($page, $limit, $totalFilteredRecords),
        'total_invoices'               => $statTotalCount,
        'paid_invoices'                => $statPaidCount,
        'unpaid_invoices'              => $statUnpaidCount,
        'total_invoice_amount'         => round($totInvoiceAmount),
        'total_invoice_amount_formatted' => formatCurrency(round($totInvoiceAmount)),
        'paid_invoice_amount'          => round($paidInvoiceAmount),
        'paid_invoice_amount_formatted' => formatCurrency(round($paidInvoiceAmount)),
        'pending_invoice_amount'       => round($pendingInvoiceAmount),
        'pending_invoice_amount_formatted' => formatCurrency(round($pendingInvoiceAmount)),
        'invoices'                     => $list
    ]);
}

if ($action === 'invoice-payment-details') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $companyId = (int)$company['id'];
    $invoiceId = (int)($input['invoice_id'] ?? ($_GET['invoice_id'] ?? 0));

    if ($invoiceId <= 0) {
        apiResponse(400, 'Invoice ID is required.');
    }

    $invoiceRows = $ai_db->aiGetQueryObj("
        SELECT id, invoice_no, party_name, grand_total, paid_amount, payment_status
        FROM tbl_invoice
        WHERE id = {$invoiceId} AND company_id = {$companyId}
        LIMIT 1
    ");
    if (empty($invoiceRows)) {
        apiResponse(404, 'Invoice not found.');
    }

    $invoice = $invoiceRows[0];
    $paymentStatus = trim((string)($invoice->payment_status ?? 'Pending'));
    if (strcasecmp($paymentStatus, 'Paid') === 0) {
        apiResponse(404, 'Invoice payment details are no longer available because this invoice is paid.');
    }

    $grandTotal = (float)($invoice->grand_total ?? 0);
    $paidAmount = (float)($invoice->paid_amount ?? 0);
    $dueAmount = max(0, $grandTotal - $paidAmount);

    apiResponse(200, 'Invoice payment details retrieved successfully.', [
        'id'                    => (int)$invoice->id,
        'invoice_no'            => $invoice->invoice_no ?? '',
        'party_name'            => $invoice->party_name ?? '',
        'grand_total'           => $grandTotal,
        'grand_total_formatted' => '₹' . number_format($grandTotal, 2),
        'paid_amount'           => $paidAmount,
        'paid_amount_formatted' => '₹' . number_format($paidAmount, 2),
        'due_amount'            => $dueAmount,
        'due_amount_formatted'  => '₹' . number_format($dueAmount, 2),
        'payment_status'        => $paymentStatus
    ]);
}

if ($action === 'invoice-payment-history') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $companyId = (int)$company['id'];
    $invoiceId = (int)($input['invoice_id'] ?? ($_GET['invoice_id'] ?? 0));

    if ($invoiceId <= 0) {
        apiResponse(400, 'Invoice ID is required.');
    }

    $invoiceRows = $ai_db->aiGetQueryObj("
        SELECT id, invoice_no, party_name, grand_total, paid_amount, payment_status
        FROM tbl_invoice
        WHERE id = {$invoiceId} AND company_id = {$companyId}
        LIMIT 1
    ");
    if (empty($invoiceRows)) {
        apiResponse(404, 'Invoice not found.');
    }

    $invoice = $invoiceRows[0];
    $paymentRows = $ai_db->aiGetQueryObj("
        SELECT id, amount, payment_date, payment_mode, reference_no, notes
        FROM tbl_invoice_payments
        WHERE invoice_id = {$invoiceId} AND company_id = {$companyId}
        ORDER BY payment_date DESC, id DESC
    ");

    $payments = [];
    $historyPaidAmount = 0.0;
    if (!empty($paymentRows)) {
        foreach ($paymentRows as $index => $payment) {
            $amount = (float)($payment->amount ?? 0);
            $historyPaidAmount += $amount;
            $paymentDate = $payment->payment_date ?? '';
            $mode = $payment->payment_mode ?? '';

            $payments[] = [
                'number'                 => $index + 1,
                'payment_id'             => (int)$payment->id,
                'payment_date'           => $paymentDate,
                'payment_date_formatted' => !empty($paymentDate) ? date('d/m/Y', strtotime($paymentDate)) : '',
                'amount'                 => $amount,
                'amount_formatted'       => '₹' . number_format($amount, 2),
                'payment_mode_id'        => (int)(function_exists('getPaymentModeId') ? getPaymentModeId($mode) : $mode),
                'payment_mode'           => function_exists('getPaymentModeName') ? getPaymentModeName($mode) : $mode,
                'reference_no'           => $payment->reference_no ?? '',
                'notes'                  => $payment->notes ?? ''
            ];
        }
    }

    $grandTotal = (float)($invoice->grand_total ?? 0);
    $paidAmount = max((float)($invoice->paid_amount ?? 0), $historyPaidAmount);
    $remainingDue = max(0, $grandTotal - $paidAmount);

    apiResponse(200, 'Invoice payment history retrieved successfully.', [
        'invoice_id'               => (int)$invoice->id,
        'invoice_no'               => $invoice->invoice_no ?? '',
        'party_name'               => $invoice->party_name ?? '',
        'grand_total'              => $grandTotal,
        'grand_total_formatted'    => '₹' . number_format($grandTotal, 2),
        'paid_amount'              => $paidAmount,
        'paid_amount_formatted'    => '₹' . number_format($paidAmount, 2),
        'remaining_due'            => $remainingDue,
        'remaining_due_formatted'  => '₹' . number_format($remainingDue, 2),
        'payment_status'           => $invoice->payment_status ?? 'Pending',
        'total_payments'           => count($payments),
        'payments'                 => $payments
    ]);
}

if ($action === 'invoice-payment') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $companyId = (int)$company['id'];
    $invoiceId = (int)($input['invoice_id'] ?? 0);
    $amountInput = $input['amount'] ?? null;
    $paymentDateInput = $input['payment_date'] ?? '';
    $paymentModeInput = $input['payment_mode'] ?? 1;
    $referenceNoInput = $input['reference_no'] ?? '';
    $notesInput = $input['notes'] ?? '';

    if ($invoiceId <= 0) {
        apiResponse(400, 'Invoice ID is required.');
    }
    if (!is_numeric($amountInput) || !is_finite((float)$amountInput) || (float)$amountInput <= 0) {
        apiResponse(400, 'Please enter a valid payment amount greater than 0.');
    }
    if (!is_scalar($paymentDateInput) || !is_scalar($paymentModeInput) || !is_scalar($referenceNoInput) || !is_scalar($notesInput)) {
        apiResponse(400, 'Payment details must be valid scalar values.');
    }

    $paymentDate = trim((string)$paymentDateInput);
    $referenceNo = trim((string)$referenceNoInput);
    $notes = trim((string)$notesInput);
    $paymentAmount = round((float)$amountInput, 2);
    if ($paymentAmount <= 0) {
        apiResponse(400, 'Please enter a valid payment amount greater than 0.');
    }

    $paymentDateObject = DateTime::createFromFormat('!Y-m-d', $paymentDate);
    $dateErrors = DateTime::getLastErrors();
    if (!$paymentDateObject || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) || $paymentDateObject->format('Y-m-d') !== $paymentDate) {
        apiResponse(400, 'Please provide a valid payment_date in YYYY-MM-DD format.');
    }

    $paymentModes = function_exists('getPaymentModes') ? getPaymentModes() : [1 => 'Cash', 2 => 'Bank', 3 => 'UPI', 4 => 'Cheque', 5 => 'Other'];
    if (is_numeric($paymentModeInput)) {
        $paymentModeId = (int)$paymentModeInput;
    } else {
        $paymentModeId = 0;
        foreach ($paymentModes as $modeId => $modeName) {
            if (strcasecmp(trim((string)$paymentModeInput), (string)$modeName) === 0) {
                $paymentModeId = (int)$modeId;
                break;
            }
        }
    }
    if (!isset($paymentModes[$paymentModeId])) {
        apiResponse(400, 'Please provide a valid payment_mode.');
    }

    if (!mysqli_begin_transaction($ai_conn)) {
        apiResponse(500, 'Could not start payment transaction.');
    }

    $invoiceRows = $ai_db->aiGetQueryObj("
        SELECT id, party_id, company_id, invoice_no, party_name, status, grand_total, paid_amount, payment_status
        FROM tbl_invoice
        WHERE id = {$invoiceId} AND company_id = {$companyId}
        LIMIT 1
        FOR UPDATE
    ");
    if (empty($invoiceRows)) {
        mysqli_rollback($ai_conn);
        apiResponse(404, 'Invoice not found.');
    }

    $invoice = $invoiceRows[0];
    if (strtolower(trim((string)($invoice->status ?? ''))) !== 'active') {
        mysqli_rollback($ai_conn);
        apiResponse(400, 'Cannot record payment for a deactive invoice.');
    }

    $partyId = (int)($invoice->party_id ?? 0);
    $grandTotal = (float)($invoice->grand_total ?? 0);
    if (strcasecmp(trim((string)($invoice->payment_status ?? '')), 'Paid') === 0) {
        mysqli_rollback($ai_conn);
        apiResponse(400, 'This invoice is already paid. No further payments can be recorded.');
    }

    $ledgerPaidRows = $ai_db->aiGetQueryObj("
        SELECT COALESCE(SUM(amount), 0) AS total_paid
        FROM tbl_invoice_payments
        WHERE invoice_id = {$invoiceId} AND company_id = {$companyId}
    ");
    if (empty($ledgerPaidRows)) {
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Could not verify the current invoice payment total.');
    }

    $currentPaid = max((float)($invoice->paid_amount ?? 0), (float)$ledgerPaidRows[0]->total_paid);

    $safeReferenceNo = mysqli_real_escape_string($ai_conn, $referenceNo);
    $safeNotes = mysqli_real_escape_string($ai_conn, $notes);
    $paymentAmountSql = number_format($paymentAmount, 2, '.', '');
    $paymentDateSql = mysqli_real_escape_string($ai_conn, $paymentDate);

    $insertResult = mysqli_query($ai_conn, "
        INSERT INTO tbl_invoice_payments
            (invoice_id, party_id, company_id, amount, payment_date, payment_mode, reference_no, notes)
        VALUES
            ({$invoiceId}, {$partyId}, {$companyId}, '{$paymentAmountSql}', '{$paymentDateSql}', {$paymentModeId}, '{$safeReferenceNo}', '{$safeNotes}')
    ");
    if (!$insertResult) {
        $dbError = mysqli_error($ai_conn);
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Failed to record payment: ' . $dbError);
    }

    $paymentId = (int)mysqli_insert_id($ai_conn);
    $newPaidAmount = round($currentPaid + $paymentAmount, 2);
    $paymentStatus = ($grandTotal > 0 && $newPaidAmount >= $grandTotal)
        ? 'Paid'
        : ($newPaidAmount > 0 ? 'Partially Paid' : 'Pending');
    $newPaidAmountSql = number_format($newPaidAmount, 2, '.', '');
    $safePaymentStatus = mysqli_real_escape_string($ai_conn, $paymentStatus);
    $updateResult = mysqli_query($ai_conn, "
        UPDATE tbl_invoice
        SET paid_amount = '{$newPaidAmountSql}', payment_status = '{$safePaymentStatus}'
        WHERE id = {$invoiceId} AND company_id = {$companyId}
    ");
    if (!$updateResult) {
        $dbError = mysqli_error($ai_conn);
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Payment was not saved because the invoice could not be updated: ' . $dbError);
    }

    if (!mysqli_commit($ai_conn)) {
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Could not finalize the payment transaction.');
    }

    if ($partyId > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($partyId);
    }

    $dueAmount = max(0, $grandTotal - $newPaidAmount);
    apiResponse(200, 'Payment recorded successfully.', [
        'payment_id'             => $paymentId,
        'invoice_id'             => $invoiceId,
        'invoice_no'             => $invoice->invoice_no ?? '',
        'party_name'             => $invoice->party_name ?? '',
        'payment_amount'         => $paymentAmount,
        'payment_amount_formatted' => '₹' . number_format($paymentAmount, 2),
        'paid_amount'            => $newPaidAmount,
        'paid_amount_formatted'  => '₹' . number_format($newPaidAmount, 2),
        'due_amount'             => $dueAmount,
        'due_amount_formatted'  => '₹' . number_format($dueAmount, 2),
        'payment_status'         => $paymentStatus
    ]);
}

if ($action === 'invoice-add') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $company_has_gst = (int)($company['gst_applicable'] ?? 0) === 1;

    $party_id = (int)($input['party_id'] ?? 0);
    $party_name = trim($input['party_name'] ?? '');
    $gst_no = $company_has_gst ? trim($input['gst_no'] ?? '') : '';
    $address = trim($input['address'] ?? '');
    $state_id = (int)($input['state_id'] ?? 0);
    $city_id = (int)($input['city_id'] ?? 0);

    if ($party_id > 0) {
        $pRow = $ai_db->aiGetQueryObj("SELECT party_name, gst_no, address, state_id, city_id FROM tbl_party WHERE id={$party_id} AND company_id={$company_id} LIMIT 1");
        if (!empty($pRow)) {
            if (empty($party_name)) $party_name = $pRow[0]->party_name ?? '';
            if ($company_has_gst && empty($gst_no)) $gst_no = $pRow[0]->gst_no ?? '';
            if (empty($address)) $address = $pRow[0]->address ?? '';
            if ($state_id <= 0) $state_id = (int)($pRow[0]->state_id ?? 0);
            if ($city_id <= 0) $city_id = (int)($pRow[0]->city_id ?? 0);
        }
    }

    if (empty($party_id) && empty($party_name)) {
        apiResponse(400, 'Party Name is required.');
    }

    if ($company_has_gst && !empty($gst_no) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    $invoice_no = trim($input['invoice_no'] ?? '');
    if (empty($invoice_no)) {
        $invoice_no = generateInvoiceNo($ai_db, $company_id);
    } else {
        $safeInvNo = mysqli_real_escape_string($ai_conn, $invoice_no);
        $checkDup = $ai_db->aiGetQueryObj("SELECT id FROM tbl_invoice WHERE invoice_no='{$safeInvNo}' AND company_id={$company_id} LIMIT 1");
        if (!empty($checkDup)) {
            apiResponse(400, "Invoice Number '{$invoice_no}' already exists for this company.");
        }
    }

    $invoice_date = !empty($input['invoice_date']) ? date('Y-m-d', strtotime($input['invoice_date'])) : date('Y-m-d');
    $due_date = !empty($input['due_date']) ? date('Y-m-d', strtotime($input['due_date'])) : $invoice_date;
    if ($due_date < $invoice_date) {
        apiResponse(400, 'Due date cannot be earlier than Invoice date.');
    }

    $reqPaymentStatus = isset($input['payment_status']) ? trim((string)$input['payment_status']) : 'Pending';
    $payment_status = ($reqPaymentStatus === 'Paid') ? 'Paid' : 'Pending';
    $rawStatus = isset($input['status']) && $input['status'] !== null ? strtolower(trim((string)$input['status'])) : 'active';
    $status = in_array($rawStatus, ['active', 'deactive'], true) ? $rawStatus : 'active';

    $isGujarat = false;
    if ($state_id > 0) {
        $stObj = $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id={$state_id} LIMIT 1");
        if (!empty($stObj)) {
            $isGujarat = (stripos($stObj[0]->state_name, 'Gujarat') !== false);
        }
    }

    $rawItems = $input['items'] ?? [];
    if (!is_array($rawItems) || empty($rawItems)) {
        apiResponse(400, 'Invoice must contain at least one item.');
    }

    // First validate products, stock, and calculate totals
    $processedItems = [];
    $totalTaxable = 0.00;
    $totalTax = 0.00;
    $outOfStockErrors = [];

    foreach ($rawItems as $idx => $it) {
        $prodId = (int)($it['product_id'] ?? ($it['id'] ?? 0));
        $desc = trim($it['description'] ?? ($it['product_name'] ?? ''));
        $hsn = trim($it['hsn_code'] ?? ($it['hsn'] ?? ''));

        if ($prodId <= 0 && !empty($desc)) {
            $escDesc = mysqli_real_escape_string($ai_conn, $desc);
            $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, sales_price, gst_rate, status, stock, min_stock_alert, track_stock FROM tbl_product WHERE LOWER(TRIM(product_name)) = LOWER(TRIM('{$escDesc}')) AND company_id={$company_id} LIMIT 1");
            if (!empty($pFind)) {
                $prodId = (int)$pFind[0]->id;
            }
        }

        if ($prodId <= 0) {
            $nameHint = !empty($desc) ? " for '{$desc}'" : "";
            apiResponse(400, "Item{$nameHint} (index {$idx}) must have a valid product_id.");
        }

        $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, sales_price, gst_rate, status, stock, min_stock_alert, track_stock FROM tbl_product WHERE id={$prodId} AND company_id={$company_id} LIMIT 1");
        if (empty($pFind)) {
            $nameText = !empty($desc) ? " '{$desc}'" : "";
            apiResponse(404, "Product{$nameText} with ID {$prodId} (index {$idx}) does not exist for your company.");
        }
        if (strtolower($pFind[0]->status ?? '') !== 'active') {
            apiResponse(400, "Product '{$pFind[0]->product_name}' (ID {$prodId}) is deactivated. Only active products can be added to an invoice.");
        }

        if (empty($desc)) $desc = $pFind[0]->product_name ?? '';
        if (empty($hsn))  $hsn  = $pFind[0]->hsn_code ?? '';

        $rate = floatval($it['rate'] ?? ($it['price'] ?? ($pFind[0]->sales_price ?? 0)));
        $qty = floatval($it['qty'] ?? ($it['quantity'] ?? 1));
        if ($qty <= 0) $qty = 1;

        // Stock availability check
        if (function_exists('checkProductStockAvailability')) {
            $avail = checkProductStockAvailability($prodId, $qty);
            if (!empty($avail['track']) && !$avail['available']) {
                $pTitle = !empty($avail['product_name']) ? $avail['product_name'] : $desc;
                $outOfStockErrors[] = [
                    'product_id'      => $prodId,
                    'product_name'    => $pTitle,
                    'required_qty'    => $qty,
                    'available_stock' => floatval($avail['stock'] ?? 0)
                ];
            }
        }

        $prodGstRate = floatval($pFind[0]->gst_rate ?? 18);
        $gstPct = $company_has_gst ? (isset($it['gst_percent']) ? floatval($it['gst_percent']) : (isset($it['gst_pct']) ? floatval($it['gst_pct']) : $prodGstRate)) : 0.00;

        $discType = in_array(strtolower(trim($it['discount_type'] ?? '')), ['fixed', 'percentage'], true) ? strtolower(trim($it['discount_type'])) : 'percentage';
        $discVal = floatval($it['discount_value'] ?? ($it['discount_val'] ?? 0));

        $baseAmt = $rate * $qty;
        $discAmt = 0.00;
        if ($discType === 'percentage') {
            $discAmt = ($baseAmt * $discVal) / 100.00;
        } else {
            $discAmt = min($baseAmt, $discVal);
        }
        if ($discAmt > $baseAmt) $discAmt = $baseAmt;

        $netAmt = $baseAmt - $discAmt;
        $itemTax = $company_has_gst ? (($netAmt * $gstPct) / 100.00) : 0.00;
        $itemTotal = $netAmt + $itemTax;

        $totalTaxable += $netAmt;
        $totalTax += $itemTax;

        $processedItems[] = [
            'product_id'      => $prodId,
            'description'     => $desc,
            'hsn_code'        => $hsn,
            'rate'            => $rate,
            'gst_percent'     => $gstPct,
            'discount_type'   => $discType,
            'discount_value'  => $discVal,
            'discount_amount' => $discAmt,
            'qty'             => $qty,
            'net_amount'      => $netAmt,
            'tax_amount'      => $itemTax,
            'total_amount'    => $itemTotal
        ];
    }

    if (!empty($outOfStockErrors)) {
        $errStrings = [];
        foreach ($outOfStockErrors as $err) {
            $errStrings[] = "• " . $err['product_name'] . " (Required: " . number_format($err['required_qty'], 2) . ", Available: " . number_format($err['available_stock'], 2) . ")";
        }
        apiResponse(400, "Cannot create invoice due to insufficient stock:\n" . implode("\n", $errStrings), [
            'insufficient_stock' => true,
            'details'            => $outOfStockErrors
        ]);
    }

    $cgst_amount = 0.00;
    $sgst_amount = 0.00;
    $igst_amount = 0.00;

    if ($company_has_gst) {
        if ($isGujarat) {
            $cgst_amount = $totalTax / 2.00;
            $sgst_amount = $totalTax / 2.00;
            $igst_amount = 0.00;
        } else {
            $cgst_amount = 0.00;
            $sgst_amount = 0.00;
            $igst_amount = $totalTax;
        }
    }

    $grand_total = round($totalTaxable + $totalTax);
    $paid_amount = ($payment_status === 'Paid') ? $grand_total : 0.00;

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $safeGstNo = mysqli_real_escape_string($ai_conn, $gst_no);
    $safeInvNo = mysqli_real_escape_string($ai_conn, $invoice_no);
    $safeAddress = mysqli_real_escape_string($ai_conn, $address);
    $dueSql = $due_date ? "'{$due_date}'" : "NULL";
    $cleanInvNo = preg_replace('/[^a-zA-Z0-9_]/', '_', $invoice_no);
    $computed_pdf_url = 'uploads/invoices/invoice_' . $cleanInvNo . '.pdf';

    $reqTemplateId = (int)($company['invoice_template_id'] ?? 1);

    $insertInvoiceQry = "INSERT INTO tbl_invoice SET
        company_id = {$company_id},
        party_id = {$party_id},
        party_name = '{$safePartyName}',
        gst_no = '{$safeGstNo}',
        invoice_no = '{$safeInvNo}',
        address = '{$safeAddress}',
        state_id = {$state_id},
        city_id = {$city_id},
        invoice_date = '{$invoice_date}',
        due_date = {$dueSql},
        total_amount = {$totalTaxable},
        cgst_amount = {$cgst_amount},
        sgst_amount = {$sgst_amount},
        igst_amount = {$igst_amount},
        tax_amount = {$totalTax},
        grand_total = {$grand_total},
        paid_amount = {$paid_amount},
        payment_status = '{$payment_status}',
        pdf_url = '{$computed_pdf_url}',
        status = '{$status}'";

    $res = mysqli_query($ai_conn, $insertInvoiceQry);
    if (!$res) {
        apiResponse(500, 'Failed to create invoice: ' . mysqli_error($ai_conn));
    }

    $newInvoiceId = mysqli_insert_id($ai_conn);

    foreach ($processedItems as $pItem) {
        $safeDesc = mysqli_real_escape_string($ai_conn, $pItem['description']);
        $safeHsn = mysqli_real_escape_string($ai_conn, $pItem['hsn_code']);
        $itemQry = "INSERT INTO tbl_invoice_items SET
            invoice_id = {$newInvoiceId},
            product_id = {$pItem['product_id']},
            description = '{$safeDesc}',
            hsn_code = '{$safeHsn}',
            rate = {$pItem['rate']},
            gst_percent = {$pItem['gst_percent']},
            discount_type = '{$pItem['discount_type']}',
            discount_value = {$pItem['discount_value']},
            discount_amount = {$pItem['discount_amount']},
            qty = {$pItem['qty']},
            net_amount = {$pItem['net_amount']},
            tax_amount = {$pItem['tax_amount']},
            total_amount = {$pItem['total_amount']}";
        mysqli_query($ai_conn, $itemQry);

        // Deduct stock for new invoice item
        if ($pItem['product_id'] > 0 && function_exists('deductProductStock')) {
            deductProductStock($pItem['product_id'], $pItem['qty']);
        }
    }

    if ($party_id > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($party_id);
    }

    // Auto generate physical PDF file on server
    require_once __DIR__ . '/../includes/server-pdf-generator.php';
    $pdfSaved = generateDocumentPdfServerSide($newInvoiceId, 'invoice');
    $actualRelPath = !empty($pdfSaved) ? $pdfSaved : ('uploads/invoices/invoice_' . $newInvoiceId . '_' . $cleanInvNo . '.pdf');
    mysqli_query($ai_conn, "UPDATE tbl_invoice SET pdf_url='{$actualRelPath}' WHERE id={$newInvoiceId}");

    $diskPdfPath = __DIR__ . '/../' . ltrim($actualRelPath, '/');
    if ($pdfSaved || (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500)) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($actualRelPath, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=invoice&id=' . $newInvoiceId;
    }

    apiResponse(200, 'Invoice created successfully.', [
        'id'                     => $newInvoiceId,
        'invoice_no'             => $invoice_no,
        'company_id'             => $company_id,
        'party_id'               => $party_id,
        'party_name'             => $party_name,
        'gst_no'                 => $gst_no,
        'invoice_date'           => $invoice_date,
        'invoice_date_formatted' => date('d-m-Y', strtotime($invoice_date)),
        'due_date'               => $due_date,
        'due_date_formatted'     => date('d-m-Y', strtotime($due_date)),
        'taxable_amount'         => round($totalTaxable, 2),
        'taxable_formatted'      => '₹' . number_format($totalTaxable, 2),
        'cgst_amount'            => round($cgst_amount, 2),
        'sgst_amount'            => round($sgst_amount, 2),
        'igst_amount'            => round($igst_amount, 2),
        'tax_amount'             => round($totalTax, 2),
        'tax_amount_formatted'   => '₹' . number_format($totalTax, 2),
        'grand_total'            => round($grand_total, 2),
        'grand_total_formatted'  => '₹' . number_format($grand_total, 2),
        'paid_amount'            => round($paid_amount, 2),
        'paid_amount_formatted'  => '₹' . number_format($paid_amount, 2),
        'payment_status'         => $payment_status,
        'status'                 => $status,
        'items_count'            => count($processedItems),
        'pdf_url'                => $fullPdfUrl
    ]);
}

if ($action === 'invoice-edit') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $invoiceId = (int)($input['id'] ?? ($input['invoice_id'] ?? ($_GET['id'] ?? ($_GET['invoice_id'] ?? 0))));

    if ($invoiceId <= 0) {
        apiResponse(400, 'Invoice id is required.');
    }

    $invoiceQry = "SELECT q.*, c.company_name, p.mobile_no AS party_mobile, p.email AS party_email,
                          s.state_name, ct.city_name
                   FROM tbl_invoice q
                   LEFT JOIN tbl_company c ON q.company_id = c.id
                   LEFT JOIN tbl_party p ON q.party_id = p.id
                   LEFT JOIN tbl_state s ON q.state_id = s.id
                   LEFT JOIN tbl_city ct ON q.city_id = ct.id
                   WHERE q.id = {$invoiceId} AND q.company_id = {$company_id}
                   LIMIT 1";
    $res = $ai_db->aiGetQueryObj($invoiceQry);

    if (empty($res)) {
        apiResponse(404, 'Invoice not found.');
    }

    $q = $res[0];
    $todayDate = date('Y-m-d');
    $grandTotal = (float)$q->grand_total;
    $paidAmt = (float)($q->paid_amount ?? 0);
    $pendingAmt = max(0, $grandTotal - $paidAmt);
    $totalTaxable = (float)$q->total_amount;
    $taxAmount = (float)$q->tax_amount;
    $cgst = (float)$q->cgst_amount;
    $sgst = (float)$q->sgst_amount;
    $igst = (float)$q->igst_amount;
    $payStatus = $q->payment_status ?? 'Pending';
    if ($grandTotal > 0 && $paidAmt >= $grandTotal) {
        $payStatus = 'Paid';
    } elseif ($paidAmt > 0) {
        $payStatus = 'Partially Paid';
    } else {
        $payStatus = 'Pending';
    }
    $isPaid = ($payStatus === 'Paid');

    $invPdfRel = !empty($q->pdf_url) ? $q->pdf_url : ('uploads/invoices/invoice_' . $invoiceId . '_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $q->invoice_no ?? $invoiceId) . '.pdf');
    $diskPdfPath = __DIR__ . '/../' . ltrim($invPdfRel, '/');
    if (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($invPdfRel, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=invoice&id=' . $invoiceId;
    }

    // Fetch items with live stock info
    $itemsRows = $ai_db->aiGetQueryObj("
        SELECT ii.*, p.sku, p.stock AS current_stock, p.min_stock_alert, p.track_stock
        FROM tbl_invoice_items ii
        LEFT JOIN tbl_product p ON ii.product_id = p.id
        WHERE ii.invoice_id = {$invoiceId}
        ORDER BY ii.id ASC
    ");

    $itemsList = [];
    if (!empty($itemsRows)) {
        foreach ($itemsRows as $iRow) {
            $itemQty = (float)$iRow->qty;
            $curStock = (float)($iRow->current_stock ?? 0);
            $effectiveStock = $curStock + $itemQty; // Current stock plus stock held in this invoice
            $itemsList[] = [
                'id'              => (int)$iRow->id,
                'product_id'      => (int)$iRow->product_id,
                'description'     => $iRow->description ?? '',
                'sku'             => $iRow->sku ?? '',
                'hsn_code'        => $iRow->hsn_code ?? '',
                'rate'            => (float)$iRow->rate,
                'rate_formatted'  => '₹' . number_format((float)$iRow->rate, 2),
                'gst_percent'     => (float)$iRow->gst_percent,
                'discount_type'   => $iRow->discount_type ?? 'percentage',
                'discount_value'  => (float)$iRow->discount_value,
                'discount_amount' => (float)$iRow->discount_amount,
                'qty'             => $itemQty,
                'net_amount'      => (float)$iRow->net_amount,
                'tax_amount'      => (float)$iRow->tax_amount,
                'total_amount'    => (float)$iRow->total_amount,
                'total_formatted' => '₹' . number_format((float)$iRow->total_amount, 2),
                'available_stock' => $effectiveStock,
                'track_stock'     => (int)($iRow->track_stock ?? 1) === 1
            ];
        }
    }

    // Payment history
    $paymentRows = $ai_db->aiGetQueryObj("SELECT * FROM tbl_invoice_payments WHERE invoice_id = {$invoiceId} ORDER BY payment_date DESC, id DESC");
    $paymentsList = [];
    if (!empty($paymentRows)) {
        foreach ($paymentRows as $pRow) {
            $paymentsList[] = [
                'id'              => (int)$pRow->id,
                'amount'          => (float)$pRow->amount,
                'payment_date'    => $pRow->payment_date,
                'payment_mode_id' => (int)(function_exists('getPaymentModeId') ? getPaymentModeId($pRow->payment_mode) : $pRow->payment_mode),
                'payment_mode'    => function_exists('getPaymentModeName') ? getPaymentModeName($pRow->payment_mode) : $pRow->payment_mode,
                'reference_no'    => $pRow->reference_no,
                'notes'           => $pRow->notes
            ];
        }
    }

    apiResponse(200, 'Invoice retrieved successfully.', [
        'id'                     => $invoiceId,
        'quotation_id'           => (int)($q->quotation_id ?? 0),
        'invoice_no'             => $q->invoice_no ?? '',
        'company_id'             => (int)$q->company_id,
        'company_name'           => $q->company_name ?? ($company['company_name'] ?? ''),
        'party_id'               => (int)$q->party_id,
        'party_name'             => $q->party_name ?? '',
        'party_mobile'           => $q->party_mobile ?? '',
        'party_email'            => $q->party_email ?? '',
        'gst_no'                 => $q->gst_no ?? '',
        'address'                => $q->address ?? '',
        'state_id'               => (int)($q->state_id ?? 0),
        'state_name'             => $q->state_name ?? '',
        'city_id'                => (int)($q->city_id ?? 0),
        'city_name'              => $q->city_name ?? '',
        'invoice_date'           => $q->invoice_date ?? '',
        'invoice_date_formatted' => !empty($q->invoice_date) ? date('d-m-Y', strtotime($q->invoice_date)) : '',
        'due_date'               => $q->due_date ?? null,
        'due_date_formatted'     => !empty($q->due_date) ? date('d-m-Y', strtotime($q->due_date)) : '',
        'taxable_amount'         => $totalTaxable,
        'taxable_formatted'      => formatCurrency($totalTaxable),
        'cgst_amount'            => $cgst,
        'sgst_amount'            => $sgst,
        'igst_amount'            => $igst,
        'tax_amount'             => $taxAmount,
        'tax_amount_formatted'   => formatCurrency($taxAmount),
        'grand_total'            => $grandTotal,
        'grand_total_formatted'  => formatCurrency($grandTotal),
        'paid_amount'            => $paidAmt,
        'paid_amount_formatted'  => formatCurrency($paidAmt),
        'pending_amount'         => $pendingAmt,
        'pending_amount_formatted' => formatCurrency($pendingAmt),
        'payment_status'         => $payStatus,
        'status'                 => $q->status ?? 'active',
        'is_overdue'             => ($payStatus !== 'Paid' && !empty($q->due_date) && $q->due_date < $todayDate),
        'is_locked'              => $isPaid,
        'template_id'            => (int)($company['invoice_template_id'] ?? 1),
        'pdf_url'                => $fullPdfUrl,
        'items'                  => $itemsList,
        'payments'               => $paymentsList
    ]);
}

if ($action === 'invoice-update') {
    if ($method !== 'POST' && $method !== 'PUT') {
        apiResponse(405, 'Method not allowed. Use POST or PUT.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $company_has_gst = (int)($company['gst_applicable'] ?? 0) === 1;

    $invoiceId = (int)($input['id'] ?? ($input['invoice_id'] ?? ($_GET['id'] ?? ($_GET['invoice_id'] ?? 0))));
    if ($invoiceId <= 0) {
        apiResponse(400, 'Invoice id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT * FROM tbl_invoice WHERE id = {$invoiceId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Invoice not found.');
    }

    $currInv = $existing[0];
    if (($currInv->payment_status ?? '') === 'Paid') {
        apiResponse(400, "Invoice '{$currInv->invoice_no}' is marked as Paid and locked. Paid invoices cannot be modified.");
    }

    $prevPartyId = (int)($currInv->party_id ?? 0);

    $party_id = isset($input['party_id']) ? (int)$input['party_id'] : $prevPartyId;
    $party_name = trim($input['party_name'] ?? ($currInv->party_name ?? ''));
    $gst_no = $company_has_gst ? trim($input['gst_no'] ?? ($currInv->gst_no ?? '')) : '';
    $address = trim($input['address'] ?? ($currInv->address ?? ''));
    $state_id = isset($input['state_id']) ? (int)$input['state_id'] : (int)($currInv->state_id ?? 0);
    $city_id = isset($input['city_id']) ? (int)$input['city_id'] : (int)($currInv->city_id ?? 0);

    if ($party_id > 0 && empty($input['party_name'])) {
        $pRow = $ai_db->aiGetQueryObj("SELECT party_name, gst_no, address, state_id, city_id FROM tbl_party WHERE id={$party_id} AND company_id={$company_id} LIMIT 1");
        if (!empty($pRow)) {
            $party_name = $pRow[0]->party_name;
            if ($company_has_gst && empty($input['gst_no'])) $gst_no = $pRow[0]->gst_no ?? '';
            if (empty($input['address'])) $address = $pRow[0]->address ?? '';
            if ($state_id <= 0) $state_id = (int)($pRow[0]->state_id ?? 0);
            if ($city_id <= 0) $city_id = (int)($pRow[0]->city_id ?? 0);
        }
    }

    if (empty($party_id) && empty($party_name)) {
        apiResponse(400, 'Party Name is required.');
    }

    if ($company_has_gst && !empty($gst_no) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    $invoice_no = trim($input['invoice_no'] ?? ($currInv->invoice_no ?? ''));
    if (empty($invoice_no)) {
        $invoice_no = $currInv->invoice_no;
    } else {
        $safeInvNo = mysqli_real_escape_string($ai_conn, $invoice_no);
        $checkDup = $ai_db->aiGetQueryObj("SELECT id FROM tbl_invoice WHERE invoice_no='{$safeInvNo}' AND company_id={$company_id} AND id != {$invoiceId} LIMIT 1");
        if (!empty($checkDup)) {
            apiResponse(400, "Invoice Number '{$invoice_no}' is already used by another invoice.");
        }
    }

    $invoice_date = !empty($input['invoice_date']) ? date('Y-m-d', strtotime($input['invoice_date'])) : ($currInv->invoice_date ?? date('Y-m-d'));
    $due_date = !empty($input['due_date']) ? date('Y-m-d', strtotime($input['due_date'])) : ($currInv->due_date ?? $invoice_date);
    if ($due_date < $invoice_date) {
        apiResponse(400, 'Due date cannot be earlier than Invoice date.');
    }

    $reqPaymentStatus = isset($input['payment_status']) ? trim((string)$input['payment_status']) : ($currInv->payment_status ?? 'Pending');
    $payment_status = in_array($reqPaymentStatus, ['Pending', 'Partially Paid', 'Paid'], true) ? $reqPaymentStatus : 'Pending';
    $rawStatus = isset($input['status']) && $input['status'] !== null ? strtolower(trim((string)$input['status'])) : ($currInv->status ?? 'active');
    $status = in_array($rawStatus, ['active', 'deactive'], true) ? $rawStatus : 'active';

    $isGujarat = false;
    if ($state_id > 0) {
        $stObj = $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id={$state_id} LIMIT 1");
        if (!empty($stObj)) {
            $isGujarat = (stripos($stObj[0]->state_name, 'Gujarat') !== false);
        }
    }

    $rawItems = $input['items'] ?? null;
    $processedItems = [];
    $totalTaxable = 0.00;
    $totalTax = 0.00;

    // Load existing items with current quantities for effective stock check
    $oldItems = $ai_db->aiGetQueryObj("SELECT product_id, qty FROM tbl_invoice_items WHERE invoice_id={$invoiceId}");
    $oldQtyMap = [];
    if (!empty($oldItems)) {
        foreach ($oldItems as $oIt) {
            $oldPId = (int)$oIt->product_id;
            $oldQtyMap[$oldPId] = ($oldQtyMap[$oldPId] ?? 0.00) + floatval($oIt->qty ?? 0);
        }
    }

    if ($rawItems !== null) {
        if (!is_array($rawItems) || empty($rawItems)) {
            apiResponse(400, 'Items must be a non-empty array.');
        }

        $outOfStockErrors = [];
        foreach ($rawItems as $idx => $it) {
            $prodId = (int)($it['product_id'] ?? ($it['id'] ?? 0));
            $desc = trim($it['description'] ?? ($it['product_name'] ?? ''));
            $hsn = trim($it['hsn_code'] ?? ($it['hsn'] ?? ''));

            if ($prodId <= 0 && !empty($desc)) {
                $escDesc = mysqli_real_escape_string($ai_conn, $desc);
                $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, sales_price, gst_rate, status, stock, min_stock_alert, track_stock FROM tbl_product WHERE LOWER(TRIM(product_name)) = LOWER(TRIM('{$escDesc}')) AND company_id={$company_id} LIMIT 1");
                if (!empty($pFind)) {
                    $prodId = (int)$pFind[0]->id;
                }
            }

            if ($prodId <= 0) {
                $nameHint = !empty($desc) ? " for '{$desc}'" : "";
                apiResponse(400, "Item{$nameHint} (index {$idx}) must have a valid product_id.");
            }

            $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, sales_price, gst_rate, status, stock, min_stock_alert, track_stock FROM tbl_product WHERE id={$prodId} AND company_id={$company_id} LIMIT 1");
            if (empty($pFind)) {
                $nameText = !empty($desc) ? " '{$desc}'" : "";
                apiResponse(404, "Product{$nameText} with ID {$prodId} (index {$idx}) does not exist for your company.");
            }
            if (strtolower($pFind[0]->status ?? '') !== 'active') {
                apiResponse(400, "Product '{$pFind[0]->product_name}' (ID {$prodId}) is deactivated. Only active products can be added to an invoice.");
            }

            if (empty($desc)) $desc = $pFind[0]->product_name ?? '';
            if (empty($hsn))  $hsn  = $pFind[0]->hsn_code ?? '';

            $rate = floatval($it['rate'] ?? ($it['price'] ?? ($pFind[0]->sales_price ?? 0)));
            $qty = floatval($it['qty'] ?? ($it['quantity'] ?? 1));
            if ($qty <= 0) $qty = 1;

            // Effective stock availability check (current DB stock + existing invoice qty)
            $track = (isset($pFind[0]->track_stock) && (int)$pFind[0]->track_stock === 0) ? false : true;
            if ($track) {
                $curDbStock = floatval($pFind[0]->stock ?? 0);
                $effectiveAvailStock = $curDbStock + ($oldQtyMap[$prodId] ?? 0.00);
                if ($effectiveAvailStock < $qty) {
                    $outOfStockErrors[] = [
                        'product_id'      => $prodId,
                        'product_name'    => $pFind[0]->product_name ?? $desc,
                        'required_qty'    => $qty,
                        'available_stock' => $effectiveAvailStock
                    ];
                }
            }

            $prodGstRate = floatval($pFind[0]->gst_rate ?? 18);
            $gstPct = $company_has_gst ? (isset($it['gst_percent']) ? floatval($it['gst_percent']) : (isset($it['gst_pct']) ? floatval($it['gst_pct']) : $prodGstRate)) : 0.00;

            $discType = in_array(strtolower(trim($it['discount_type'] ?? '')), ['fixed', 'percentage'], true) ? strtolower(trim($it['discount_type'])) : 'percentage';
            $discVal = floatval($it['discount_value'] ?? ($it['discount_val'] ?? 0));

            $baseAmt = $rate * $qty;
            $discAmt = 0.00;
            if ($discType === 'percentage') {
                $discAmt = ($baseAmt * $discVal) / 100.00;
            } else {
                $discAmt = min($baseAmt, $discVal);
            }
            if ($discAmt > $baseAmt) $discAmt = $baseAmt;

            $netAmt = $baseAmt - $discAmt;
            $itemTax = $company_has_gst ? (($netAmt * $gstPct) / 100.00) : 0.00;
            $itemTotal = $netAmt + $itemTax;

            $totalTaxable += $netAmt;
            $totalTax += $itemTax;

            $processedItems[] = [
                'product_id'      => $prodId,
                'description'     => $desc,
                'hsn_code'        => $hsn,
                'rate'            => $rate,
                'gst_percent'     => $gstPct,
                'discount_type'   => $discType,
                'discount_value'  => $discVal,
                'discount_amount' => $discAmt,
                'qty'             => $qty,
                'net_amount'      => $netAmt,
                'tax_amount'      => $itemTax,
                'total_amount'    => $itemTotal
            ];
        }

        if (!empty($outOfStockErrors)) {
            $errStrings = [];
            foreach ($outOfStockErrors as $err) {
                $errStrings[] = "• " . $err['product_name'] . " (Required: " . number_format($err['required_qty'], 2) . ", Available: " . number_format($err['available_stock'], 2) . ")";
            }
            apiResponse(400, "Cannot update invoice due to insufficient stock:\n" . implode("\n", $errStrings), [
                'insufficient_stock' => true,
                'details'            => $outOfStockErrors
            ]);
        }
    } else {
        $totalTaxable = floatval($currInv->total_amount ?? 0);
        $totalTax = floatval($currInv->tax_amount ?? 0);
    }

    $cgst_amount = 0.00;
    $sgst_amount = 0.00;
    $igst_amount = 0.00;

    if ($company_has_gst) {
        if ($isGujarat) {
            $cgst_amount = $totalTax / 2.00;
            $sgst_amount = $totalTax / 2.00;
            $igst_amount = 0.00;
        } else {
            $cgst_amount = 0.00;
            $sgst_amount = 0.00;
            $igst_amount = $totalTax;
        }
    }

    $grand_total = round($totalTaxable + $totalTax);
    $curPaidAmount = floatval($currInv->paid_amount ?? 0);
    $paid_amount = ($payment_status === 'Paid') ? $grand_total : $curPaidAmount;

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $safeGstNo = mysqli_real_escape_string($ai_conn, $gst_no);
    $safeInvNo = mysqli_real_escape_string($ai_conn, $invoice_no);
    $safeAddress = mysqli_real_escape_string($ai_conn, $address);
    $dueSql = $due_date ? "'{$due_date}'" : "NULL";
    $cleanInvNo = preg_replace('/[^a-zA-Z0-9_]/', '_', $invoice_no);
    $computed_pdf_url = 'uploads/invoices/invoice_' . $invoiceId . '_' . $cleanInvNo . '.pdf';

    $finalTemplateId = (int)($company['invoice_template_id'] ?? 1);
    $tplUpdateSql = "";

    $updateInvoiceQry = "UPDATE tbl_invoice SET
        {$tplUpdateSql}
        party_id = {$party_id},
        party_name = '{$safePartyName}',
        gst_no = '{$safeGstNo}',
        invoice_no = '{$safeInvNo}',
        address = '{$safeAddress}',
        state_id = {$state_id},
        city_id = {$city_id},
        invoice_date = '{$invoice_date}',
        due_date = {$dueSql},
        total_amount = {$totalTaxable},
        cgst_amount = {$cgst_amount},
        sgst_amount = {$sgst_amount},
        igst_amount = {$igst_amount},
        tax_amount = {$totalTax},
        grand_total = {$grand_total},
        paid_amount = {$paid_amount},
        payment_status = '{$payment_status}',
        pdf_url = '{$computed_pdf_url}',
        status = '{$status}'
        WHERE id = {$invoiceId} AND company_id = {$company_id}";

    $updRes = mysqli_query($ai_conn, $updateInvoiceQry);
    if (!$updRes) {
        apiResponse(500, 'Failed to update invoice: ' . mysqli_error($ai_conn));
    }

    if ($rawItems !== null) {
        // Restore stock from old items before re-inserting
        if (function_exists('restoreInvoiceProductStock')) {
            restoreInvoiceProductStock($invoiceId);
        }

        mysqli_query($ai_conn, "DELETE FROM tbl_invoice_items WHERE invoice_id = {$invoiceId}");

        foreach ($processedItems as $pItem) {
            $safeDesc = mysqli_real_escape_string($ai_conn, $pItem['description']);
            $safeHsn = mysqli_real_escape_string($ai_conn, $pItem['hsn_code']);
            $itemQry = "INSERT INTO tbl_invoice_items SET
                invoice_id = {$invoiceId},
                product_id = {$pItem['product_id']},
                description = '{$safeDesc}',
                hsn_code = '{$safeHsn}',
                rate = {$pItem['rate']},
                gst_percent = {$pItem['gst_percent']},
                discount_type = '{$pItem['discount_type']}',
                discount_value = {$pItem['discount_value']},
                discount_amount = {$pItem['discount_amount']},
                qty = {$pItem['qty']},
                net_amount = {$pItem['net_amount']},
                tax_amount = {$pItem['tax_amount']},
                total_amount = {$pItem['total_amount']}";
            mysqli_query($ai_conn, $itemQry);

            // Deduct stock for new items
            if ($pItem['product_id'] > 0 && function_exists('deductProductStock')) {
                deductProductStock($pItem['product_id'], $pItem['qty']);
            }
        }
    }

    if (function_exists('recalculatePartyOutstanding')) {
        if ($party_id > 0) recalculatePartyOutstanding($party_id);
        if ($prevPartyId > 0 && $prevPartyId !== $party_id) recalculatePartyOutstanding($prevPartyId);
    }

    // Auto generate physical PDF file on server
    require_once __DIR__ . '/../includes/server-pdf-generator.php';
    $pdfSaved = generateDocumentPdfServerSide($invoiceId, 'invoice');
    $actualRelPath = !empty($pdfSaved) ? $pdfSaved : $computed_pdf_url;
    if ($pdfSaved) {
        mysqli_query($ai_conn, "UPDATE tbl_invoice SET pdf_url='{$actualRelPath}' WHERE id={$invoiceId}");
    }
    $diskPdfPath = __DIR__ . '/../' . ltrim($actualRelPath, '/');
    if ($pdfSaved || (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500)) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($actualRelPath, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=invoice&id=' . $invoiceId;
    }

    apiResponse(200, 'Invoice updated successfully.', [
        'id'                     => $invoiceId,
        'invoice_no'             => $invoice_no,
        'template_id'            => $finalTemplateId,
        'company_id'             => $company_id,
        'party_id'               => $party_id,
        'party_name'             => $party_name,
        'gst_no'                 => $gst_no,
        'invoice_date'           => $invoice_date,
        'invoice_date_formatted' => date('d-m-Y', strtotime($invoice_date)),
        'due_date'               => $due_date,
        'due_date_formatted'     => date('d-m-Y', strtotime($due_date)),
        'taxable_amount'         => round($totalTaxable, 2),
        'taxable_formatted'      => '₹' . number_format($totalTaxable, 2),
        'cgst_amount'            => round($cgst_amount, 2),
        'sgst_amount'            => round($sgst_amount, 2),
        'igst_amount'            => round($igst_amount, 2),
        'tax_amount'             => round($totalTax, 2),
        'tax_amount_formatted'   => '₹' . number_format($totalTax, 2),
        'grand_total'            => round($grand_total, 2),
        'grand_total_formatted'  => '₹' . number_format($grand_total, 2),
        'paid_amount'            => round($paid_amount, 2),
        'paid_amount_formatted'  => '₹' . number_format($paid_amount, 2),
        'payment_status'         => $payment_status,
        'status'                 => $status,
        'items_count'            => ($rawItems !== null) ? count($processedItems) : count($ai_db->aiGetQueryObj("SELECT id FROM tbl_invoice_items WHERE invoice_id = {$invoiceId}")),
        'pdf_url'                => $fullPdfUrl
    ]);
}

if ($action === 'invoice-delete') {
    if ($method !== 'DELETE' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use DELETE or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $invoiceId = (int)($input['id'] ?? ($input['invoice_id'] ?? ($_GET['id'] ?? ($_GET['invoice_id'] ?? 0))));

    if ($invoiceId <= 0) {
        apiResponse(400, 'Invoice id is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT id, invoice_no, party_id, payment_status, quotation_id FROM tbl_invoice WHERE id = {$invoiceId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Invoice not found.');
    }

    $iRow = $existing[0];
    if (($iRow->payment_status ?? '') === 'Paid') {
        apiResponse(400, "Invoice '{$iRow->invoice_no}' is marked as Paid and cannot be deleted.");
    }

    $partyId = (int)($iRow->party_id ?? 0);
    $invNo   = $iRow->invoice_no ?? '';
    $quotId  = (int)($iRow->quotation_id ?? 0);

    // 1. Restore product stock before deleting invoice items
    if (function_exists('restoreInvoiceProductStock')) {
        restoreInvoiceProductStock($invoiceId);
    }

    // 2. Delete invoice records
    $delQry = "DELETE FROM tbl_invoice WHERE id = {$invoiceId} AND company_id = {$company_id}";
    $res = mysqli_query($ai_conn, $delQry);

    if (!$res) {
        apiResponse(500, 'Failed to delete invoice: ' . mysqli_error($ai_conn));
    }

    mysqli_query($ai_conn, "DELETE FROM tbl_invoice_items WHERE invoice_id = {$invoiceId}");
    mysqli_query($ai_conn, "DELETE FROM tbl_invoice_payments WHERE invoice_id = {$invoiceId}");

    // 3. Reset quotation converted_invoice_id if it originated from a quotation
    if ($quotId > 0) {
        mysqli_query($ai_conn, "UPDATE tbl_quotation SET converted_invoice_id = 0 WHERE id = {$quotId} AND converted_invoice_id = {$invoiceId}");
    }

    // 4. Recalculate party outstanding
    if ($partyId > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($partyId);
    }

    apiResponse(200, 'Invoice deleted successfully.', [
        'id'           => $invoiceId,
        'invoice_no'   => $invNo,
        'deleted'      => true
    ]);
}

if ($action === 'purchase-generate-no') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];

    $nextPurchaseNo = generatePurchaseNo($ai_db, $company_id);

    apiResponse(200, 'Next purchase bill number generated successfully.', [
        'company_id'  => $company_id,
        'purchase_no' => $nextPurchaseNo
    ]);
}

if ($action === 'purchase-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $cId = (int)$company['id'];

    $todayDate = date('Y-m-d');
    $filterPayment = trim($input['payment_status'] ?? ($_GET['payment_status'] ?? ''));
    $payCond = "";
    if (in_array($filterPayment, ['Pending', 'Partially Paid', 'Paid'], true)) {
        $payCond = " AND q.payment_status = '{$filterPayment}'";
    } elseif ($filterPayment === 'Overdue') {
        $payCond = " AND q.payment_status IN ('Pending','Partially Paid') AND q.due_date IS NOT NULL AND q.due_date < '{$todayDate}'";
    }

    $filterStatus = trim($input['status'] ?? ($_GET['status'] ?? ''));
    $statusCond = "";
    if ($filterStatus === 'active' || $filterStatus === 'deactive') {
        $statusCond = " AND q.status = '{$filterStatus}'";
    }

    $partyId = (int)($input['party_id'] ?? ($_GET['party_id'] ?? 0));
    $partyCond = ($partyId > 0) ? " AND q.party_id = {$partyId}" : "";

    // Date range filter (from_date / to_date or start_date / end_date)
    $fromDate = trim($_GET['from_date'] ?? '');
    $toDate = trim($_GET['to_date'] ?? '');
    $dateCond = "";
    if ($fromDate !== '') {
        $sDate = date('Y-m-d', strtotime($fromDate));
        $dateCond .= " AND q.purchase_date >= '{$sDate}'";
    }
    if ($toDate !== '') {
        $eDate = date('Y-m-d', strtotime($toDate));
        $dateCond .= " AND q.purchase_date <= '{$eDate}'";
    }

    $search = trim($input['search'] ?? ($_GET['search'] ?? ''));
    $searchCond = "";
    if ($search !== '') {
        $safeSearch = mysqli_real_escape_string($ai_conn, $search);
        $searchCond = " AND (q.purchase_no LIKE '%{$safeSearch}%' OR q.party_name LIKE '%{$safeSearch}%' OR q.gst_no LIKE '%{$safeSearch}%')";
    }

    list($page, $limit, $offset, $isPaginated) = getApiPaginationParams($input, 10);

    // Sort Filter: latest (default), oldest, highest amt, lowest amt, name (party_name A-Z / Z-A)
    $orderBy = resolveListSortOrderBy($input, 'q', "COALESCE(NULLIF(TRIM(q.party_name), ''), p.party_name)", true, 'purchase_list_' . $cId, $page);

    // Count total filtered purchases for pagination
    $countQry = "SELECT COUNT(q.id) AS cnt FROM tbl_purchase q WHERE q.company_id = {$cId} {$payCond} {$statusCond} {$partyCond} {$dateCond} {$searchCond}";
    $countRes = $ai_db->aiGetQueryObj($countQry);
    $totalFilteredRecords = (int)($countRes[0]->cnt ?? 0);

    $limitSql = ($limit > 0) ? " LIMIT {$offset}, {$limit}" : "";

    $purchaseQry = "SELECT q.*, c.company_name, p.mobile_no AS party_mobile, p.email AS party_email,
                           s.state_name, ct.city_name
                    FROM tbl_purchase q
                    LEFT JOIN tbl_company c ON q.company_id = c.id
                    LEFT JOIN tbl_party p ON q.party_id = p.id
                    LEFT JOIN tbl_state s ON q.state_id = s.id
                    LEFT JOIN tbl_city ct ON q.city_id = ct.id
                    WHERE q.company_id = {$cId} {$payCond} {$statusCond} {$partyCond} {$dateCond} {$searchCond}
                    {$orderBy}{$limitSql}";
    $purchases = $ai_db->aiGetQueryObj($purchaseQry);

    $summaryDateCond = "";
    if ($fromDate !== '') {
        $sDate = date('Y-m-d', strtotime($fromDate));
        $summaryDateCond .= " AND purchase_date >= '{$sDate}'";
    }
    if ($toDate !== '') {
        $eDate = date('Y-m-d', strtotime($toDate));
        $summaryDateCond .= " AND purchase_date <= '{$eDate}'";
    }

    $summaryQry = "SELECT 
                        COUNT(id) AS total_count,
                        COUNT(CASE WHEN payment_status = 'Paid' THEN 1 END) AS paid_count,
                        COUNT(CASE WHEN payment_status != 'Paid' THEN 1 END) AS unpaid_count,
                        COALESCE(SUM(grand_total), 0) AS total_purchase_amount,
                        COALESCE(SUM(paid_amount), 0) AS paid_purchase_amount
                   FROM tbl_purchase
                   WHERE company_id = {$cId} AND status = 'active' {$summaryDateCond}";
    $sumRes = $ai_db->aiGetQueryObj($summaryQry);
    $m = !empty($sumRes) ? $sumRes[0] : null;

    $statTotalCount = (int)($m->total_count ?? 0);
    $statPaidCount = (int)($m->paid_count ?? 0);
    $statUnpaidCount = (int)($m->unpaid_count ?? 0);
    $totPurchaseAmount = (float)($m->total_purchase_amount ?? 0);
    $paidPurchaseAmount = (float)($m->paid_purchase_amount ?? 0);
    $pendingPurchaseAmount = max(0, $totPurchaseAmount - $paidPurchaseAmount);

    $includeItems = !empty($input['include_items']) || !empty($_GET['include_items']);

    $list = [];
    if (!empty($purchases)) {
        $itemsByPurchase = [];
        if ($includeItems) {
            $purIds = array_map(function ($item) {
                return (int)$item->id;
            }, $purchases);
            if (!empty($purIds)) {
                $purIdsStr = implode(',', $purIds);
                $itemsRows = $ai_db->aiGetQueryObj("
                    SELECT pi.*, p.sku, p.stock AS current_stock
                    FROM tbl_purchase_items pi
                    LEFT JOIN tbl_product p ON pi.product_id = p.id
                    WHERE pi.purchase_id IN ({$purIdsStr})
                    ORDER BY pi.id ASC
                ");
                if (!empty($itemsRows)) {
                    foreach ($itemsRows as $iRow) {
                        $pid = (int)$iRow->purchase_id;
                        if (!isset($itemsByPurchase[$pid])) {
                            $itemsByPurchase[$pid] = [];
                        }
                        $itemsByPurchase[$pid][] = [
                            'id'              => (int)$iRow->id,
                            'product_id'      => (int)$iRow->product_id,
                            'description'     => $iRow->description ?? '',
                            'sku'             => $iRow->sku ?? '',
                            'hsn_code'        => $iRow->hsn_code ?? '',
                            'rate'            => (float)$iRow->rate,
                            'rate_formatted'  => '₹' . number_format((float)$iRow->rate, 2),
                            'gst_percent'     => (float)$iRow->gst_percent,
                            'discount_type'   => $iRow->discount_type ?? 'percentage',
                            'discount_value'  => (float)$iRow->discount_value,
                            'discount_amount' => (float)$iRow->discount_amount,
                            'qty'             => (float)$iRow->qty,
                            'net_amount'      => (float)$iRow->net_amount,
                            'tax_amount'      => (float)$iRow->tax_amount,
                            'total_amount'    => (float)$iRow->total_amount,
                            'total_formatted' => '₹' . number_format((float)$iRow->total_amount, 2)
                        ];
                    }
                }
            }
        }

        // Fetch last payment mode for each purchase (most recent payment)
        $allPurIds = array_map(function ($item) {
            return (int)$item->id;
        }, $purchases);
        $lastPaymentModeByPur = [];
        if (!empty($allPurIds)) {
            $allPurIdsStr = implode(',', $allPurIds);
            $lastPmPurRows = $ai_db->aiGetQueryObj("
                SELECT pp1.purchase_id, pp1.payment_mode, pp1.payment_date
                FROM tbl_purchase_payments pp1
                INNER JOIN (
                    SELECT purchase_id, MAX(id) AS max_id
                    FROM tbl_purchase_payments
                    WHERE purchase_id IN ({$allPurIdsStr})
                    GROUP BY purchase_id
                ) pp2 ON pp1.purchase_id = pp2.purchase_id AND pp1.id = pp2.max_id
            ");
            if (!empty($lastPmPurRows)) {
                foreach ($lastPmPurRows as $pmRow) {
                    $lastPaymentModeByPur[(int)$pmRow->purchase_id] = [
                        'raw'  => $pmRow->payment_mode,
                        'date' => $pmRow->payment_date
                    ];
                }
            }
        }

        foreach ($purchases as $row) {
            $pid = (int)$row->id;
            $grandTotal = (float)$row->grand_total;
            $paidAmt = (float)($row->paid_amount ?? 0);
            $pendingAmt = max(0, $grandTotal - $paidAmt);
            $totalTaxable = (float)$row->total_amount;
            $taxAmount = (float)$row->tax_amount;
            $cgst = (float)$row->cgst_amount;
            $sgst = (float)$row->sgst_amount;
            $igst = (float)$row->igst_amount;
            $payStatus = $row->payment_status ?? 'Pending';
            if ($grandTotal > 0 && $paidAmt >= $grandTotal) {
                $payStatus = 'Paid';
            } elseif ($paidAmt > 0) {
                $payStatus = 'Partially Paid';
            } else {
                $payStatus = 'Pending';
            }
            $isPaid = ($payStatus === 'Paid');

            // Resolve last payment mode for this purchase
            $lastPmRawP  = $lastPaymentModeByPur[$pid]['raw'] ?? '';
            $lastPmDateP = $lastPaymentModeByPur[$pid]['date'] ?? '';
            $lastPmNameP = !empty($lastPmRawP) && function_exists('getPaymentModeName') ? getPaymentModeName($lastPmRawP) : ($lastPmRawP ?: 'Cash');
            $lastPmIdP   = !empty($lastPmRawP) && function_exists('getPaymentModeId')   ? getPaymentModeId($lastPmRawP)   : 1;

            // Build human-readable label e.g. "Paid Today Via Cash"
            $todayStr = date('Y-m-d');
            $pmDateLabelP = '';
            if (!empty($lastPmDateP)) {
                $pmDateLabelP = (substr($lastPmDateP, 0, 10) === $todayStr) ? 'Today' : date('d M Y', strtotime($lastPmDateP));
            }
            if ($paidAmt > 0 && !empty($lastPmNameP)) {
                $lastPmLabelP = 'Paid' . ($pmDateLabelP ? ' ' . $pmDateLabelP : '') . ' Via ' . $lastPmNameP;
            } else {
                $lastPmLabelP = '';
            }

            $printUrl = rtrim(ADMIN_URL, '/') . '/purchase-print.php?id=' . $pid;

            $cleanPurSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', $row->purchase_no ?? $pid);
            $computedPdfRel = 'uploads/purchase/purchase_' . str_pad($pid, 2, '0', STR_PAD_LEFT) . '_' . $cleanPurSlug . '.pdf';
            $pdfRel = !empty($row->pdf_url) ? $row->pdf_url : $computedPdfRel;
            $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($pdfRel, '/');

            $itemData = [
                'id'                      => $pid,
                'purchase_no'             => $row->purchase_no ?? '',
                'template_id'             => (int)($company['invoice_template_id'] ?? 1),
                'company_id'              => (int)$row->company_id,
                'company_name'            => $row->company_name ?? ($company['company_name'] ?? ''),
                'party_id'                => (int)$row->party_id,
                'party_name'              => $row->party_name ?? '',
                'party_mobile'            => $row->party_mobile ?? '',
                'party_email'             => $row->party_email ?? '',
                'gst_no'                  => $row->gst_no ?? '',
                'address'                 => $row->address ?? '',
                'state_id'                => (int)($row->state_id ?? 0),
                'state_name'              => $row->state_name ?? '',
                'city_id'                 => (int)($row->city_id ?? 0),
                'city_name'               => $row->city_name ?? '',
                'purchase_date'           => $row->purchase_date ?? '',
                'purchase_date_formatted' => !empty($row->purchase_date) ? date('d-m-Y', strtotime($row->purchase_date)) : '',
                'due_date'                => $row->due_date ?? null,
                'due_date_formatted'      => !empty($row->due_date) ? date('d-m-Y', strtotime($row->due_date)) : '',
                'taxable_amount'          => round($totalTaxable),
                'taxable_formatted'       => formatCurrency(round($totalTaxable)),
                'cgst_amount'             => round($cgst),
                'sgst_amount'             => round($sgst),
                'igst_amount'             => round($igst),
                'tax_amount'              => round($taxAmount),
                'tax_amount_formatted'    => formatCurrency(round($taxAmount)),
                'grand_total'             => round($grandTotal),
                'grand_total_formatted'   => formatCurrency(round($grandTotal)),
                'paid_amount'             => round($paidAmt),
                'paid_amount_formatted'   => formatCurrency(round($paidAmt)),
                'pending_amount'          => round($pendingAmt),
                'pending_amount_formatted' => formatCurrency(round($pendingAmt)),
                'payment_status'              => $payStatus,
                'last_payment_mode_label'     => $lastPmLabelP,
                'status'                  => $row->status ?? 'active',
                'is_overdue'              => ($payStatus !== 'Paid' && !empty($row->due_date) && $row->due_date < $todayDate),
                'is_locked'               => $isPaid,
                'pdf_url'                 => $fullPdfUrl,
                'created_at'              => $row->created_at ?? ''
            ];

            if ($includeItems) {
                $itemData['items'] = $itemsByPurchase[$pid] ?? [];
            }

            $list[] = $itemData;
        }
    }

    apiResponse(200, 'Purchase list retrieved successfully.', [
        'company_id'                     => $cId,
        'company_name'                   => $company['company_name'] ?? '',
        'total'                          => count($list),
        'pagination'                     => buildApiPaginationData($page, $limit, $totalFilteredRecords),
        'total_purchases'                => $statTotalCount,
        'paid_purchases'                 => $statPaidCount,
        'unpaid_purchases'               => $statUnpaidCount,
        'total_purchase_amount'          => round($totPurchaseAmount),
        'total_purchase_amount_formatted' => formatCurrency(round($totPurchaseAmount)),
        'paid_purchase_amount'           => round($paidPurchaseAmount),
        'paid_purchase_amount_formatted' => formatCurrency(round($paidPurchaseAmount)),
        'pending_purchase_amount'        => round($pendingPurchaseAmount),
        'pending_purchase_amount_formatted' => formatCurrency(round($pendingPurchaseAmount)),
        'purchases'                      => $list
    ]);
}

if ($action === 'purchase-payment-details') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $companyId = (int)$company['id'];
    $purchaseId = (int)($input['purchase_id'] ?? ($_GET['purchase_id'] ?? 0));

    if ($purchaseId <= 0) {
        apiResponse(400, 'Purchase ID is required.');
    }

    $purchaseRows = $ai_db->aiGetQueryObj("
        SELECT id, purchase_no, party_name, grand_total, paid_amount, payment_status
        FROM tbl_purchase
        WHERE id = {$purchaseId} AND company_id = {$companyId}
        LIMIT 1
    ");
    if (empty($purchaseRows)) {
        apiResponse(404, 'Purchase bill not found.');
    }

    $purchase = $purchaseRows[0];
    $paymentStatus = trim((string)($purchase->payment_status ?? 'Pending'));
    if (strcasecmp($paymentStatus, 'Paid') === 0) {
        apiResponse(404, 'Purchase payment details are no longer available because this bill is paid.');
    }

    $grandTotal = (float)($purchase->grand_total ?? 0);
    $paidAmount = (float)($purchase->paid_amount ?? 0);
    $dueAmount = max(0, $grandTotal - $paidAmount);

    apiResponse(200, 'Purchase payment details retrieved successfully.', [
        'id'                    => (int)$purchase->id,
        'purchase_no'           => $purchase->purchase_no ?? '',
        'party_name'             => $purchase->party_name ?? '',
        'grand_total'           => $grandTotal,
        'grand_total_formatted' => '₹' . number_format($grandTotal, 2),
        'paid_amount'           => $paidAmount,
        'paid_amount_formatted' => '₹' . number_format($paidAmount, 2),
        'due_amount'            => $dueAmount,
        'due_amount_formatted'  => '₹' . number_format($dueAmount, 2),
        'payment_status'        => $paymentStatus
    ]);
}

if ($action === 'purchase-payment-history') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $companyId = (int)$company['id'];
    $purchaseId = (int)($input['purchase_id'] ?? ($_GET['purchase_id'] ?? 0));

    if ($purchaseId <= 0) {
        apiResponse(400, 'Purchase ID is required.');
    }

    $purchaseRows = $ai_db->aiGetQueryObj("
        SELECT id, purchase_no, party_name, grand_total, paid_amount, payment_status
        FROM tbl_purchase
        WHERE id = {$purchaseId} AND company_id = {$companyId}
        LIMIT 1
    ");
    if (empty($purchaseRows)) {
        apiResponse(404, 'Purchase bill not found.');
    }

    $purchase = $purchaseRows[0];
    $paymentRows = $ai_db->aiGetQueryObj("
        SELECT id, amount, payment_date, payment_mode, reference_no, notes
        FROM tbl_purchase_payments
        WHERE purchase_id = {$purchaseId} AND company_id = {$companyId}
        ORDER BY payment_date DESC, id DESC
    ");

    $payments = [];
    $historyPaidAmount = 0.0;
    if (!empty($paymentRows)) {
        foreach ($paymentRows as $index => $payment) {
            $amount = (float)($payment->amount ?? 0);
            $historyPaidAmount += $amount;
            $paymentDate = $payment->payment_date ?? '';
            $mode = $payment->payment_mode ?? '';

            $payments[] = [
                'number'                 => $index + 1,
                'payment_id'             => (int)$payment->id,
                'payment_date'           => $paymentDate,
                'payment_date_formatted' => !empty($paymentDate) ? date('d/m/Y', strtotime($paymentDate)) : '',
                'amount'                 => $amount,
                'amount_formatted'       => '₹' . number_format($amount, 2),
                'payment_mode_id'        => (int)(function_exists('getPaymentModeId') ? getPaymentModeId($mode) : $mode),
                'payment_mode'           => function_exists('getPaymentModeName') ? getPaymentModeName($mode) : $mode,
                'reference_no'           => $payment->reference_no ?? '',
                'notes'                  => $payment->notes ?? ''
            ];
        }
    }

    $grandTotal = (float)($purchase->grand_total ?? 0);
    $paidAmount = max((float)($purchase->paid_amount ?? 0), $historyPaidAmount);
    $remainingDue = max(0, $grandTotal - $paidAmount);

    apiResponse(200, 'Purchase payment history retrieved successfully.', [
        'purchase_id'              => (int)$purchase->id,
        'purchase_no'              => $purchase->purchase_no ?? '',
        'party_name'               => $purchase->party_name ?? '',
        'grand_total'              => $grandTotal,
        'grand_total_formatted'    => '₹' . number_format($grandTotal, 2),
        'paid_amount'              => $paidAmount,
        'paid_amount_formatted'    => '₹' . number_format($paidAmount, 2),
        'remaining_due'            => $remainingDue,
        'remaining_due_formatted'  => '₹' . number_format($remainingDue, 2),
        'payment_status'           => $purchase->payment_status ?? 'Pending',
        'total_payments'           => count($payments),
        'payments'                 => $payments
    ]);
}

if ($action === 'purchase-payment') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $companyId = (int)$company['id'];
    $purchaseId = (int)($input['purchase_id'] ?? 0);
    $amountInput = $input['amount'] ?? null;
    $paymentDateInput = $input['payment_date'] ?? '';
    $paymentModeInput = $input['payment_mode'] ?? 1;
    $referenceNoInput = $input['reference_no'] ?? '';
    $notesInput = $input['notes'] ?? '';

    if ($purchaseId <= 0) {
        apiResponse(400, 'Purchase ID is required.');
    }
    if (!is_numeric($amountInput) || !is_finite((float)$amountInput) || (float)$amountInput <= 0) {
        apiResponse(400, 'Please enter a valid payment amount greater than 0.');
    }
    if (!is_scalar($paymentDateInput) || !is_scalar($paymentModeInput) || !is_scalar($referenceNoInput) || !is_scalar($notesInput)) {
        apiResponse(400, 'Payment details must be valid scalar values.');
    }

    $paymentDate = trim((string)$paymentDateInput);
    $referenceNo = trim((string)$referenceNoInput);
    $notes = trim((string)$notesInput);
    $paymentAmount = round((float)$amountInput, 2);
    if ($paymentAmount <= 0) {
        apiResponse(400, 'Please enter a valid payment amount greater than 0.');
    }

    $paymentDateObject = DateTime::createFromFormat('!Y-m-d', $paymentDate);
    $dateErrors = DateTime::getLastErrors();
    if (!$paymentDateObject || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) || $paymentDateObject->format('Y-m-d') !== $paymentDate) {
        apiResponse(400, 'Please provide a valid payment_date in YYYY-MM-DD format.');
    }

    $paymentModes = function_exists('getPaymentModes') ? getPaymentModes() : [1 => 'Cash', 2 => 'Bank', 3 => 'UPI', 4 => 'Cheque', 5 => 'Other'];
    if (is_numeric($paymentModeInput)) {
        $paymentModeId = (int)$paymentModeInput;
    } else {
        $paymentModeId = 0;
        foreach ($paymentModes as $modeId => $modeName) {
            if (strcasecmp(trim((string)$paymentModeInput), (string)$modeName) === 0) {
                $paymentModeId = (int)$modeId;
                break;
            }
        }
    }
    if (!isset($paymentModes[$paymentModeId])) {
        apiResponse(400, 'Please provide a valid payment_mode.');
    }

    if (!mysqli_begin_transaction($ai_conn)) {
        apiResponse(500, 'Could not start payment transaction.');
    }

    $purchaseRows = $ai_db->aiGetQueryObj("
        SELECT id, party_id, company_id, purchase_no, party_name, status, grand_total, paid_amount, payment_status
        FROM tbl_purchase
        WHERE id = {$purchaseId} AND company_id = {$companyId}
        LIMIT 1
        FOR UPDATE
    ");
    if (empty($purchaseRows)) {
        mysqli_rollback($ai_conn);
        apiResponse(404, 'Purchase bill not found.');
    }

    $purchase = $purchaseRows[0];
    if (strtolower(trim((string)($purchase->status ?? ''))) !== 'active') {
        mysqli_rollback($ai_conn);
        apiResponse(400, 'Cannot record payment for a deactive purchase bill.');
    }

    $partyId = (int)($purchase->party_id ?? 0);
    $grandTotal = (float)($purchase->grand_total ?? 0);
    if (strcasecmp(trim((string)($purchase->payment_status ?? '')), 'Paid') === 0) {
        mysqli_rollback($ai_conn);
        apiResponse(400, 'This purchase bill is already paid. No further payments can be recorded.');
    }

    $ledgerPaidRows = $ai_db->aiGetQueryObj("
        SELECT COALESCE(SUM(amount), 0) AS total_paid
        FROM tbl_purchase_payments
        WHERE purchase_id = {$purchaseId} AND company_id = {$companyId}
    ");
    if (empty($ledgerPaidRows)) {
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Could not verify the current purchase payment total.');
    }

    $currentPaid = max((float)($purchase->paid_amount ?? 0), (float)$ledgerPaidRows[0]->total_paid);
    $safeReferenceNo = mysqli_real_escape_string($ai_conn, $referenceNo);
    $safeNotes = mysqli_real_escape_string($ai_conn, $notes);
    $paymentAmountSql = number_format($paymentAmount, 2, '.', '');
    $paymentDateSql = mysqli_real_escape_string($ai_conn, $paymentDate);

    $insertResult = mysqli_query($ai_conn, "
        INSERT INTO tbl_purchase_payments
            (purchase_id, party_id, company_id, amount, payment_date, payment_mode, reference_no, notes)
        VALUES
            ({$purchaseId}, {$partyId}, {$companyId}, '{$paymentAmountSql}', '{$paymentDateSql}', {$paymentModeId}, '{$safeReferenceNo}', '{$safeNotes}')
    ");
    if (!$insertResult) {
        $dbError = mysqli_error($ai_conn);
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Failed to record purchase payment: ' . $dbError);
    }

    $paymentId = (int)mysqli_insert_id($ai_conn);
    $newPaidAmount = round($currentPaid + $paymentAmount, 2);
    $paymentStatus = ($grandTotal > 0 && $newPaidAmount >= $grandTotal)
        ? 'Paid'
        : ($newPaidAmount > 0 ? 'Partially Paid' : 'Pending');
    $newPaidAmountSql = number_format($newPaidAmount, 2, '.', '');
    $safePaymentStatus = mysqli_real_escape_string($ai_conn, $paymentStatus);
    $updateResult = mysqli_query($ai_conn, "
        UPDATE tbl_purchase
        SET paid_amount = '{$newPaidAmountSql}', payment_status = '{$safePaymentStatus}'
        WHERE id = {$purchaseId} AND company_id = {$companyId}
    ");
    if (!$updateResult) {
        $dbError = mysqli_error($ai_conn);
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Payment was not saved because the purchase bill could not be updated: ' . $dbError);
    }

    if (!mysqli_commit($ai_conn)) {
        mysqli_rollback($ai_conn);
        apiResponse(500, 'Could not finalize the purchase payment transaction.');
    }

    if ($partyId > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($partyId);
    }

    $dueAmount = max(0, $grandTotal - $newPaidAmount);
    apiResponse(200, 'Purchase payment recorded successfully.', [
        'payment_id'               => $paymentId,
        'purchase_id'              => $purchaseId,
        'purchase_no'              => $purchase->purchase_no ?? '',
        'party_name'               => $purchase->party_name ?? '',
        'payment_amount'           => $paymentAmount,
        'payment_amount_formatted' => '₹' . number_format($paymentAmount, 2),
        'paid_amount'              => $newPaidAmount,
        'paid_amount_formatted'    => '₹' . number_format($newPaidAmount, 2),
        'due_amount'               => $dueAmount,
        'due_amount_formatted'     => '₹' . number_format($dueAmount, 2),
        'payment_status'           => $paymentStatus
    ]);
}

if ($action === 'purchase-add') {
    if ($method !== 'POST') {
        apiResponse(405, 'Only POST method is allowed.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $company_has_gst = (int)($company['gst_applicable'] ?? 0) === 1;

    $party_id = (int)($input['party_id'] ?? 0);
    $party_name = trim($input['party_name'] ?? '');
    $gst_no = $company_has_gst ? trim($input['gst_no'] ?? '') : '';
    $address = trim($input['address'] ?? '');
    $state_id = (int)($input['state_id'] ?? 0);
    $city_id = (int)($input['city_id'] ?? 0);
    if ($party_id > 0) {
        $pRow = $ai_db->aiGetQueryObj("SELECT party_name, gst_no, address, state_id, city_id FROM tbl_party WHERE id={$party_id} AND company_id={$company_id} LIMIT 1");
        if (!empty($pRow)) {
            if (empty($party_name)) $party_name = $pRow[0]->party_name ?? '';
            if ($company_has_gst && empty($gst_no)) $gst_no = $pRow[0]->gst_no ?? '';
            if (empty($address)) $address = $pRow[0]->address ?? '';
            if ($state_id <= 0) $state_id = (int)($pRow[0]->state_id ?? 0);
            if ($city_id <= 0) $city_id = (int)($pRow[0]->city_id ?? 0);
        }
    }

    if (empty($party_id) && empty($party_name)) {
        apiResponse(400, 'Party Name is required.');
    }

    if ($company_has_gst && !empty($gst_no) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    $purchase_no = trim($input['purchase_no'] ?? '');
    if (empty($purchase_no)) {
        $purchase_no = generateCompanyPurchaseNo($ai_db, $company_id);
    } else {
        $safePurNo = mysqli_real_escape_string($ai_conn, $purchase_no);
        $checkDup = $ai_db->aiGetQueryObj("SELECT id FROM tbl_purchase WHERE purchase_no='{$safePurNo}' AND company_id={$company_id} LIMIT 1");
        if (!empty($checkDup)) {
            apiResponse(400, "Purchase Bill Number '{$purchase_no}' already exists for this company.");
        }
    }

    $purchase_date = !empty($input['purchase_date']) ? date('Y-m-d', strtotime($input['purchase_date'])) : date('Y-m-d');
    $due_date = !empty($input['due_date']) ? date('Y-m-d', strtotime($input['due_date'])) : $purchase_date;
    if ($due_date < $purchase_date) {
        apiResponse(400, 'Due date cannot be earlier than Purchase date.');
    }

    $reqPaymentStatus = isset($input['payment_status']) ? trim((string)$input['payment_status']) : 'Pending';
    $payment_status = ($reqPaymentStatus === 'Paid') ? 'Paid' : 'Pending';
    $rawStatus = isset($input['status']) && $input['status'] !== null ? strtolower(trim((string)$input['status'])) : 'active';
    $status = in_array($rawStatus, ['active', 'deactive'], true) ? $rawStatus : 'active';

    $isGujarat = false;
    if ($state_id > 0) {
        $stObj = $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id={$state_id} LIMIT 1");
        if (!empty($stObj)) {
            $isGujarat = (stripos($stObj[0]->state_name, 'Gujarat') !== false);
        }
    }

    $rawItems = $input['items'] ?? [];
    if (!is_array($rawItems) || empty($rawItems)) {
        apiResponse(400, 'Purchase bill must contain at least one item.');
    }

    $processedItems = [];
    $totalTaxable = 0.00;
    $totalTax = 0.00;

    foreach ($rawItems as $idx => $it) {
        $prodId = (int)($it['product_id'] ?? ($it['id'] ?? 0));
        $desc = trim($it['description'] ?? ($it['product_name'] ?? ''));
        $hsn = trim($it['hsn_code'] ?? ($it['hsn'] ?? ''));

        if ($prodId <= 0 && !empty($desc)) {
            $escDesc = mysqli_real_escape_string($ai_conn, $desc);
            $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, purchase_price, gst_rate, status FROM tbl_product WHERE LOWER(TRIM(product_name)) = LOWER(TRIM('{$escDesc}')) AND company_id={$company_id} LIMIT 1");
            if (!empty($pFind)) {
                $prodId = (int)$pFind[0]->id;
            }
        }

        if ($prodId <= 0) {
            $nameHint = !empty($desc) ? " for '{$desc}'" : "";
            apiResponse(400, "Item{$nameHint} (index {$idx}) must have a valid product_id.");
        }

        $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, purchase_price, gst_rate, status FROM tbl_product WHERE id={$prodId} AND company_id={$company_id} LIMIT 1");
        if (empty($pFind)) {
            $nameText = !empty($desc) ? " '{$desc}'" : "";
            apiResponse(404, "Product{$nameText} with ID {$prodId} (index {$idx}) does not exist for your company.");
        }
        if (strtolower($pFind[0]->status ?? '') !== 'active') {
            apiResponse(400, "Product '{$pFind[0]->product_name}' (ID {$prodId}) is deactivated. Only active products can be added to a purchase bill.");
        }

        if (empty($desc)) $desc = $pFind[0]->product_name ?? '';
        if (empty($hsn))  $hsn  = $pFind[0]->hsn_code ?? '';

        $rate = floatval($it['rate'] ?? ($it['price'] ?? ($pFind[0]->purchase_price ?? 0)));
        $qty = floatval($it['qty'] ?? ($it['quantity'] ?? 1));
        if ($qty <= 0) $qty = 1;

        $prodGstRate = floatval($pFind[0]->gst_rate ?? 18);
        $gstPct = $company_has_gst ? (isset($it['gst_percent']) ? floatval($it['gst_percent']) : (isset($it['gst_pct']) ? floatval($it['gst_pct']) : $prodGstRate)) : 0.00;

        $discType = in_array(strtolower(trim($it['discount_type'] ?? '')), ['fixed', 'percentage'], true) ? strtolower(trim($it['discount_type'])) : 'percentage';
        $discVal = floatval($it['discount_value'] ?? ($it['discount_val'] ?? 0));

        $baseAmt = $rate * $qty;
        $discAmt = 0.00;
        if ($discType === 'percentage') {
            $discAmt = ($baseAmt * $discVal) / 100.00;
        } else {
            $discAmt = min($baseAmt, $discVal);
        }
        if ($discAmt > $baseAmt) $discAmt = $baseAmt;

        $netAmt = $baseAmt - $discAmt;
        $itemTax = $company_has_gst ? (($netAmt * $gstPct) / 100.00) : 0.00;
        $itemTotal = $netAmt + $itemTax;

        $totalTaxable += $netAmt;
        $totalTax += $itemTax;

        $processedItems[] = [
            'product_id'      => $prodId,
            'description'     => $desc,
            'hsn_code'        => $hsn,
            'rate'            => $rate,
            'gst_percent'     => $gstPct,
            'discount_type'   => $discType,
            'discount_value'  => $discVal,
            'discount_amount' => $discAmt,
            'qty'             => $qty,
            'net_amount'      => $netAmt,
            'tax_amount'      => $itemTax,
            'total_amount'    => $itemTotal
        ];
    }

    $cgst_amount = 0.00;
    $sgst_amount = 0.00;
    $igst_amount = 0.00;

    if ($company_has_gst) {
        if ($isGujarat) {
            $cgst_amount = $totalTax / 2.00;
            $sgst_amount = $totalTax / 2.00;
            $igst_amount = 0.00;
        } else {
            $cgst_amount = 0.00;
            $sgst_amount = 0.00;
            $igst_amount = $totalTax;
        }
    }

    $grand_total = round($totalTaxable + $totalTax);
    $paid_amount = ($payment_status === 'Paid') ? $grand_total : 0.00;

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $safeGstNo = mysqli_real_escape_string($ai_conn, $gst_no);
    $safePurNo = mysqli_real_escape_string($ai_conn, $purchase_no);
    $safeAddress = mysqli_real_escape_string($ai_conn, $address);
    $dueSql = $due_date ? "'{$due_date}'" : "NULL";
    $reqTemplateId = (int)($company['invoice_template_id'] ?? 1);

    $cleanPurNo = preg_replace('/[^a-zA-Z0-9_]/', '_', $purchase_no);
    $computed_pdf_url = 'uploads/purchase/purchase_' . $cleanPurNo . '.pdf';

    $insertPurchaseQry = "INSERT INTO tbl_purchase SET
        company_id = {$company_id},
        party_id = {$party_id},
        party_name = '{$safePartyName}',
        gst_no = '{$safeGstNo}',
        purchase_no = '{$safePurNo}',
        address = '{$safeAddress}',
        state_id = {$state_id},
        city_id = {$city_id},
        purchase_date = '{$purchase_date}',
        due_date = {$dueSql},
        total_amount = {$totalTaxable},
        cgst_amount = {$cgst_amount},
        sgst_amount = {$sgst_amount},
        igst_amount = {$igst_amount},
        tax_amount = {$totalTax},
        grand_total = {$grand_total},
        paid_amount = {$paid_amount},
        payment_status = '{$payment_status}',
        pdf_url = '{$computed_pdf_url}',
        status = '{$status}'";

    $res = mysqli_query($ai_conn, $insertPurchaseQry);
    if (!$res) {
        apiResponse(500, 'Failed to create purchase bill: ' . mysqli_error($ai_conn));
    }

    $newPurchaseId = mysqli_insert_id($ai_conn);

    foreach ($processedItems as $pItem) {
        $safeDesc = mysqli_real_escape_string($ai_conn, $pItem['description']);
        $safeHsn = mysqli_real_escape_string($ai_conn, $pItem['hsn_code']);
        $itemQry = "INSERT INTO tbl_purchase_items SET
            purchase_id = {$newPurchaseId},
            product_id = {$pItem['product_id']},
            description = '{$safeDesc}',
            hsn_code = '{$safeHsn}',
            rate = {$pItem['rate']},
            gst_percent = {$pItem['gst_percent']},
            discount_type = '{$pItem['discount_type']}',
            discount_value = {$pItem['discount_value']},
            discount_amount = {$pItem['discount_amount']},
            qty = {$pItem['qty']},
            net_amount = {$pItem['net_amount']},
            tax_amount = {$pItem['tax_amount']},
            total_amount = {$pItem['total_amount']}";
        mysqli_query($ai_conn, $itemQry);

        // Increase product stock upon purchase (+)
        if ($pItem['product_id'] > 0 && function_exists('addProductStock')) {
            addProductStock($pItem['product_id'], $pItem['qty']);
        }
    }

    if ($party_id > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($party_id);
    }

    // Auto generate physical PDF file on server
    require_once __DIR__ . '/../includes/server-pdf-generator.php';
    $pdfSaved = generateDocumentPdfServerSide($newPurchaseId, 'purchase');
    $formattedPurId = str_pad($newPurchaseId, 2, '0', STR_PAD_LEFT);
    $actualRelPath = !empty($pdfSaved) ? $pdfSaved : ('uploads/purchase/purchase_' . $formattedPurId . '_' . $cleanPurNo . '.pdf');
    mysqli_query($ai_conn, "UPDATE tbl_purchase SET pdf_url='{$actualRelPath}' WHERE id={$newPurchaseId}");

    $diskPdfPath = __DIR__ . '/../' . ltrim($actualRelPath, '/');
    if ($pdfSaved || (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500)) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($actualRelPath, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=purchase&id=' . $newPurchaseId;
    }

    apiResponse(200, 'Purchase bill created successfully.', [
        'id'                      => $newPurchaseId,
        'purchase_no'             => $purchase_no,
        'template_id'             => $reqTemplateId,
        'company_id'              => $company_id,
        'party_id'                => $party_id,
        'party_name'              => $party_name,
        'gst_no'                  => $gst_no,
        'purchase_date'           => $purchase_date,
        'purchase_date_formatted' => date('d-m-Y', strtotime($purchase_date)),
        'due_date'                => $due_date,
        'due_date_formatted'      => date('d-m-Y', strtotime($due_date)),
        'taxable_amount'          => round($totalTaxable, 2),
        'taxable_formatted'       => '₹' . number_format($totalTaxable, 2),
        'cgst_amount'             => round($cgst_amount, 2),
        'sgst_amount'             => round($sgst_amount, 2),
        'igst_amount'             => round($igst_amount, 2),
        'tax_amount'              => round($totalTax, 2),
        'tax_amount_formatted'    => '₹' . number_format($totalTax, 2),
        'grand_total'             => round($grand_total, 2),
        'grand_total_formatted'   => '₹' . number_format($grand_total, 2),
        'paid_amount'             => round($paid_amount, 2),
        'paid_amount_formatted'   => '₹' . number_format($paid_amount, 2),
        'payment_status'          => $payment_status,
        'status'                  => $status,
        'items_count'             => count($processedItems),
        'pdf_url'                 => $fullPdfUrl
    ]);
}

if ($action === 'purchase-edit') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $purchaseId = (int)($input['id'] ?? ($input['purchase_id'] ?? ($_GET['id'] ?? ($_GET['purchase_id'] ?? 0))));

    if ($purchaseId <= 0) {
        apiResponse(400, 'Purchase ID is required.');
    }

    $purchaseQry = "SELECT q.*, c.company_name, p.mobile_no AS party_mobile, p.email AS party_email,
                           s.state_name, ct.city_name
                    FROM tbl_purchase q
                    LEFT JOIN tbl_company c ON q.company_id = c.id
                    LEFT JOIN tbl_party p ON q.party_id = p.id
                    LEFT JOIN tbl_state s ON q.state_id = s.id
                    LEFT JOIN tbl_city ct ON q.city_id = ct.id
                    WHERE q.id = {$purchaseId} AND q.company_id = {$company_id}
                    LIMIT 1";
    $res = $ai_db->aiGetQueryObj($purchaseQry);

    if (empty($res)) {
        apiResponse(404, 'Purchase bill not found.');
    }

    $q = $res[0];
    $todayDate = date('Y-m-d');
    $grandTotal = (float)$q->grand_total;
    $paidAmt = (float)($q->paid_amount ?? 0);
    $pendingAmt = max(0, $grandTotal - $paidAmt);
    $totalTaxable = (float)$q->total_amount;
    $taxAmount = (float)$q->tax_amount;
    $cgst = (float)$q->cgst_amount;
    $sgst = (float)$q->sgst_amount;
    $igst = (float)$q->igst_amount;
    $payStatus = $q->payment_status ?? 'Pending';
    if ($grandTotal > 0 && $paidAmt >= $grandTotal) {
        $payStatus = 'Paid';
    } elseif ($paidAmt > 0) {
        $payStatus = 'Partially Paid';
    } else {
        $payStatus = 'Pending';
    }
    $isPaid = ($payStatus === 'Paid');

    $cleanPurSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', $q->purchase_no ?? $purchaseId);
    $computedPdfRel = 'uploads/purchase/purchase_' . str_pad($purchaseId, 2, '0', STR_PAD_LEFT) . '_' . $cleanPurSlug . '.pdf';
    $pdfRel = !empty($q->pdf_url) ? $q->pdf_url : $computedPdfRel;
    $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($pdfRel, '/');

    // Fetch items with product information
    $itemsRows = $ai_db->aiGetQueryObj("
        SELECT pi.*, p.sku, p.stock AS current_stock, p.min_stock_alert, p.track_stock
        FROM tbl_purchase_items pi
        LEFT JOIN tbl_product p ON pi.product_id = p.id
        WHERE pi.purchase_id = {$purchaseId}
        ORDER BY pi.id ASC
    ");

    $itemsList = [];
    if (!empty($itemsRows)) {
        foreach ($itemsRows as $iRow) {
            $itemQty = (float)$iRow->qty;
            $itemsList[] = [
                'id'              => (int)$iRow->id,
                'product_id'      => (int)$iRow->product_id,
                'description'     => $iRow->description ?? '',
                'sku'             => $iRow->sku ?? '',
                'hsn_code'        => $iRow->hsn_code ?? '',
                'rate'            => (float)$iRow->rate,
                'rate_formatted'  => '₹' . number_format((float)$iRow->rate, 2),
                'gst_percent'     => (float)$iRow->gst_percent,
                'discount_type'   => $iRow->discount_type ?? 'percentage',
                'discount_value'  => (float)$iRow->discount_value,
                'discount_amount' => (float)$iRow->discount_amount,
                'qty'             => $itemQty,
                'net_amount'      => (float)$iRow->net_amount,
                'tax_amount'      => (float)$iRow->tax_amount,
                'total_amount'    => (float)$iRow->total_amount,
                'total_formatted' => '₹' . number_format((float)$iRow->total_amount, 2),
                'current_stock'   => (float)($iRow->current_stock ?? 0),
                'track_stock'     => (int)($iRow->track_stock ?? 1) === 1
            ];
        }
    }

    // Payment history
    $paymentRows = $ai_db->aiGetQueryObj("SELECT * FROM tbl_purchase_payments WHERE purchase_id = {$purchaseId} ORDER BY payment_date DESC, id DESC");
    $paymentsList = [];
    if (!empty($paymentRows)) {
        foreach ($paymentRows as $pRow) {
            $paymentsList[] = [
                'id'              => (int)$pRow->id,
                'amount'          => (float)$pRow->amount,
                'payment_date'    => $pRow->payment_date,
                'payment_mode_id' => (int)(function_exists('getPaymentModeId') ? getPaymentModeId($pRow->payment_mode) : $pRow->payment_mode),
                'payment_mode'    => function_exists('getPaymentModeName') ? getPaymentModeName($pRow->payment_mode) : $pRow->payment_mode,
                'reference_no'    => $pRow->reference_no,
                'notes'           => $pRow->notes
            ];
        }
    }

    apiResponse(200, 'Purchase bill retrieved successfully.', [
        'id'                      => $purchaseId,
        'purchase_no'             => $q->purchase_no ?? '',
        'company_id'              => (int)$q->company_id,
        'company_name'            => $q->company_name ?? ($company['company_name'] ?? ''),
        'party_id'                => (int)$q->party_id,
        'party_name'              => $q->party_name ?? '',
        'party_mobile'            => $q->party_mobile ?? '',
        'party_email'             => $q->party_email ?? '',
        'gst_no'                  => $q->gst_no ?? '',
        'address'                 => $q->address ?? '',
        'state_id'                => (int)($q->state_id ?? 0),
        'state_name'              => $q->state_name ?? '',
        'city_id'                 => (int)($q->city_id ?? 0),
        'city_name'               => $q->city_name ?? '',
        'purchase_date'           => $q->purchase_date ?? '',
        'purchase_date_formatted' => !empty($q->purchase_date) ? date('d-m-Y', strtotime($q->purchase_date)) : '',
        'due_date'                => $q->due_date ?? null,
        'due_date_formatted'      => !empty($q->due_date) ? date('d-m-Y', strtotime($q->due_date)) : '',
        'taxable_amount'          => $totalTaxable,
        'taxable_formatted'       => '₹' . number_format($totalTaxable, 2),
        'cgst_amount'             => $cgst,
        'sgst_amount'             => $sgst,
        'igst_amount'             => $igst,
        'tax_amount'              => $taxAmount,
        'tax_amount_formatted'    => '₹' . number_format($taxAmount, 2),
        'grand_total'             => $grandTotal,
        'grand_total_formatted'   => '₹' . number_format($grandTotal, 2),
        'paid_amount'             => $paidAmt,
        'paid_amount_formatted'   => '₹' . number_format($paidAmt, 2),
        'pending_amount'          => $pendingAmt,
        'pending_amount_formatted' => '₹' . number_format($pendingAmt, 2),
        'payment_status'          => $payStatus,
        'status'                  => $q->status ?? 'active',
        'is_overdue'              => ($payStatus !== 'Paid' && !empty($q->due_date) && $q->due_date < $todayDate),
        'is_locked'               => $isPaid,
        'template_id'             => (int)($q->template_id ?? 1),
        'pdf_url'                 => $fullPdfUrl,
        'items'                   => $itemsList,
        'payments'                => $paymentsList
    ]);
}

if ($action === 'purchase-update') {
    if ($method !== 'POST' && $method !== 'PUT') {
        apiResponse(405, 'Method not allowed. Use POST or PUT.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $company_has_gst = (int)($company['gst_applicable'] ?? 0) === 1;

    $purchaseId = (int)($input['id'] ?? ($input['purchase_id'] ?? ($_GET['id'] ?? ($_GET['purchase_id'] ?? 0))));
    if ($purchaseId <= 0) {
        apiResponse(400, 'Purchase ID is required.');
    }

    $currRes = $ai_db->aiGetQueryObj("SELECT * FROM tbl_purchase WHERE id = {$purchaseId} AND company_id = {$company_id} LIMIT 1");
    if (empty($currRes)) {
        apiResponse(404, 'Purchase bill not found.');
    }

    $currPur = $currRes[0];
    $prevPartyId = (int)($currPur->party_id ?? 0);

    $party_id = isset($input['party_id']) ? (int)$input['party_id'] : $prevPartyId;
    $party_name = trim($input['party_name'] ?? ($currPur->party_name ?? ''));
    $gst_no = $company_has_gst ? trim($input['gst_no'] ?? ($currPur->gst_no ?? '')) : '';
    $address = trim($input['address'] ?? ($currPur->address ?? ''));
    $state_id = isset($input['state_id']) ? (int)$input['state_id'] : (int)($currPur->state_id ?? 0);
    $city_id = isset($input['city_id']) ? (int)$input['city_id'] : (int)($currPur->city_id ?? 0);

    if ($party_id > 0 && empty($input['party_name'])) {
        $pRow = $ai_db->aiGetQueryObj("SELECT party_name, gst_no, address, state_id, city_id FROM tbl_party WHERE id={$party_id} AND company_id={$company_id} LIMIT 1");
        if (!empty($pRow)) {
            $party_name = $pRow[0]->party_name;
            if ($company_has_gst && empty($input['gst_no'])) $gst_no = $pRow[0]->gst_no ?? '';
            if (empty($input['address'])) $address = $pRow[0]->address ?? '';
            if ($state_id <= 0) $state_id = (int)($pRow[0]->state_id ?? 0);
            if ($city_id <= 0) $city_id = (int)($pRow[0]->city_id ?? 0);
        }
    }

    if (empty($party_id) && empty($party_name)) {
        apiResponse(400, 'Party Name is required.');
    }

    if ($company_has_gst && !empty($gst_no) && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        apiResponse(400, 'Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5).');
    }

    $purchase_no = trim($input['purchase_no'] ?? ($currPur->purchase_no ?? ''));
    if (empty($purchase_no)) {
        $purchase_no = $currPur->purchase_no;
    } else {
        $safePurNo = mysqli_real_escape_string($ai_conn, $purchase_no);
        $checkDup = $ai_db->aiGetQueryObj("SELECT id FROM tbl_purchase WHERE purchase_no='{$safePurNo}' AND company_id={$company_id} AND id != {$purchaseId} LIMIT 1");
        if (!empty($checkDup)) {
            apiResponse(400, "Purchase Bill Number '{$purchase_no}' is already used by another purchase bill.");
        }
    }

    $purchase_date = !empty($input['purchase_date']) ? date('Y-m-d', strtotime($input['purchase_date'])) : ($currPur->purchase_date ?? date('Y-m-d'));
    $due_date = !empty($input['due_date']) ? date('Y-m-d', strtotime($input['due_date'])) : ($currPur->due_date ?? $purchase_date);
    if ($due_date < $purchase_date) {
        apiResponse(400, 'Due date cannot be earlier than Purchase date.');
    }

    $reqPaymentStatus = isset($input['payment_status']) ? trim((string)$input['payment_status']) : ($currPur->payment_status ?? 'Pending');
    $payment_status = in_array($reqPaymentStatus, ['Pending', 'Partially Paid', 'Paid'], true) ? $reqPaymentStatus : 'Pending';
    $rawStatus = isset($input['status']) && $input['status'] !== null ? strtolower(trim((string)$input['status'])) : ($currPur->status ?? 'active');
    $status = in_array($rawStatus, ['active', 'deactive'], true) ? $rawStatus : 'active';

    $isGujarat = false;
    if ($state_id > 0) {
        $stObj = $ai_db->aiGetQueryObj("SELECT state_name FROM tbl_state WHERE id={$state_id} LIMIT 1");
        if (!empty($stObj)) {
            $isGujarat = (stripos($stObj[0]->state_name, 'Gujarat') !== false);
        }
    }

    $rawItems = $input['items'] ?? null;
    $processedItems = [];
    $totalTaxable = 0.00;
    $totalTax = 0.00;

    if ($rawItems !== null) {
        if (!is_array($rawItems) || empty($rawItems)) {
            apiResponse(400, 'Items must be a non-empty array.');
        }

        foreach ($rawItems as $idx => $it) {
            $prodId = (int)($it['product_id'] ?? ($it['id'] ?? 0));
            $desc = trim($it['description'] ?? ($it['product_name'] ?? ''));
            $hsn = trim($it['hsn_code'] ?? ($it['hsn'] ?? ''));

            if ($prodId <= 0 && !empty($desc)) {
                $escDesc = mysqli_real_escape_string($ai_conn, $desc);
                $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, purchase_price, gst_rate, status FROM tbl_product WHERE LOWER(TRIM(product_name)) = LOWER(TRIM('{$escDesc}')) AND company_id={$company_id} LIMIT 1");
                if (!empty($pFind)) {
                    $prodId = (int)$pFind[0]->id;
                }
            }

            if ($prodId <= 0) {
                $nameHint = !empty($desc) ? " for '{$desc}'" : "";
                apiResponse(400, "Item{$nameHint} (index {$idx}) must have a valid product_id.");
            }

            $pFind = $ai_db->aiGetQueryObj("SELECT id, product_name, hsn_code, purchase_price, gst_rate, status FROM tbl_product WHERE id={$prodId} AND company_id={$company_id} LIMIT 1");
            if (empty($pFind)) {
                $nameText = !empty($desc) ? " '{$desc}'" : "";
                apiResponse(404, "Product{$nameText} with ID {$prodId} (index {$idx}) does not exist for your company.");
            }
            if (strtolower($pFind[0]->status ?? '') !== 'active') {
                apiResponse(400, "Product '{$pFind[0]->product_name}' (ID {$prodId}) is deactivated. Only active products can be added to a purchase bill.");
            }

            if (empty($desc)) $desc = $pFind[0]->product_name ?? '';
            if (empty($hsn))  $hsn  = $pFind[0]->hsn_code ?? '';

            $rate = floatval($it['rate'] ?? ($it['price'] ?? ($pFind[0]->purchase_price ?? 0)));
            $qty = floatval($it['qty'] ?? ($it['quantity'] ?? 1));
            if ($qty <= 0) $qty = 1;

            $prodGstRate = floatval($pFind[0]->gst_rate ?? 18);
            $gstPct = $company_has_gst ? (isset($it['gst_percent']) ? floatval($it['gst_percent']) : (isset($it['gst_pct']) ? floatval($it['gst_pct']) : $prodGstRate)) : 0.00;

            $discType = in_array(strtolower(trim($it['discount_type'] ?? '')), ['fixed', 'percentage'], true) ? strtolower(trim($it['discount_type'])) : 'percentage';
            $discVal = floatval($it['discount_value'] ?? ($it['discount_val'] ?? 0));

            $baseAmt = $rate * $qty;
            $discAmt = 0.00;
            if ($discType === 'percentage') {
                $discAmt = ($baseAmt * $discVal) / 100.00;
            } else {
                $discAmt = min($baseAmt, $discVal);
            }
            if ($discAmt > $baseAmt) $discAmt = $baseAmt;

            $netAmt = $baseAmt - $discAmt;
            $itemTax = $company_has_gst ? (($netAmt * $gstPct) / 100.00) : 0.00;
            $itemTotal = $netAmt + $itemTax;

            $totalTaxable += $netAmt;
            $totalTax += $itemTax;

            $processedItems[] = [
                'product_id'      => $prodId,
                'description'     => $desc,
                'hsn_code'        => $hsn,
                'rate'            => $rate,
                'gst_percent'     => $gstPct,
                'discount_type'   => $discType,
                'discount_value'  => $discVal,
                'discount_amount' => $discAmt,
                'qty'             => $qty,
                'net_amount'      => $netAmt,
                'tax_amount'      => $itemTax,
                'total_amount'    => $itemTotal
            ];
        }

        $cgst_amount = 0.00;
        $sgst_amount = 0.00;
        $igst_amount = 0.00;

        if ($company_has_gst) {
            if ($isGujarat) {
                $cgst_amount = $totalTax / 2.00;
                $sgst_amount = $totalTax / 2.00;
                $igst_amount = 0.00;
            } else {
                $cgst_amount = 0.00;
                $sgst_amount = 0.00;
                $igst_amount = $totalTax;
            }
        }
    } else {
        // Items not provided, keep current totals
        $totalTaxable = (float)$currPur->total_amount;
        $cgst_amount = (float)$currPur->cgst_amount;
        $sgst_amount = (float)$currPur->sgst_amount;
        $igst_amount = (float)$currPur->igst_amount;
        $totalTax = (float)$currPur->tax_amount;
    }

    $grand_total = round($totalTaxable + $totalTax);
    $curPaidAmount = floatval($currPur->paid_amount ?? 0);
    $paid_amount = ($payment_status === 'Paid') ? $grand_total : $curPaidAmount;

    $safePartyName = mysqli_real_escape_string($ai_conn, $party_name);
    $safeGstNo = mysqli_real_escape_string($ai_conn, $gst_no);
    $safePurNo = mysqli_real_escape_string($ai_conn, $purchase_no);
    $safeAddress = mysqli_real_escape_string($ai_conn, $address);
    $dueSql = $due_date ? "'{$due_date}'" : "NULL";
    $cleanPurNo = preg_replace('/[^a-zA-Z0-9_]/', '_', $purchase_no);
    $computed_pdf_url = 'uploads/purchase/purchase_' . $cleanPurNo . '.pdf';

    $finalTemplateId = (int)($company['invoice_template_id'] ?? 1);
    $tplUpdateSql = "";

    $updatePurchaseQry = "UPDATE tbl_purchase SET
        {$tplUpdateSql}
        party_id = {$party_id},
        party_name = '{$safePartyName}',
        gst_no = '{$safeGstNo}',
        purchase_no = '{$safePurNo}',
        address = '{$safeAddress}',
        state_id = {$state_id},
        city_id = {$city_id},
        purchase_date = '{$purchase_date}',
        due_date = {$dueSql},
        total_amount = {$totalTaxable},
        cgst_amount = {$cgst_amount},
        sgst_amount = {$sgst_amount},
        igst_amount = {$igst_amount},
        tax_amount = {$totalTax},
        grand_total = {$grand_total},
        paid_amount = {$paid_amount},
        payment_status = '{$payment_status}',
        pdf_url = '{$computed_pdf_url}',
        status = '{$status}'
        WHERE id = {$purchaseId} AND company_id = {$company_id}";

    $updRes = mysqli_query($ai_conn, $updatePurchaseQry);
    if (!$updRes) {
        apiResponse(500, 'Failed to update purchase bill: ' . mysqli_error($ai_conn));
    }

    if ($rawItems !== null) {
        // Revert previous stock addition before re-inserting
        if (function_exists('restorePurchaseProductStock')) {
            restorePurchaseProductStock($purchaseId);
        }

        mysqli_query($ai_conn, "DELETE FROM tbl_purchase_items WHERE purchase_id = {$purchaseId}");

        foreach ($processedItems as $pItem) {
            $safeDesc = mysqli_real_escape_string($ai_conn, $pItem['description']);
            $safeHsn = mysqli_real_escape_string($ai_conn, $pItem['hsn_code']);
            $itemQry = "INSERT INTO tbl_purchase_items SET
                purchase_id = {$purchaseId},
                product_id = {$pItem['product_id']},
                description = '{$safeDesc}',
                hsn_code = '{$safeHsn}',
                rate = {$pItem['rate']},
                gst_percent = {$pItem['gst_percent']},
                discount_type = '{$pItem['discount_type']}',
                discount_value = {$pItem['discount_value']},
                discount_amount = {$pItem['discount_amount']},
                qty = {$pItem['qty']},
                net_amount = {$pItem['net_amount']},
                tax_amount = {$pItem['tax_amount']},
                total_amount = {$pItem['total_amount']}";
            mysqli_query($ai_conn, $itemQry);

            // Add stock for updated items
            if ($pItem['product_id'] > 0 && function_exists('addProductStock')) {
                addProductStock($pItem['product_id'], $pItem['qty']);
            }
        }
    }

    if (function_exists('recalculatePartyOutstanding')) {
        if ($party_id > 0) recalculatePartyOutstanding($party_id);
        if ($prevPartyId > 0 && $prevPartyId !== $party_id) recalculatePartyOutstanding($prevPartyId);
    }

    // Auto generate physical PDF file on server
    require_once __DIR__ . '/../includes/server-pdf-generator.php';
    $pdfSaved = generateDocumentPdfServerSide($purchaseId, 'purchase');
    $formattedPurId = str_pad($purchaseId, 2, '0', STR_PAD_LEFT);
    $actualRelPath = !empty($pdfSaved) ? $pdfSaved : ('uploads/purchase/purchase_' . $formattedPurId . '_' . $cleanPurNo . '.pdf');
    mysqli_query($ai_conn, "UPDATE tbl_purchase SET pdf_url='{$actualRelPath}' WHERE id={$purchaseId}");

    $diskPdfPath = __DIR__ . '/../' . ltrim($actualRelPath, '/');
    if ($pdfSaved || (file_exists($diskPdfPath) && filesize($diskPdfPath) > 500)) {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/' . ltrim($actualRelPath, '/');
    } else {
        $fullPdfUrl = rtrim(SITE_URL, '/') . '/view-pdf.php?type=purchase&id=' . $purchaseId;
    }

    apiResponse(200, 'Purchase bill updated successfully.', [
        'id'                      => $purchaseId,
        'purchase_no'             => $purchase_no,
        'template_id'             => $finalTemplateId,
        'company_id'              => $company_id,
        'party_id'                => $party_id,
        'party_name'              => $party_name,
        'gst_no'                  => $gst_no,
        'purchase_date'           => $purchase_date,
        'purchase_date_formatted' => date('d-m-Y', strtotime($purchase_date)),
        'due_date'                => $due_date,
        'due_date_formatted'      => date('d-m-Y', strtotime($due_date)),
        'taxable_amount'          => round($totalTaxable, 2),
        'taxable_formatted'       => '₹' . number_format($totalTaxable, 2),
        'cgst_amount'             => round($cgst_amount, 2),
        'sgst_amount'             => round($sgst_amount, 2),
        'igst_amount'             => round($igst_amount, 2),
        'tax_amount'              => round($totalTax, 2),
        'tax_amount_formatted'    => '₹' . number_format($totalTax, 2),
        'grand_total'             => round($grand_total, 2),
        'grand_total_formatted'   => '₹' . number_format($grand_total, 2),
        'paid_amount'             => round($paid_amount, 2),
        'paid_amount_formatted'   => '₹' . number_format($paid_amount, 2),
        'payment_status'          => $payment_status,
        'status'                  => $status,
        'items_count'             => ($rawItems !== null) ? count($processedItems) : count($ai_db->aiGetQueryObj("SELECT id FROM tbl_purchase_items WHERE purchase_id = {$purchaseId}")),
        'pdf_url'                 => $fullPdfUrl
    ]);
}

if ($action === 'purchase-delete') {
    if ($method !== 'DELETE' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use DELETE or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];
    $purchaseId = (int)($input['id'] ?? ($input['purchase_id'] ?? ($_GET['id'] ?? ($_GET['purchase_id'] ?? 0))));

    if ($purchaseId <= 0) {
        apiResponse(400, 'Purchase ID is required.');
    }

    $existing = $ai_db->aiGetQueryObj("SELECT id, purchase_no, party_id, payment_status, paid_amount FROM tbl_purchase WHERE id = {$purchaseId} AND company_id = {$company_id} LIMIT 1");
    if (empty($existing)) {
        apiResponse(404, 'Purchase bill not found.');
    }

    $currPur = $existing[0];
    $partyId = (int)($currPur->party_id ?? 0);
    $purNo = $currPur->purchase_no ?? "#{$purchaseId}";

    // Revert added product stock before deleting purchase items
    if (function_exists('restorePurchaseProductStock')) {
        restorePurchaseProductStock($purchaseId);
    }

    // Delete purchase, items, and payments
    $delQry = "DELETE FROM tbl_purchase WHERE id = {$purchaseId} AND company_id = {$company_id}";
    $res = mysqli_query($ai_conn, $delQry);

    if (!$res) {
        apiResponse(500, 'Failed to delete purchase bill: ' . mysqli_error($ai_conn));
    }

    mysqli_query($ai_conn, "DELETE FROM tbl_purchase_items WHERE purchase_id = {$purchaseId}");
    mysqli_query($ai_conn, "DELETE FROM tbl_purchase_payments WHERE purchase_id = {$purchaseId}");

    // Recalculate party outstanding
    if ($partyId > 0 && function_exists('recalculatePartyOutstanding')) {
        recalculatePartyOutstanding($partyId);
    }

    apiResponse(200, 'Purchase bill deleted successfully.', [
        'id'           => $purchaseId,
        'purchase_no'  => $purNo,
        'deleted'      => true
    ]);
}

if ($action === 'ledger') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];

    $partyId = (int)($input['party_id'] ?? ($_GET['party_id'] ?? 0));
    if ($partyId <= 0) {
        apiResponse(400, 'Party ID is required.');
    }

    $pRow = $ai_db->aiGetQueryObj("SELECT p.*, c.company_name, s.state_name, ct.city_name 
        FROM tbl_party p 
        LEFT JOIN tbl_company c ON p.company_id = c.id 
        LEFT JOIN tbl_state s ON p.state_id = s.id 
        LEFT JOIN tbl_city ct ON p.city_id = ct.id 
        WHERE p.id = {$partyId} AND p.company_id = {$company_id} 
        LIMIT 1");

    if (empty($pRow)) {
        apiResponse(404, 'Party not found for your company.');
    }

    $party = $pRow[0];
    $partyStatus = $party->party_status ?? 'Sales';
    $openingBalance = floatval($party->opening_balance ?? 0);
    $openingType = $party->balance_type ?? 'Debit';

    $startDate = trim($input['start_date'] ?? ($_GET['start_date'] ?? ''));
    $endDate = trim($input['end_date'] ?? ($_GET['end_date'] ?? ''));

    // Date filters sanitization
    $sDate = '';
    $eDate = '';
    $dateWhereInvoice = "";
    $dateWherePayment = "";
    $dateWherePurchase = "";

    if (!empty($startDate)) {
        if (strtotime($startDate) === false) {
            apiResponse(400, 'Invalid start_date format.');
        }
        $sDate = date('Y-m-d', strtotime($startDate));
        $dateWhereInvoice .= " AND invoice_date >= '{$sDate}'";
        $dateWherePayment .= " AND payment_date >= '{$sDate}'";
        $dateWherePurchase .= " AND purchase_date >= '{$sDate}'";
    }
    if (!empty($endDate)) {
        if (strtotime($endDate) === false) {
            apiResponse(400, 'Invalid end_date format.');
        }
        $eDate = date('Y-m-d', strtotime($endDate));
        $dateWhereInvoice .= " AND invoice_date <= '{$eDate}'";
        $dateWherePayment .= " AND payment_date <= '{$eDate}'";
        $dateWherePurchase .= " AND purchase_date <= '{$eDate}'";
    }

    $rawList = [];
    $totalDebit = 0.00;
    $totalCredit = 0.00;

    if ($partyStatus === 'Purchase') {
        // Purchase Party: Opening Credit = (+ payable), Debit = (- advance)
        $currentSign = ($openingType === 'Credit') ? $openingBalance : -$openingBalance;

        // 1. Purchase Bills
        $purchases = $ai_db->aiGetQueryObj("SELECT id, purchase_no AS ref_no, purchase_date AS tx_date, 
            grand_total AS debit_or_credit, 'Purchase Bill' AS tx_type 
            FROM tbl_purchase 
            WHERE party_id = {$partyId} AND company_id = {$company_id} AND status = 'active' {$dateWherePurchase}");

        // 2. Purchase Payments
        $payments = $ai_db->aiGetQueryObj("SELECT id, reference_no AS ref_no, payment_date AS tx_date, 
            amount AS debit_or_credit, payment_mode, notes 
            FROM tbl_purchase_payments 
            WHERE party_id = {$partyId} AND company_id = {$company_id} {$dateWherePayment}");

        if (!empty($purchases)) {
            foreach ($purchases as $pur) {
                $amt = floatval($pur->debit_or_credit);
                $rawList[] = [
                    'id'         => (int)$pur->id,
                    'date'       => $pur->tx_date,
                    'type'       => 'Purchase Bill',
                    'ref_no'     => $pur->ref_no ?? ('PUR-' . $pur->id),
                    'debit'      => 0.00,
                    'credit'     => $amt,
                    'notes'      => 'Bill Total',
                    'sort_order' => 1
                ];
            }
        }

        if (!empty($payments)) {
            foreach ($payments as $pay) {
                $amt = floatval($pay->debit_or_credit);
                $pModeLabel = function_exists('getPaymentModeName') ? getPaymentModeName($pay->payment_mode) : $pay->payment_mode;
                $rawList[] = [
                    'id'         => (int)$pay->id,
                    'date'       => $pay->tx_date,
                    'type'       => 'Payment (' . $pModeLabel . ')',
                    'ref_no'     => !empty($pay->ref_no) ? $pay->ref_no : ('PAY-' . $pay->id),
                    'debit'      => $amt,
                    'credit'     => 0.00,
                    'notes'      => $pay->notes ?? 'Paid to Supplier',
                    'sort_order' => 2
                ];
            }
        }

        usort($rawList, function ($a, $b) {
            $t1 = strtotime($a['date']);
            $t2 = strtotime($b['date']);
            if ($t1 === $t2) {
                return $a['sort_order'] - $b['sort_order'];
            }
            return $t1 - $t2;
        });

        $running = $currentSign;
        $transactions = [];
        foreach ($rawList as $item) {
            $deb = $item['debit'];
            $crd = $item['credit'];
            $totalDebit += $deb;
            $totalCredit += $crd;

            // In Purchase: Credit increases payable (+), Debit payment decreases payable (-)
            $running += ($crd - $deb);
            $balType = ($running >= 0) ? 'Credit' : 'Debit';
            $balVal = abs($running);

            $transactions[] = [
                'id'                => $item['id'],
                'date'              => $item['date'],
                'date_formatted'    => !empty($item['date']) ? date('d-m-Y', strtotime($item['date'])) : '',
                'type'              => $item['type'],
                'ref_no'            => $item['ref_no'],
                'debit'             => $deb,
                'debit_formatted'   => '₹' . number_format($deb, 2),
                'credit'            => $crd,
                'credit_formatted'  => '₹' . number_format($crd, 2),
                'notes'             => $item['notes'],
                'balance'           => round($balVal, 2),
                'balance_type'      => $balType,
                'balance_formatted' => '₹' . number_format($balVal, 2) . ' ' . ($balType === 'Credit' ? 'Cr' : 'Dr')
            ];
        }

        $finalBalance = abs($running);
        $finalType = ($running >= 0) ? 'Credit' : 'Debit';
    } else {
        // Sales Party: Opening Debit = (+ receivable), Credit = (- advance)
        $currentSign = ($openingType === 'Debit') ? $openingBalance : -$openingBalance;

        // 1. Invoices (Debit to customer)
        $invoices = $ai_db->aiGetQueryObj("SELECT id, invoice_no AS ref_no, invoice_date AS tx_date, 
            grand_total AS amount, 'Invoice' AS tx_type 
            FROM tbl_invoice 
            WHERE party_id = {$partyId} AND company_id = {$company_id} AND status = 'active' {$dateWhereInvoice}");

        // 2. Payments (Credit / payment received from customer)
        $payments = $ai_db->aiGetQueryObj("SELECT id, reference_no AS ref_no, payment_date AS tx_date, 
            amount, payment_mode, notes 
            FROM tbl_invoice_payments 
            WHERE party_id = {$partyId} AND company_id = {$company_id} {$dateWherePayment}");

        if (!empty($invoices)) {
            foreach ($invoices as $inv) {
                $amt = floatval($inv->amount);
                $rawList[] = [
                    'id'         => (int)$inv->id,
                    'date'       => $inv->tx_date,
                    'type'       => 'Invoice',
                    'ref_no'     => $inv->ref_no ?? ('INV-' . $inv->id),
                    'debit'      => $amt,
                    'credit'     => 0.00,
                    'notes'      => 'Invoice Generated',
                    'sort_order' => 1
                ];
            }
        }

        if (!empty($payments)) {
            foreach ($payments as $pay) {
                $amt = floatval($pay->amount);
                $pModeLabel = function_exists('getPaymentModeName') ? getPaymentModeName($pay->payment_mode) : $pay->payment_mode;
                $rawList[] = [
                    'id'         => (int)$pay->id,
                    'date'       => $pay->tx_date,
                    'type'       => 'Receipt (' . $pModeLabel . ')',
                    'ref_no'     => !empty($pay->ref_no) ? $pay->ref_no : ('REC-' . $pay->id),
                    'debit'      => 0.00,
                    'credit'     => $amt,
                    'notes'      => $pay->notes ?? 'Payment Received',
                    'sort_order' => 2
                ];
            }
        }

        usort($rawList, function ($a, $b) {
            $t1 = strtotime($a['date']);
            $t2 = strtotime($b['date']);
            if ($t1 === $t2) {
                return $a['sort_order'] - $b['sort_order'];
            }
            return $t1 - $t2;
        });

        $running = $currentSign;
        $transactions = [];
        foreach ($rawList as $item) {
            $deb = $item['debit'];
            $crd = $item['credit'];
            $totalDebit += $deb;
            $totalCredit += $crd;

            // In Sales: Debit invoice increases receivable (+), Credit payment decreases receivable (-)
            $running += ($deb - $crd);
            $balType = ($running >= 0) ? 'Debit' : 'Credit';
            $balVal = abs($running);

            $transactions[] = [
                'id'                => $item['id'],
                'date'              => $item['date'],
                'date_formatted'    => !empty($item['date']) ? date('d-m-Y', strtotime($item['date'])) : '',
                'type'              => $item['type'],
                'ref_no'            => $item['ref_no'],
                'debit'             => $deb,
                'debit_formatted'   => '₹' . number_format($deb, 2),
                'credit'            => $crd,
                'credit_formatted'  => '₹' . number_format($crd, 2),
                'notes'             => $item['notes'],
                'balance'           => round($balVal, 2),
                'balance_type'      => $balType,
                'balance_formatted' => '₹' . number_format($balVal, 2) . ' ' . ($balType === 'Debit' ? 'Dr' : 'Cr')
            ];
        }

        $finalBalance = abs($running);
        $finalType = ($running >= 0) ? 'Debit' : 'Credit';
    }

    require_once __DIR__ . '/../includes/server-pdf-generator.php';
    $summaryForPdf = [
        'total_transactions'   => count($transactions),
        'total_debit'          => round($totalDebit, 2),
        'total_credit'         => round($totalCredit, 2),
        'closing_balance'      => round($finalBalance, 2),
        'closing_balance_type' => $finalType
    ];
    $pdfRelPath = generateLedgerPdfMpdf($company, $party, $transactions, $summaryForPdf, $sDate, $eDate);
    $fullPdfUrl = !empty($pdfRelPath) ? (rtrim(SITE_URL, '/') . '/' . ltrim($pdfRelPath, '/')) : '';

    apiResponse(200, 'Party ledger retrieved successfully.', [
        'company_id'      => $company_id,
        'company_name'    => $company['company_name'] ?? '',
        'party'           => [
            'id'                        => (int)$party->id,
            'party_name'                => $party->party_name ?? '',
            'party_status'              => $partyStatus,
            'mobile_no'                 => $party->mobile_no ?? '',
            'email'                     => $party->email ?? '',
            'gst_no'                    => $party->gst_no ?? '',
            'pan_no'                    => $party->pan_no ?? '',
            'address'                   => $party->address ?? '',
            'state_id'                  => (int)($party->state_id ?? 0),
            'state_name'                => $party->state_name ?? '',
            'city_id'                   => (int)($party->city_id ?? 0),
            'city_name'                 => $party->city_name ?? '',
            'pincode'                   => $party->pincode ?? '',
            'opening_balance'           => $openingBalance,
            'opening_balance_type'      => $openingType,
            'opening_balance_formatted' => '₹' . number_format($openingBalance, 2) . ' ' . ($openingType === 'Debit' ? 'Dr' : 'Cr')
        ],
        'date_filter'     => [
            'start_date' => !empty($sDate) ? $sDate : null,
            'end_date'   => !empty($eDate) ? $eDate : null
        ],
        'transactions'    => $transactions,
        'summary'         => [
            'total_transactions'     => count($transactions),
            'total_debit'            => round($totalDebit, 2),
            'total_debit_formatted'  => '₹' . number_format($totalDebit, 2),
            'total_credit'           => round($totalCredit, 2),
            'total_credit_formatted' => '₹' . number_format($totalCredit, 2),
            'closing_balance'        => round($finalBalance, 2),
            'closing_balance_type'   => $finalType,
            'closing_balance_formatted' => '₹' . number_format($finalBalance, 2) . ' ' . ($finalType === 'Debit' ? 'Dr' : 'Cr')
        ],
        'pdf_url'         => $fullPdfUrl
    ]);
}

if ($action === 'dashboard') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];

    // Unified Date Filter: start_date & end_date (Default: Current Month)
    // Party Status Filter: 'Sales' (default), 'Purchase', or 'All'
    $startDateRaw   = trim((string)($input['start_date'] ?? ($_GET['start_date'] ?? '')));
    $endDateRaw     = trim((string)($input['end_date'] ?? ($_GET['end_date'] ?? '')));
    $rawPartyStatus = trim((string)($input['party_status'] ?? ($input['type'] ?? ($_GET['party_status'] ?? ($_GET['type'] ?? '')))));

    if ($startDateRaw !== '' && strtotime($startDateRaw) === false) {
        apiResponse(400, 'Invalid start_date format.');
    }
    if ($endDateRaw !== '' && strtotime($endDateRaw) === false) {
        apiResponse(400, 'Invalid end_date format.');
    }

    $partyStatusFilter = 'Sales';
    if ($rawPartyStatus !== '') {
        if (strcasecmp($rawPartyStatus, 'Sales') === 0 || strcasecmp($rawPartyStatus, 'Sale') === 0) {
            $partyStatusFilter = 'Sales';
        } elseif (strcasecmp($rawPartyStatus, 'Purchase') === 0) {
            $partyStatusFilter = 'Purchase';
        } elseif (strcasecmp($rawPartyStatus, 'All') === 0 || strcasecmp($rawPartyStatus, 'Both') === 0) {
            $partyStatusFilter = 'All';
        } else {
            apiResponse(400, "Invalid party_status. Allowed values: 'Sales', 'Purchase', or 'All'.");
        }
    }

    $isDefaultCurrentMonth = ($startDateRaw === '' && $endDateRaw === '');
    if ($isDefaultCurrentMonth) {
        $filterStartDate = date('Y-m-01');
        $filterEndDate   = date('Y-m-t');
    } else {
        $filterStartDate = ($startDateRaw !== '') ? date('Y-m-d', strtotime($startDateRaw)) : '';
        $filterEndDate   = ($endDateRaw !== '') ? date('Y-m-d', strtotime($endDateRaw)) : '';
    }

    $invDateCond = "";
    $purDateCond = "";
    if ($filterStartDate !== '') {
        $invDateCond .= " AND invoice_date >= '{$filterStartDate}'";
        $purDateCond .= " AND purchase_date >= '{$filterStartDate}'";
    }
    if ($filterEndDate !== '') {
        $invDateCond .= " AND invoice_date <= '{$filterEndDate}'";
        $purDateCond .= " AND purchase_date <= '{$filterEndDate}'";
    }

    // 1. Overall Summary / Metric Cards (ALL Company Data - NO Date/Month Filter)
    // Total Sales & Payment Received (All Invoices)
    $salesRow = $ai_db->aiGetQueryObj("SELECT 
        COALESCE(SUM(grand_total), 0) AS total_sales,
        COALESCE(SUM(paid_amount), 0) AS total_sales_received,
        COUNT(id) AS total_invoices
        FROM tbl_invoice 
        WHERE status = 'active' AND company_id = {$company_id}");

    $totalSales         = !empty($salesRow) ? floatval($salesRow[0]->total_sales) : 0.00;
    $totalSalesReceived = !empty($salesRow) ? floatval($salesRow[0]->total_sales_received) : 0.00;
    $totalSalesPending  = max(0, $totalSales - $totalSalesReceived);

    // Total Purchase & Payment Payable (All Bills)
    $purRow = $ai_db->aiGetQueryObj("SELECT 
        COALESCE(SUM(grand_total), 0) AS total_purchase,
        COALESCE(SUM(paid_amount), 0) AS total_purchase_paid,
        COUNT(id) AS total_purchases
        FROM tbl_purchase 
        WHERE status = 'active' AND company_id = {$company_id}");

    $totalPurchase        = !empty($purRow) ? floatval($purRow[0]->total_purchase) : 0.00;
    $totalPurchasePaid    = !empty($purRow) ? floatval($purRow[0]->total_purchase_paid) : 0.00;
    $totalPurchasePayable = max(0, $totalPurchase - $totalPurchasePaid);

    // 2. Customer Counts (Current Year customers for tbl_party of this company)
    $currentYear = date('Y');
    $custRow = $ai_db->aiGetQueryObj("SELECT 
        COUNT(CASE WHEN YEAR(created_at) = '{$currentYear}' THEN 1 END) AS current_year_customers,
        COUNT(id) AS total_company_customers
        FROM tbl_party 
        WHERE company_id = {$company_id} AND status = 'active' ");

    $currentYearCustomers = !empty($custRow) ? (int)($custRow[0]->current_year_customers ?? 0) : 0;
    $totalCompanyCustomers = !empty($custRow) ? (int)($custRow[0]->total_company_customers ?? 0) : 0;

    // Suppliers Count (tbl_party where party_status = 'Purchase')
    $suppRow = $ai_db->aiGetQueryObj("SELECT 
        COUNT(id) AS total_suppliers,
        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_suppliers
        FROM tbl_party 
        WHERE company_id = {$company_id} AND party_status = 'Purchase'");

    $totalSuppliers  = !empty($suppRow) ? (int)$suppRow[0]->total_suppliers : 0;
    $activeSuppliers = !empty($suppRow) ? (int)$suppRow[0]->active_suppliers : 0;

    // Total Parties Count (all parties of this company)
    $partyTotalRow = $ai_db->aiGetQueryObj("SELECT COUNT(id) AS total_parties FROM tbl_party WHERE company_id = {$company_id}");
    $totalParties = !empty($partyTotalRow) ? (int)$partyTotalRow[0]->total_parties : 0;

    // 3. Product Counts & Low Stock Metrics
    $prodRow = $ai_db->aiGetQueryObj("SELECT 
        COUNT(id) AS total_products,
        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_products,
        SUM(CASE WHEN (track_stock = 1 OR track_stock IS NULL) AND stock <= min_stock_alert THEN 1 ELSE 0 END) AS restock_needed_products,
        SUM(CASE WHEN (track_stock = 1 OR track_stock IS NULL) AND stock > 0 AND stock <= min_stock_alert THEN 1 ELSE 0 END) AS low_stock_products,
        SUM(CASE WHEN (track_stock = 1 OR track_stock IS NULL) AND stock <= 0 THEN 1 ELSE 0 END) AS out_of_stock_products,
        COALESCE(SUM(stock), 0) AS total_stock_quantity
        FROM tbl_product 
        WHERE company_id = {$company_id}");

    $totalProducts         = !empty($prodRow) ? (int)$prodRow[0]->total_products : 0;
    $activeProducts        = !empty($prodRow) ? (int)$prodRow[0]->active_products : 0;
    $lowStockProducts      = !empty($prodRow) ? (int)$prodRow[0]->low_stock_products : 0;
    $outOfStockProducts    = !empty($prodRow) ? (int)$prodRow[0]->out_of_stock_products : 0;
    $restockNeededProducts = !empty($prodRow) ? (int)$prodRow[0]->restock_needed_products : 0;
    $totalStockQuantity    = !empty($prodRow) ? floatval($prodRow[0]->total_stock_quantity) : 0.00;

    // 4. Sales & Purchase Outstanding Section (Filtered by start_date & end_date / Default: Current Month, party_status default: 'Sales')
    $fromDateFormatted = ($filterStartDate !== '') ? date('d/m/Y', strtotime($filterStartDate)) : 'Beginning';
    $toDateFormatted   = ($filterEndDate !== '') ? date('d/m/Y', strtotime($filterEndDate)) : 'Today';
    $rangeText         = 'From Date :- ' . $fromDateFormatted . ' To Date :- ' . $toDateFormatted;

    $responseData = [
        'company_id'   => $company_id,
        'company_name' => $company['company_name'] ?? '',
        'party_status' => $partyStatusFilter,
        'date_filter'  => [
            'start_date' => $filterStartDate !== '' ? $filterStartDate : null,
            'end_date'   => $filterEndDate !== '' ? $filterEndDate : null,
            'is_default_current_month' => $isDefaultCurrentMonth
        ],

        // Metrics (Overview - All Company Data)
        'metrics' => [
            'total_sales' => [
                'amount'           => round($totalSales, 2),
                'amount_formatted' => '₹' . number_format($totalSales, 2),
                'label'            => 'Total Sales',
                'sub_label'        => 'All Invoices'
            ],
            'total_purchase' => [
                'amount'           => round($totalPurchase, 2),
                'amount_formatted' => '₹' . number_format($totalPurchase, 2),
                'label'            => 'Total Purchase',
                'sub_label'        => 'All Bills'
            ],
            'payment_received' => [
                'amount'           => round($totalSalesReceived, 2),
                'amount_formatted' => '₹' . number_format($totalSalesReceived, 2),
                'label'            => 'Payment Received',
                'sub_label'        => 'From Customers'
            ],
            'payment_payable' => [
                'amount'           => round($totalPurchasePayable, 2),
                'amount_formatted' => '₹' . number_format($totalPurchasePayable, 2),
                'label'            => 'Payment Payable',
                'sub_label'        => 'To Suppliers'
            ],
            'sales_pending' => [
                'amount'           => round($totalSalesPending, 2),
                'amount_formatted' => '₹' . number_format($totalSalesPending, 2),
                'label'            => 'Sales Pending'
            ],
            'total_customers' => [
                'total_count'     => $totalCompanyCustomers,
                'label'           => 'All'
            ],
            'total_products' => [
                'count'                  => $totalProducts,
                'active_count'           => $activeProducts,
                'low_stock_count'        => $lowStockProducts,
                'out_of_stock_count'     => $outOfStockProducts,
                'restock_needed_count'   => $restockNeededProducts,
                'stock_quantity'         => round($totalStockQuantity, 2),
                'label'                  => 'Total Products'
            ]
        ]
    ];

    if ($partyStatusFilter === 'Sales' || $partyStatusFilter === 'All') {
        $filteredInvRow = $ai_db->aiGetQueryObj("SELECT 
            COALESCE(SUM(grand_total), 0) AS total_payment,
            COALESCE(SUM(paid_amount), 0) AS total_received,
            COALESCE(SUM(cgst_amount), 0) AS total_cgst,
            COALESCE(SUM(sgst_amount), 0) AS total_sgst,
            COUNT(id) AS total_invoices
            FROM tbl_invoice 
            WHERE status = 'active' AND company_id = {$company_id} {$invDateCond}");

        $sTotPayment   = !empty($filteredInvRow) ? floatval($filteredInvRow[0]->total_payment) : 0.00;
        $sTotReceived  = !empty($filteredInvRow) ? floatval($filteredInvRow[0]->total_received) : 0.00;
        $sTotPending   = max(0, $sTotPayment - $sTotReceived);
        $sTotCgst      = !empty($filteredInvRow) ? floatval($filteredInvRow[0]->total_cgst) : 0.00;
        $sTotSgst      = !empty($filteredInvRow) ? floatval($filteredInvRow[0]->total_sgst) : 0.00;
        $totalInvoices = !empty($filteredInvRow) ? (int)$filteredInvRow[0]->total_invoices : 0;

        $responseData['sales_outstanding'] = [
            'title'                    => 'Sales Outstanding',
            'sub_title'                => 'Customer Overview',
            'from_date'                => $filterStartDate,
            'to_date'                  => $filterEndDate,
            'from_date_formatted'      => $fromDateFormatted,
            'to_date_formatted'        => $toDateFormatted,
            'range_text'               => $rangeText,
            'total_amount'             => round($sTotPayment, 2),
            'total_amount_formatted'   => '₹' . number_format($sTotPayment, 2),
            'total_received'           => round($sTotReceived, 2),
            'total_received_formatted' => '₹' . number_format($sTotReceived, 2),
            'total_pending'            => round($sTotPending, 2),
            'total_pending_formatted'  => '₹' . number_format($sTotPending, 2),
            'total_sgst'               => round($sTotSgst, 2),
            'total_sgst_formatted'     => '₹' . number_format($sTotSgst, 2),
            'total_cgst'               => round($sTotCgst, 2),
            'total_cgst_formatted'     => '₹' . number_format($sTotCgst, 2),
            'total_invoices'           => $totalInvoices
        ];
    }

    if ($partyStatusFilter === 'Purchase' || $partyStatusFilter === 'All') {
        $filteredPurRow = $ai_db->aiGetQueryObj("SELECT 
            COALESCE(SUM(grand_total), 0) AS total_payment,
            COALESCE(SUM(paid_amount), 0) AS total_payable,
            COALESCE(SUM(cgst_amount), 0) AS total_cgst,
            COALESCE(SUM(sgst_amount), 0) AS total_sgst,
            COUNT(id) AS total_purchases
            FROM tbl_purchase 
            WHERE status = 'active' AND company_id = {$company_id} {$purDateCond}");

        $pTotPayment    = !empty($filteredPurRow) ? floatval($filteredPurRow[0]->total_payment) : 0.00;
        $pTotPayable    = !empty($filteredPurRow) ? floatval($filteredPurRow[0]->total_payable) : 0.00;
        $pTotPending    = max(0, $pTotPayment - $pTotPayable);
        $pTotCgst       = !empty($filteredPurRow) ? floatval($filteredPurRow[0]->total_cgst) : 0.00;
        $pTotSgst       = !empty($filteredPurRow) ? floatval($filteredPurRow[0]->total_sgst) : 0.00;
        $totalPurchases = !empty($filteredPurRow) ? (int)$filteredPurRow[0]->total_purchases : 0;

        $responseData['purchase_outstanding'] = [
            'title'                   => 'Purchase Outstanding',
            'sub_title'               => 'Supplier Overview',
            'from_date'               => $filterStartDate,
            'to_date'                 => $filterEndDate,
            'from_date_formatted'     => $fromDateFormatted,
            'to_date_formatted'       => $toDateFormatted,
            'range_text'              => $rangeText,
            'total_bill'              => round($pTotPayment, 2),
            'total_bill_formatted'    => '₹' . number_format($pTotPayment, 2),
            'total_payable'           => round($pTotPayable, 2),
            'total_payable_formatted' => '₹' . number_format($pTotPayable, 2),
            'total_pending'           => round($pTotPending, 2),
            'total_pending_formatted' => '₹' . number_format($pTotPending, 2),
            'total_sgst'              => round($pTotSgst, 2),
            'total_sgst_formatted'    => '₹' . number_format($pTotSgst, 2),
            'total_cgst'              => round($pTotCgst, 2),
            'total_cgst_formatted'    => '₹' . number_format($pTotCgst, 2),
            'total_purchases'         => $totalPurchases
        ];
    }

    apiResponse(200, 'Dashboard data retrieved successfully.', $responseData);
}

if ($action === 'payment-mode-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $rawModes = function_exists('getPaymentModes') ? getPaymentModes() : [
        1 => 'Cash',
        2 => 'Bank',
        3 => 'UPI',
        4 => 'Cheque',
        5 => 'Other'
    ];

    $list = [];
    foreach ($rawModes as $id => $title) {
        $list[] = [
            'id'    => (int)$id,
            'name'  => (string)$title,
        ];
    }

    apiResponse(200, 'Payment modes retrieved successfully.', [
        'total'         => count($list),
        'payment_modes' => $list
    ]);
}

if ($action === 'invoice-template-list') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $cId = (int)$company['id'];

    // Get current company default template id
    $currCompany = $ai_db->aiGetQueryObj("SELECT invoice_template_id FROM tbl_company WHERE id = {$cId} LIMIT 1");
    $currentTplId = (!empty($currCompany) && isset($currCompany[0]->invoice_template_id)) ? (int)$currCompany[0]->invoice_template_id : 1;

    $tplRows = $ai_db->aiGetQueryObj("SELECT * FROM tbl_invoice_templates WHERE status='active' ORDER BY id ASC");
    $list = [];

    // Get a sample invoice id for live preview
    $sampleInv = $ai_db->aiGetQueryObj("SELECT id FROM tbl_invoice WHERE company_id={$cId} ORDER BY id DESC LIMIT 1");
    $sampleId = !empty($sampleInv) ? (int)$sampleInv[0]->id : 0;

    foreach ($tplRows as $tpl) {
        $previewImg = !empty($tpl->preview_image) ? rtrim(SITE_URL, '/') . '/' . ltrim($tpl->preview_image, '/') : '';
        // If real invoice exists use it, otherwise provide sample_preview URL
        if ($sampleId > 0) {
            $previewUrl = rtrim(ADMIN_URL, '/') . '/invoice-print.php?id=' . $sampleId . '&preview_template=' . $tpl->id;
        } else {
            $previewUrl = rtrim(ADMIN_URL, '/') . '/invoice-print.php?sample_preview=1&company_id=' . $cId . '&preview_template=' . $tpl->id;
        }

        $list[] = [
            'id'            => (int)$tpl->id,
            'template_name' => (string)$tpl->template_name,
            'template_slug' => (string)$tpl->template_slug,
            'preview_image' => $previewImg,
            'is_premium'    => (!empty($tpl->is_premium) && (int)$tpl->is_premium === 1),
            'is_selected'   => ((int)$tpl->id === $currentTplId),
            'preview_url'   => $previewUrl
        ];
    }

    apiResponse(200, 'Invoice templates retrieved successfully.', [
        'company_id'          => $cId,
        'current_template_id' => $currentTplId,
        'total'               => count($list),
        'templates'           => $list
    ]);
}

if ($action === 'invoice-template-set-default') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    require_once __DIR__ . '/../includes/company-logo-migrate.php';
    require_once __DIR__ . '/../includes/image-transparent-helper.php';

    $input = getApiInput();
    $company = authenticateCompany($input, true);
    $cId = (int)$company['id'];

    if ($method === 'GET') {
        $templateId = (int)($company['invoice_template_id'] ?? 0);
        $tplName = '';
        $tplPreview = '';

        if ($templateId > 0) {
            $tplFind = $ai_db->aiGetQueryObj("SELECT id, template_name, preview_image FROM tbl_invoice_templates WHERE id={$templateId} LIMIT 1");
            if (!empty($tplFind)) {
                $tplName = (string)$tplFind[0]->template_name;
                $tplPreview = !empty($tplFind[0]->preview_image) ? SITE_URL . ltrim($tplFind[0]->preview_image, '/') : '';
            }
        }

        $logoPath = trim($company['logo'] ?? '');
        $logoUrl = !empty($logoPath) ? SITE_URL . ltrim($logoPath, '/') : '';

        $signPath = trim($company['signature'] ?? '');
        $signUrl = !empty($signPath) ? SITE_URL . ltrim($signPath, '/') : '';

        apiResponse(200, 'Invoice template settings retrieved successfully.', [
            'company_id'          => $cId,
            'company_name'        => (string)($company['company_name'] ?? ''),
            'invoice_template_id' => $templateId,
            'template_name'       => $tplName,
            'preview_image_url'   => $tplPreview,
            'logo'                => $logoPath,
            'logo_url'            => $logoUrl,
            'signature'           => $signPath,
            'signature_url'       => $signUrl
        ]);
    }

    // Support both invoice_template_id and template_id
    $templateId = (int)($input['invoice_template_id'] ?? ($input['template_id'] ?? 0));
    if ($templateId <= 0) {
        apiResponse(400, 'invoice_template_id is required.');
    }

    $tplFind = $ai_db->aiGetQueryObj("SELECT id, template_name, is_premium FROM tbl_invoice_templates WHERE id={$templateId} AND status='active' LIMIT 1");
    if (empty($tplFind)) {
        apiResponse(404, 'Template not found or inactive.');
    }

    if (!empty($tplFind[0]->is_premium) && (int)$tplFind[0]->is_premium === 1) {
        apiResponse(400, "Template '{$tplFind[0]->template_name}' is a Premium template and cannot be used.");
    }

    // Handle file uploads (Logo & Signature) just like profile API
    $uploadDir = dirname(__DIR__) . '/uploads/company/';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0777, true);
    }

    $logoSql = "";
    $updatedLogoPath = $company['logo'] ?? '';

    // 1. Logo upload via multipart/form-data $_FILES['logo']
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'webp'])) {
            $newLogoFile = 'logo_' . time() . '_' . rand(100, 999) . '.' . $ext;
            if (move_uploaded_file($_FILES['logo']['tmp_name'], $uploadDir . $newLogoFile)) {
                $updatedLogoPath = 'uploads/company/' . $newLogoFile;
                $safeLogoPath = mysqli_real_escape_string($ai_conn, $updatedLogoPath);
                $logoSql = ", logo = '{$safeLogoPath}'";
            }
        } else {
            apiResponse(400, 'Invalid logo format. Allowed formats: jpg, jpeg, png, svg, webp.');
        }
    }
    // 2. Logo upload via Base64 string in JSON / POST
    elseif (!empty($input['logo_base64']) || !empty($input['logo'])) {
        $rawLogoData = $input['logo_base64'] ?? $input['logo'];
        if (is_string($rawLogoData) && preg_match('/^data:image\/(\w+);base64,/', $rawLogoData, $typeMatches)) {
            $ext = strtolower($typeMatches[1]);
            if ($ext === 'jpeg') $ext = 'jpg';
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'webp'])) {
                $base64Str = substr($rawLogoData, strpos($rawLogoData, ',') + 1);
                $decodedData = base64_decode($base64Str);
                if ($decodedData !== false) {
                    $newLogoFile = 'logo_' . time() . '_' . rand(100, 999) . '.' . $ext;
                    if (file_put_contents($uploadDir . $newLogoFile, $decodedData)) {
                        $updatedLogoPath = 'uploads/company/' . $newLogoFile;
                        $safeLogoPath = mysqli_real_escape_string($ai_conn, $updatedLogoPath);
                        $logoSql = ", logo = '{$safeLogoPath}'";
                    }
                }
            }
        }
    }

    $signSql = "";
    $updatedSignPath = $company['signature'] ?? '';

    // 1. Signature upload via multipart/form-data $_FILES['signature']
    if (isset($_FILES['signature']) && $_FILES['signature']['error'] === UPLOAD_ERR_OK) {
        $newSignFile = 'sign_' . time() . '_' . rand(100, 999) . '.png';
        $destSignPath = $uploadDir . $newSignFile;
        $tmpPath = $_FILES['signature']['tmp_name'];
        if (function_exists('makeSignatureTransparent') && makeSignatureTransparent($tmpPath, $destSignPath)) {
            $updatedSignPath = 'uploads/company/' . $newSignFile;
            $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
            $signSql = ", signature = '{$safeSignPath}'";
        } elseif (move_uploaded_file($tmpPath, $destSignPath)) {
            $updatedSignPath = 'uploads/company/' . $newSignFile;
            $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
            $signSql = ", signature = '{$safeSignPath}'";
        }
    }
    // 2. Signature upload via Base64 string in JSON / POST
    elseif (!empty($input['signature_base64']) || !empty($input['signature'])) {
        $rawSignData = $input['signature_base64'] ?? $input['signature'];
        if (is_string($rawSignData) && preg_match('/^data:image\/(\w+);base64,/', $rawSignData, $typeMatches)) {
            $base64Str = substr($rawSignData, strpos($rawSignData, ',') + 1);
            $decodedData = base64_decode($base64Str);
            if ($decodedData !== false) {
                $tmpSignFile = $uploadDir . 'temp_sign_' . time() . '_' . rand(100, 999) . '.png';
                file_put_contents($tmpSignFile, $decodedData);
                $newSignFile = 'sign_' . time() . '_' . rand(100, 999) . '.png';
                $destSignPath = $uploadDir . $newSignFile;

                if (function_exists('makeSignatureTransparent') && makeSignatureTransparent($tmpSignFile, $destSignPath)) {
                    @unlink($tmpSignFile);
                    $updatedSignPath = 'uploads/company/' . $newSignFile;
                    $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
                    $signSql = ", signature = '{$safeSignPath}'";
                } else {
                    rename($tmpSignFile, $destSignPath);
                    $updatedSignPath = 'uploads/company/' . $newSignFile;
                    $safeSignPath = mysqli_real_escape_string($ai_conn, $updatedSignPath);
                    $signSql = ", signature = '{$safeSignPath}'";
                }
            }
        }
    }

    // Update invoice_template_id, logo and signature in tbl_company
    $updateQry = "UPDATE tbl_company SET 
                  invoice_template_id = {$templateId}
                  {$logoSql}
                  {$signSql},
                  modified_at = NOW()
                  WHERE id = {$cId}";

    if (!mysqli_query($ai_conn, $updateQry)) {
        apiResponse(500, 'Failed to update invoice template and files: ' . mysqli_error($ai_conn));
    }

    $logoUrl = !empty($updatedLogoPath) ? SITE_URL . ltrim($updatedLogoPath, '/') : '';
    $signUrl = !empty($updatedSignPath) ? SITE_URL . ltrim($updatedSignPath, '/') : '';

    apiResponse(200, 'Invoice template settings updated successfully.', [
        'company_id'          => $cId,
        'company_name'        => (string)($company['company_name'] ?? ''),
        'invoice_template_id' => $templateId,
        'template_name'       => (string)$tplFind[0]->template_name,
        'logo'                => $updatedLogoPath,
        'logo_url'            => $logoUrl,
        'signature'           => $updatedSignPath,
        'signature_url'       => $signUrl
    ]);
}

/**
 * Fetch all setting_key => setting_value rows from tbl_settings safely.
 */
function getApiSettingsMap($ai_db)
{
    $settingsMap = [];
    if (function_exists('tableExists') ? tableExists('tbl_settings') : true) {
        $settingRows = $ai_db->aiGetQueryObj("SELECT setting_key, setting_value FROM tbl_settings");
        if (!empty($settingRows)) {
            foreach ($settingRows as $row) {
                $settingsMap[$row->setting_key] = $row->setting_value;
            }
        }
    }
    return $settingsMap;
}

if ($action === 'app-configuration') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $settingsMap = getApiSettingsMap($ai_db);

    $appName            = (string)($settingsMap['app_name']            ?? 'OC-GST Invoice');
    $supportEmail       = (string)($settingsMap['support_email']       ?? 'support@mail.com');
    $privacyPolicy      = (string)($settingsMap['privacy_policy']      ?? '');
    $termsConditions    = (string)($settingsMap['terms_conditions']    ?? '');
    $latestVersion      = (string)($settingsMap['latest_version']      ?? ($settingsMap['app_version'] ?? '1.0.0'));
    $isMaintenanceMode  = ((int)($settingsMap['is_maintenance_mode'] ?? 0) === 1);
    $maintenanceTitle   = (string)($settingsMap['maintenance_title']   ?? 'Under Maintenance');
    $maintenanceMessage = (string)($settingsMap['maintenance_message'] ?? 'Our app is currently under maintenance. We will be back shortly.');
    $appUpdateUrl       = (string)($settingsMap['app_update_url']      ?? 'https://play.google.com/store/apps/details?id=com.ocgst.invoice');

    apiResponse(200, 'App configuration retrieved successfully.', [
        'app_name'             => $appName,
        'support_email'        => $supportEmail,
        'privacy_policy'       => $privacyPolicy,
        'terms & conditions'   => $termsConditions,
        'latest_version'       => $latestVersion,
        'is_maintenance_mode'  => $isMaintenanceMode,
        'maintenance_title'    => $maintenanceTitle,
        'maintenance_message'  => $maintenanceMessage,
        'app_update_url'       => $appUpdateUrl
    ]);
}

if ($action === 'export-for-ca') {
    if ($method !== 'GET' && $method !== 'POST') {
        apiResponse(405, 'Method not allowed. Use GET or POST.');
    }

    $input = getApiInput();
    $company = authenticateCompany($input);
    $company_id = (int)$company['id'];

    // Compulsory GST Check: Only allowed when company has gst_applicable = 1
    if ((int)($company['gst_applicable'] ?? 0) !== 1) {
        apiResponse(403, 'GST is not applicable for your company. Export for CA is only available for GST-registered companies.');
    }

    // 1. Party Status Filter: 'Sales', 'Purchase', or 'All'/empty (Both)
    $rawPartyStatus = trim((string)($input['party_status'] ?? ($input['type'] ?? ($_GET['party_status'] ?? ($_GET['type'] ?? '')))));
    $partyStatusFilter = '';
    if (strcasecmp($rawPartyStatus, 'Sales') === 0 || strcasecmp($rawPartyStatus, 'Sale') === 0) {
        $partyStatusFilter = 'Sales';
    } elseif (strcasecmp($rawPartyStatus, 'Purchase') === 0) {
        $partyStatusFilter = 'Purchase';
    } elseif ($rawPartyStatus !== '' && strcasecmp($rawPartyStatus, 'All') !== 0 && strcasecmp($rawPartyStatus, 'Both') !== 0) {
        apiResponse(400, "Invalid party_status. Allowed values: 'Sales', 'Purchase', or 'All'.");
    }

    // Optional Party ID filter
    $partyId = (int)($input['party_id'] ?? ($_GET['party_id'] ?? 0));
    $partyCond = ($partyId > 0) ? " AND q.party_id = {$partyId}" : "";

    // 2. Date & Month/Year Filters
    $exactDateRaw = trim((string)($input['date'] ?? ($_GET['date'] ?? '')));
    $startDateRaw = trim((string)($input['start_date'] ?? ($_GET['start_date'] ?? '')));
    $endDateRaw   = trim((string)($input['end_date'] ?? ($_GET['end_date'] ?? '')));
    $monthRaw     = trim((string)($input['month'] ?? ($_GET['month'] ?? '')));
    $yearRaw      = trim((string)($input['year'] ?? ($_GET['year'] ?? '')));

    $exactDateYmd = '';
    $sDate = '';
    $eDate = '';
    $filterMonth = 0;
    $filterYear  = 0;

    if ($exactDateRaw !== '') {
        if (strtotime($exactDateRaw) === false) {
            apiResponse(400, 'Invalid date format.');
        }
        $exactDateYmd = date('Y-m-d', strtotime($exactDateRaw));
        $sDate = $exactDateYmd;
        $eDate = $exactDateYmd;
    } elseif ($startDateRaw !== '' || $endDateRaw !== '') {
        if ($startDateRaw !== '') {
            if (strtotime($startDateRaw) === false) {
                apiResponse(400, 'Invalid start_date format.');
            }
            $sDate = date('Y-m-d', strtotime($startDateRaw));
        }
        if ($endDateRaw !== '') {
            if (strtotime($endDateRaw) === false) {
                apiResponse(400, 'Invalid end_date format.');
            }
            $eDate = date('Y-m-d', strtotime($endDateRaw));
        }
    } elseif ($monthRaw !== '' || $yearRaw !== '') {
        if ($yearRaw !== '') {
            $filterYear = (int)$yearRaw;
            if ($filterYear < 1900 || $filterYear > 2100) {
                apiResponse(400, 'Invalid year. Please provide a valid 4-digit year.');
            }
        }
        if ($monthRaw !== '') {
            if (is_numeric($monthRaw)) {
                $filterMonth = (int)$monthRaw;
            } else {
                $tsMonth = strtotime("1 {$monthRaw} 2026");
                $filterMonth = ($tsMonth !== false) ? (int)date('n', $tsMonth) : 0;
            }
            if ($filterMonth < 1 || $filterMonth > 12) {
                apiResponse(400, 'Invalid month. Please provide month between 1 and 12 (or valid month name).');
            }
            if ($filterYear === 0) {
                $filterYear = (int)date('Y');
            }
        }

        if ($filterMonth > 0 && $filterYear > 0) {
            $sDate = sprintf('%04d-%02d-01', $filterYear, $filterMonth);
            $eDate = date('Y-m-t', strtotime($sDate));
        } elseif ($filterYear > 0) {
            $sDate = sprintf('%04d-01-01', $filterYear);
            $eDate = sprintf('%04d-12-31', $filterYear);
        }
    }

    $invDateWhere = "";
    $purDateWhere = "";
    if ($sDate !== '') {
        $invDateWhere .= " AND q.invoice_date >= '{$sDate}'";
        $purDateWhere .= " AND q.purchase_date >= '{$sDate}'";
    }
    if ($eDate !== '') {
        $invDateWhere .= " AND q.invoice_date <= '{$eDate}'";
        $purDateWhere .= " AND q.purchase_date <= '{$eDate}'";
    }

    // Only include invoices/purchases generated AFTER gst_applicable was enabled (gst_enabled_at)
    $gstEnabledAt = trim((string)($company['gst_enabled_at'] ?? ''));
    $gstSinceCond = "";
    if ($gstEnabledAt !== '' && $gstEnabledAt !== '0000-00-00 00:00:00') {
        $safeGstEnabledAt = mysqli_real_escape_string($ai_conn, $gstEnabledAt);
        $gstSinceCond = " AND q.created_at >= '{$safeGstEnabledAt}'";
    }

    $rawList = [];
    $salesCount = 0;
    $purchaseCount = 0;
    $salesGrand = 0.00;
    $purchaseGrand = 0.00;

    require_once __DIR__ . '/../includes/server-pdf-generator.php';

    // Fetch Sales Invoices (when party_status is 'Sales' or All)
    if ($partyStatusFilter === '' || $partyStatusFilter === 'Sales') {
        $invQry = "SELECT q.id, q.party_id, COALESCE(NULLIF(q.party_name, ''), p.party_name, '') AS party_name,
                          COALESCE(NULLIF(q.gst_no, ''), p.gst_no, '') AS party_gst_no,
                          q.invoice_no AS voucher_no, q.invoice_date AS tx_date, q.gst_type,
                          q.total_amount, q.cgst_amount, q.sgst_amount, q.igst_amount, q.tax_amount,
                          q.grand_total, q.payment_status, q.pdf_url
                   FROM tbl_invoice q
                   LEFT JOIN tbl_party p ON q.party_id = p.id
                   WHERE q.company_id = {$company_id} AND q.status = 'active' AND q.payment_status = 'Paid' {$gstSinceCond} {$partyCond} {$invDateWhere}
                   ORDER BY q.invoice_date ASC, q.id ASC";
        $invoices = $ai_db->aiGetQueryObj($invQry);
        if (!empty($invoices)) {
            foreach ($invoices as $inv) {
                $docId = (int)$inv->id;
                $voucherNo = $inv->voucher_no ?? ('INV-' . $docId);
                $grand = floatval($inv->grand_total ?? 0);
                $salesCount++;
                $salesGrand += $grand;

                // Resolve or generate individual invoice PDF in uploads/invoices/
                $cleanInvSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', $voucherNo);
                $expectedRel = 'uploads/invoices/invoice_' . str_pad($docId, 2, '0', STR_PAD_LEFT) . '_' . $cleanInvSlug . '.pdf';
                $pdfRel = !empty($inv->pdf_url) ? ltrim($inv->pdf_url, '/') : $expectedRel;
                $diskPath = dirname(__DIR__) . '/' . $pdfRel;

                if ((!file_exists($diskPath) || filesize($diskPath) < 500) && file_exists(dirname(__DIR__) . '/' . $expectedRel) && filesize(dirname(__DIR__) . '/' . $expectedRel) >= 500) {
                    $pdfRel = $expectedRel;
                    $diskPath = dirname(__DIR__) . '/' . $pdfRel;
                }

                if (!file_exists($diskPath) || filesize($diskPath) < 500) {
                    $genPath = generateDocumentPdfServerSide($docId, 'invoice');
                    if (!empty($genPath) && file_exists(dirname(__DIR__) . '/' . ltrim($genPath, '/'))) {
                        $pdfRel = ltrim($genPath, '/');
                        $diskPath = dirname(__DIR__) . '/' . $pdfRel;
                    }
                }

                $rawList[] = [
                    'id'             => $docId,
                    'party_status'   => 'Sales',
                    'party_id'       => (int)$inv->party_id,
                    'party_name'     => $inv->party_name ?? '',
                    'gst_no'         => $inv->party_gst_no ?? '',
                    'voucher_no'     => $voucherNo,
                    'date'           => $inv->tx_date ?? '',
                    'gst_type'       => $inv->gst_type ?? 'with_gst',
                    'taxable_amount' => floatval($inv->total_amount ?? 0),
                    'cgst_amount'    => floatval($inv->cgst_amount ?? 0),
                    'sgst_amount'    => floatval($inv->sgst_amount ?? 0),
                    'igst_amount'    => floatval($inv->igst_amount ?? 0),
                    'tax_amount'     => floatval($inv->tax_amount ?? 0),
                    'grand_total'    => $grand,
                    'payment_status' => $inv->payment_status ?? 'Pending',
                    'pdf_rel'        => file_exists($diskPath) ? $pdfRel : '',
                    'pdf_disk'       => file_exists($diskPath) ? $diskPath : ''
                ];
            }
        }
    }

    // Fetch Purchase Bills (when party_status is 'Purchase' or All)
    if ($partyStatusFilter === '' || $partyStatusFilter === 'Purchase') {
        $purQry = "SELECT q.id, q.party_id, COALESCE(NULLIF(q.party_name, ''), p.party_name, '') AS party_name,
                          COALESCE(NULLIF(q.gst_no, ''), p.gst_no, '') AS party_gst_no,
                          q.purchase_no AS voucher_no, q.purchase_date AS tx_date, q.gst_type,
                          q.total_amount, q.cgst_amount, q.sgst_amount, q.igst_amount, q.tax_amount,
                          q.grand_total, q.payment_status, q.pdf_url
                   FROM tbl_purchase q
                   LEFT JOIN tbl_party p ON q.party_id = p.id
                   WHERE q.company_id = {$company_id} AND q.status = 'active' AND q.payment_status = 'Paid' {$gstSinceCond} {$partyCond} {$purDateWhere}
                   ORDER BY q.purchase_date ASC, q.id ASC";
        $purchases = $ai_db->aiGetQueryObj($purQry);
        if (!empty($purchases)) {
            foreach ($purchases as $pur) {
                $docId = (int)$pur->id;
                $voucherNo = $pur->voucher_no ?? ('PUR-' . $docId);
                $grand = floatval($pur->grand_total ?? 0);
                $purchaseCount++;
                $purchaseGrand += $grand;

                // Resolve or generate individual purchase PDF in uploads/purchase/
                $cleanPurSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', $voucherNo);
                $expectedRel = 'uploads/purchase/purchase_' . str_pad($docId, 2, '0', STR_PAD_LEFT) . '_' . $cleanPurSlug . '.pdf';
                $pdfRel = !empty($pur->pdf_url) ? ltrim($pur->pdf_url, '/') : $expectedRel;
                $diskPath = dirname(__DIR__) . '/' . $pdfRel;

                if ((!file_exists($diskPath) || filesize($diskPath) < 500) && file_exists(dirname(__DIR__) . '/' . $expectedRel) && filesize(dirname(__DIR__) . '/' . $expectedRel) >= 500) {
                    $pdfRel = $expectedRel;
                    $diskPath = dirname(__DIR__) . '/' . $pdfRel;
                }

                if (!file_exists($diskPath) || filesize($diskPath) < 500) {
                    $genPath = generateDocumentPdfServerSide($docId, 'purchase');
                    if (!empty($genPath) && file_exists(dirname(__DIR__) . '/' . ltrim($genPath, '/'))) {
                        $pdfRel = ltrim($genPath, '/');
                        $diskPath = dirname(__DIR__) . '/' . $pdfRel;
                    }
                }

                $rawList[] = [
                    'id'             => $docId,
                    'party_status'   => 'Purchase',
                    'party_id'       => (int)$pur->party_id,
                    'party_name'     => $pur->party_name ?? '',
                    'gst_no'         => $pur->party_gst_no ?? '',
                    'voucher_no'     => $voucherNo,
                    'date'           => $pur->tx_date ?? '',
                    'gst_type'       => $pur->gst_type ?? 'with_gst',
                    'taxable_amount' => floatval($pur->total_amount ?? 0),
                    'cgst_amount'    => floatval($pur->cgst_amount ?? 0),
                    'sgst_amount'    => floatval($pur->sgst_amount ?? 0),
                    'igst_amount'    => floatval($pur->igst_amount ?? 0),
                    'tax_amount'     => floatval($pur->tax_amount ?? 0),
                    'grand_total'    => $grand,
                    'payment_status' => $pur->payment_status ?? 'Pending',
                    'pdf_rel'        => file_exists($diskPath) ? $pdfRel : '',
                    'pdf_disk'       => file_exists($diskPath) ? $diskPath : ''
                ];
            }
        }
    }

    // Sort combined records chronologically
    usort($rawList, function ($a, $b) {
        $t1 = strtotime($a['date']);
        $t2 = strtotime($b['date']);
        if ($t1 === $t2) {
            return $a['id'] - $b['id'];
        }
        return $t1 - $t2;
    });

    $records = [];
    $pdfFilesToZip = [];
    $totTaxable = 0.00;
    $totCgst    = 0.00;
    $totSgst    = 0.00;
    $totIgst    = 0.00;
    $totTax     = 0.00;
    $totGrand   = 0.00;

    foreach ($rawList as $item) {
        $taxable = $item['taxable_amount'];
        $cgst    = $item['cgst_amount'];
        $sgst    = $item['sgst_amount'];
        $igst    = $item['igst_amount'];
        $tax     = $item['tax_amount'];
        $grand   = $item['grand_total'];

        $totTaxable += $taxable;
        $totCgst    += $cgst;
        $totSgst    += $sgst;
        $totIgst    += $igst;
        $totTax     += $tax;
        $totGrand   += $grand;

        $itemPdfUrl = !empty($item['pdf_rel']) ? (rtrim(SITE_URL, '/') . '/' . ltrim($item['pdf_rel'], '/')) : '';
        if (!empty($item['pdf_disk']) && file_exists($item['pdf_disk'])) {
            $folderInZip = ($item['party_status'] === 'Purchase') ? 'purchase' : 'sales';
            $zipEntryName = $folderInZip . '/' . basename($item['pdf_disk']);
            $pdfFilesToZip[$item['pdf_disk']] = $zipEntryName;
        }

        $records[] = [
            'id'                    => $item['id'],
            'party_status'          => $item['party_status'],
            'party_id'              => $item['party_id'],
            'party_name'            => $item['party_name'],
            'gst_no'                => $item['gst_no'],
            'voucher_no'            => $item['voucher_no'],
            'date'                  => $item['date'],
            'date_formatted'        => !empty($item['date']) ? date('d-m-Y', strtotime($item['date'])) : '',
            'gst_type'              => $item['gst_type'],
            'taxable_amount'        => round($taxable, 2),
            'taxable_formatted'     => '₹' . number_format($taxable, 2),
            'cgst_amount'           => round($cgst, 2),
            'cgst_formatted'        => '₹' . number_format($cgst, 2),
            'sgst_amount'           => round($sgst, 2),
            'sgst_formatted'        => '₹' . number_format($sgst, 2),
            'igst_amount'           => round($igst, 2),
            'igst_formatted'        => '₹' . number_format($igst, 2),
            'tax_amount'            => round($tax, 2),
            'tax_formatted'         => '₹' . number_format($tax, 2),
            'grand_total'           => round($grand, 2),
            'grand_total_formatted' => '₹' . number_format($grand, 2),
            'payment_status'        => $item['payment_status'],
            'pdf_url'               => $itemPdfUrl
        ];
    }

    $summaryData = [
        'total_records'            => count($records),
        'sales_count'              => $salesCount,
        'purchase_count'           => $purchaseCount,
        'total_taxable'            => round($totTaxable, 2),
        'total_taxable_formatted'  => '₹' . number_format($totTaxable, 2),
        'total_cgst'               => round($totCgst, 2),
        'total_cgst_formatted'     => '₹' . number_format($totCgst, 2),
        'total_sgst'               => round($totSgst, 2),
        'total_sgst_formatted'     => '₹' . number_format($totSgst, 2),
        'total_igst'               => round($totIgst, 2),
        'total_igst_formatted'     => '₹' . number_format($totIgst, 2),
        'total_tax'                => round($totTax, 2),
        'total_tax_formatted'      => '₹' . number_format($totTax, 2),
        'grand_total'              => round($totGrand, 2),
        'grand_total_formatted'    => '₹' . number_format($totGrand, 2),
        'sales_total'              => round($salesGrand, 2),
        'sales_total_formatted'    => '₹' . number_format($salesGrand, 2),
        'purchase_total'           => round($purchaseGrand, 2),
        'purchase_total_formatted' => '₹' . number_format($purchaseGrand, 2)
    ];

    $filterData = [
        'party_status' => $partyStatusFilter !== '' ? $partyStatusFilter : 'All',
        'date'         => $exactDateYmd !== '' ? $exactDateYmd : null,
        'start_date'   => $sDate !== '' ? $sDate : null,
        'end_date'     => $eDate !== '' ? $eDate : null,
        'month'        => $filterMonth > 0 ? $filterMonth : null,
        'year'         => $filterYear > 0 ? $filterYear : null
    ];

    // Build ZIP archive containing all filtered invoice/purchase PDFs (sales/ and purchase/ folders)
    $fullZipUrl = '';
    $addedToZipCount = 0;
    if (!empty($pdfFilesToZip) && class_exists('ZipArchive')) {
        $zipDir = dirname(__DIR__) . '/uploads/ca-export/';
        if (!is_dir($zipDir)) {
            @mkdir($zipDir, 0777, true);
        }

        $typeSlug = preg_replace('/[^a-zA-Z0-9_]/', '_', strtolower($filterData['party_status']));
        if ($typeSlug === '') $typeSlug = 'all';
        $zipSuffix = '';
        if (!empty($sDate) || !empty($eDate)) {
            $sPart = !empty($sDate) ? date('Ymd', strtotime($sDate)) : 'start';
            $ePart = !empty($eDate) ? date('Ymd', strtotime($eDate)) : 'end';
            $zipSuffix = '_' . $sPart . '_' . $ePart;
        } elseif ($filterMonth > 0 && $filterYear > 0) {
            $zipSuffix = '_' . sprintf('%04d%02d', $filterYear, $filterMonth);
        } elseif ($filterYear > 0) {
            $zipSuffix = '_' . $filterYear;
        }

        $zipFileName = 'ca_export_c' . str_pad($company_id, 2, '0', STR_PAD_LEFT) . '_' . $typeSlug . $zipSuffix . '.zip';
        $zipTargetFile = $zipDir . $zipFileName;

        $zip = new ZipArchive();
        if ($zip->open($zipTargetFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach ($pdfFilesToZip as $diskPdf => $entryName) {
                if (file_exists($diskPdf)) {
                    $zip->addFile($diskPdf, $entryName);
                    $addedToZipCount++;
                }
            }
            $zip->close();

            if ($addedToZipCount > 0 && file_exists($zipTargetFile) && filesize($zipTargetFile) > 0) {
                $fullZipUrl = rtrim(SITE_URL, '/') . '/uploads/ca-export/' . $zipFileName;
            }
        }
    }

    apiResponse(200, 'CA export data retrieved successfully.', [
        'company_id'     => $company_id,
        'company_name'   => $company['company_name'] ?? '',
        'company_gst_no' => $company['gst_no'] ?? '',
        'gst_applicable' => 1,
        'gst_enabled_at' => !empty($gstEnabledAt) ? $gstEnabledAt : null,
        'filters'        => $filterData,
        'sales_count'    => $salesCount,
        'purchase_count' => $purchaseCount,
        'zip_url'        => $fullZipUrl,
        'zip_file_count' => $addedToZipCount
    ]);
}

apiResponse(404, 'Invalid API action.');
