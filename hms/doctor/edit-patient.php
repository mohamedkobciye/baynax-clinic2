<?php
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$patientId = hms_int(hms_get('editid'));
$patient = hms_fetch_one($con, 'SELECT * FROM patients WHERE id = ?', 'i', array($patientId));

if (!$patient) {
    hms_flash('danger', 'Patient record not found.');
    hms_redirect('manage-patient.php');
}

if (isset($_POST['submit'])) {
    hms_verify_csrf();
    $name = hms_post('patname');
    $contact = hms_post('patcontact');
    $email = hms_post('patemail');
    $gender = hms_post('gender');
    $address = hms_post('pataddress');
    $blood = hms_post('blood_group');
    $history = hms_post('medhis');

    if ($name === '' || $contact === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        hms_flash('danger', 'Please enter patient name, contact number, and a valid email.');
    } else {
        $nameParts = explode(' ', $name, 2);
        $firstName = $nameParts[0];
        $lastName = isset($nameParts[1]) && $nameParts[1] !== '' ? $nameParts[1] : '-';

        $updated = hms_execute(
            $con,
            'UPDATE patients SET first_name = ?, last_name = ?, phone = ?, email = ?, gender = ?, address = ?, blood_group = ?, medical_history = ? WHERE id = ?',
            'ssssssssi',
            array($firstName, $lastName, $contact, $email, $gender, $address, $blood, $history, $patientId)
        );
        if ($updated !== false) {
            hms_log_audit($con, 'doctor', $doctorId, 'patient_updated', 'patients', $patientId, 'Patient updated: ' . $name);
            hms_flash('success', 'Patient updated successfully.');
            hms_redirect('manage-patient.php');
        }
        hms_flash('danger', 'Unable to update patient.');
    }
    $patient = hms_fetch_one($con, 'SELECT * FROM patients WHERE id = ?', 'i', array($patientId));
}

$fullName = trim($patient['first_name'] . ' ' . $patient['last_name']);
hms_layout_header('Edit Patient', 'doctor', 'patients');
?>
<div class="hms-page-title">
    <div>
        <h1>Edit Patient</h1>
        <p class="text-muted mb-0">Update patient profile and baseline medical history.</p>
    </div>
    <a class="btn btn-light" href="manage-patient.php">Back to Patients</a>
</div>

<div class="hms-card p-4">
    <form method="post">
        <?php echo hms_csrf_field(); ?>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="patname">Patient name</label>
                <input type="text" class="form-control" id="patname" name="patname" value="<?php echo hms_e($fullName); ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="patcontact">Contact number</label>
                <input type="text" class="form-control" id="patcontact" name="patcontact" value="<?php echo hms_e($patient['phone']); ?>" maxlength="15" required>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="patemail">Email</label>
                <input type="email" class="form-control" id="patemail" name="patemail" value="<?php echo hms_e($patient['email']); ?>" required>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="gender">Gender</label>
                <select class="form-select" id="gender" name="gender" required>
                    <?php foreach (array('Female', 'Male', 'Other') as $genderOption) { ?>
                        <option value="<?php echo hms_e($genderOption); ?>" <?php echo strcasecmp($patient['gender'], $genderOption) === 0 ? 'selected' : ''; ?>><?php echo hms_e($genderOption); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="blood_group">Blood Group</label>
                <?php echo hms_blood_group_select('blood_group', $patient['blood_group'], 'blood_group'); ?>
            </div>
            <div class="col-md-3">
                <label class="form-label">MRN</label>
                <input type="text" class="form-control" value="<?php echo hms_e($patient['patient_number']); ?>" readonly>
            </div>
            <div class="col-12">
                <label class="form-label" for="pataddress">Address</label>
                <textarea class="form-control" id="pataddress" name="pataddress" rows="3" required><?php echo hms_e($patient['address']); ?></textarea>
            </div>
            <div class="col-12">
                <label class="form-label" for="medhis">Medical history</label>
                <textarea class="form-control" id="medhis" name="medhis" rows="4" required><?php echo hms_e($patient['medical_history']); ?></textarea>
            </div>
            <div class="col-md-6">
                <label class="form-label">Created</label>
                <input type="text" class="form-control" value="<?php echo hms_e($patient['created_at']); ?>" readonly>
            </div>
        </div>
        <button type="submit" name="submit" class="btn btn-primary mt-4">
            <i class="bi bi-save me-1"></i>Update Patient
        </button>
    </form>
</div>
<?php hms_layout_footer(); ?>