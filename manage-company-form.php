<?php
include('includes/header.php');
require_once __DIR__ . '/includes/company-logo-migrate.php';
require_once __DIR__ . '/includes/image-transparent-helper.php';

$page_nm = 'Company';
$table = 'tbl_company';
$redirection_url = 'manage-company-list.php';

error_reporting(E_ALL);

$mode = $_REQUEST['mode'] ?? 'add';
$id = isset($_REQUEST['id']) ? intval($_REQUEST['id']) : 0;

$err_msg = '';
$categoryData = null;

function validatePasswordComplexity($password, $confirm_password)
{
    if (empty($password)) return '';
    if (strlen($password) < 8) {
        return "Password must be at least 8 characters long!";
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return "Password must contain at least 1 uppercase letter!";
    }
    if (!preg_match('/[0-9]/', $password)) {
        return "Password must contain at least 1 number!";
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        return "Password must contain at least 1 special character!";
    }
    if ($password !== $confirm_password) {
        return "Password and Confirm Password do not match!";
    }
    return '';
}

// Fetch active states for dropdown
$states = $ai_db->aiGetQueryObj("SELECT id, state_name, state_code FROM tbl_state WHERE status='active' ORDER BY order_no ASC, state_name ASC");
$templates = $ai_db->aiGetQueryObj("SELECT id, template_name, preview_image, is_premium FROM tbl_invoice_templates WHERE status='active' ORDER BY id ASC");

// ===================== ADD =====================
if ($mode === 'add' && ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_POST['btn_submit']))) {
    $company_name = addslashes(trim($_POST['company_name'] ?? ''));
    $gst_applicable = isset($_POST['gst_applicable']) ? intval($_POST['gst_applicable']) : 0;
    $gst_no = ($gst_applicable === 1) ? addslashes(trim($_POST['gst_no'] ?? '')) : '';
    $pan_no = addslashes(strtoupper(trim($_POST['pan_no'] ?? '')));
    $state_id = intval($_POST['state_id'] ?? 0);
    $city_id = intval($_POST['city_id'] ?? 0);
    $pincode = addslashes(trim($_POST['pincode'] ?? ''));
    $address = addslashes(trim($_POST['address'] ?? ''));
    $owner_name = addslashes(trim($_POST['owner_name'] ?? ''));
    $mobile_no = addslashes(trim($_POST['mobile_no'] ?? ''));
    $email = addslashes(trim($_POST['email'] ?? ''));
    $username = addslashes(trim($_POST['username'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $order_no = intval($_POST['order_no'] ?? 0);
    $status = $_POST['status'] ?? 'deactive';

    $pass_err = validatePasswordComplexity($password, $confirm_password);

    if (empty($company_name)) {
        $err_msg = "Company Name is required!";
    } elseif ($gst_applicable === 1 && empty($gst_no)) {
        $err_msg = "GST Number is required when GST is Applicable!";
    } elseif ($gst_applicable === 1 && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        $err_msg = "Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5)!";
    } elseif (!empty($pan_no) && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/', $pan_no)) {
        $err_msg = "PAN Number must be valid 10-character alphanumeric (e.g. ABCDE1234F)!";
    } elseif (!empty($pincode) && !preg_match('/^[0-9]{6}$/', $pincode)) {
        $err_msg = "Pincode must be exactly 6 digits!";
    } elseif (!empty($mobile_no) && !preg_match('/^[0-9]{10}$/', $mobile_no)) {
        $err_msg = "Mobile Number must be exactly 10 digits!";
    } elseif (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err_msg = "Please enter a valid Email Address!";
    } elseif (!empty($pass_err)) {
        $err_msg = $pass_err;
    } else {
        // Check duplicate
        $dup_conds = [];
        if (!empty($gst_no)) $dup_conds[] = "LOWER(gst_no)='" . strtolower($gst_no) . "'";
        if (!empty($mobile_no)) $dup_conds[] = "mobile_no='" . $mobile_no . "'";
        if (!empty($email)) $dup_conds[] = "LOWER(email)='" . strtolower($email) . "'";
        if (!empty($username)) $dup_conds[] = "LOWER(username)='" . strtolower($username) . "'";

        if (!empty($dup_conds)) {
            $check_dup = $ai_db->aiGetQueryObj("SELECT id, company_name, gst_no, mobile_no, email, username FROM $table WHERE (" . implode(" OR ", $dup_conds) . ") LIMIT 1");

            if (!empty($check_dup)) {
                if (!empty($gst_no) && strtolower($check_dup[0]->gst_no) === strtolower($gst_no)) {
                    $err_msg = "GST Number '$gst_no' already exists!";
                } elseif (!empty($mobile_no) && $check_dup[0]->mobile_no === $mobile_no) {
                    $err_msg = "Mobile Number '$mobile_no' already exists!";
                } elseif (!empty($email) && strtolower($check_dup[0]->email) === strtolower($email)) {
                    $err_msg = "Email Address '$email' already exists!";
                } elseif (!empty($username) && strtolower($check_dup[0]->username) === strtolower($username)) {
                    $err_msg = "Username '$username' already exists!";
                }
            }
        }

        if (empty($err_msg)) {
            $uploadDir = __DIR__ . '/uploads/company/';
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0777, true);

            $logo_path = '';
            if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'webp'])) {
                    $newLogo = 'logo_' . time() . '_' . rand(100, 999) . '.' . $ext;
                    if (move_uploaded_file($_FILES['logo']['tmp_name'], $uploadDir . $newLogo)) {
                        $logo_path = 'uploads/company/' . $newLogo;
                    }
                }
            }

            $sign_path = '';
            if (isset($_FILES['signature']) && $_FILES['signature']['error'] === UPLOAD_ERR_OK) {
                $newSign = 'sign_' . time() . '_' . rand(100, 999) . '.png';
                $destSignPath = $uploadDir . $newSign;
                if (function_exists('makeSignatureTransparent') && makeSignatureTransparent($_FILES['signature']['tmp_name'], $destSignPath)) {
                    $sign_path = 'uploads/company/' . $newSign;
                } elseif (move_uploaded_file($_FILES['signature']['tmp_name'], $destSignPath)) {
                    $sign_path = 'uploads/company/' . $newSign;
                }
            }

            $pass_hash = !empty($password) ? md5($password) : '';

            $gstEnabledVal = ($gst_applicable === 1) ? "NOW()" : "NULL";
            $add_qry = "INSERT INTO $table SET 
                company_name='" . $company_name . "',
                gst_applicable='" . $gst_applicable . "',
                gst_enabled_at=" . $gstEnabledVal . ",
                gst_no='" . $gst_no . "',
                pan_no='" . $pan_no . "',
                state_id='" . $state_id . "',
                city_id='" . $city_id . "',
                pincode='" . $pincode . "',
                address='" . $address . "',
                owner_name='" . $owner_name . "',
                mobile_no='" . $mobile_no . "',
                email='" . $email . "',
                logo='" . $logo_path . "',
                signature='" . $sign_path . "',
                username='" . $username . "',
                password='" . $pass_hash . "',
                status='" . $status . "'";

            $ai_db->aiQuery($add_qry);
            $ai_core->aiGoPage($redirection_url . '?msg=1');
            exit;
        }
    }
}

