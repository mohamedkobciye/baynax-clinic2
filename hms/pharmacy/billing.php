<?php
/**
 * Pharmacy: the billing queue.
 *
 * Two piles of work. Prescriptions the doctor has sent over that nobody has
 * priced yet, and invoices already raised that are waiting for the patient to
 * pay at the counter. Medicine is the only charge the pharmacy takes itself -
 * consultation, investigations and admissions are reception's.
 */
session_start();
include 'include/config.php';
hms_require_role('pharmacist', 'logout.php');

$toBill = hms_fetch_all(
    $con,
    'SELECT rx.id, rx.created_at, rx.diagnosis, v.visit_number,
            p.patient_number, p.first_name, p.middle_name, p.last_name,
            d.doctorName,
            (SELECT COUNT(*) FROM prescription_items pi WHERE pi.prescription_id = rx.id) AS line_count,
            (SELECT COUNT(*) FROM prescription_items pi
              LEFT JOIN medicines m ON m.id = pi.medicine_id
              WHERE pi.prescription_id = rx.id AND (m.id IS NULL OR m.sale_price <= 0 OR m.status <> "Active")) AS problem_count
     FROM prescriptions rx
     JOIN patient_visits v ON v.id = rx.visit_id
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN doctors d ON d.id = rx.doctor_id
     WHERE (rx.invoice_id IS NULL OR rx.invoice_id = 0)
       AND rx.status NOT IN ("Cancelled","Dispensed")
     ORDER BY rx.created_at ASC'
);

$toCollect = hms_fetch_all(
    $con,
    'SELECT i.id AS invoice_id, i.invoice_no, i.invoice_date, i.total_amount, i.status,
            rx.id AS prescription_id,
            p.patient_number, p.first_name, p.middle_name, p.last_name,
            v.visit_number,
            (SELECT COALESCE(SUM(pay.amount), 0) FROM payments pay WHERE pay.invoice_id = i.id) AS paid_amount
     FROM invoices i
     JOIN prescriptions rx ON rx.invoice_id = i.id
     JOIN patient_visits v ON v.id = rx.visit_id
     JOIN patients p ON p.id = v.patient_id
     WHERE i.status = "Pending"
     ORDER BY i.invoice_date ASC'
);

$stats = array(
    'to_bill' => count($toBill),
    'to_collect' => count($toCollect),
    'outstanding' => 0.0,
    'taken_today' => (float) hms_scalar(
        $con,
        'SELECT COALESCE(SUM(pay.amount), 0) FROM payments pay
          JOIN invoices i ON i.id = pay.invoice_id
          JOIN invoice_items it ON it.invoice_id = i.id AND it.item_type = "Medicine"
          WHERE DATE(pay.paid_at) = CURDATE()'
    ),
    'unpriced' => hms_pharmacy_unpriced_count($con)
);
foreach ($toCollect as $row) {
    $stats['outstanding'] += max(0, (float) $row['total_amount'] - (float) $row['paid_amount']);
}

hms_layout_header('Pharmacy Billing', 'pharmacist', 'pharmacy-billing');
?>
<div class="hms-page-title">
    <div>
        <h1>Pharmacy Billing</h1>
        <p class="text-muted mb-0">Price the prescription, take the payment, print the receipt, then dispense.</p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="price-list.php"><i class="bi bi-tags me-1"></i>Price List</a>
        <a class="btn btn-outline-secondary" href="prescriptions.php"><i class="bi bi-capsule me-1"></i>Dispensing Queue</a>
    </div>
</div>

