<?php
include('includes/header.php');

$page_nm = 'About App';
$err_msg = '';
$success_msg = '';

if (isset($_GET['msg']) && $_GET['msg'] == '2') {
    $success_msg = 'About App settings updated successfully!';
}

// Ensure tbl_settings and required About App / App Configuration keys exist
$ai_conn->query("CREATE TABLE IF NOT EXISTS `tbl_settings` (
    `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `setting_key` varchar(100) NOT NULL UNIQUE,
    `setting_value` longtext DEFAULT NULL,
    `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$aboutDefaultKeys = [
    'app_name'            => 'OC-GST Invoice',
    'support_email'       => 'support@mail.com',
    'privacy_policy'      => '',
    'terms_conditions'    => '',
    'latest_version'      => '1.0.0',
    'is_maintenance_mode' => '0',
    'maintenance_title'   => 'Under Maintenance',
    'maintenance_message' => 'Our app is currently under maintenance. We will be back shortly.',
    'app_update_url'      => 'https://play.google.com/store/apps/details?id=com.ocgst.invoice'
];

$ai_conn->query("DELETE FROM `tbl_settings` WHERE `setting_key` = 'app_logo'");

$insStmt = $ai_conn->prepare("INSERT IGNORE INTO `tbl_settings` (`setting_key`, `setting_value`) VALUES (?, ?)");
if ($insStmt) {
    foreach ($aboutDefaultKeys as $defKey => $defVal) {
        $insStmt->bind_param('ss', $defKey, $defVal);
        $insStmt->execute();
    }
    $insStmt->close();
}

// Fetch existing settings from tbl_settings
$settingsMap = $aboutDefaultKeys;
$settingRows = $ai_db->aiGetQueryObj("SELECT setting_key, setting_value FROM tbl_settings WHERE setting_key IN ('app_name','support_email','privacy_policy','terms_conditions','latest_version','app_version','is_maintenance_mode','maintenance_title','maintenance_message','app_update_url')");
if (!empty($settingRows)) {
    $rawDbMap = [];
    foreach ($settingRows as $row) {
        $rawDbMap[$row->setting_key] = $row->setting_value ?? '';
    }
    foreach ($aboutDefaultKeys as $k => $defVal) {
        if ($k === 'latest_version') {
            $settingsMap[$k] = ($rawDbMap['latest_version'] ?? '') !== '' ? $rawDbMap['latest_version'] : (($rawDbMap['app_version'] ?? '') !== '' ? $rawDbMap['app_version'] : $defVal);
        } elseif (array_key_exists($k, $rawDbMap)) {
            $settingsMap[$k] = $rawDbMap[$k];
        }
    }
}

$canEditAbout = true;
if (isset($ai_page_perm) && is_array($ai_page_perm) && ($ai_page_perm['user_type'] ?? '') === 'user') {
    $canEditAbout = !empty($ai_page_perm['can_edit']) || !empty($ai_page_perm['can_add']);
}

// ===================== UPDATE SETTINGS =====================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['btn_submit'])) {
    if (!$canEditAbout) {
        $err_msg = 'You do not have permission to update About App settings.';
    } else {
        $appName            = trim((string)($_POST['app_name'] ?? ''));
        $supportEmail       = trim((string)($_POST['support_email'] ?? ''));
        $privacyPolicy      = trim((string)($_POST['privacy_policy'] ?? ''));
        $termsConditions    = trim((string)($_POST['terms_conditions'] ?? ''));
        $latestVersion      = trim((string)($_POST['latest_version'] ?? ''));
        $isMaintenanceMode  = (($_POST['is_maintenance_mode'] ?? '0') === '1') ? '1' : '0';
        $maintenanceTitle   = trim((string)($_POST['maintenance_title'] ?? ''));
        $maintenanceMessage = trim((string)($_POST['maintenance_message'] ?? ''));
        $appUpdateUrl       = trim((string)($_POST['app_update_url'] ?? ''));

        if ($appName === '') {
            $err_msg = 'App Name is required!';
        } elseif ($latestVersion === '') {
            $err_msg = 'Latest Version is required!';
        } elseif ($supportEmail !== '' && !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            $err_msg = 'Please enter a valid Support Email Address!';
        } elseif ($appUpdateUrl !== '' && !filter_var($appUpdateUrl, FILTER_VALIDATE_URL)) {
            $err_msg = 'Please enter a valid App Update URL!';
        }

        if ($err_msg === '') {
            $valuesToSave = [
                'app_name'            => $appName,
                'support_email'       => $supportEmail,
                'privacy_policy'      => $privacyPolicy,
                'terms_conditions'    => $termsConditions,
                'latest_version'      => $latestVersion,
                'app_version'         => $latestVersion,
                'is_maintenance_mode' => $isMaintenanceMode,
                'maintenance_title'   => $maintenanceTitle,
                'maintenance_message' => $maintenanceMessage,
                'app_update_url'      => $appUpdateUrl
            ];

            $updStmt = $ai_conn->prepare("INSERT INTO `tbl_settings` (`setting_key`, `setting_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_at` = NOW()");
            if ($updStmt) {
                foreach ($valuesToSave as $k => $v) {
                    $updStmt->bind_param('ss', $k, $v);
                    $updStmt->execute();
                }
                $updStmt->close();
                $ai_core->aiGoPage('about-app.php?msg=2');
                exit;
            } else {
                $err_msg = 'Database error while updating settings: ' . $ai_conn->error;
            }
        }

        // Preserve posted values on validation error
        $settingsMap['app_name']            = $appName;
        $settingsMap['support_email']       = $supportEmail;
        $settingsMap['privacy_policy']      = $privacyPolicy;
        $settingsMap['terms_conditions']    = $termsConditions;
        $settingsMap['latest_version']      = $latestVersion;
        $settingsMap['is_maintenance_mode'] = $isMaintenanceMode;
        $settingsMap['maintenance_title']   = $maintenanceTitle;
        $settingsMap['maintenance_message'] = $maintenanceMessage;
        $settingsMap['app_update_url']      = $appUpdateUrl;
    }
}
?>

