<?php
/**
 * Doctor: admissions, from "To Admit: Yes" to discharge.
 *
 * Every patient the doctor has decided to admit, grouped by where they are:
 * form still to send, waiting for payment or a bed, in a bed, and recently
 * discharged (so the outcome and ICD codes can still be completed).
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$scope = hms_get('scope') === 'all' ? 'all' : 'mine';

$mineSql = $scope === 'mine' ? ' AND (v.doctor_id = ' . $doctorId . ' OR v.doctor_id IS NULL)' : '';

/* 1. Decided to admit, request not sent yet. */
$toSend = hms_fetch_all(
    $con,
    'SELECT v.id AS visit_id, v.visit_number, v.visit_date, p.patient_number, p.first_name, p.middle_name, p.last_name,
            o.admit_unit, o.admitting_doctor, f.form_no, f.diagnosis_on_admission
     FROM outpatient_forms o
     JOIN patient_visits v ON v.id = o.visit_id
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN inpatient_admission_forms f ON f.visit_id = v.id
     WHERE o.to_admit = "Yes"
       AND v.status NOT IN ("Completed","Cancelled")
       AND NOT EXISTS (SELECT 1 FROM admission_requests ar WHERE ar.visit_id = v.id AND ar.status <> "Cancelled")
       AND NOT EXISTS (SELECT 1 FROM admissions a WHERE a.visit_id = v.id AND a.status <> "Cancelled")' . $mineSql . '
     ORDER BY v.visit_date DESC'
);

/* 2. Sent, waiting for the fee or a bed. */
$waiting = hms_fetch_all(
    $con,
    'SELECT ar.*, ar.id, ar.request_no, ar.status, ar.priority, ar.requested_at, ar.diagnosis,
            v.id AS visit_id, v.visit_number, p.patient_number, p.first_name, p.middle_name, p.last_name, d.doctorName
     FROM admission_requests ar
     JOIN patient_visits v ON v.id = ar.visit_id
     JOIN patients p ON p.id = ar.patient_id
     LEFT JOIN doctors d ON d.id = ar.doctor_id
     WHERE ar.status IN ("Requested","Payment Pending","Paid")' . ($scope === 'mine' ? ' AND ar.doctor_id = ' . $doctorId : '') . '
     ORDER BY FIELD(ar.priority,"Critical","Urgent","Normal"), ar.requested_at'
);

/* 3. In a bed now. */
$admitted = hms_fetch_all(
    $con,
            'SELECT a.id, a.admission_no, a.admitted_at, a.visit_id, v.visit_number, p.patient_number, p.first_name, p.middle_name, p.last_name,
            w.name AS ward_name, b.bed_no, d.doctorName, f.outcome, f.doctor_signed_by,
            ia.id AS assessment_id, ia.status AS assessment_status,
            TIMESTAMPDIFF(DAY, a.admitted_at, NOW()) AS days_in
     FROM admissions a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN patient_visits v ON v.id = a.visit_id
     LEFT JOIN beds b ON b.id = a.bed_id
     LEFT JOIN rooms r ON r.id = b.room_id
     LEFT JOIN wards w ON w.id = r.ward_id
     LEFT JOIN doctors d ON d.id = a.doctor_id
     LEFT JOIN inpatient_admission_forms f ON f.admission_id = a.id
     LEFT JOIN inpatient_assessments ia ON ia.admission_id = a.id
     WHERE a.status IN ("Admitted","Transferred")' . ($scope === 'mine' ? ' AND a.doctor_id = ' . $doctorId : '') . '
     ORDER BY a.admitted_at DESC'
);

/* 4. Discharged in the last 30 days. */
$discharged = hms_fetch_all(
    $con,
    'SELECT a.id, a.admission_no, a.admitted_at, a.discharged_at, a.visit_id, p.patient_number, p.first_name, p.middle_name, p.last_name,
            d.doctorName, f.outcome, f.provisional_icd
     FROM admissions a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN doctors d ON d.id = a.doctor_id
     LEFT JOIN inpatient_admission_forms f ON f.admission_id = a.id
     WHERE a.status = "Discharged" AND a.discharged_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)' . ($scope === 'mine' ? ' AND a.doctor_id = ' . $doctorId : '') . '
     ORDER BY a.discharged_at DESC'
);

function afl_name($row)
{
    return trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name']);
}

hms_layout_header('Admissions', 'doctor', 'admission-request');
?>
<div class="hms-page-title">
    <div>
        <h1>Admissions</h1>
        <p class="text-muted mb-0">Patients you decided to admit on the Outpatient Form, through to discharge.</p>
    </div>
    <div class="btn-group">
        <a class="btn btn-<?php echo $scope === 'mine' ? 'primary' : 'outline-primary'; ?>" href="admission-forms.php?scope=mine">My patients</a>
        <a class="btn btn-<?php echo $scope === 'all' ? 'primary' : 'outline-primary'; ?>" href="admission-forms.php?scope=all">All doctors</a>
    </div>
</div>

