<?php
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');
hms_sync_module_permissions($con);
hms_require_permission($con, 'patients.edit', 'patients.php');

$patientId = hms_int(hms_get('patient_id'));
$patient = hms_fetch_one($con, 'SELECT * FROM patients WHERE id=? LIMIT 1', 'i', array($patientId));

if (!$patient) {
    hms_flash('danger', 'Patient not found.');
    hms_redirect('patients.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();

    $first = hms_post('first_name');
    $middle = hms_post('middle_name');
    $last = hms_post('last_name');
    $gender = hms_post('gender');
    $age = hms_int(hms_post('age'));
    $dob = hms_post('dob');
    $phone = hms_post('phone');
    $email = hms_post('email');
    $address = hms_post('address');
    $blood = hms_post('blood_group');
    $allergies = hms_post('allergies');
    $history = hms_post('medical_history');
    $emName = hms_post('emergency_contact_name');
    $emPhone = hms_post('emergency_contact_phone');

    if ($first === '' || $last === '' || $gender === '' || $age < 0 || $age > 130) {
        hms_flash('danger', 'Please complete the required patient information.');
    } else {
        $updated = hms_execute(
            $con,
            'UPDATE patients SET first_name=?, middle_name=?, last_name=?, gender=?, dob=NULLIF(?, ""), age=?, phone=?, email=?, address=?, blood_group=?, allergies=?, medical_history=?, emergency_contact_name=?, emergency_contact_phone=? WHERE id=?',
            'sssssissssssssi',
            array($first, $middle ?: null, $last, $gender, $dob, $age, $phone, $email, $address, $blood, $allergies, $history, $emName, $emPhone, $patientId)
        );

        if ($updated !== false) {
            hms_log_audit($con, 'receptionist', (int)$_SESSION['id'], 'patient_updated', 'patients', $patientId, 'Patient record updated: ' . $patient['patient_number']);
            hms_flash('success', 'Patient updated successfully.');
            hms_redirect('view-patient.php?viewid=' . $patientId);
        }

        hms_flash('danger', 'Unable to update patient.');
    }

    $patient = hms_fetch_one($con, 'SELECT * FROM patients WHERE id=? LIMIT 1', 'i', array($patientId));
}

hms_layout_header('Edit Patient', 'receptionist', 'patients');
?>
<div class="hms-page-title">
    <div>
        <div class="text-muted small mb-1"><?php echo hms_e($patient['patient_number']); ?></div>
        <h1>Edit Patient</h1>
        <p class="text-muted mb-0">Update demographic and contact information without changing the patient MRN.</p>
    </div>
    <a class="btn btn-light" href="view-patient.php?viewid=<?php echo (int)$patientId; ?>"><i class="bi bi-arrow-left me-1"></i>Back to Record</a>
</div>

<div class="hms-card p-4">
<form method="post">
<?php echo hms_csrf_field(); ?>
<div class="row g-3">
<div class="col-md-4"><label class="form-label">First Name *</label><input name="first_name" class="form-control" value="<?php echo hms_e($patient['first_name']); ?>" required></div>
<div class="col-md-4"><label class="form-label">Middle Name</label><input name="middle_name" class="form-control" value="<?php echo hms_e($patient['middle_name']); ?>"></div>
<div class="col-md-4"><label class="form-label">Last Name *</label><input name="last_name" class="form-control" value="<?php echo hms_e($patient['last_name']); ?>" required></div>
<div class="col-md-3"><label class="form-label">Gender *</label><select name="gender" class="form-select" required><option value="">Select</option><?php foreach(array('Male','Female','Other') as $g){ ?><option value="<?php echo $g; ?>"<?php echo $patient['gender']===$g?' selected':''; ?>><?php echo $g; ?></option><?php } ?></select></div>
<div class="col-md-3"><label class="form-label">Age *</label><input type="number" name="age" min="0" max="130" class="form-control" value="<?php echo hms_e($patient['age']); ?>" required></div>
<div class="col-md-3"><label class="form-label">Date of Birth</label><input type="date" name="dob" class="form-control" value="<?php echo hms_e($patient['dob']); ?>"><small class="text-muted d-block mt-1">Auto-filled from age — edit for the exact date.</small></div>
<div class="col-md-3"><label class="form-label">Blood Group</label><?php echo hms_blood_group_select('blood_group', $patient['blood_group']); ?></div>
<div class="col-md-6"><label class="form-label">Phone</label><input type="tel" name="phone" class="form-control" value="<?php echo hms_e($patient['phone']); ?>"></div>
<div class="col-md-6"><label class="form-label">Email</label><input type="email" name="email" class="form-control" value="<?php echo hms_e($patient['email']); ?>"></div>
<div class="col-12"><label class="form-label">Address</label><textarea name="address" class="form-control" rows="2"><?php echo hms_e($patient['address']); ?></textarea></div>
<div class="col-md-6"><label class="form-label">Allergies</label><textarea name="allergies" class="form-control" rows="2"><?php echo hms_e($patient['allergies']); ?></textarea></div>
<div class="col-md-6"><label class="form-label">Existing Medical History</label><textarea name="medical_history" class="form-control" rows="2"><?php echo hms_e($patient['medical_history']); ?></textarea></div>
<div class="col-md-6"><label class="form-label">Emergency Contact Name</label><input name="emergency_contact_name" class="form-control" value="<?php echo hms_e($patient['emergency_contact_name']); ?>"></div>
<div class="col-md-6"><label class="form-label">Emergency Contact Phone</label><input type="tel" name="emergency_contact_phone" class="form-control" value="<?php echo hms_e($patient['emergency_contact_phone']); ?>"></div>
</div>
<div class="d-flex justify-content-end gap-2 mt-4">
<a class="btn btn-light" href="view-patient.php?viewid=<?php echo (int)$patientId; ?>">Cancel</a>
<button class="btn btn-primary"><i class="bi bi-check2-circle me-1"></i>Save Changes</button>
</div>
</form>
</div>
<script>
(function(){
    var ageInput = document.querySelector('input[name="age"]');
    var dobInput = document.querySelector('input[name="dob"]');
    if(!ageInput || !dobInput) return;
    if(dobInput.value){ dobInput.dataset.auto = '0'; }
    function estimateDobFromAge(age){
        var year = new Date().getFullYear() - age;
        return year + '-01-01';
    }
    ageInput.addEventListener('input', function(){
        var age = parseInt(ageInput.value, 10);
        if(isNaN(age) || age < 0 || age > 130) return;
        if(dobInput.dataset.auto !== '0'){
            dobInput.value = estimateDobFromAge(age);
            dobInput.dataset.auto = '1';
        }
    });
    dobInput.addEventListener('input', function(){
        dobInput.dataset.auto = '0';
    });
})();
</script>
<?php hms_layout_footer(); ?>