// ===================== EDIT =====================
if ($mode === 'edit' && (isset($_POST['btn_submit']) || $_SERVER['REQUEST_METHOD'] === 'POST')) {
    $company_name = addslashes(trim($_POST['company_name'] ?? ''));
    $gst_applicable = isset($_POST['gst_applicable']) ? intval($_POST['gst_applicable']) : 0;
    $gst_no = ($gst_applicable === 1) ? addslashes(trim($_POST['gst_no'] ?? '')) : '';
    $pan_no = addslashes(strtoupper(trim($_POST['pan_no'] ?? '')));
    $state_id = intval($_POST['state_id'] ?? 0);
    $city_id = intval($_POST['city_id'] ?? 0);
    $pincode = addslashes(trim($_POST['pincode'] ?? ''));
    $address = addslashes(trim($_POST['address'] ?? ''));
    $owner_name = addslashes(trim($_POST['owner_name'] ?? ''));
    $mobile_no = addslashes(trim($_POST['mobile_no'] ?? ''));
    $email = addslashes(trim($_POST['email'] ?? ''));
    $username = addslashes(trim($_POST['username'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    $order_no = intval($_POST['order_no'] ?? 0);
    $status = $_POST['status'] ?? 'deactive';

    $pass_err = validatePasswordComplexity($password, $confirm_password);

    if (empty($company_name)) {
        $err_msg = "Company Name is required!";
    } elseif ($gst_applicable === 1 && empty($gst_no)) {
        $err_msg = "GST Number is required when GST is Applicable!";
    } elseif ($gst_applicable === 1 && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i', $gst_no)) {
        $err_msg = "Please enter a valid 15-digit GST Number (e.g. 24AAAAA0000A1Z5)!";
    } elseif (!empty($pan_no) && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/', $pan_no)) {
        $err_msg = "PAN Number must be valid 10-character alphanumeric (e.g. ABCDE1234F)!";
    } elseif (!empty($pincode) && !preg_match('/^[0-9]{6}$/', $pincode)) {
        $err_msg = "Pincode must be exactly 6 digits!";
    } elseif (!empty($mobile_no) && !preg_match('/^[0-9]{10}$/', $mobile_no)) {
        $err_msg = "Mobile Number must be exactly 10 digits!";
    } elseif (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err_msg = "Please enter a valid Email Address!";
    } elseif (!empty($pass_err)) {
        $err_msg = $pass_err;
    } else {
        // Check duplicate excluding current ID
        $dup_conds = [];
        if (!empty($gst_no)) $dup_conds[] = "LOWER(gst_no)='" . strtolower($gst_no) . "'";
        if (!empty($mobile_no)) $dup_conds[] = "mobile_no='" . $mobile_no . "'";
        if (!empty($email)) $dup_conds[] = "LOWER(email)='" . strtolower($email) . "'";
        if (!empty($username)) $dup_conds[] = "LOWER(username)='" . strtolower($username) . "'";

        if (!empty($dup_conds)) {
            $check_dup = $ai_db->aiGetQueryObj("SELECT id, company_name, gst_no, mobile_no, email, username FROM $table WHERE (" . implode(" OR ", $dup_conds) . ") AND id!='" . intval($id) . "' LIMIT 1");

            if (!empty($check_dup)) {
                if (!empty($gst_no) && strtolower($check_dup[0]->gst_no) === strtolower($gst_no)) {
                    $err_msg = "GST Number '$gst_no' already exists!";
                } elseif (!empty($mobile_no) && $check_dup[0]->mobile_no === $mobile_no) {
                    $err_msg = "Mobile Number '$mobile_no' already exists!";
                } elseif (!empty($email) && strtolower($check_dup[0]->email) === strtolower($email)) {
                    $err_msg = "Email Address '$email' already exists!";
                } elseif (!empty($username) && strtolower($check_dup[0]->username) === strtolower($username)) {
                    $err_msg = "Username '$username' already exists!";
                }
            }
        }

        if (empty($err_msg)) {
            $uploadDir = __DIR__ . '/uploads/company/';
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0777, true);

            $logo_sql = "";
            if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'webp'])) {
                    $newLogo = 'logo_' . time() . '_' . rand(100, 999) . '.' . $ext;
                    if (move_uploaded_file($_FILES['logo']['tmp_name'], $uploadDir . $newLogo)) {
                        $logo_sql = ", logo='uploads/company/" . $newLogo . "'";
                    }
                }
            }

            $sign_sql = "";
            if (isset($_FILES['signature']) && $_FILES['signature']['error'] === UPLOAD_ERR_OK) {
                $newSign = 'sign_' . time() . '_' . rand(100, 999) . '.png';
                $destSignPath = $uploadDir . $newSign;
                if (function_exists('makeSignatureTransparent') && makeSignatureTransparent($_FILES['signature']['tmp_name'], $destSignPath)) {
                    $sign_sql = ", signature='uploads/company/" . $newSign . "'";
                } elseif (move_uploaded_file($_FILES['signature']['tmp_name'], $destSignPath)) {
                    $sign_sql = ", signature='uploads/company/" . $newSign . "'";
                }
            }

            $pass_sql = !empty($password) ? ", password='" . md5($password) . "'" : "";

            $invoice_template_id = intval($_POST['invoice_template_id'] ?? 1);
            if ($invoice_template_id <= 0) $invoice_template_id = 1;

            // Track exact time when gst_applicable transitions from 0 to 1
            $prevCompRow = $ai_db->aiGetQueryObj("SELECT gst_applicable, gst_enabled_at FROM $table WHERE id='" . intval($id) . "' LIMIT 1");
            $prevGstApp = !empty($prevCompRow) ? intval($prevCompRow[0]->gst_applicable ?? 0) : 0;
            $prevGstAt  = !empty($prevCompRow) ? ($prevCompRow[0]->gst_enabled_at ?? null) : null;
            if ($gst_applicable === 1) {
                $gst_enabled_sql = ($prevGstApp !== 1 || empty($prevGstAt)) ? ", gst_enabled_at=NOW()" : "";
            } else {
                $gst_enabled_sql = ", gst_enabled_at=NULL";
            }

            $edit_qry = "UPDATE $table SET 
                company_name='" . $company_name . "',
                gst_applicable='" . $gst_applicable . "'
                $gst_enabled_sql,
                gst_no='" . $gst_no . "',
                pan_no='" . $pan_no . "',
                state_id='" . $state_id . "',
                city_id='" . $city_id . "',
                pincode='" . $pincode . "',
                address='" . $address . "',
                owner_name='" . $owner_name . "',
                mobile_no='" . $mobile_no . "',
                email='" . $email . "',
                username='" . $username . "'
                $pass_sql
                $logo_sql
                $sign_sql,
                invoice_template_id='" . $invoice_template_id . "',
                status='" . $status . "'
                WHERE id='" . intval($id) . "'";

            $ai_db->aiQuery($edit_qry);
            $ai_core->aiGoPage($redirection_url . '?msg=2');
            exit;
        }
    }
}

