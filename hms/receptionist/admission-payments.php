<?php
/**
 * Reception: admission payments.
 *
 * Moved here from the cashier/pharmacy screens. Reception now takes every
 * charge except medicine - consultation, investigations and admission - and the
 * pharmacy takes medicine at its own counter.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$staffId = (int) $_SESSION['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();

    /* Reception may let a patient into a bed now and settle the fee at discharge. */
    if (hms_post('action') === 'defer') {
        $requestId = hms_int(hms_post('request_id'));
        $req = hms_fetch_one($con, 'SELECT id, request_no FROM admission_requests WHERE id = ? AND status = "Payment Pending" LIMIT 1', 'i', array($requestId));
        if (!$req) {
            hms_flash('danger', 'That request is no longer waiting for payment.');
            hms_redirect('admission-payments.php');
        }
        hms_execute($con, 'UPDATE admission_requests SET payment_timing = "At Discharge", status = "Paid" WHERE id = ?', 'i', array($requestId));
        hms_notify($con, 'nurse', null, 'Admission - bed needed', 'Admission ' . $req['request_no'] . ' is cleared for a bed (fee to be paid at discharge).');
        hms_log_audit($con, 'receptionist', $staffId, 'admission_payment_deferred', 'admission_requests', $requestId, 'Admission fee for ' . $req['request_no'] . ' moved to payment at discharge.');
        hms_flash('success', 'The patient can be given a bed now. The admission fee stays open until discharge.');
        hms_redirect('admission-payments.php');
    }

    $invoiceId = hms_int(hms_post('invoice_id'));
    $method = hms_normalize_payment_method(hms_post('payment_method', 'Cash'));
    $reference = trim((string) hms_post('reference_no'));
    $notes = trim((string) hms_post('notes'));

    $invoice = hms_fetch_one(
        $con,
        'SELECT i.*, ar.id AS request_id, ar.request_no, ar.patient_id, ar.status AS request_status
         FROM invoices i
         JOIN admission_requests ar ON ar.invoice_id = i.id
         WHERE i.id = ? AND i.status = "Pending" LIMIT 1',
        'i',
        array($invoiceId)
    );

    if (!$invoice || !hms_mark_invoice_paid($con, $invoiceId, $staffId, $method, $reference, $notes)) {
        hms_flash('danger', 'The admission payment could not be recorded.');
        hms_redirect('admission-payments.php');
    }

    /*
     * Paying before admission clears the request for a bed. A fee paid later -
     * while the patient is in a bed or at discharge - must not move an
     * admitted request back to "waiting for a bed".
     */
    if ((string) $invoice['request_status'] === 'Payment Pending') {
        hms_execute($con, 'UPDATE admission_requests SET status = "Paid" WHERE id = ?', 'i', array((int) $invoice['request_id']));
        hms_notify(
            $con,
            'nurse',
            null,
            'Admission cleared - bed needed',
            'Admission ' . $invoice['request_no'] . ' has been paid and is waiting for a bed.'
        );
        hms_log_audit($con, 'receptionist', $staffId, 'admission_payment_paid', 'admission_requests', (int) $invoice['request_id'], 'Admission request ' . $invoice['request_no'] . ' financially cleared at reception.');
        hms_flash('success', 'Admission payment recorded. A bed can now be assigned.');
    } else {
        hms_log_audit($con, 'receptionist', $staffId, 'admission_payment_paid', 'admission_requests', (int) $invoice['request_id'], 'Admission fee for ' . $invoice['request_no'] . ' paid after admission.');
        hms_flash('success', 'Admission fee received.');
    }
    hms_redirect('admission-payments.php');
}

