<?php
/**
 * Reception: take the consultation fee for one visit and release it to the doctor.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$staffId = (int) $_SESSION['id'];
$visitId = hms_int(hms_get('visit_id'));
if ($visitId <= 0) {
    hms_redirect('consultation-payments.php');
}

$visit = hms_fetch_one(
    $con,
    'SELECT v.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender, p.phone, p.address,
            d.name AS department_name, doc.doctorName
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
    hms_redirect('consultation-payments.php');
}

/* Needed by the POST handler below as well as the page, so it is built here. */
$patientName = trim($visit['first_name'] . ' ' . $visit['middle_name'] . ' ' . $visit['last_name']);

$invoice = hms_visit_consultation_invoice($con, $visitId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = hms_post('action');

    /* Raise a missing invoice (visit checked in before this module, or a failed insert). */
    if ($action === 'raise') {
        $feeRaw = str_replace(',', '', trim(hms_post('consultation_fee')));
        $fee = is_numeric($feeRaw) ? round((float) $feeRaw, 2) : -1;
        if ($fee < 0) {
            hms_flash('danger', 'Enter the consultation fee as a number.');
            hms_redirect('consultation-payment.php?visit_id=' . $visitId);
        }
        $newId = hms_create_consultation_invoice($con, (int) $visit['patient_id'], $visitId, $fee, 'Consultation Fee - ' . $visit['visit_number']);
        if ($newId <= 0) {
            hms_flash('danger', 'The consultation invoice could not be created.');
        } else {
            hms_log_audit($con, 'receptionist', $staffId, 'consultation_invoice_raised', 'invoices', $newId, 'Consultation invoice for visit ' . $visit['visit_number'] . '.');
            hms_flash('success', 'Consultation invoice raised.');
        }
        hms_redirect('consultation-payment.php?visit_id=' . $visitId);
    }

    if ($action === 'pay') {
        if (!$invoice) {
            hms_flash('danger', 'There is no consultation invoice for this visit yet.');
            hms_redirect('consultation-payment.php?visit_id=' . $visitId);
        }
        if ((string) $invoice['status'] === 'Paid') {
            hms_flash('info', 'This consultation fee is already paid.');
            hms_redirect('consultation-payment.php?visit_id=' . $visitId);
        }

        $method = hms_normalize_payment_method(hms_post('payment_method', 'Cash'));
        $reference = trim(hms_post('reference_no'));
        $notes = trim(hms_post('notes'));

        if (hms_mark_invoice_paid($con, (int) $invoice['id'], $staffId, $method, $reference, $notes)) {
            /* Fee settled: release the visit into the doctor's queue. */
            hms_execute($con, 'UPDATE patient_visits SET status = "Waiting" WHERE id = ? AND status = "Awaiting Payment"', 'i', array($visitId));
            /* The fee is what releases the visit, so this is when the doctor
               gains a patient. Alert the named doctor if the visit has one,
               otherwise every doctor, since anyone may pick it up. */
            hms_notify(
                $con,
                'doctor',
                !empty($visit['doctor_id']) ? (int) $visit['doctor_id'] : null,
                'Patient ready to be seen',
                $patientName . ' (' . $visit['patient_number'] . ') - visit ' . $visit['visit_number']
                    . ($visit['department_name'] ? ', ' . $visit['department_name'] : '') . '.'
            );
            hms_log_audit($con, 'receptionist', $staffId, 'consultation_paid', 'invoices', (int) $invoice['id'], 'Consultation fee received for visit ' . $visit['visit_number'] . '.');
            if (!empty($visit['phone'])) {
                hms_sms_send($con, $visit['phone'], 'Consultation fee received for visit ' . $visit['visit_number'] . '. Please proceed to the doctor.', (int) $visit['patient_id']);
            }
            hms_flash('success', 'Payment recorded. The patient can now see the doctor.');
        } else {
            hms_flash('danger', 'The payment could not be recorded. Please check the invoice.');
        }
        hms_redirect('consultation-payment.php?visit_id=' . $visitId);
    }
}

$paid = $invoice ? hms_invoice_paid_amount($con, (int) $invoice['id']) : 0.0;
$isPaid = hms_visit_consultation_paid($con, $visitId);

hms_layout_header('Consultation Payment', 'receptionist', 'consultation-payments');
?>
<div class="hms-page-title">
    <div>
        <h1>Consultation Payment</h1>
        <p class="text-muted mb-0">Visit <?php echo hms_e($visit['visit_number']); ?> &mdash; <?php echo hms_e($patientName); ?></p>
    </div>
    <a class="btn btn-outline-secondary" href="consultation-payments.php"><i class="bi bi-arrow-left me-1"></i>All Payments</a>
