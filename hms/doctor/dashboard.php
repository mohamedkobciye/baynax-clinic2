<?php
/**
 * Doctor dashboard.
 *
 * Rebuilt around the real clinical workflow (reception check-in -> patient_visits
 * -> doctor queue -> consultation -> pharmacy). The old version was built entirely
 * on the legacy `appointment`/`users` tables from the original online-booking demo,
 * which is no longer how patients reach a doctor here - it showed "Today's
 * Appointments" and a "Prescription" quick action that both dead-ended in a
 * prescription flow that never reached pharmacy billing. This version reflects
 * the same data queue.php and consultation.php actually work from.
 */
session_start();
include('include/config.php');

hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];

$queueVisits = hms_fetch_all(
    $con,
    'SELECT v.id, v.visit_number, v.visit_type, v.priority, v.status, v.chief_complaint,
            p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender,
            i.status AS consult_status, i.total_amount AS consult_amount, i.id AS consult_invoice_id
     FROM patient_visits v
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN invoices i ON i.id = v.consultation_invoice_id
     WHERE (v.doctor_id = ? OR v.doctor_id IS NULL)
       AND v.status IN ("Waiting","With Doctor","Awaiting Payment","Lab Pending","In Laboratory","Results Ready")
     ORDER BY FIELD(v.status,"Results Ready","Waiting","With Doctor","Awaiting Payment","Lab Pending","In Laboratory"),
              FIELD(v.priority,"Critical","Urgent","Normal"), v.visit_date ASC
     LIMIT 8',
    'i',
    array($doctorId)
);

$waitingOnPayment = 0;
foreach ($queueVisits as $v) {
    $feePaid = (string) $v['consult_status'] === 'Paid' || ($v['consult_invoice_id'] !== null && (float) $v['consult_amount'] <= 0);
    if (!$feePaid) {
        $waitingOnPayment++;
    }
}

$stats = array(
    'queue' => (int) hms_scalar(
        $con,
        'SELECT COUNT(*) FROM patient_visits v WHERE (v.doctor_id = ? OR v.doctor_id IS NULL)
           AND v.status IN ("Waiting","With Doctor","Awaiting Payment","Lab Pending","In Laboratory","Results Ready")',
        'i',
        array($doctorId)
    ),
    'completed_today' => (int) hms_scalar(
        $con,
        'SELECT COUNT(*) FROM consultations WHERE doctor_id = ? AND DATE(created_at) = CURDATE()',
        'i',
        array($doctorId)
    ),
    'patients' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM patients WHERE status = "Active"')
);
$stats['followups'] = hms_table_exists($con, 'prescriptions')
    ? (int) hms_scalar(
        $con,
        'SELECT COUNT(*) FROM prescriptions p JOIN patient_visits v ON v.id = p.visit_id
         WHERE p.doctor_id = ? AND p.followup_date >= CURDATE()',
        'i',
        array($doctorId)
    )
    : 0;

