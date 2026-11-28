<?php
session_start();
include('include/config.php');
include('include/checklogin.php');
check_login();
hms_require_role('patient', 'logout.php');

$userId = (int) $_SESSION['id'];
$viewId = hms_int(hms_get('viewid'));
$patient = hms_fetch_one(
    $con,
    'SELECT p.* FROM patients p JOIN users u ON u.email = p.email WHERE p.id = ? AND u.id = ?',
    'ii',
    array($viewId, $userId)
);

if (!$patient) {
    hms_flash('error', 'Medical history record not found.');
    hms_redirect('manage-medhistory.php');
}

$history = hms_fetch_all(
    $con,
    'SELECT * FROM tblmedicalhistory WHERE PatientID = ? ORDER BY CreationDate DESC, ID DESC',
    'i',
    array($viewId)
);

$patientName = trim($patient['first_name'] . ' ' . $patient['last_name']);
hms_layout_header('Medical History Details', 'patient', 'history');
?>
<div class="hms-page-title">
    <div>
        <h1>Medical History Details</h1>
        <div class="text-muted">Read-only patient record and visit history.</div>
    </div>
    <a class="btn btn-outline-secondary" href="manage-medhistory.php">Back to Timeline</a>
</div>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="hms-card p-3">
            <h2 class="h5 mb-3">Patient Details</h2>
            <div class="mb-2"><span class="text-muted">Name</span><div class="fw-semibold"><?php echo hms_e($patientName); ?></div></div>
            <div class="mb-2"><span class="text-muted">MRN</span><div><?php echo hms_e($patient['patient_number']); ?></div></div>
            <div class="mb-2"><span class="text-muted">Email</span><div><?php echo hms_e($patient['email']); ?></div></div>
            <div class="mb-2"><span class="text-muted">Contact</span><div><?php echo hms_e($patient['phone']); ?></div></div>
            <div class="mb-2"><span class="text-muted">Gender</span><div><?php echo hms_e($patient['gender']); ?></div></div>
            <div class="mb-2"><span class="text-muted">Address</span><div><?php echo hms_e($patient['address']); ?></div></div>
            <div class="mb-2"><span class="text-muted">Initial History</span><div><?php echo nl2br(hms_e($patient['medical_history'])); ?></div></div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="hms-card p-3">
            <h2 class="h5 mb-3">Visits</h2>
            <div class="timeline">
                <?php foreach ($history as $item) { ?>
                    <div class="timeline-item">
                        <div class="fw-semibold"><?php echo hms_e($item['CreationDate']); ?></div>
                        <div class="small text-muted">BP: <?php echo hms_e($item['BloodPressure']); ?> | Sugar: <?php echo hms_e($item['BloodSugar']); ?> | Weight: <?php echo hms_e($item['Weight']); ?> | Temp: <?php echo hms_e($item['Temperature']); ?></div>
                        <div><?php echo nl2br(hms_e($item['MedicalPres'])); ?></div>
                    </div>
                <?php } ?>
                <?php if (!$history) { ?>
                    <div class="text-muted">No visit history has been recorded yet.</div>
                <?php } ?>
            </div>
        </div>
    </div>
</div>
<?php hms_layout_footer(); ?>