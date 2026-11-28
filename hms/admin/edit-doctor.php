<?php
session_start();
include 'include/config.php';
hms_require_role('admin', 'logout.php');

$doctorId = hms_int(hms_get('id'));
$doctor = hms_fetch_one($con, 'SELECT * FROM doctors WHERE id = ?', 'i', array($doctorId));

if (!$doctor) {
    hms_flash('danger', 'Doctor not found.');
    hms_redirect('manage-doctors.php');
}

if (isset($_POST['submit'])) {
    hms_verify_csrf();
    $specialization = hms_post('Doctorspecialization');
    $name = hms_post('docname');
    $address = hms_post('clinicaddress');
    $fees = hms_post('docfees');
    $contact = hms_post('doccontact');
    $email = hms_post('docemail');

    if ($specialization === '' || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        hms_flash('danger', 'Please complete required doctor details.');
    } elseif ((int) hms_scalar($con, 'SELECT COUNT(*) FROM doctors WHERE docEmail = ? AND id <> ?', 'si', array($email, $doctorId)) > 0) {
        hms_flash('danger', 'Another doctor is already using that email.');
    } else {
        $updated = hms_execute(
            $con,
            'UPDATE doctors SET specilization = ?, doctorName = ?, address = ?, docFees = ?, contactno = ?, docEmail = ?, updationDate = NOW() WHERE id = ?',
            'ssssssi',
            array($specialization, $name, $address, $fees, $contact, $email, $doctorId)
        );
        if ($updated !== false) {
            hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'doctor_updated', 'doctors', $doctorId, 'Doctor updated: ' . $name);
            hms_flash('success', 'Doctor details updated successfully.');
            hms_redirect('manage-doctors.php');
        }
        hms_flash('danger', 'Unable to update doctor.');
    }
    $doctor = hms_fetch_one($con, 'SELECT * FROM doctors WHERE id = ?', 'i', array($doctorId));
}

/*
 * Password reset is a separate form/submit button from the profile details
 * above - a super admin resetting a forgotten password shouldn't have to
 * also re-type every other field correctly, and a mistyped profile save
 * should never silently blank out the doctor's password.
 */
if (isset($_POST['reset_password'])) {
    hms_verify_csrf();
    $newPassword = isset($_POST['reset_pass']) ? (string) $_POST['reset_pass'] : '';
    $confirmPassword = isset($_POST['reset_cfpass']) ? (string) $_POST['reset_cfpass'] : '';

    if (strlen($newPassword) < 6) {
        hms_flash('danger', 'New password must be at least 6 characters.');
    } elseif ($newPassword !== $confirmPassword) {
        hms_flash('danger', 'New password and confirm password must match.');
    } else {
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        hms_execute($con, 'UPDATE doctors SET password = ?, updationDate = NOW() WHERE id = ?', 'si', array($hash, $doctorId));
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'doctor_password_reset', 'doctors', $doctorId, 'Password reset by admin for ' . $doctor['doctorName'] . '.');
        hms_flash('success', 'Password reset. Share the new password with the doctor directly.');
    }
    hms_redirect('edit-doctor.php?id=' . $doctorId);
}

$specializations = hms_fetch_all($con, 'SELECT specilization FROM doctorspecilization ORDER BY specilization ASC');

hms_layout_header('Edit Doctor', 'admin', 'doctors');
?>
<div class="hms-page-title">
    <div>
        <h1>Edit Doctor</h1>
        <p class="text-muted mb-0">Update doctor profile, contact, and fee details.</p>
    </div>
    <a class="btn btn-light" href="manage-doctors.php">Back to Doctors</a>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="hms-card p-4">
            <form method="post">
                <?php echo hms_csrf_field(); ?>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="Doctorspecialization">Specialization</label>
                        <select class="form-select" id="Doctorspecialization" name="Doctorspecialization" required>
                            <option value="<?php echo hms_e($doctor['specilization']); ?>"><?php echo hms_e($doctor['specilization']); ?></option>
                            <?php foreach ($specializations as $row) { ?>
                                <option value="<?php echo hms_e($row['specilization']); ?>"><?php echo hms_e($row['specilization']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="docname">Doctor name</label>
                        <input type="text" class="form-control" id="docname" name="docname" value="<?php echo hms_e($doctor['doctorName']); ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="docfees">Consultancy fees</label>
                        <input type="number" min="0" step="0.01" class="form-control" id="docfees" name="docfees" value="<?php echo hms_e($doctor['docFees']); ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="doccontact">Contact number</label>
                        <input type="text" class="form-control" id="doccontact" name="doccontact" value="<?php echo hms_e($doctor['contactno']); ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="docemail">Email</label>
                        <input type="email" class="form-control" id="docemail" name="docemail" value="<?php echo hms_e($doctor['docEmail']); ?>" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="clinicaddress">Clinic address</label>
                        <textarea class="form-control" id="clinicaddress" name="clinicaddress" rows="4"><?php echo hms_e($doctor['address']); ?></textarea>
                    </div>
                </div>
                <button type="submit" name="submit" class="btn btn-primary mt-4">
                    <i class="bi bi-save me-1"></i>Update Doctor
                </button>
            </form>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="hms-card p-4 mb-4">
            <h2 class="h5">Reset Password</h2>
            <p class="text-muted small">Sets a new login password for this doctor. Their login username is the email above.</p>
            <form method="post">
                <?php echo hms_csrf_field(); ?>
                <div class="mb-3">
                    <label class="form-label" for="reset_pass">New password</label>
                    <input type="password" class="form-control" id="reset_pass" name="reset_pass" minlength="6" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="reset_cfpass">Confirm new password</label>
                    <input type="password" class="form-control" id="reset_cfpass" name="reset_cfpass" minlength="6" required>
                </div>
                <button type="submit" name="reset_password" class="btn btn-outline-danger w-100">
                    <i class="bi bi-key me-1"></i>Reset Password
                </button>
            </form>
        </div>
        <div class="hms-card p-4">
            <h2 class="h5">Profile Activity</h2>
            <dl class="mb-0">
                <dt class="text-muted small mt-3">Created</dt>
                <dd><?php echo hms_e($doctor['creationDate']); ?></dd>
                <dt class="text-muted small mt-3">Last updated</dt>
                <dd><?php echo hms_e($doctor['updationDate'] ?: 'Not updated'); ?></dd>
            </dl>
        </div>
    </div>
</div>
<?php hms_layout_footer(); ?>