<body>
    <div class="layout-wrapper layout-content-navbar">
        <div class="layout-container">
            <?php include('sidebar.php'); ?>

            <div class="layout-page">
                <?php include('navbar.php'); ?>

                <div class="content-wrapper">
                    <div class="container-xxl flex-grow-1 container-p-y">
                        <h4 class="py-3 mb-4">
                            <span class="text-muted fw-light">Settings /</span> <?= htmlspecialchars($page_nm) ?>
                        </h4>

                        <div class="row">
                            <div class="col-12">
                                <div class="card mb-4">
                                    <div class="card-header border-bottom d-flex justify-content-between align-items-center py-3">
                                        <h5 class="mb-0 fw-bold">
                                            <i class="ti ti-info-circle me-2 text-primary"></i>About App &amp; Configuration Settings
                                        </h5>
                                    </div>

                                    <form class="card-body pt-4" id="aboutAppForm" method="post" action="about-app.php">

                                        <div class="row g-3">
                                            <!-- App Name -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold" for="app_name">
                                                    App Name <span class="text-danger">*</span>
                                                </label>
                                                <input type="text"
                                                    name="app_name"
                                                    id="app_name"
                                                    class="form-control"
                                                    placeholder="e.g. OC-GST Invoice"
                                                    value="<?= htmlspecialchars($settingsMap['app_name'] ?? '') ?>"
                                                    required>
                                            </div>

                                            <!-- Latest Version -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold" for="latest_version">
                                                    Latest Version <span class="text-danger">*</span>
                                                </label>
                                                <input type="text"
                                                    name="latest_version"
                                                    id="latest_version"
                                                    class="form-control"
                                                    placeholder="e.g. 1.0.0"
                                                    value="<?= htmlspecialchars($settingsMap['latest_version'] ?? '') ?>"
                                                    required>
                                            </div>

                                            <!-- Support Email -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold" for="support_email">
                                                    Support Email
                                                </label>
                                                <input type="email"
                                                    name="support_email"
                                                    id="support_email"
                                                    class="form-control"
                                                    placeholder="e.g. support@mail.com"
                                                    value="<?= htmlspecialchars($settingsMap['support_email'] ?? '') ?>">
                                            </div>

                                            <!-- Privacy Policy -->
                                            <div class="col-md-6 mt-3">
                                                <label class="form-label fw-semibold" for="privacy_policy">
                                                    <i class="ti ti-shield-lock me-1 text-primary"></i> Privacy Policy
                                                </label>
                                                <input type="text"
                                                    name="privacy_policy"
                                                    id="privacy_policy"
                                                    class="form-control"
                                                    placeholder="e.g. https://oc-gst.oceanhub.co.in/"
                                                    value="<?= htmlspecialchars($settingsMap['privacy_policy'] ?? '') ?>">
                                            </div>

                                            <!-- Terms & Conditions -->
                                            <div class="col-md-6 mt-3">
                                                <label class="form-label fw-semibold" for="terms_conditions">
                                                    <i class="ti ti-file-text me-1 text-primary"></i> Terms &amp; Conditions
                                                </label>
                                                <input type="text"
                                                    name="terms_conditions"
                                                    id="terms_conditions"
                                                    class="form-control"
                                                    placeholder="e.g. https://oc-gst.oceanhub.co.in/"
                                                    value="<?= htmlspecialchars($settingsMap['terms_conditions'] ?? '') ?>">
                                            </div>

                                            <!-- App Update URL -->
                                            <div class="col-md-6 mt-3">
                                                <label class="form-label fw-semibold" for="app_update_url">
                                                    <i class="ti ti-brand-google-play me-1 text-primary"></i> App Update URL
                                                </label>
                                                <input type="text"
                                                    name="app_update_url"
                                                    id="app_update_url"
                                                    class="form-control"
                                                    placeholder="e.g. https://play.google.com/store/apps/details?id=com.ocgst.invoice"
                                                    value="<?= htmlspecialchars($settingsMap['app_update_url'] ?? '') ?>">
                                            </div>

                                            <!-- Is Maintenance Mode -->
                                            <div class="col-md-3 mt-3">
                                                <label class="form-label fw-semibold" for="is_maintenance_mode">
                                                    <i class="ti ti-tool me-1 text-primary"></i> Maintenance Mode
                                                </label>
                                                <select name="is_maintenance_mode" id="is_maintenance_mode" class="form-select">
                                                    <option value="0" <?= ((int)($settingsMap['is_maintenance_mode'] ?? 0) !== 1) ? 'selected' : '' ?>>No (False)</option>
                                                    <option value="1" <?= ((int)($settingsMap['is_maintenance_mode'] ?? 0) === 1) ? 'selected' : '' ?>>Yes (True)</option>
                                                </select>
                                            </div>

                                            <!-- Maintenance Title -->
                                            <div class="col-md-3 mt-3">
                                                <label class="form-label fw-semibold" for="maintenance_title">
                                                    Maintenance Title
                                                </label>
                                                <input type="text"
                                                    name="maintenance_title"
                                                    id="maintenance_title"
                                                    class="form-control"
                                                    placeholder="e.g. Under Maintenance"
                                                    value="<?= htmlspecialchars($settingsMap['maintenance_title'] ?? '') ?>">
                                            </div>

                                            <!-- Maintenance Message -->
                                            <div class="col-12 mt-3">
                                                <label class="form-label fw-semibold" for="maintenance_message">
                                                    Maintenance Message
                                                </label>
                                                <textarea name="maintenance_message"
                                                    id="maintenance_message"
                                                    class="form-control"
                                                    rows="3"
                                                    placeholder="e.g. Our app is currently under maintenance. We will be back shortly."><?= htmlspecialchars($settingsMap['maintenance_message'] ?? '') ?></textarea>
                                            </div>
                                        </div>

                                        <div class="pt-4">
                                            <?php if ($canEditAbout) { ?>
                                                <button type="submit" name="btn_submit" class="btn btn-primary me-sm-3 me-1 waves-effect waves-light" id="btnSubmitAbout">
                                                    <i class="ti ti-device-floppy me-1"></i> Save Settings
                                                </button>
                                            <?php } ?>
                                            <a href="dashboard.php" class="btn btn-label-secondary waves-effect">Cancel</a>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php include('includes/footer.php'); ?>
                    <div class="content-backdrop fade"></div>
                </div>
            </div>
        </div>

        <div class="layout-overlay layout-menu-toggle"></div>
        <div class="drag-target"></div>
    </div>

    <?php include('includes/footer_js.php'); ?>

    <script>
        $(document).ready(function() {
            $('#aboutAppForm').on('submit', function(e) {
                var appName = $.trim($('#app_name').val());
                var latestVersion = $.trim($('#latest_version').val());
                var email = $.trim($('#support_email').val());

                if (appName === '') {
                    e.preventDefault();
                    Swal.fire({ icon: 'error', title: 'Validation Error!', text: 'App Name is required!', toast: true, position: 'top-end', showConfirmButton: false, timer: 3500 });
                    $('#app_name').focus();
                    return false;
                }
                if (latestVersion === '') {
                    e.preventDefault();
                    Swal.fire({ icon: 'error', title: 'Validation Error!', text: 'Latest Version is required!', toast: true, position: 'top-end', showConfirmButton: false, timer: 3500 });
                    $('#latest_version').focus();
                    return false;
                }
                if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                    e.preventDefault();
                    Swal.fire({ icon: 'error', title: 'Validation Error!', text: 'Please enter a valid Support Email Address!', toast: true, position: 'top-end', showConfirmButton: false, timer: 3500 });
                    $('#support_email').focus();
                    return false;
                }
            });
        });
    </script>

    <?php if (!empty($err_msg)) { ?>
        <script>
            document.addEventListener("DOMContentLoaded", function() {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'error',
                        title: 'Validation Error!',
                        text: <?= json_encode($err_msg) ?>,
                        toast: true,
                        position: 'top-end',
                        showConfirmButton: false,
                        timer: 4000,
                        timerProgressBar: true
                    });
                } else {
                    alert(<?= json_encode($err_msg) ?>);
                }
            });
        </script>
    <?php } ?>

    <?php if (!empty($success_msg)) { ?>
        <script>
            document.addEventListener("DOMContentLoaded", function() {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'success',
                        title: 'Success!',
                        text: <?= json_encode($success_msg) ?>,
                        toast: true,
                        position: 'top-end',
                        showConfirmButton: false,
                        timer: 3500,
                        timerProgressBar: true
                    });
                } else {
                    alert(<?= json_encode($success_msg) ?>);
                }
            });
        </script>
    <?php } ?>
</body>

</html>
