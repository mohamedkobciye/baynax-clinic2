<?php
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');
hms_sync_module_permissions($con);
hms_require_permission($con, 'patients.create', 'patients.php');
$staffId = (int)$_SESSION['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $first = hms_post('first_name'); $middle = hms_post('middle_name'); $last = hms_post('last_name');
    $gender = hms_post('gender'); $age = hms_int(hms_post('age')); $dob = hms_post('dob');
    $phone = hms_post('phone'); $email = hms_post('email'); $address = hms_post('address');
    $blood = hms_post('blood_group');
    $allergies = hms_post('allergies'); $history = hms_post('medical_history');
    $emName = hms_post('emergency_contact_name'); $emPhone = hms_post('emergency_contact_phone');
    if ($first === '' || $last === '' || $gender === '' || $age < 0 || $age > 130) {
        hms_flash('danger', 'Please complete the required patient information.');
    } else {
        $created = hms_execute(
    $con,
    'INSERT INTO patients(
        patient_number,
        first_name,
        middle_name,
        last_name,
        gender,
        dob,
        age,
        phone,
        email,
        address,
        blood_group,
        allergies,
        medical_history,
        emergency_contact_name,
        emergency_contact_phone,
        status
    ) VALUES(
        ?, ?, ?, ?, ?, NULLIF(?, ""), ?, ?, ?, ?, ?, ?, ?, ?, ?, "Active"
    )',
    'ssssssissssssss',
    array(
        'TEMP',
        $first,
        $middle ?: null,
        $last,
        $gender,
        $dob,
        $age,
        $phone,
        $email,
        $address,
        $blood,
        $allergies,
        $history,
        $emName,
        $emPhone
    )
);
        if ($created !== false) {
            $id = mysqli_insert_id($con); $mrn = 'PT-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
            hms_execute($con, 'UPDATE patients SET patient_number=? WHERE id=?', 'si', array($mrn, $id));
            hms_log_audit($con, 'receptionist', $staffId, 'patient_registered', 'patients', $id, 'Patient registered: '.$mrn);
            if ($phone !== '') hms_sms_send($con, $phone, 'Welcome to HMS. Your patient MRN is '.$mrn.'.', $id);
            hms_flash('success', 'Patient registered successfully. MRN: '.$mrn);
            hms_redirect('check-in.php?patient_id='.$id);
        }
        hms_flash('danger', 'Unable to register patient.');
    }
}
hms_layout_header('Register Patient', 'receptionist', 'patients');
?>
<div class="hms-page-title"><div><h1>Register Patient</h1><p class="text-muted mb-0">Create one permanent patient record and MRN.</p></div><a class="btn btn-light" href="patients.php">Patient List</a></div>
<div class="hms-card p-4">
<form method="post"><?php echo hms_csrf_field(); ?>
<div class="row g-3">
<div class="col-md-4"><label class="form-label">First Name *</label><input name="first_name" class="form-control" required></div>
<div class="col-md-4"><label class="form-label">Middle Name</label><input name="middle_name" class="form-control"></div>
<div class="col-md-4"><label class="form-label">Last Name *</label><input name="last_name" class="form-control" required></div>
<div class="col-md-3"><label class="form-label">Gender *</label><select name="gender" class="form-select" required><option value="">Select</option><option>Male</option><option>Female</option><option>Other</option></select></div>
<div class="col-md-3"><label class="form-label">Age *</label><input type="number" name="age" min="0" max="130" class="form-control" required></div>
<div class="col-md-3"><label class="form-label">Date of Birth</label><input type="date" name="dob" class="form-control"><small class="text-muted d-block mt-1">Auto-filled from age — edit for the exact date.</small></div>
<div class="col-md-3"><label class="form-label">Blood Group</label><?php echo hms_blood_group_select('blood_group', ''); ?></div>
<div class="col-md-6"><label class="form-label">Phone</label><input type="tel" name="phone" class="form-control"></div>
<div class="col-md-6"><label class="form-label">Email</label><input type="email" name="email" class="form-control"></div>
<div class="col-12"><label class="form-label">Address</label><textarea name="address" class="form-control" rows="2"></textarea></div>
<div class="col-md-6"><label class="form-label">Allergies</label><textarea name="allergies" class="form-control" rows="2" placeholder="e.g. Penicillin, peanuts, latex - or 'None known'"></textarea></div>
<div class="col-md-6"><label class="form-label">Existing Medical History</label><textarea name="medical_history" class="form-control" rows="2" placeholder="e.g. Diabetes, high blood pressure, asthma, past surgeries - or 'None known'"></textarea></div>
<div class="col-md-6"><label class="form-label">Emergency Contact Name</label><input name="emergency_contact_name" class="form-control"></div>
<div class="col-md-6"><label class="form-label">Emergency Contact Phone</label><input type="tel" name="emergency_contact_phone" class="form-control"></div>
</div>
<button class="btn btn-primary mt-4"><i class="bi bi-person-plus me-1"></i>Register Patient</button>
</form></div>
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
