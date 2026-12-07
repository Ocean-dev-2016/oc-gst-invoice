<?php
include('includes/header.php');

$page_nm = 'About App';
$err_msg = '';
$success_msg = '';

if (isset($_GET['msg']) && $_GET['msg'] == '2') {
    $success_msg = 'About App settings updated successfully!';
}

// Ensure tbl_settings and required About App keys exist
$ai_conn->query("CREATE TABLE IF NOT EXISTS `tbl_settings` (
    `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `setting_key` varchar(100) NOT NULL UNIQUE,
    `setting_value` longtext DEFAULT NULL,
    `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$aboutDefaultKeys = [
    'app_logo'       => '',
    'app_name'       => 'OC-GST Invoice',
    'app_version'    => '1.0.0',
    'support_email'  => 'info@mail.com',
    'privacy_policy' => ''
];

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
$settingRows = $ai_db->aiGetQueryObj("SELECT setting_key, setting_value FROM tbl_settings WHERE setting_key IN ('app_logo','app_name','app_version','support_email','privacy_policy')");
if (!empty($settingRows)) {
    foreach ($settingRows as $row) {
        $settingsMap[$row->setting_key] = $row->setting_value ?? '';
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
        $appName       = trim((string)($_POST['app_name'] ?? ''));
        $appVersion    = trim((string)($_POST['app_version'] ?? ''));
        $supportEmail  = trim((string)($_POST['support_email'] ?? ''));
        $privacyPolicy = trim((string)($_POST['privacy_policy'] ?? ''));
        $removeLogo    = (($_POST['remove_logo'] ?? '0') === '1');
        $newLogoPath   = (string)($settingsMap['app_logo'] ?? '');

        if ($appName === '') {
            $err_msg = 'App Name is required!';
        } elseif ($appVersion === '') {
            $err_msg = 'App Version is required!';
        } elseif ($supportEmail !== '' && !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            $err_msg = 'Please enter a valid Email Address!';
        }

        if ($err_msg === '') {
            $uploadRelDir = 'uploads/settings/';
            $uploadAbsDir = __DIR__ . '/' . $uploadRelDir;

            if ($removeLogo && $newLogoPath !== '') {
                $oldAbs = __DIR__ . '/' . ltrim($newLogoPath, '/');
                if (is_file($oldAbs)) {
                    @unlink($oldAbs);
                }
                $newLogoPath = '';
            }

            if (isset($_FILES['app_logo']) && $_FILES['app_logo']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['app_logo']['error'] !== UPLOAD_ERR_OK) {
                    $err_msg = 'Failed to upload App Logo. Please try again.';
                } else {
                    $ext = strtolower(pathinfo($_FILES['app_logo']['name'], PATHINFO_EXTENSION));
                    $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'svg'];
                    if (!in_array($ext, $allowedExt, true)) {
                        $err_msg = 'Invalid App Logo format! Allowed: JPG, JPEG, PNG, WEBP, SVG.';
                    } else {
                        if (!is_dir($uploadAbsDir)) {
                            @mkdir($uploadAbsDir, 0777, true);
                        }
                        $fileName = 'app_logo_' . time() . '_' . rand(100, 999) . '.' . $ext;
                        $destPath = $uploadAbsDir . $fileName;
                        if (move_uploaded_file($_FILES['app_logo']['tmp_name'], $destPath)) {
                            if ($newLogoPath !== '') {
                                $oldAbs = __DIR__ . '/' . ltrim($newLogoPath, '/');
                                if (is_file($oldAbs)) {
                                    @unlink($oldAbs);
                                }
                            }
                            $newLogoPath = $uploadRelDir . $fileName;
                        } else {
                            $err_msg = 'Unable to save uploaded App Logo file.';
                        }
                    }
                }
            }
        }

        if ($err_msg === '') {
            $valuesToSave = [
                'app_logo'       => $newLogoPath,
                'app_name'       => $appName,
                'app_version'    => $appVersion,
                'support_email'  => $supportEmail,
                'privacy_policy' => $privacyPolicy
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
        $settingsMap['app_name']       = $appName;
        $settingsMap['app_version']    = $appVersion;
        $settingsMap['support_email']  = $supportEmail;
        $settingsMap['privacy_policy'] = $privacyPolicy;
        $settingsMap['app_logo']       = $newLogoPath;
    }
}

$currentLogo     = (string)($settingsMap['app_logo'] ?? '');
$currentLogoUrl  = $currentLogo !== '' ? rtrim(SITE_URL, '/') . '/' . ltrim($currentLogo, '/') : '';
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
                                            <i class="ti ti-info-circle me-2 text-primary"></i>About App Settings
                                        </h5>
                                    </div>

                                    <form class="card-body pt-4" id="aboutAppForm" method="post" action="about-app.php" enctype="multipart/form-data">
                                        <input type="hidden" name="remove_logo" id="remove_logo" value="0">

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

                                            <!-- App Version -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold" for="app_version">
                                                    App Version <span class="text-danger">*</span>
                                                </label>
                                                <input type="text"
                                                    name="app_version"
                                                    id="app_version"
                                                    class="form-control"
                                                    placeholder="e.g. 1.0.0"
                                                    value="<?= htmlspecialchars($settingsMap['app_version'] ?? '') ?>"
                                                    required>
                                            </div>

                                            <!-- Email -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-semibold" for="support_email">
                                                    Email Address
                                                </label>
                                                <input type="email"
                                                    name="support_email"
                                                    id="support_email"
                                                    class="form-control"
                                                    placeholder="e.g. info@mail.com"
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
                                                    placeholder="Enter privacy policy URL or text..."
                                                    value="<?= htmlspecialchars($settingsMap['privacy_policy'] ?? '') ?>">
                                            </div>

                                            <!-- App Logo -->
                                            <div class="col-md-6 mt-3">
                                                <label class="form-label fw-semibold" for="appLogoInput">
                                                    <i class="ti ti-photo me-1 text-primary"></i> App Logo
                                                </label>
                                                <input type="file"
                                                    name="app_logo"
                                                    id="appLogoInput"
                                                    class="form-control"
                                                    accept="image/png,image/jpeg,image/jpg,image/webp,image/svg+xml">
                                                <small class="text-muted d-block mt-1">Allowed: PNG, JPG, JPEG, WEBP, SVG.</small>

                                                <div class="mt-2 p-3 bg-light border rounded text-center position-relative" style="min-height: 120px; display: flex; flex-direction: column; align-items: center; justify-content: center;">
                                                    <button type="button"
                                                        id="btnRemoveLogo"
                                                        class="btn btn-sm btn-label-danger position-absolute"
                                                        style="top: 8px; right: 8px; <?= ($currentLogoUrl === '') ? 'display:none;' : '' ?>"
                                                        title="Remove Logo">
                                                        <i class="ti ti-trash ti-xs me-1"></i> Remove
                                                    </button>
                                                    <span class="text-muted small mb-2" id="appLogoPreviewTitle" style="<?= ($currentLogoUrl === '') ? 'display:none;' : '' ?>">Current App Logo:</span>
                                                    <img id="appLogoPreview"
                                                        src="<?= htmlspecialchars($currentLogoUrl) ?>"
                                                        alt="App Logo Preview"
                                                        style="max-height: 80px; max-width: 220px; object-fit: contain; <?= ($currentLogoUrl === '') ? 'display:none;' : '' ?>">
                                                    <div id="appLogoPlaceholder" class="text-muted" style="<?= ($currentLogoUrl !== '') ? 'display:none;' : '' ?>">
                                                        <i class="ti ti-photo-off fs-2 d-block text-secondary"></i>
                                                        <span class="small">No App Logo uploaded yet</span>
                                                    </div>
                                                </div>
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
            $('#appLogoInput').on('change', function(e) {
                var file = e.target.files[0];
                if (file) {
                    $('#remove_logo').val('0');
                    var reader = new FileReader();
                    reader.onload = function(evt) {
                        $('#appLogoPreview').attr('src', evt.target.result).show();
                        $('#appLogoPreviewTitle').text('Selected App Logo Preview:').show();
                        $('#appLogoPlaceholder').hide();
                        $('#btnRemoveLogo').show();
                    };
                    reader.readAsDataURL(file);
                }
            });

            $('#btnRemoveLogo').on('click', function() {
                $('#appLogoInput').val('');
                $('#remove_logo').val('1');
                $('#appLogoPreview').attr('src', '').hide();
                $('#appLogoPreviewTitle').hide();
                $('#appLogoPlaceholder').show();
                $(this).hide();
            });

            $('#aboutAppForm').on('submit', function(e) {
                var appName = $.trim($('#app_name').val());
                var appVersion = $.trim($('#app_version').val());
                var email = $.trim($('#support_email').val());

                if (appName === '') {
                    e.preventDefault();
                    Swal.fire({ icon: 'error', title: 'Validation Error!', text: 'App Name is required!', toast: true, position: 'top-end', showConfirmButton: false, timer: 3500 });
                    $('#app_name').focus();
                    return false;
                }
                if (appVersion === '') {
                    e.preventDefault();
                    Swal.fire({ icon: 'error', title: 'Validation Error!', text: 'App Version is required!', toast: true, position: 'top-end', showConfirmButton: false, timer: 3500 });
                    $('#app_version').focus();
                    return false;
                }
                if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                    e.preventDefault();
                    Swal.fire({ icon: 'error', title: 'Validation Error!', text: 'Please enter a valid Email Address!', toast: true, position: 'top-end', showConfirmButton: false, timer: 3500 });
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
