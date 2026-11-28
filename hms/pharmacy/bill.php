<?php
/**
 * Pharmacy: build the bill for one prescription, then take the payment.
 *
 * One screen for the whole counter transaction. Before the invoice exists it
 * shows the prescribed lines with the price list's price and an editable
 * quantity; after it exists it shows the bill and the payment form. Payment
 * releases the prescription to the dispensing queue.
 */
session_start();
include 'include/config.php';
hms_require_role('pharmacist', 'logout.php');

$pharmacistId = (int) $_SESSION['id'];
$prescriptionId = hms_int(hms_get('prescription_id'));
if ($prescriptionId <= 0) {
    hms_redirect('billing.php');
}

$rx = hms_pharmacy_prescription($con, $prescriptionId);
if (!$rx) {
    hms_flash('danger', 'Prescription not found.');
    hms_redirect('billing.php');
}

$self = 'bill.php?prescription_id=' . $prescriptionId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = (string) hms_post('action');

    if ($action === 'bill') {
        /* Quantities arrive as qty[item_id]; hms_post() would flatten an array
           to the string "Array", so read it from $_POST directly. */
        $lines = (isset($_POST['qty']) && is_array($_POST['qty'])) ? $_POST['qty'] : array();

        $error = '';
        $invoice = hms_pharmacy_build_invoice($con, $prescriptionId, $lines, $error);
        if (!$invoice) {
            hms_flash('danger', $error !== '' ? $error : 'The bill could not be created.');
            hms_redirect($self);
        }

        hms_log_audit($con, 'pharmacist', $pharmacistId, 'medicine_invoice_raised', 'invoices', (int) $invoice['id'], 'Pharmacy invoice ' . $invoice['invoice_no'] . ' raised for RX-' . $prescriptionId . '.');
        hms_flash('success', 'Invoice ' . $invoice['invoice_no'] . ' raised for ' . hms_money($invoice['total']) . '. Take the payment at the counter.');
        hms_redirect($self);
    }

    if ($action === 'pay') {
        if (empty($rx['invoice_id'])) {
            hms_flash('danger', 'Build the bill before taking payment.');
            hms_redirect($self);
        }
        if ((string) $rx['invoice_status'] === 'Paid') {
            hms_flash('info', 'This invoice is already paid.');
            hms_redirect($self);
        }

        $method = hms_normalize_payment_method(hms_post('payment_method', 'Cash'));

        if (hms_pharmacy_mark_paid($con, (int) $rx['invoice_id'], $pharmacistId, $method, trim((string) hms_post('reference_no')), trim((string) hms_post('notes')))) {
            if (!empty($rx['phone'])) {
                hms_sms_send(
                    $con,
                    $rx['phone'],
                    'HMS: Pharmacy payment received for invoice ' . $rx['invoice_no'] . '. Please collect your medicines.',
                    (int) $rx['patient_id']
                );
            }
            hms_flash('success', 'Payment received. Print the receipt, then dispense the medicines.');
        } else {
            hms_flash('danger', 'The payment could not be recorded.');
        }
        hms_redirect($self);
    }

    if ($action === 'cancel_invoice') {
        /* Before any money has been taken the pharmacy can void a wrong bill
           and rebuild it - after a payment exists it must not vanish. */
        if (empty($rx['invoice_id'])) {
            hms_redirect($self);
        }
        $paid = hms_invoice_paid_amount($con, (int) $rx['invoice_id']);
        if ($paid > 0) {
            hms_flash('danger', 'This invoice has a payment against it and cannot be cancelled here.');
            hms_redirect($self);
        }
        hms_execute($con, 'UPDATE invoices SET status = "Cancelled" WHERE id = ?', 'i', array((int) $rx['invoice_id']));
        hms_execute($con, 'UPDATE prescriptions SET invoice_id = NULL, status = "Pending Payment" WHERE id = ?', 'i', array($prescriptionId));
        hms_execute($con, 'UPDATE prescription_items SET billed_quantity = NULL, unit_price = 0.00, status = "Pending" WHERE prescription_id = ?', 'i', array($prescriptionId));
        hms_log_audit($con, 'pharmacist', $pharmacistId, 'medicine_invoice_cancelled', 'invoices', (int) $rx['invoice_id'], 'Pharmacy invoice ' . $rx['invoice_no'] . ' cancelled before payment.');
        hms_flash('success', 'Invoice cancelled. You can build the bill again.');
        hms_redirect($self);
    }
}

$items = hms_pharmacy_prescription_items($con, $prescriptionId);
$isBilled = !empty($rx['invoice_id']);
$isPaid = $isBilled && (string) $rx['invoice_status'] === 'Paid';
$invoiceLines = $isBilled ? hms_pharmacy_invoice_lines($con, (int) $rx['invoice_id']) : array();
$paid = $isBilled ? hms_invoice_paid_amount($con, (int) $rx['invoice_id']) : 0.0;
$balance = $isBilled ? max(0, (float) $rx['invoice_total'] - $paid) : 0.0;

$patientName = trim($rx['first_name'] . ' ' . $rx['middle_name'] . ' ' . $rx['last_name']);

