<?php
/**
 * Reception: take payment for one investigation / procedure invoice.
 *
 * Settling the invoice is what releases the work: diagnostic requests appear on
 * the department worklist, procedures are marked complete, and the visit moves
 * out of "Awaiting Payment".
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$staffId = (int) $_SESSION['id'];
$invoiceId = hms_int(hms_get('invoice_id'));
if ($invoiceId <= 0) {
    hms_redirect('investigation-payments.php');
}

$invoice = hms_fetch_one($con, 'SELECT * FROM invoices WHERE id = ? LIMIT 1', 'i', array($invoiceId));
if (!$invoice) {
    hms_flash('danger', 'Invoice not found.');
    hms_redirect('investigation-payments.php');
}

$patient = hms_fetch_one(
    $con,
    'SELECT patient_number, first_name, middle_name, last_name, age, gender, phone, address, allergies
     FROM patients WHERE id = ?',
    'i',
    array((int) $invoice['patient_id'])
);

$visit = null;
if (!empty($invoice['visit_id'])) {
    $visit = hms_fetch_one(
        $con,
        'SELECT v.*, d.name AS department_name, doc.doctorName
         FROM patient_visits v
         LEFT JOIN departments d ON d.id = v.department_id
         LEFT JOIN doctors doc ON doc.id = v.doctor_id
         WHERE v.id = ?',
        'i',
        array((int) $invoice['visit_id'])
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();

    if (hms_post('action') === 'pay') {
        if ((string) $invoice['status'] === 'Paid') {
            hms_flash('info', 'This invoice is already paid.');
            hms_redirect('investigation-payment.php?invoice_id=' . $invoiceId);
        }
        if ((string) $invoice['status'] === 'Cancelled') {
            hms_flash('danger', 'This invoice has been cancelled and cannot be paid.');
            hms_redirect('investigation-payment.php?invoice_id=' . $invoiceId);
        }

        $method = hms_normalize_payment_method(hms_post('payment_method', 'Cash'));
        $reference = trim((string) hms_post('reference_no'));
        $notes = trim((string) hms_post('notes'));

        if (hms_mark_investigation_invoice_paid($con, $invoiceId, $staffId, $method, $reference, $notes)) {
            if ($patient && !empty($patient['phone'])) {
                hms_sms_send(
                    $con,
                    $patient['phone'],
                    'HMS: Payment received for investigation invoice ' . $invoice['invoice_no'] . '. Please proceed to the department.',
                    (int) $invoice['patient_id']
                );
            }
            hms_flash('success', 'Payment recorded. Print the receipt for the patient to take to the department.');
        } else {
            hms_flash('danger', 'The payment could not be recorded. Please check the invoice.');
        }
        hms_redirect('investigation-payment.php?invoice_id=' . $invoiceId);
    }
}

$requests = hms_investigation_invoice_requests($con, $invoiceId);
$payments = hms_fetch_all($con, 'SELECT * FROM payments WHERE invoice_id = ? ORDER BY id', 'i', array($invoiceId));
$paid = hms_invoice_paid_amount($con, $invoiceId);
$balance = max(0, (float) $invoice['total_amount'] - $paid);
$isPaid = (string) $invoice['status'] === 'Paid' || $balance <= 0;

$patientName = $patient
    ? trim($patient['first_name'] . ' ' . $patient['middle_name'] . ' ' . $patient['last_name'])
    : 'Unknown patient';

hms_layout_header('Investigation Payment', 'receptionist', 'investigation-payments');
?>
<div class="hms-page-title">
    <div>
        <h1>Investigation Payment</h1>
        <p class="text-muted mb-0">
            Invoice <?php echo hms_e($invoice['invoice_no']); ?> &mdash; <?php echo hms_e($patientName); ?>
            <?php if ($isPaid) { ?><span class="badge text-bg-success ms-2">Paid</span><?php } ?>
        </p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" target="_blank" href="investigation-invoice.php?invoice_id=<?php echo (int) $invoiceId; ?>">
            <i class="bi bi-printer me-1"></i><?php echo $isPaid ? 'Print Receipt' : 'Print Invoice'; ?>
        </a>
        <a class="btn btn-outline-secondary" href="investigation-payments.php"><i class="bi bi-arrow-left me-1"></i>All Payments</a>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="hms-card p-4 mb-3">
            <h2 class="h5 mb-3">Patient</h2>
            <div><strong>Name:</strong> <?php echo hms_e($patientName); ?></div>
            <div><strong>Patient ID:</strong> <?php echo hms_e($patient ? $patient['patient_number'] : '—'); ?></div>
            <div><strong>Age / Gender:</strong> <?php echo hms_e($patient ? $patient['age'] : '—'); ?> / <?php echo hms_e($patient ? $patient['gender'] : '—'); ?></div>
            <div><strong>Mobile:</strong> <?php echo hms_e($patient && $patient['phone'] ? $patient['phone'] : '—'); ?></div>
            <hr>
            <div><strong>Visit:</strong> <?php echo hms_e($visit ? $visit['visit_number'] : '—'); ?></div>
            <div><strong>Date:</strong> <?php echo hms_e(date('d M Y H:i', strtotime($invoice['invoice_date']))); ?></div>
            <div><strong>Department:</strong> <?php echo hms_e($visit && $visit['department_name'] ? $visit['department_name'] : '—'); ?></div>
            <div><strong>Requested by:</strong> <?php echo hms_e($visit && $visit['doctorName'] ? $visit['doctorName'] : '—'); ?></div>
        </div>

        <div class="hms-card p-4">
            <h2 class="h5 mb-3">Amount</h2>
            <div class="d-flex justify-content-between"><span class="text-muted">Total</span><strong><?php echo hms_e(hms_money($invoice['total_amount'])); ?></strong></div>
            <div class="d-flex justify-content-between"><span class="text-muted">Paid</span><strong><?php echo hms_e(hms_money($paid)); ?></strong></div>
            <hr>
            <div class="d-flex justify-content-between fs-5"><span>Balance</span><strong class="<?php echo $balance > 0 ? 'text-danger' : 'text-success'; ?>"><?php echo hms_e(hms_money($balance)); ?></strong></div>

            <?php if ($payments) { ?>
                <hr>
                <h3 class="h6">Payments Received</h3>
                <?php foreach ($payments as $payment) { ?>
                    <div class="small text-muted">
                        <?php echo hms_e(hms_money($payment['amount'])); ?> by <?php echo hms_e($payment['payment_method']); ?>
                        on <?php echo hms_e(date('d M Y H:i', strtotime($payment['paid_at']))); ?>
                        <?php if (trim((string) $payment['reference_no']) !== '') { ?>&middot; Ref <?php echo hms_e($payment['reference_no']); ?><?php } ?>
                    </div>
                <?php } ?>
            <?php } ?>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="hms-card p-4 mb-3">
            <h2 class="h5 mb-3">What Was Ordered</h2>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Item</th><th>Type</th><th>Priority</th><th class="text-end">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($requests as $request) { ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?php echo hms_e(hms_investigation_label($request['test_name'], $request['variant_name'])); ?></div>
                                <small class="text-muted">
                                    <?php echo hms_e($request['category_name'] ?: 'Uncategorised'); ?>
                                    <?php if (trim((string) $request['turnaround_time']) !== '' && $request['turnaround_time'] !== 'Not set') { ?>
                                        &middot; Result in <?php echo hms_e($request['turnaround_time']); ?>
                                    <?php } ?>
                                </small>
                                <?php if (trim((string) $request['prep_instructions']) !== '') { ?>
                                    <div class="small text-warning-emphasis"><i class="bi bi-info-circle me-1"></i><?php echo hms_e($request['prep_instructions']); ?></div>
                                <?php } ?>
                            </td>
                            <td><span class="badge text-bg-light border"><?php echo hms_e($request['modality']); ?></span></td>
                            <td><?php echo hms_e($request['priority']); ?></td>
                            <td class="text-end"><?php echo hms_e(hms_money(hms_investigation_request_price($request))); ?></td>
                        </tr>
                    <?php } ?>
                    <?php if (!$requests) { ?>
                        <tr><td colspan="4" class="text-center text-muted py-3">No items on this invoice.</td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="hms-card p-4">
            <h2 class="h5 mb-3">Take Payment</h2>
            <?php if ($isPaid) { ?>
                <div class="alert alert-success mb-0">
                    <i class="bi bi-check2-circle me-1"></i>
                    This invoice is settled. The work has been released to the department
                    &mdash; print the receipt for the patient to carry.
                </div>
            <?php } elseif ((string) $invoice['status'] === 'Cancelled') { ?>
                <div class="alert alert-secondary mb-0">This invoice has been cancelled.</div>
            <?php } else { ?>
                <form method="post">
                    <?php echo hms_csrf_field(); ?>
                    <input type="hidden" name="action" value="pay">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Payment Method</label>
                            <?php hms_render_payment_method_select(); ?>
                        </div>
                        <?php hms_render_reference_field('', 'col-md-6'); ?>
                        <div class="col-12">
                            <label class="form-label">Notes</label>
                            <input type="text" name="notes" class="form-control" maxlength="255">
                        </div>
                    </div>
                    <div class="alert alert-light border mt-3 mb-3">
                        Receiving <strong><?php echo hms_e(hms_money($balance)); ?></strong>.
                        Once recorded, the laboratory and imaging work becomes visible to the department,
                        and any procedure on this invoice is marked as done.
                    </div>
                    <button class="btn btn-success"><i class="bi bi-cash-coin me-1"></i>Record Payment</button>
                </form>
            <?php } ?>
        </div>
    </div>
</div>
<?php hms_reference_toggle_script(); ?>
<?php hms_layout_footer(); ?>
