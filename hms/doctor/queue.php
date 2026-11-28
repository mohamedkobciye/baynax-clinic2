<?php
/**
 * Doctor queue.
 *
 * A visit only becomes openable once reception has recorded its consultation
 * fee. Unpaid visits are still listed, so the doctor can see who is coming, but
 * the action button is disabled until payment clears.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];

$visits = hms_fetch_all(
    $con,
    'SELECT v.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender, p.phone, p.allergies,
            dp.name AS department_name,
            i.id AS consult_invoice_id, i.status AS consult_status, i.total_amount AS consult_amount
     FROM patient_visits v
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN departments dp ON dp.id = v.department_id
     LEFT JOIN invoices i ON i.id = v.consultation_invoice_id
     WHERE (v.doctor_id = ? OR v.doctor_id IS NULL)
       AND v.status IN ("Waiting","With Doctor","Awaiting Payment","Lab Pending","In Laboratory","Results Ready")
     ORDER BY FIELD(v.priority,"Critical","Urgent","Normal"), v.id DESC',
    'i',
    array($doctorId)
);

$waitingOnPayment = 0;
foreach ($visits as $v) {
    if ((string) $v['consult_status'] !== 'Paid' && (float) $v['consult_amount'] > 0) {
        $waitingOnPayment++;
    }
}

/*
 * Per-visit investigation progress, so the doctor can see at a glance
 * whether labs/imaging are still in process or already back - not just the
 * single overall visit status. One grouped query for every visit on this
 * page, rather than one query per row.
 */
$investigationSummary = array();
$outpatientStatus = array();
$visitIds = array();

/*
 * Patients holding more than one open visit at once.
 *
 * Reception used to be able to check the same patient in twice, which put that
 * person on this queue twice - typically once under "Results Ready" and once
 * under "Awaiting" - looking like a duplicated row. Check-in now blocks a second
 * visit, but any pair created before that is still here, so the rows are marked
 * rather than silently merged: both are real visits and only the doctor can say
 * which one to finish.
 */
$duplicatePatients = array();
foreach ($visits as $v) {
    $pid = (int) $v['patient_id'];
    $duplicatePatients[$pid] = isset($duplicatePatients[$pid]) ? $duplicatePatients[$pid] + 1 : 1;
}
foreach ($visits as $v) {
    $visitIds[] = (int) $v['id'];
}
if ($visitIds) {
    $placeholders = implode(',', array_fill(0, count($visitIds), '?'));
    $types = str_repeat('i', count($visitIds));
    $countRows = hms_fetch_all(
        $con,
        'SELECT visit_id,
                SUM(CASE WHEN status IN ("Approved","Reviewed") THEN 1 ELSE 0 END) AS released_count,
                SUM(CASE WHEN status IN ("Sample Collected","Processing","Result Entered") THEN 1 ELSE 0 END) AS in_process_count,
                SUM(CASE WHEN status IN ("Payment Pending","Payment Approved") THEN 1 ELSE 0 END) AS not_started_count,
                COUNT(*) AS total_count
         FROM lab_requests
         WHERE visit_id IN (' . $placeholders . ')
         GROUP BY visit_id',
        $types,
        $visitIds
    );
    foreach ($countRows as $row) {
        $investigationSummary[(int) $row['visit_id']] = $row;
    }

    /*
     * Where each visit's Outpatient Form stands. The consultation only opens
     * once that form is completed, so the doctor works in the paper form's
     * order - assess and record first, consult second - instead of jumping
     * straight to the consultation and leaving the form half filled.
     */
    $formRows = hms_fetch_all(
        $con,
        'SELECT visit_id, status FROM outpatient_forms WHERE visit_id IN (' . $placeholders . ')',
        $types,
        $visitIds
    );
    foreach ($formRows as $row) {
        $outpatientStatus[(int) $row['visit_id']] = (string) $row['status'];
    }
}

/** Small text summarising where a visit's investigations stand, or '' if none were ordered. */
function queue_investigation_summary_label($summary)
{
    if (!$summary || (int) $summary['total_count'] === 0) {
        return '';
    }
    $parts = array();
    if ((int) $summary['released_count'] > 0) {
        $parts[] = '<span class="text-success">' . (int) $summary['released_count'] . ' result ready</span>';
    }
    if ((int) $summary['in_process_count'] > 0) {
        $parts[] = '<span class="text-primary">' . (int) $summary['in_process_count'] . ' in process</span>';
    }
    if ((int) $summary['not_started_count'] > 0) {
        $parts[] = '<span class="text-muted">' . (int) $summary['not_started_count'] . ' awaiting sample/payment</span>';
    }
    return '<br><small>' . implode(' &middot; ', $parts) . '</small>';
}

/*
 * Split into two clear categories for the doctor: results that have come
 * back and are ready to act on, versus everything still awaiting something
 * (payment, the doctor, or the lab). Newest patient sorts to the top of
 * each category (see ORDER BY above).
 */
$released = array();
$awaiting = array();
foreach ($visits as $v) {
    if ($v['status'] === 'Results Ready') {
        $released[] = $v;
    } else {
        $awaiting[] = $v;
    }
}