$followups = hms_table_exists($con, 'prescriptions')
    ? hms_fetch_all(
        $con,
        'SELECT p.followup_date, p.diagnosis, v.visit_number, pt.patient_number,
                CONCAT_WS(\' \', pt.first_name, pt.middle_name, pt.last_name) AS patient_name
         FROM prescriptions p
         JOIN patient_visits v ON v.id = p.visit_id
         JOIN patients pt ON pt.id = v.patient_id
         WHERE p.doctor_id = ? AND p.followup_date >= CURDATE()
         ORDER BY p.followup_date ASC
         LIMIT 5',
        'i',
        array($doctorId)
    )
    : array();

hms_layout_header('Doctor Dashboard', 'doctor', 'dashboard');
?>
<div class="hms-page-title">
    <div>
        <h1>Doctor Dashboard</h1>
        <div class="text-muted">Your patient queue, today's activity, and upcoming follow-ups.</div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-primary" href="availability.php"><i class="bi bi-clock-history me-1"></i>Availability</a>
        <a class="btn btn-primary" href="queue.php"><i class="bi bi-person-lines-fill me-1"></i>Open Queue</a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-12 col-sm-6 col-xl-3">
        <a class="hms-card hms-stat d-block text-reset" href="queue.php">
            <span class="icon"><i class="bi bi-person-lines-fill"></i></span>
            <div class="value"><?php echo hms_e($stats['queue']); ?></div>
            <div class="label">In Queue</div>
        </a>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <a class="hms-card hms-stat d-block text-reset" href="queue.php">
            <span class="icon"><i class="bi bi-hourglass-split"></i></span>
            <div class="value"><?php echo hms_e($waitingOnPayment); ?></div>
            <div class="label">Awaiting Payment</div>
        </a>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <a class="hms-card hms-stat d-block text-reset" href="reports.php">
            <span class="icon"><i class="bi bi-check2-circle"></i></span>
            <div class="value"><?php echo hms_e($stats['completed_today']); ?></div>
            <div class="label">Completed Today</div>
        </a>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <a class="hms-card hms-stat d-block text-reset" href="manage-patient.php">
            <span class="icon"><i class="bi bi-people"></i></span>
            <div class="value"><?php echo hms_e($stats['patients']); ?></div>
            <div class="label">Patients</div>
        </a>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-8">
        <div class="hms-card p-3">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Patient Queue</h2>
                <a class="btn btn-sm btn-outline-primary" href="queue.php">View Full Queue</a>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                    <tr>
                        <th>Patient</th>
                        <th>Type</th>
                        <th>Priority</th>
                        <th>Fee</th>
                        <th>Status</th>
                        <th class="text-end">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($queueVisits as $v) {
                        $feePaid = (string) $v['consult_status'] === 'Paid' || ($v['consult_invoice_id'] !== null && (float) $v['consult_amount'] <= 0);
                        $notBilled = $v['consult_invoice_id'] === null;
                        ?>
                        <tr<?php echo $feePaid ? '' : ' class="table-warning"'; ?>>
                            <td>
                                <div class="fw-semibold"><?php echo hms_e(trim($v['first_name'] . ' ' . $v['middle_name'] . ' ' . $v['last_name'])); ?></div>
                                <small class="text-muted"><?php echo hms_e($v['patient_number']); ?> &middot; <?php echo hms_e($v['visit_number']); ?></small>
                            </td>
                            <td><?php echo hms_e($v['visit_type']); ?></td>
                            <td><?php echo hms_e($v['priority']); ?></td>
                            <td>
                                <?php if ($feePaid) { ?>
                                    <span class="badge text-bg-success">Paid</span>
                                <?php } elseif ($notBilled) { ?>
                                    <span class="badge text-bg-secondary">Not billed</span>
                                <?php } else { ?>
                                    <span class="badge text-bg-warning"><?php echo hms_e(hms_money($v['consult_amount'])); ?> due</span>
                                <?php } ?>
                            </td>
                            <td><?php echo hms_status_badge($v['status']); ?></td>
                            <td class="text-end">
                                <?php if ($feePaid) { ?>
                                    <a class="btn btn-sm btn-primary" href="consultation.php?visit_id=<?php echo (int) $v['id']; ?>">Open</a>
                                <?php } else { ?>
                                    <button class="btn btn-sm btn-secondary" type="button" disabled title="Consultation fee not yet received at reception">
                                        <i class="bi bi-lock me-1"></i>Awaiting Payment
                                    </button>
                                <?php } ?>
                            </td>
                        </tr>
                    <?php } ?>
                    <?php if (!$queueVisits) { ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No patients waiting.</td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="hms-card p-3">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Follow-ups</h2>
                <span class="badge text-bg-light"><?php echo hms_e($stats['followups']); ?></span>
            </div>
            <?php if ($followups) { ?>
                <div class="timeline">
                    <?php foreach ($followups as $followup) { ?>
                        <div class="timeline-item">
                            <div class="fw-semibold"><?php echo hms_e($followup['patient_name']); ?></div>
                            <div class="small text-muted"><?php echo hms_e($followup['patient_number']); ?> &middot; <?php echo hms_e($followup['followup_date']); ?></div>
                            <div class="small"><?php echo hms_e($followup['diagnosis']); ?></div>
                        </div>
                    <?php } ?>
                </div>
            <?php } else { ?>
                <div class="text-muted">No follow-up visits recorded yet.</div>
            <?php } ?>
        </div>
    </div>
</div>
<?php hms_layout_footer(); ?>