$pendingSql = 'SELECT i.*, ar.id AS request_id, ar.request_no, ar.priority, ar.diagnosis, ar.requested_at, ar.status AS request_status,
            p.patient_number, p.first_name, p.middle_name, p.last_name,
            d.doctorName,
            (SELECT a.status FROM admissions a WHERE a.visit_id = ar.visit_id AND a.status <> "Cancelled" ORDER BY a.id DESC LIMIT 1) AS admission_status,
            (SELECT a.admission_no FROM admissions a WHERE a.visit_id = ar.visit_id AND a.status <> "Cancelled" ORDER BY a.id DESC LIMIT 1) AS admission_no
     FROM invoices i
     JOIN admission_requests ar ON ar.invoice_id = i.id
     JOIN patients p ON p.id = ar.patient_id
     LEFT JOIN doctors d ON d.id = ar.doctor_id
     WHERE i.status = "Pending" AND ar.status <> "Cancelled"';

/* Must be paid before a bed is given. */
$pending = hms_fetch_all(
    $con,
    $pendingSql . ' AND ar.status = "Payment Pending"
     ORDER BY FIELD(ar.priority, "Critical", "Urgent", "Normal"), ar.requested_at ASC'
);

/* Patient already cleared for / in a bed; fee paid later or at discharge. */
$later = hms_fetch_all(
    $con,
    $pendingSql . ' AND ar.status <> "Payment Pending"
     ORDER BY ar.requested_at ASC'
);

$recent = hms_fetch_all(
    $con,
    'SELECT i.*, ar.request_no, p.patient_number, p.first_name, p.middle_name, p.last_name,
            (SELECT pay.payment_method FROM payments pay WHERE pay.invoice_id = i.id ORDER BY pay.id DESC LIMIT 1) AS payment_method,
            (SELECT pay.paid_at FROM payments pay WHERE pay.invoice_id = i.id ORDER BY pay.id DESC LIMIT 1) AS paid_at
     FROM invoices i
     JOIN admission_requests ar ON ar.invoice_id = i.id
     JOIN patients p ON p.id = ar.patient_id
     WHERE i.status = "Paid"
     ORDER BY i.invoice_date DESC
     LIMIT 15'
);

$outstanding = 0.0;
foreach (array_merge($pending, $later) as $row) {
    $outstanding += max(0, (float) $row['total_amount'] - hms_invoice_paid_amount($con, (int) $row['id']));
}

hms_layout_header('Admission Payments', 'receptionist', 'admission-payments');
?>
<div class="hms-page-title">
    <div>
        <h1>Admission Payments</h1>
        <p class="text-muted mb-0">Admission fees paid before a bed is given, or later &mdash; while in a bed or at discharge.</p>
    </div>
    <a class="btn btn-outline-secondary" href="dashboard.php"><i class="bi bi-arrow-left me-1"></i>Dashboard</a>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-hospital"></i></span><div class="value"><?php echo count($pending) + count($later); ?></div><div class="label">Awaiting Payment</div></div></div>
    <div class="col-md-4"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-cash-stack"></i></span><div class="value"><?php echo hms_e(hms_money($outstanding)); ?></div><div class="label">Outstanding Value</div></div></div>
    <div class="col-md-4"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-check2-circle"></i></span><div class="value"><?php echo count($recent); ?></div><div class="label">Recently Settled</div></div></div>
</div>