<div class="hms-card p-4 mb-4">
    <h2 class="h5 mb-3">To Admit &mdash; request not sent <span class="badge text-bg-secondary"><?php echo count($toSend); ?></span></h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Patient</th><th>Visit</th><th>Unit</th><th>Admitting Doctor</th><th>Diagnosis</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($toSend as $row) { ?>
                <tr>
                    <td><?php echo hms_e(afl_name($row)); ?><br><small class="text-muted"><?php echo hms_e($row['patient_number']); ?></small></td>
                    <td><?php echo hms_e($row['visit_number']); ?></td>
                    <td><?php echo hms_e($row['admit_unit'] ?: '—'); ?></td>
                    <td><?php echo hms_e($row['admitting_doctor'] ?: '—'); ?></td>
                    <td><?php echo hms_e($row['diagnosis_on_admission'] ?: '—'); ?></td>
                    <td class="text-end"><a class="btn btn-sm btn-danger" href="admission-form.php?visit_id=<?php echo (int) $row['visit_id']; ?>"><i class="bi bi-file-earmark-medical me-1"></i><?php echo $row['form_no'] ? 'Continue Form' : 'Open Admission Form'; ?></a></td>
                </tr>
            <?php } ?>
            <?php if (!$toSend) { ?><tr><td colspan="6" class="text-center text-muted py-3">Nobody is waiting for an admission form.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="hms-card p-4 mb-4">
    <h2 class="h5 mb-3">Waiting for Payment or Bed <span class="badge text-bg-warning"><?php echo count($waiting); ?></span></h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Request</th><th>Patient</th><th>Doctor</th><th>Priority</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($waiting as $row) { ?>
                <tr>
                    <td><?php echo hms_e($row['request_no']); ?><br><small class="text-muted"><?php echo hms_e(date('d M H:i', strtotime($row['requested_at']))); ?></small></td>
                    <td><?php echo hms_e(afl_name($row)); ?><br><small class="text-muted"><?php echo hms_e($row['patient_number']); ?></small></td>
                    <td><?php echo hms_e($row['doctorName']); ?></td>
                    <td><?php echo hms_status_badge($row['priority']); ?></td>
                    <td><?php echo $row['status'] === 'Paid' ? '<span class="badge text-bg-info">Cleared &middot; awaiting bed</span>' : hms_status_badge($row['status']); ?> <?php echo hms_admission_payment_badge($con, $row); ?></td>
                    <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="admission-form.php?visit_id=<?php echo (int) $row['visit_id']; ?>">Admission Form</a> <a class="btn btn-sm btn-outline-dark" target="_blank" title="Print admission form" href="admission-form-print.php?visit_id=<?php echo (int) $row['visit_id']; ?>"><i class="bi bi-printer"></i></a></td>
                </tr>
            <?php } ?>
            <?php if (!$waiting) { ?><tr><td colspan="6" class="text-center text-muted py-3">No requests waiting.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="hms-card p-4 mb-4">
    <h2 class="h5 mb-3">Admitted <span class="badge text-bg-success"><?php echo count($admitted); ?></span></h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Admission</th><th>Patient</th><th>Ward / Bed</th><th>Day</th><th>Doctor</th><th>Signed</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($admitted as $row) { ?>
                <tr>
                    <td><?php echo hms_e($row['admission_no']); ?><br><small class="text-muted"><?php echo hms_e(date('d M H:i', strtotime($row['admitted_at']))); ?></small></td>
                    <td><?php echo hms_e(afl_name($row)); ?><br><small class="text-muted"><?php echo hms_e($row['patient_number']); ?></small></td>
                    <td><?php echo hms_e(($row['ward_name'] ?: 'Ward') . ' / ' . ($row['bed_no'] ?: '—')); ?></td>
                    <td><?php echo (int) $row['days_in'] + 1; ?></td>
                    <td><?php echo hms_e($row['doctorName']); ?></td>
                    <td><?php echo (int) $row['doctor_signed_by'] > 0 ? '<i class="bi bi-patch-check-fill text-success"></i>' : '<span class="text-muted">—</span>'; ?></td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-<?php echo (int) $row['assessment_id'] > 0 ? 'outline-danger' : 'danger'; ?>" href="initial-assessment.php?admission_id=<?php echo (int) $row['id']; ?>" title="Initial assessment"><i class="bi bi-clipboard2-pulse me-1"></i><?php echo (int) $row['assessment_id'] > 0 ? hms_e($row['assessment_status']) : 'Assess'; ?></a>
                        <?php if ((int) $row['visit_id'] > 0) { ?>
                            <a class="btn btn-sm btn-outline-primary" href="admission-form.php?visit_id=<?php echo (int) $row['visit_id']; ?>">Admission Form</a> <a class="btn btn-sm btn-outline-dark" target="_blank" title="Print admission form" href="admission-form-print.php?visit_id=<?php echo (int) $row['visit_id']; ?>"><i class="bi bi-printer"></i></a>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$admitted) { ?><tr><td colspan="7" class="text-center text-muted py-3">No patients in a bed.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="hms-card p-4">
    <h2 class="h5 mb-3">Discharged &mdash; last 30 days</h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Admission</th><th>Patient</th><th>Discharged</th><th>Outcome</th><th>ICD</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($discharged as $row) { ?>
                <tr>
                    <td><?php echo hms_e($row['admission_no']); ?></td>
                    <td><?php echo hms_e(afl_name($row)); ?><br><small class="text-muted"><?php echo hms_e($row['patient_number']); ?></small></td>
                    <td><?php echo hms_e(date('d M Y', strtotime($row['discharged_at']))); ?></td>
                    <td><?php echo $row['outcome'] ? hms_e($row['outcome']) : '<span class="badge text-bg-warning">Outcome missing</span>'; ?></td>
                    <td><?php echo hms_e($row['provisional_icd'] ?: '—'); ?></td>
                    <td class="text-end">
                        <?php if ((int) $row['visit_id'] > 0) { ?>
                            <a class="btn btn-sm btn-outline-secondary" href="admission-form.php?visit_id=<?php echo (int) $row['visit_id']; ?>">Admission Form</a> <a class="btn btn-sm btn-outline-dark" target="_blank" title="Print admission form" href="admission-form-print.php?visit_id=<?php echo (int) $row['visit_id']; ?>"><i class="bi bi-printer"></i></a>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$discharged) { ?><tr><td colspan="6" class="text-center text-muted py-3">No discharges in the last 30 days.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php hms_layout_footer(); ?>