</div>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="hms-card p-4">
            <h2 class="h5 mb-3">Patient</h2>
            <div><strong>Name:</strong> <?php echo hms_e($patientName); ?></div>
            <div><strong>Patient ID:</strong> <?php echo hms_e($visit['patient_number']); ?></div>
            <div><strong>Age / Gender:</strong> <?php echo hms_e($visit['age']); ?> / <?php echo hms_e($visit['gender']); ?></div>
            <div><strong>Address:</strong> <?php echo hms_e($visit['address'] ?: '—'); ?></div>
            <hr>
            <div><strong>Visit Type:</strong> <?php echo hms_e($visit['visit_type']); ?></div>
            <div><strong>Date:</strong> <?php echo hms_e(date('d M Y H:i', strtotime($visit['visit_date']))); ?></div>
            <div><strong>Department:</strong> <?php echo hms_e($visit['department_name'] ?: '—'); ?></div>
            <div><strong>Doctor:</strong> <?php echo hms_e($visit['doctorName'] ?: 'Assign later'); ?></div>
            <div class="mt-3"><?php echo hms_status_badge($visit['status']); ?></div>
        </div>
    </div>

    <div class="col-lg-7">
        <?php if (!$invoice) { ?>
        <div class="hms-card p-4">
            <h2 class="h5 mb-2">No consultation invoice yet</h2>
            <p class="text-muted">This visit was checked in without a consultation fee. Raise one now.</p>
            <form method="post" class="row g-3 align-items-end">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="raise">
                <div class="col-sm-6">
                    <label class="form-label">Consultation Fee</label>
                    <div class="input-group">
                        <span class="input-group-text">$</span>
                        <input type="number" step="0.01" min="0" name="consultation_fee" class="form-control" required>
                    </div>
                </div>
                <div class="col-sm-6">
                    <button class="btn btn-primary w-100"><i class="bi bi-receipt me-1"></i>Raise Invoice</button>
                </div>
            </form>
        </div>
        <?php } else { ?>

        <div class="hms-card p-4 mb-3">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                <div>
                    <h2 class="h5 mb-1">Invoice <?php echo hms_e($invoice['invoice_no']); ?></h2>
                    <div class="text-muted small"><?php echo hms_e(date('d M Y H:i', strtotime($invoice['invoice_date']))); ?></div>
                </div>
                <?php if ($isPaid) { ?>
                    <span class="badge text-bg-success fs-6">Paid</span>
                <?php } else { ?>
                    <span class="badge text-bg-warning fs-6">Pending</span>
                <?php } ?>
            </div>
            <table class="table mb-0">
                <tbody>
                    <tr><td>Consultation Fee</td><td class="text-end fw-semibold"><?php echo hms_e(hms_money($invoice['total_amount'])); ?></td></tr>
                    <tr><td>Received</td><td class="text-end"><?php echo hms_e(hms_money($paid)); ?></td></tr>
                    <tr class="table-light"><td class="fw-semibold">Balance</td><td class="text-end fw-semibold"><?php echo hms_e(hms_money(max(0, (float) $invoice['total_amount'] - $paid))); ?></td></tr>
                </tbody>
            </table>
        </div>

        <?php if ($isPaid) { ?>
        <div class="hms-card p-4">
            <h2 class="h5 mb-2">Payment complete</h2>
            <p class="text-muted">The consultation fee has been received and this visit is released to the doctor.</p>
            <a class="btn btn-primary" target="_blank" href="consultation-invoice.php?visit_id=<?php echo (int) $visitId; ?>">
                <i class="bi bi-printer me-1"></i>Print Invoice
            </a>
            <a class="btn btn-outline-secondary" href="consultation-payments.php">Next Patient</a>
        </div>
        <?php } else { ?>
        <div class="hms-card p-4">
            <h2 class="h5 mb-3">Record Payment</h2>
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
                <button class="btn btn-primary mt-4"><i class="bi bi-cash-coin me-1"></i>Confirm Payment of <?php echo hms_e(hms_money($invoice['total_amount'])); ?></button>
            </form>
        </div>
        <?php } ?>

        <?php } ?>
    </div>
</div>
<?php hms_reference_toggle_script(); ?>
<?php hms_layout_footer(); ?>
