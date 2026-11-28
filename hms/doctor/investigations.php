<?php
/**
 * Doctor: Investigations & Procedures (own page).
 *
 * Used to live embedded at the bottom of the Outpatient Form. Split out to
 * its own screen so ordering tests/procedures isn't buried under a very long
 * form - the doctor lands here right after completing the Outpatient Form,
 * or can jump back in any time from Consultation or the form itself.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$visitId = hms_int(hms_get('visit_id'));
if ($visitId <= 0) {
    hms_redirect('outpatient-forms.php');
}

$visit = hms_fetch_one(
    $con,
    'SELECT v.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender, p.phone, p.address,
            p.allergies, p.blood_group, d.name AS department_name, doc.doctorName
     FROM patient_visits v
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN departments d ON d.id = v.department_id
     LEFT JOIN doctors doc ON doc.id = v.doctor_id
     WHERE v.id = ?',
    'i',
    array($visitId)
);
if (!$visit) {
    hms_flash('danger', 'Visit not found.');
    hms_redirect('outpatient-forms.php');
}

/* Same payment gate as the Outpatient Form - no ordering before reception has taken the consultation fee. */
if (!hms_visit_consultation_paid($con, $visitId)) {
    hms_flash('warning', 'The consultation fee for visit ' . $visit['visit_number'] . ' has not been received yet. Reception must take payment first.');
    hms_redirect('queue.php');
}

require_once __DIR__ . '/investigations-panel.php';
hms_investigations_handle_post($con, $visit, $doctorId, 'investigations.php?visit_id=' . $visitId);

$patientName = trim($visit['first_name'] . ' ' . $visit['middle_name'] . ' ' . $visit['last_name']);
$outpatientForm = hms_fetch_one($con, 'SELECT status FROM outpatient_forms WHERE visit_id = ? LIMIT 1', 'i', array($visitId));

hms_layout_header('Investigations', 'doctor', 'outpatient');
?>
<div class="hms-page-title">
    <div>
        <h1>Investigations &amp; Procedures</h1>
        <p class="text-muted mb-0">
            Visit <?php echo hms_e($visit['visit_number']); ?> &mdash; <?php echo hms_e($patientName); ?>
            <span class="badge text-bg-success ms-2">Consultation Paid</span>
        </p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-primary" href="outpatient-form.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-file-earmark-medical me-1"></i>Outpatient Form</a>
        <a class="btn btn-outline-secondary" href="consultation.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-clipboard2-pulse me-1"></i>Consultation</a>
        <a class="btn btn-outline-secondary" href="queue.php"><i class="bi bi-arrow-left me-1"></i>Queue</a>
    </div>
</div>

<div class="hms-card p-4 mb-4">
    <div class="row g-3">
        <div class="col-md-3"><div class="text-muted small">Patient</div><div class="fw-semibold"><?php echo hms_e($patientName); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Patient ID</div><div class="fw-semibold"><?php echo hms_e($visit['patient_number']); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Age / Gender</div><div class="fw-semibold"><?php echo hms_e($visit['age']); ?> / <?php echo hms_e($visit['gender']); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Known Allergies</div><div class="fw-semibold text-danger"><?php echo hms_e($visit['allergies'] ?: 'None recorded'); ?></div></div>
    </div>
    <?php if (!$outpatientForm) { ?>
        <hr>
        <div class="alert alert-warning mb-0"><i class="bi bi-exclamation-triangle me-1"></i>No Outpatient Form has been started for this visit yet. You can still order tests here, but fill in the <a href="outpatient-form.php?visit_id=<?php echo (int) $visitId; ?>">Outpatient Form</a> as well.</div>
    <?php } ?>
</div>

<?php hms_investigations_render($con, $visit); ?>

<?php hms_layout_footer(); ?>