// ===================== DELETE =====================
if ($mode === 'delete' && $id) {
    $ai_db->aiQuery("DELETE FROM $table WHERE id='" . intval($id) . "'");
    $ai_core->aiGoPage($redirection_url . '?msg=3');
    exit;
}

// ===================== FETCH =====================
if ($mode === 'edit' && $id && !isset($_POST['btn_submit'])) {
    $query = "SELECT * FROM $table WHERE id='" . intval($id) . "' LIMIT 1";
    $result = $ai_db->aiGetQueryObj($query);
    $categoryData = isset($result[0]) ? $result[0] : null;
}

// Pre-fetch cities if state is selected
$selected_state_id = $_POST['state_id'] ?? $categoryData->state_id ?? 0;
$cities = [];
if ($selected_state_id > 0) {
    $cities = $ai_db->aiGetQueryObj("SELECT id, city_name FROM tbl_city WHERE state_id='" . intval($selected_state_id) . "' AND status='active' ORDER BY order_no ASC, city_name ASC");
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
                            <span class="text-muted fw-light">Manage /</span> <?= $page_nm ?>
                        </h4>

                        <div class="row">
                            <div class="col-12">
                                <div class="card mb-4" id="categoryForm">
                                    <h5 class="card-header" id="formTitle">
                                        <?= ($mode == 'edit') ? 'Edit ' . $page_nm : 'Add ' . $page_nm ?>
                                    </h5>

                                    <form class="card-body" id="mainForm" method="post"
                                        action="manage-company-form.php?mode=<?= $mode ?>&id=<?= $id ?>"
                                        enctype="multipart/form-data">

                                        <input type="hidden" name="id" id="cat_id" value="<?= $categoryData->id ?? $id ?>">

                                        <div class="row g-3">
                                            <!-- Company Name -->
                                            <div class="col-md-4">
                                                <label class="form-label">Company Name <span class="text-danger">*</span></label>
                                                <input type="text" name="company_name" class="form-control" placeholder="e.g. Ocean Infotech" value="<?= htmlspecialchars($_POST['company_name'] ?? $categoryData->company_name ?? '') ?>" required>
                                            </div>

                                            <!-- Owner Name -->
                                            <div class="col-md-4">
                                                <label class="form-label">Owner Name</label>
                                                <input type="text" name="owner_name" class="form-control" placeholder="e.g. John Doe" value="<?= htmlspecialchars($_POST['owner_name'] ?? $categoryData->owner_name ?? '') ?>">
                                            </div>

                                            <!-- Mobile No -->
                                            <div class="col-md-4">
                                                <label class="form-label">Mobile No</label>
                                                <input type="text" name="mobile_no" class="form-control" placeholder="e.g. 9876543210" value="<?= htmlspecialchars($_POST['mobile_no'] ?? $categoryData->mobile_no ?? '') ?>">
                                            </div>

                                            <!-- Email -->
                                            <div class="col-md-4">
                                                <label class="form-label">Email Address</label>
                                                <input type="email" name="email" class="form-control" placeholder="e.g. info@company.com" value="<?= htmlspecialchars($_POST['email'] ?? $categoryData->email ?? '') ?>">
                                            </div>

                                            <!-- Username -->
                                            <div class="col-md-4">
                                                <label class="form-label">Username</label>
                                                <input type="text" name="username" class="form-control" placeholder="e.g. oceanadmin" value="<?= htmlspecialchars($_POST['username'] ?? $categoryData->username ?? '') ?>">
                                            </div>

                                            <!-- Password -->
                                            <div class="col-md-4">
                                                <label class="form-label">Password <?= $mode === 'edit' ? '<small class="text-muted">(Leave blank to keep unchanged)</small>' : '' ?></label>
                                                <div class="input-group input-group-merge">
                                                    <input type="password" name="password" id="password" class="form-control" placeholder="••••••••">
                                                    <span class="input-group-text cursor-pointer toggle-pass"><i class="ti ti-eye-off"></i></span>
                                                </div>
                                            </div>

                                            <!-- Confirm Password -->
                                            <div class="col-md-4">
                                                <label class="form-label">Confirm Password</label>
                                                <div class="input-group input-group-merge">
                                                    <input type="password" name="confirm_password" id="confirm_password" class="form-control" placeholder="••••••••">
                                                    <span class="input-group-text cursor-pointer toggle-pass"><i class="ti ti-eye-off"></i></span>
                                                </div>
                                            </div>

                                            <!-- Status -->
                                            <div class="col-md-4">
                                                <label class="form-label">Status</label>
                                                <select name="status" id="cat_status" class="form-select select2">
                                                    <option value="active" <?= ((($_POST['status'] ?? $categoryData->status ?? 'active') == 'active')) ? 'selected' : '' ?>>Active</option>
                                                    <option value="deactive" <?= ((($_POST['status'] ?? $categoryData->status ?? '') == 'deactive')) ? 'selected' : '' ?>>Deactive</option>
                                                </select>
                                            </div>

                                            <!-- Invoice & Quotation PDF Template -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-bold">
                                                    <i class="ti ti-template me-1 text-primary"></i> Invoice / Quotation Template <span class="text-danger">*</span>
                                                </label>
                                                <?php
                                                $selected_tpl_id = intval($_POST['invoice_template_id'] ?? $categoryData->invoice_template_id ?? 1);
                                                ?>
                                                <select name="invoice_template_id" id="invoice_template_id" class="form-select select2" required>
                                                    <?php if (!empty($templates)) {
                                                        foreach ($templates as $tpl) {
                                                            $isPrem = (!empty($tpl->is_premium) && (int)$tpl->is_premium === 1);
                                                    ?>
                                                            <option value="<?= $tpl->id ?>" <?= ($selected_tpl_id === (int)$tpl->id) ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($tpl->template_name) ?><?= $isPrem ? ' (PRO)' : '' ?>
                                                            </option>
                                                    <?php }
                                                    } else { ?>
                                                        <option value="1">Classic Professional GST</option>
                                                    <?php } ?>
                                                </select>
                                                <small class="text-muted">PDF invoices and quotations for this company will use this template.</small>
                                            </div>

                                            <?php
                                            $curr_gst_applicable = isset($_POST['gst_applicable'])
                                                ? intval($_POST['gst_applicable'])
                                                : intval($categoryData->gst_applicable ?? 0);
                                            ?>
                                            <!-- GST Applicable -->
                                            <div class="col-md-4">
                                                <label class="form-label">GST Applicable <span class="text-danger">*</span></label>
                                                <select name="gst_applicable" id="gst_applicable" class="form-select select2" required>
                                                    <option value="0" <?= ($curr_gst_applicable === 0) ? 'selected' : '' ?>>No</option>
                                                    <option value="1" <?= ($curr_gst_applicable === 1) ? 'selected' : '' ?>>Yes</option>
                                                </select>
                                            </div>

                                            <!-- GST No (Shown only when GST Applicable is Yes) -->
                                            <div class="col-md-4" id="gst_no_wrapper" style="<?= ($curr_gst_applicable === 1) ? '' : 'display: none;' ?>">
                                                <label class="form-label">GST No <span class="text-danger">*</span></label>
                                                <input type="text" name="gst_no" id="gst_no" class="form-control text-uppercase" placeholder="e.g. 24AAAAA0000A1Z5" value="<?= htmlspecialchars($_POST['gst_no'] ?? $categoryData->gst_no ?? '') ?>" maxlength="15">
                                            </div>

                                            <!-- PAN No -->
                                            <div class="col-md-4">
                                                <label class="form-label">PAN No</label>
                                                <input type="text" name="pan_no" id="pan_no" class="form-control text-uppercase" placeholder="e.g. ABCDE1234F" value="<?= htmlspecialchars($_POST['pan_no'] ?? $categoryData->pan_no ?? '') ?>" maxlength="10" style="text-transform: uppercase;">
                                            </div>

                                            <!-- State (Select2) -->
                                            <div class="col-md-4">
                                                <label class="form-label">State</label>
                                                <select name="state_id" id="state_id" class="form-select select2">
                                                    <option value="">-- Select State --</option>
                                                    <?php if (!empty($states)) {
                                                        foreach ($states as $st) { ?>
                                                            <option value="<?= $st->id ?>" <?= ($selected_state_id == $st->id) ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($st->state_name) ?>
                                                            </option>
                                                    <?php }
                                                    } ?>
                                                </select>
                                            </div>

                                            <!-- City (Select2 Dynamic) -->
                                            <div class="col-md-4">
                                                <label class="form-label">City</label>
                                                <select name="city_id" id="city_id" class="form-select select2">
                                                    <option value="">-- Select City --</option>
                                                    <?php if (!empty($cities)) {
                                                        $selected_city_id = $_POST['city_id'] ?? $categoryData->city_id ?? 0;
                                                        foreach ($cities as $ct) { ?>
                                                            <option value="<?= $ct->id ?>" <?= ($selected_city_id == $ct->id) ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($ct->city_name) ?>
                                                            </option>
                                                    <?php }
                                                    } ?>
                                                </select>
                                            </div>

                                            <!-- Pincode -->
                                            <div class="col-md-4">
                                                <label class="form-label">Pincode</label>
                                                <input type="text" name="pincode" id="pincode" class="form-control" placeholder="e.g. 360004" value="<?= htmlspecialchars($_POST['pincode'] ?? $categoryData->pincode ?? '') ?>" maxlength="6">
                                            </div>

                                            <!-- Address -->
                                            <div class="col-md-4">
                                                <label class="form-label">Address</label>
                                                <textarea name="address" class="form-control" rows="2" placeholder="Enter full address..."><?= htmlspecialchars($_POST['address'] ?? $categoryData->address ?? '') ?></textarea>
                                            </div>

                                            <!-- Company Logo Box -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-bold text-dark">
                                                    <i class="ti ti-photo me-1 text-primary"></i> Company Logo (for Invoices)
                                                </label>
                                                <input type="file" name="logo" id="logoInput" class="form-control" accept="image/*">
                                                <small class="text-muted d-block mt-1">Recommended: PNG or JPG. Appears on invoice header.</small>

                                                <div class="mt-2 p-3 bg-light border rounded text-center position-relative" style="min-height: 110px; display: flex; flex-direction: column; align-items: center; justify-content: center; background: #fafafa;">
                                                    <span class="text-muted fs-7 mb-1" id="logoPreviewTitle" style="<?= empty($categoryData->logo) ? 'display:none;' : '' ?>">Current Logo:</span>
                                                    <img id="logoPreview" src="<?= !empty($categoryData->logo) ? SITE_URL . $categoryData->logo : '' ?>" alt="Logo Preview" style="max-height: 70px; max-width: 220px; object-fit: contain; <?= empty($categoryData->logo) ? 'display:none;' : '' ?>">
                                                    <div id="logoPlaceholder" class="text-muted" style="<?= !empty($categoryData->logo) ? 'display:none;' : '' ?>">
                                                        <i class="ti ti-photo-off fs-2 d-block text-secondary"></i>
                                                        <span class="small">No Logo uploaded yet</span>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Company Signature Box -->
                                            <div class="col-md-4">
                                                <label class="form-label fw-bold text-dark">
                                                    <i class="ti ti-writing-sign me-1 text-primary"></i> Authorized Signature / Stamp
                                                </label>
                                                <input type="file" name="signature" id="signatureInput" class="form-control" accept="image/*">
                                                <small class="text-muted d-block mt-1">Background will be made 100% transparent automatically.</small>

                                                <div class="mt-2 p-3 bg-light border rounded text-center position-relative" style="min-height: 110px; display: flex; flex-direction: column; align-items: center; justify-content: center; background: #fafafa;">
                                                    <span class="text-muted fs-7 mb-1" id="signPreviewTitle" style="<?= empty($categoryData->signature) ? 'display:none;' : '' ?>">Current Signature:</span>
                                                    <img id="signPreview" src="<?= !empty($categoryData->signature) ? SITE_URL . $categoryData->signature : '' ?>" alt="Signature Preview" style="max-height: 65px; max-width: 180px; object-fit: contain; <?= empty($categoryData->signature) ? 'display:none;' : '' ?>">
                                                    <div id="signPlaceholder" class="text-muted" style="<?= !empty($categoryData->signature) ? 'display:none;' : '' ?>">
                                                        <i class="ti ti-signature-off fs-2 d-block text-secondary"></i>
                                                        <span class="small">No Signature uploaded yet</span>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Password Requirements Terms -->
                                            <div class="col-md-4">
                                                <div class="card bg-label-warning border-warning border shadow-none mb-0">
                                                    <div class="card-body py-2 px-3">
                                                        <h6 class="card-title text-warning fw-bold mb-1" style="font-size: 13px;">
                                                            <i class="ti ti-lock me-1"></i> Password Requirements:
                                                        </h6>
                                                        <ul class="list-unstyled mb-0 small" style="font-size: 12px; line-height: 1.6;">
                                                            <li id="rule-minlen" class="text-muted"><i class="ti ti-circle-dot me-1"></i> Minimum 8 characters</li>
                                                            <div id="rule-number" class="text-muted"><i class="ti ti-circle-dot me-1"></i> At least 1 number</div>
                                                            <div id="rule-uppercase" class="text-muted"><i class="ti ti-circle-dot me-1"></i> At least 1 uppercase letter</div>
                                                            <div id="rule-special" class="text-muted"><i class="ti ti-circle-dot me-1"></i> At least 1 special character</div>
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="pt-4">
                                            <button type="submit" name="btn_submit" class="btn btn-primary me-sm-3 me-1 waves-effect waves-light" id="btnSubmit">
                                                <?= ($mode == 'edit') ? 'Update' : 'Submit' ?>
                                            </button>
                                            <a href="<?= $redirection_url ?>" class="btn btn-label-secondary waves-effect">Cancel</a>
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

    <?php if (!empty($err_msg)) { ?>
        <script>
            document.addEventListener("DOMContentLoaded", function() {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'error',
                        title: 'Validation Error!',
                        text: '<?= addslashes($err_msg) ?>',
                        toast: true,
                        position: 'top-end',
                        showConfirmButton: false,
                        timer: 4000,
                        timerProgressBar: true
                    });
                } else {
                    alert('<?= addslashes($err_msg) ?>');
                }
            });
        </script>
    <?php } ?>

    <script>
        $(document).ready(function() {
            // Toggle Password Visibility
            $(".toggle-pass").click(function() {
                var input = $(this).closest('.input-group').find('input');
                var icon = $(this).find('i');
                if (input.attr('type') === 'password') {
                    input.attr('type', 'text');
                    icon.removeClass('ti-eye-off').addClass('ti-eye');
                } else {
                    input.attr('type', 'password');
                    icon.removeClass('ti-eye').addClass('ti-eye-off');
                }
            });

            // Dynamic City Loading on State Change
            // Instant Logo Preview upon file select
            $('#logoInput').on('change', function(e) {
                var file = e.target.files[0];
                if (file) {
                    var reader = new FileReader();
                    reader.onload = function(e) {
                        $('#logoPreview').attr('src', e.target.result).show();
                        $('#logoPreviewTitle').text('Selected Logo Preview:').show();
                        $('#logoPlaceholder').hide();
                    }
                    reader.readAsDataURL(file);
                }
            });

            // Instant Signature Preview upon file select
            $('#signatureInput').on('change', function(e) {
                var file = e.target.files[0];
                if (file) {
                    var reader = new FileReader();
                    reader.onload = function(e) {
                        $('#signPreview').attr('src', e.target.result).show();
                        $('#signPreviewTitle').text('Selected Signature Preview:').show();
                        $('#signPlaceholder').hide();
                    }
                    reader.readAsDataURL(file);
                }
            });

            $('#state_id').on('change', function() {
                var stateId = $(this).val();
                var $cityDropdown = $('#city_id');
                $cityDropdown.html('<option value="">Loading cities...</option>');

                if (stateId > 0) {
                    $.ajax({
                        type: "POST",
                        url: "ajax.php",
                        data: {
                            action: "get_cities_by_state",
                            state_id: stateId
                        },
                        dataType: "json",
                        success: function(response) {
                            $cityDropdown.html('<option value="">-- Select City --</option>');
                            if (response.status === "success" && response.cities.length > 0) {
                                $.each(response.cities, function(i, city) {
                                    $cityDropdown.append('<option value="' + city.id + '">' + city.city_name + '</option>');
                                });
                            }
                            if ($.fn.select2) {
                                $cityDropdown.trigger('change');
                            }
                        }
                    });
                } else {
                    $cityDropdown.html('<option value="">-- Select City --</option>');
                    if ($.fn.select2) {
                        $cityDropdown.trigger('change');
                    }
                }
            });



            // Real-time password requirement checklist update
            $('#password').on('keyup input change', function() {
                var val = $(this).val();

                // 1. Min 8 chars
                if (val.length >= 8) {
                    $('#rule-minlen').removeClass('text-muted').addClass('text-success fw-bold')
                        .find('i').removeClass('ti-circle-dot').addClass('ti-circle-check');
                } else {
                    $('#rule-minlen').removeClass('text-success fw-bold').addClass('text-muted')
                        .find('i').removeClass('ti-circle-check').addClass('ti-circle-dot');
                }

                // 2. Number
                if (/[0-9]/.test(val)) {
                    $('#rule-number').removeClass('text-muted').addClass('text-success fw-bold')
                        .find('i').removeClass('ti-circle-dot').addClass('ti-circle-check');
                } else {
                    $('#rule-number').removeClass('text-success fw-bold').addClass('text-muted')
                        .find('i').removeClass('ti-circle-check').addClass('ti-circle-dot');
                }

                // 3. Uppercase
                if (/[A-Z]/.test(val)) {
                    $('#rule-uppercase').removeClass('text-muted').addClass('text-success fw-bold')
                        .find('i').removeClass('ti-circle-dot').addClass('ti-circle-check');
                } else {
                    $('#rule-uppercase').removeClass('text-success fw-bold').addClass('text-muted')
                        .find('i').removeClass('ti-circle-check').addClass('ti-circle-dot');
                }

                // 4. Special char
                if (/[^A-Za-z0-9]/.test(val)) {
                    $('#rule-special').removeClass('text-muted').addClass('text-success fw-bold')
                        .find('i').removeClass('ti-circle-dot').addClass('ti-circle-check');
                } else {
                    $('#rule-special').removeClass('text-success fw-bold').addClass('text-muted')
                        .find('i').removeClass('ti-circle-check').addClass('ti-circle-dot');
                }
            });

            // Toggle GST No field based on GST Applicable (Yes / No)
            function syncGstField() {
                var gstApp = $('#gst_applicable').val();
                if (gstApp === '1' || gstApp === 1) {
                    $('#gst_no_wrapper').slideDown(200);
                    $('#gst_no').prop('required', true);
                } else {
                    $('#gst_no_wrapper').slideUp(200);
                    $('#gst_no').prop('required', false).val('');
                }
            }

            $('#gst_applicable').on('change', function() {
                syncGstField();
            });

            // Run once on initial page load
            syncGstField();

            // Client AJAX validation for duplicate company name / gst / username / mobile / email
            $('#mainForm').on('submit', function(e) {
                var form = this;
                var companyName = $('input[name="company_name"]').val().trim();
                var gstApplicable = $('#gst_applicable').val();
                var gstNo = (gstApplicable === '1' || gstApplicable === 1) ? $('input[name="gst_no"]').val().trim() : '';
                var panNo = $('input[name="pan_no"]').val().trim().toUpperCase();
                $('input[name="pan_no"]').val(panNo);
                var mobileNo = $('input[name="mobile_no"]').val().trim();
                var pincode = $('input[name="pincode"]').val().trim();
                var email = $('input[name="email"]').val().trim();
                var username = $('input[name="username"]').val().trim();
                var password = $('#password').val();
                var confirmPassword = $('#confirm_password').val();
                var id = $('input[name="id"]').val();

                function showToastError(msg) {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: 'Validation Error!',
                            text: msg,
                            toast: true,
                            position: 'top-end',
                            showConfirmButton: false,
                            timer: 4000,
                            timerProgressBar: true
                        });
                    } else {
                        alert(msg);
                    }
                }

                if (companyName === '') {
                    e.preventDefault();
                    showToastError('Company Name is required!');
                    return false;
                }

                if ((gstApplicable === '1' || gstApplicable === 1) && gstNo === '') {
                    e.preventDefault();
                    showToastError('GST Number is required when GST is Applicable!');
                    $('#gst_no').focus();
                    return false;
                }

                if (panNo !== '' && !/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/.test(panNo)) {
                    e.preventDefault();
                    showToastError('PAN Number must be valid 10-character alphanumeric (e.g. ABCDE1234F)!');
                    $('#pan_no').focus();
                    return false;
                }

                if (pincode !== '' && !/^[0-9]{6}$/.test(pincode)) {
                    e.preventDefault();
                    showToastError('Pincode must be exactly 6 digits!');
                    $('#pincode').focus();
                    return false;
                }

                if (mobileNo !== '' && !/^[0-9]{10}$/.test(mobileNo)) {
                    e.preventDefault();
                    showToastError('Mobile Number must be exactly 10 digits!');
                    return false;
                }

                if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                    e.preventDefault();
                    showToastError('Please enter a valid Email Address!');
                    return false;
                }

                if (password !== '') {
                    if (password.length < 8) {
                        e.preventDefault();
                        showToastError('Password must be at least 8 characters long!');
                        return false;
                    }
                    if (!/[A-Z]/.test(password)) {
                        e.preventDefault();
                        showToastError('Password must contain at least 1 uppercase letter!');
                        return false;
                    }
                    if (!/[0-9]/.test(password)) {
                        e.preventDefault();
                        showToastError('Password must contain at least 1 number!');
                        return false;
                    }
                    if (!/[^A-Za-z0-9]/.test(password)) {
                        e.preventDefault();
                        showToastError('Password must contain at least 1 special character!');
                        return false;
                    }
                    if (password !== confirmPassword) {
                        e.preventDefault();
                        showToastError('Password and Confirm Password do not match!');
                        return false;
                    }
                }

                if ($(form).data('valid') === true) {
                    return true;
                }

                e.preventDefault();

                $.ajax({
                    type: "POST",
                    url: "ajax.php",
                    data: {
                        action: "check_company_duplicate",
                        company_name: companyName,
                        gst_no: gstNo,
                        mobile_no: mobileNo,
                        email: email,
                        username: username,
                        id: id
                    },
                    dataType: "json",
                    success: function(response) {
                        if (response.status === "duplicate") {
                            if (typeof Swal !== 'undefined') {
                                Swal.fire({
                                    icon: 'error',
                                    title: 'Duplicate Entry!',
                                    text: response.message,
                                    toast: true,
                                    position: 'top-end',
                                    showConfirmButton: false,
                                    timer: 4000,
                                    timerProgressBar: true
                                });
                            } else {
                                alert(response.message);
                            }
                        } else {
                            $(form).data('valid', true);
                            HTMLFormElement.prototype.submit.call(form);
                        }
                    },
                    error: function() {
                        $(form).data('valid', true);
                        HTMLFormElement.prototype.submit.call(form);
                    }
                });
            });
        });
    </script>
</body>

</html>