/* What the bill would come to if every line were billed as prescribed. */
$estimate = 0.0;
$blocked = array();
foreach ($items as $item) {
    $price = (float) $item['sale_price'];
    $quantity = max(1, (int) $item['quantity']);
    if (empty($item['medicine_id']) || $price <= 0 || (string) $item['medicine_status'] !== 'Active') {
        $blocked[] = hms_pharmacy_item_label($item);
        continue;
    }
    $estimate += $price * $quantity;
}

hms_layout_header('Pharmacy Bill', 'pharmacist', 'pharmacy-billing');
?>
<style>
    .bill-num { width: 92px; text-align: right; font-variant-numeric: tabular-nums; }
    .bill-meta { font-size: 12px; color: #7b8794; }
    .bill-total { font-size: 20px; font-weight: 700; color: #4c1d95; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Pharmacy Bill</h1>
        <p class="text-muted mb-0">
            RX-<?php echo (int) $rx['id']; ?> &middot; <?php echo hms_e($patientName); ?>
            <?php if ($isPaid) { ?><span class="badge text-bg-success ms-2">Paid</span>
            <?php } elseif ($isBilled) { ?><span class="badge text-bg-warning ms-2">Awaiting payment</span>
            <?php } else { ?><span class="badge text-bg-secondary ms-2">Not billed</span><?php } ?>
        </p>
    </div>
    <div class="d-flex gap-2">
        <?php if ($isBilled) { ?>
            <a class="btn btn-outline-secondary" target="_blank" href="medicine-invoice.php?invoice_id=<?php echo (int) $rx['invoice_id']; ?>">
                <i class="bi bi-printer me-1"></i><?php echo $isPaid ? 'Print Receipt' : 'Print Invoice'; ?>
            </a>
        <?php } ?>
        <a class="btn btn-outline-secondary" href="billing.php"><i class="bi bi-arrow-left me-1"></i>Billing Queue</a>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="hms-card p-4 mb-3">
            <h2 class="h5 mb-3">Patient</h2>
            <div><strong>Name:</strong> <?php echo hms_e($patientName); ?></div>
            <div><strong>Patient ID:</strong> <?php echo hms_e($rx['patient_number']); ?></div>
            <div><strong>Age / Gender:</strong> <?php echo hms_e($rx['age']); ?> / <?php echo hms_e($rx['gender']); ?></div>
            <div><strong>Mobile:</strong> <?php echo hms_e($rx['phone'] ?: '—'); ?></div>
            <hr>
            <div><strong>Visit:</strong> <?php echo hms_e($rx['visit_number']); ?></div>
            <div><strong>Prescriber:</strong> <?php echo hms_e($rx['doctorName'] ?: '—'); ?></div>
            <div><strong>Diagnosis:</strong> <?php echo hms_e($rx['diagnosis'] ?: '—'); ?></div>
            <?php if (trim((string) $rx['allergies']) !== '') { ?>
                <div class="alert alert-danger mt-3 mb-0 py-2">
                    <i class="bi bi-exclamation-octagon me-1"></i>
                    <strong>Allergies:</strong> <?php echo hms_e($rx['allergies']); ?>
                </div>
            <?php } ?>
        </div>

        <?php if ($isBilled) { ?>
            <div class="hms-card p-4">
                <h2 class="h5 mb-3">Amount</h2>
                <div class="d-flex justify-content-between"><span class="text-muted">Invoice</span><strong><?php echo hms_e($rx['invoice_no']); ?></strong></div>
                <div class="d-flex justify-content-between"><span class="text-muted">Total</span><strong><?php echo hms_e(hms_money($rx['invoice_total'])); ?></strong></div>
                <div class="d-flex justify-content-between"><span class="text-muted">Paid</span><strong><?php echo hms_e(hms_money($paid)); ?></strong></div>
                <hr>
                <div class="d-flex justify-content-between fs-5">
                    <span>Balance</span>
                    <strong class="<?php echo $balance > 0 ? 'text-danger' : 'text-success'; ?>"><?php echo hms_e(hms_money($balance)); ?></strong>
                </div>
                <?php if (!$isPaid && $paid <= 0) { ?>
                    <form method="post" class="mt-3">
                        <?php echo hms_csrf_field(); ?>
                        <input type="hidden" name="action" value="cancel_invoice">
                        <button class="btn btn-sm btn-outline-danger w-100"><i class="bi bi-x-circle me-1"></i>Cancel &amp; Rebuild</button>
                    </form>
                <?php } ?>
            </div>
        <?php } ?>
    </div>

    <div class="col-lg-8">
        <?php if (!$isBilled) { ?>
            <div class="hms-card p-4 mb-3">
                <h2 class="h5 mb-1">Build the Bill</h2>
                <p class="text-muted">
                    Prices come from the price list. Adjust the quantity to what you are actually handing over,
                    or set it to zero to leave a line off the bill.
                </p>

                <?php if ($blocked) { ?>
                    <div class="alert alert-warning">
                        <strong>These lines cannot be billed yet:</strong>
                        <?php echo hms_e(implode(', ', $blocked)); ?>.
                        They are missing a price or are not active on the
                        <a href="price-list.php?show=unpriced">price list</a>. Leave them at zero to bill the rest.
                    </div>
                <?php } ?>

                <form method="post">
                    <?php echo hms_csrf_field(); ?>
                    <input type="hidden" name="action" value="bill">
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                                <tr>
                                    <th>Medicine</th>
                                    <th>Directions</th>
                                    <th class="text-end" style="width:90px;">Stock</th>
                                    <th class="text-end" style="width:110px;">Unit Price</th>
                                    <th class="text-end" style="width:110px;">Qty to Bill</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($items as $item) {
                                $id = (int) $item['id'];
                                $price = (float) $item['sale_price'];
                                $usable = !empty($item['medicine_id']) && $price > 0 && (string) $item['medicine_status'] === 'Active';
                                $stock = (int) $item['stock_quantity'];
                                $prescribed = max(1, (int) $item['quantity']);
                                /* Never propose billing more than is on the shelf. */
                                $default = $usable ? min($prescribed, max(0, $stock)) : 0;
                                $directions = array_filter(array(
                                    trim((string) $item['dose']),
                                    trim((string) $item['route']),
                                    trim((string) $item['frequency']),
                                    trim((string) $item['duration'])
                                ), function ($v) { return $v !== ''; });
                            ?>
                                <tr<?php echo $usable ? '' : ' class="table-light"'; ?>>
                                    <td>
                                        <div class="fw-semibold"><?php echo hms_e(hms_pharmacy_item_label($item)); ?></div>
                                        <div class="bill-meta">
                                            Prescribed <?php echo (int) $prescribed; ?>
                                            <?php if (!empty($item['unit'])) { ?> <?php echo hms_e($item['unit']); ?><?php } ?>
                                            <?php if (!$usable) { ?>
                                                &middot; <span class="text-danger">not billable</span>
                                            <?php } ?>
                                        </div>
                                    </td>
                                    <td class="bill-meta"><?php echo hms_e($directions ? implode(' · ', $directions) : '—'); ?></td>
                                    <td class="text-end<?php echo ($usable && $stock < $prescribed) ? ' text-danger fw-semibold' : ''; ?>">
                                        <?php echo $usable ? (int) $stock : '—'; ?>
                                    </td>
                                    <td class="text-end"><?php echo $usable ? hms_e(hms_money($price)) : '—'; ?></td>
                                    <td class="text-end">
                                        <input type="text" inputmode="numeric" class="form-control form-control-sm bill-num"
                                               name="qty[<?php echo $id; ?>]"
                                               value="<?php echo (int) $default; ?>"
                                               <?php echo $usable ? '' : 'readonly'; ?>>
                                    </td>
                                </tr>
                            <?php } ?>
                            <?php if (!$items) { ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">This prescription has no lines.</td></tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($items) { ?>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                            <div>
                                <div class="text-muted small">As prescribed, this would come to</div>
                                <div class="bill-total"><?php echo hms_e(hms_money($estimate)); ?></div>
                            </div>
                            <button class="btn btn-primary"><i class="bi bi-receipt me-1"></i>Create Invoice</button>
                        </div>
                    <?php } ?>
                </form>
            </div>
        <?php } else { ?>
            <div class="hms-card p-4 mb-3">
                <h2 class="h5 mb-3">Invoice <?php echo hms_e($rx['invoice_no']); ?></h2>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Medicine</th><th class="text-end">Qty</th><th class="text-end">Unit Price</th><th class="text-end">Amount</th></tr></thead>
                        <tbody>
                        <?php foreach ($invoiceLines as $line) { ?>
                            <tr>
                                <td><?php echo hms_e(preg_replace('/^Medicine - /', '', (string) $line['description'])); ?></td>
                                <td class="text-end"><?php echo (int) $line['quantity']; ?></td>
                                <td class="text-end"><?php echo hms_e(hms_money($line['unit_price'])); ?></td>
                                <td class="text-end"><?php echo hms_e(hms_money($line['total_price'])); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                        <tfoot>
                            <tr class="fw-bold"><td colspan="3" class="text-end">Total</td><td class="text-end"><?php echo hms_e(hms_money($rx['invoice_total'])); ?></td></tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="hms-card p-4">
                <h2 class="h5 mb-3">Take Payment</h2>
                <?php if ($isPaid) { ?>
                    <div class="alert alert-success mb-0">
                        <i class="bi bi-check2-circle me-1"></i>
                        Paid in full. Print the receipt for the patient, then hand over the medicines from the
                        <a href="prescriptions.php">dispensing queue</a>.
                    </div>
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
                            Receiving <strong><?php echo hms_e(hms_money($balance)); ?></strong> at the pharmacy counter.
                            Once recorded, the prescription moves to the dispensing queue.
                        </div>
                        <button class="btn btn-success"><i class="bi bi-cash-coin me-1"></i>Record Payment</button>
                    </form>
                <?php } ?>
            </div>
        <?php } ?>
    </div>
</div>
<?php hms_reference_toggle_script(); ?>
<?php hms_layout_footer(); ?>