<div class="hms-card p-4 mb-4">
    <h2 class="h5 mb-3">Pending Admission Charges</h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr><th>Request</th><th>Patient</th><th>Diagnosis</th><th>Doctor</th><th>Priority</th><th class="text-end">Amount</th><th class="text-end">Action</th></tr>
            </thead>
            <tbody>
            <?php foreach ($pending as $row) {
                $name = trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name']);
            ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($row['request_no']); ?></div>
                        <small class="text-muted"><?php echo hms_e($row['invoice_no']); ?></small>
                    </td>
                    <td><?php echo hms_e($name); ?><br><small class="text-muted"><?php echo hms_e($row['patient_number']); ?></small></td>
                    <td><?php echo hms_e($row['diagnosis'] ?: '—'); ?></td>
                    <td><?php echo hms_e($row['doctorName'] ?: '—'); ?></td>
                    <td><?php echo hms_status_badge($row['priority']); ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($row['total_amount'])); ?></td>
                    <td class="text-end text-nowrap">
                        <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#pay<?php echo (int) $row['id']; ?>">
                            <i class="bi bi-cash-coin me-1"></i>Receive Payment
                        </button>
                        <form method="post" class="d-inline">
                            <?php echo hms_csrf_field(); ?>
                            <input type="hidden" name="action" value="defer">
                            <input type="hidden" name="request_id" value="<?php echo (int) $row['request_id']; ?>">
                            <button class="btn btn-sm btn-outline-warning" title="Give a bed now; the fee is paid at discharge"><i class="bi bi-clock-history me-1"></i>Pay at Discharge</button>
                        </form>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$pending) { ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No admission payments are pending.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="hms-card p-4 mb-4">
    <h2 class="h5 mb-1">Pay Later &mdash; in a bed or at discharge</h2>
    <p class="text-muted small mb-3">These patients were given a bed without paying first. Take the fee whenever they pay, and before they leave.</p>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr><th>Request</th><th>Patient</th><th>Doctor</th><th>Status</th><th class="text-end">Due</th><th class="text-end">Action</th></tr>
            </thead>
            <tbody>
            <?php foreach ($later as $row) {
                $name = trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name']);
                $due = max(0, (float) $row['total_amount'] - hms_invoice_paid_amount($con, (int) $row['id']));
                if ((string) $row['admission_status'] === 'Discharged') {
                    $where = '<span class="badge text-bg-danger">Discharged &middot; unpaid</span>';
                } elseif (in_array((string) $row['admission_status'], array('Admitted', 'Transferred'), true)) {
                    $where = '<span class="badge text-bg-success">In a bed</span> <small class="text-muted">' . hms_e($row['admission_no']) . '</small>';
                } else {
                    $where = '<span class="badge text-bg-info">Waiting for bed</span>';
                }
            ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($row['request_no']); ?></div>
                        <small class="text-muted"><?php echo hms_e($row['invoice_no']); ?></small>
                    </td>
                    <td><?php echo hms_e($name); ?><br><small class="text-muted"><?php echo hms_e($row['patient_number']); ?></small></td>
                    <td><?php echo hms_e($row['doctorName'] ?: '—'); ?></td>
                    <td><?php echo $where; ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($due)); ?></td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#pay<?php echo (int) $row['id']; ?>">
                            <i class="bi bi-cash-coin me-1"></i>Receive Payment
                        </button>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$later) { ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No admission fees are waiting to be paid later.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="hms-card p-4">
    <h2 class="h5 mb-3">Recently Settled</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th>Request</th><th>Patient</th><th class="text-end">Amount</th><th>Method</th><th>Paid</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $row) { ?>
                <tr>
                    <td><?php echo hms_e($row['request_no']); ?></td>
                    <td><?php echo hms_e(trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name'])); ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($row['total_amount'])); ?></td>
                    <td><?php echo hms_e($row['payment_method'] ?: '—'); ?></td>
                    <td><?php echo hms_e($row['paid_at'] ? date('d M Y H:i', strtotime($row['paid_at'])) : '—'); ?></td>
                </tr>
            <?php } ?>
            <?php if (!$recent) { ?><tr><td colspan="5" class="text-center text-muted py-3">Nothing settled yet.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php foreach (array_merge($pending, $later) as $row) { $rowDue = max(0, (float) $row['total_amount'] - hms_invoice_paid_amount($con, (int) $row['id'])); ?>
<div class="modal fade" id="pay<?php echo (int) $row['id']; ?>" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">Admission Payment <?php echo hms_e($row['request_no']); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="invoice_id" value="<?php echo (int) $row['id']; ?>">
                <div class="alert alert-info">Amount due: <strong><?php echo hms_e(hms_money($rowDue)); ?></strong></div>
                <label class="form-label">Payment Method</label>
                <?php hms_render_payment_method_select(); ?>
                <div class="mt-3"><?php hms_render_reference_field(); ?></div>
                <label class="form-label mt-3">Notes</label>
                <textarea name="notes" class="form-control" rows="2" maxlength="255"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-success">Confirm Payment</button>
            </div>
        </form>
    </div>
</div>
<?php } ?>
<?php hms_reference_toggle_script(); ?>
<?php hms_layout_footer(); ?>