<?php if ($stats['unpriced'] > 0) { ?>
    <div class="alert alert-warning d-flex align-items-start gap-2">
        <i class="bi bi-exclamation-triangle-fill mt-1"></i>
        <div>
            <strong><?php echo (int) $stats['unpriced']; ?> products on the price list have no price.</strong>
            A prescription containing one of them cannot be billed until it is priced.
            <a href="price-list.php?show=unpriced">Price them now</a>.
        </div>
    </div>
<?php } ?>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-clipboard-plus"></i></span><div class="value"><?php echo (int) $stats['to_bill']; ?></div><div class="label">Waiting to be Billed</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-hourglass-split"></i></span><div class="value"><?php echo (int) $stats['to_collect']; ?></div><div class="label">Awaiting Payment</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-cash-stack"></i></span><div class="value"><?php echo hms_e(hms_money($stats['outstanding'])); ?></div><div class="label">Outstanding</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-wallet2"></i></span><div class="value"><?php echo hms_e(hms_money($stats['taken_today'])); ?></div><div class="label">Taken Today</div></div></div>
</div>

<div class="hms-card p-4 mb-4">
    <h2 class="h5 mb-1">Prescriptions to Bill</h2>
    <p class="text-muted">The doctor has prescribed; the pharmacy decides quantities and prices.</p>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr><th>Prescription</th><th>Patient</th><th>Diagnosis</th><th>Prescriber</th><th class="text-end">Lines</th><th class="text-end">Action</th></tr>
            </thead>
            <tbody>
            <?php foreach ($toBill as $rx) {
                $name = trim($rx['first_name'] . ' ' . $rx['middle_name'] . ' ' . $rx['last_name']);
            ?>
                <tr>
                    <td>
                        <div class="fw-semibold">RX-<?php echo (int) $rx['id']; ?></div>
                        <small class="text-muted"><?php echo hms_e($rx['visit_number']); ?> &middot; <?php echo hms_e(date('d M Y H:i', strtotime($rx['created_at']))); ?></small>
                    </td>
                    <td><?php echo hms_e($name); ?><br><small class="text-muted"><?php echo hms_e($rx['patient_number']); ?></small></td>
                    <td><?php echo hms_e($rx['diagnosis'] ?: '—'); ?></td>
                    <td><?php echo hms_e($rx['doctorName'] ?: '—'); ?></td>
                    <td class="text-end">
                        <?php echo (int) $rx['line_count']; ?>
                        <?php if ((int) $rx['problem_count'] > 0) { ?>
                            <br><span class="badge text-bg-warning"><?php echo (int) $rx['problem_count']; ?> need pricing</span>
                        <?php } ?>
                    </td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-primary" href="bill.php?prescription_id=<?php echo (int) $rx['id']; ?>">
                            <i class="bi bi-receipt me-1"></i>Build Bill
                        </a>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$toBill) { ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No prescriptions are waiting to be billed.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<div class="hms-card p-4">
    <h2 class="h5 mb-1">Awaiting Payment</h2>
    <p class="text-muted">Billed, but the patient has not paid at the counter yet.</p>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr><th>Invoice</th><th>Patient</th><th>Visit</th><th class="text-end">Total</th><th class="text-end">Balance</th><th class="text-end">Action</th></tr>
            </thead>
            <tbody>
            <?php foreach ($toCollect as $row) {
                $name = trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name']);
                $balance = max(0, (float) $row['total_amount'] - (float) $row['paid_amount']);
            ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($row['invoice_no']); ?></div>
                        <small class="text-muted"><?php echo hms_e(date('d M Y H:i', strtotime($row['invoice_date']))); ?></small>
                    </td>
                    <td><?php echo hms_e($name); ?><br><small class="text-muted"><?php echo hms_e($row['patient_number']); ?></small></td>
                    <td><?php echo hms_e($row['visit_number']); ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($row['total_amount'])); ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($balance)); ?></td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-success" href="bill.php?prescription_id=<?php echo (int) $row['prescription_id']; ?>">
                            <i class="bi bi-cash-coin me-1"></i>Take Payment
                        </a>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$toCollect) { ?>
                <tr><td colspan="6" class="text-center text-muted py-4">Nothing is waiting for payment.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php hms_layout_footer(); ?>