hms_layout_header('Doctor Queue', 'doctor', 'queue');
?>
<div class="hms-page-title">
    <div>
        <h1>Doctor Queue</h1>
        <p class="text-muted mb-0">Patients checked in by reception. Consultation fee must be settled first.</p>
    </div>
    <?php if ($waitingOnPayment > 0) { ?>
        <span class="badge text-bg-warning fs-6"><?php echo hms_e($waitingOnPayment); ?> awaiting payment</span>
    <?php } ?>
</div>

<?php
/** Renders one category's queue table. Newest patient is already first in $rows. */
function queue_render_table($rows, $emptyText, $investigationSummary = array(), $outpatientStatus = array(), $duplicatePatients = array())
{
    ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle" data-sortable>
            <thead>
                <tr><th>Visit</th><th>Patient</th><th>Age/Gender</th><th>Type</th><th>Priority</th><th>Complaint</th><th>Fee</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $v) {
                /* A zero-value invoice (exempt visit) needs no payment row. */
                $feePaid = (string) $v['consult_status'] === 'Paid'
                    || ($v['consult_invoice_id'] !== null && (float) $v['consult_amount'] <= 0);
                $notBilled = $v['consult_invoice_id'] === null;
                /* Consultation stays hidden until the Outpatient Form is completed. */
                $formStatus = isset($outpatientStatus[(int) $v['id']]) ? $outpatientStatus[(int) $v['id']] : '';
                $formDone = ($formStatus === 'Completed');
                ?>
                <tr<?php echo $feePaid ? '' : ' class="table-warning"'; ?>>
                    <td><?php echo hms_e($v['visit_number']); ?></td>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e(trim($v['first_name'] . ' ' . $v['middle_name'] . ' ' . $v['last_name'])); ?></div>
                        <small class="text-muted"><?php echo hms_e($v['patient_number']); ?></small>
                        <?php if (isset($duplicatePatients[(int) $v['patient_id']]) && $duplicatePatients[(int) $v['patient_id']] > 1) { ?>
                            <div>
                                <span class="badge text-bg-danger" title="This patient has more than one visit open at the same time. Finish or cancel the one you are not using.">
                                    <i class="bi bi-exclamation-triangle me-1"></i><?php echo (int) $duplicatePatients[(int) $v['patient_id']]; ?> open visits
                                </span>
                            </div>
                        <?php } ?>
                    </td>
                    <td><?php echo hms_e($v['age']); ?> / <?php echo hms_e($v['gender']); ?></td>
                    <td><?php echo hms_e($v['visit_type']); ?></td>
                    <td><?php echo hms_e($v['priority']); ?></td>
                    <td><?php echo hms_e($v['chief_complaint']); ?></td>
                    <td>
                        <?php if ($feePaid) { ?>
                            <span class="badge text-bg-success">Paid</span>
                        <?php } elseif ($notBilled) { ?>
                            <span class="badge text-bg-secondary">Not billed</span>
                        <?php } else { ?>
                            <span class="badge text-bg-warning"><?php echo hms_e(hms_money($v['consult_amount'])); ?> due</span>
                        <?php } ?>
                    </td>
                    <td>
                        <?php echo hms_status_badge($v['status']); ?>
                        <?php echo queue_investigation_summary_label($investigationSummary[(int) $v['id']] ?? null); ?>
                    </td>
                    <td class="text-end text-nowrap">
                        <?php if ($feePaid) { ?>
                            <a class="btn btn-sm <?php echo $formDone ? 'btn-outline-primary' : 'btn-primary'; ?>"
                               href="outpatient-form.php?visit_id=<?php echo (int) $v['id']; ?>"
                               title="<?php echo $formDone ? 'Outpatient Form completed' : 'Complete the Outpatient Form to open the consultation'; ?>">
                                Outpatient Form<?php if ($formStatus === 'Draft') { ?> <span class="badge text-bg-warning ms-1">Draft</span><?php } ?>
                            </a>
                            <?php if ($formDone) { ?>
                                <a class="btn btn-sm btn-primary" href="consultation.php?visit_id=<?php echo (int) $v['id']; ?>">Open</a>
                            <?php } ?>
                        <?php } else { ?>
                            <button class="btn btn-sm btn-secondary" type="button" disabled
                                    title="Consultation fee not yet received at reception">
                                <i class="bi bi-lock me-1"></i>Awaiting Payment
                            </button>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$rows) { ?>
                <tr><td colspan="9" class="text-center text-muted py-4"><?php echo hms_e($emptyText); ?></td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <?php
}
?>

<div class="hms-card p-4 mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0"><i class="bi bi-send-check text-success me-1"></i>Released &mdash; Results Ready</h2>
        <span class="badge text-bg-success"><?php echo count($released); ?></span>
    </div>
    <p class="text-muted small mb-3">Investigation results are back from the lab. Newest patient first.</p>
    <?php queue_render_table($released, 'No results have been released back to you yet.', $investigationSummary, $outpatientStatus, $duplicatePatients); ?>
</div>

<div class="hms-card p-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0"><i class="bi bi-hourglass-split text-warning me-1"></i>Awaiting</h2>
        <span class="badge text-bg-secondary"><?php echo count($awaiting); ?></span>
    </div>
    <p class="text-muted small mb-3">Still waiting on payment, the doctor, or the lab. Newest patient first.</p>
    <?php queue_render_table($awaiting, 'No patients waiting.', $investigationSummary, $outpatientStatus, $duplicatePatients); ?>
</div>
<?php hms_layout_footer(); ?>
