<?php
/**
 * Reception: price one visit's investigation order, then raise the invoice.
 *
 * The doctor orders the work and never touches money - anything the catalogue
 * cannot price arrives here at 0.00. This is where the amount is decided, so
 * the price lands on the request itself (lab_requests.unit_price) rather than
 * on the shared catalogue: one patient's negotiated price must never quietly
 * rewrite the hospital's price list.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$staffId   = (int) $_SESSION['id'];
$visitId   = hms_int(hms_get('visit_id'));
$patientId = hms_int(hms_get('patient_id'));

if ($patientId <= 0) {
    hms_flash('danger', 'That order could not be found.');
    hms_redirect('investigation-payments.php');
}

/**
 * Everything still unbilled on this order, with whatever price the system can
 * already work out. A visit_id of 0 is legitimate - some requests are not tied
 * to a visit - so it is matched as written rather than required.
 */
function hms_ix_price_rows($con, $visitId, $patientId)
{
    return hms_fetch_all(
        $con,
        'SELECT r.id, r.unit_price, r.priority, r.requested_at, r.clinical_notes,
                t.name AS test_name, t.modality, t.price AS catalog_price,
                v.name AS variant_name, v.price AS variant_price,
                c.name AS category_name
         FROM lab_requests r
         JOIN lab_tests t ON t.id = r.test_id
         LEFT JOIN lab_test_variants v ON v.id = r.variant_id
         LEFT JOIN lab_categories c ON c.id = t.category_id
         WHERE r.patient_id = ?
           AND COALESCE(r.visit_id, 0) = ?
           AND (r.invoice_id IS NULL OR r.invoice_id = 0)
           AND r.status <> "Cancelled"
         ORDER BY r.id',
        'ii',
        array($patientId, $visitId)
    );
}

$patient = hms_fetch_one(
    $con,
    'SELECT p.*, v.visit_number, doc.doctorName
     FROM patients p
     LEFT JOIN patient_visits v ON v.id = ?
     LEFT JOIN doctors doc ON doc.id = v.doctor_id
     WHERE p.id = ?',
    'ii',
    array($visitId, $patientId)
);
if (!$patient) {
    hms_flash('danger', 'That patient could not be found.');
    hms_redirect('investigation-payments.php');
}
$patientName = trim($patient['first_name'] . ' ' . $patient['middle_name'] . ' ' . $patient['last_name']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();

    /* Re-read rather than trusting the posted list: the doctor may have added
       or cancelled something while this page was open. */
    $rows = hms_ix_price_rows($con, $visitId, $patientId);
    if (!$rows) {
        hms_flash('warning', 'That order has already been invoiced.');
        hms_redirect('investigation-payments.php');
    }

    $posted  = isset($_POST['price']) && is_array($_POST['price']) ? $_POST['price'] : array();
    $prices  = array();
    $missing = array();

    foreach ($rows as $row) {
        $id    = (int) $row['id'];
        $label = hms_investigation_label($row['test_name'], $row['variant_name']);
        $raw   = isset($posted[$id]) ? str_replace(',', '', trim((string) $posted[$id])) : '';

        if ($raw === '' || !is_numeric($raw)) {
            $missing[] = $label;
            continue;
        }
        $value = round((float) $raw, 2);
        if ($value <= 0) {
            $missing[] = $label;
            continue;
        }
        $prices[$id] = $value;
    }

    /*
     * Every line must carry a price before the invoice is raised.
     * hms_create_investigation_invoice() skips a zero-priced row rather than
     * failing, so a half-priced order would produce an invoice that quietly
     * left tests off it and still owing.
     */
    if ($missing) {
        hms_flash('danger', 'Enter a price above zero for: ' . implode(', ', $missing) . '.');
        hms_redirect('investigation-price.php?visit_id=' . $visitId . '&patient_id=' . $patientId);
    }

    foreach ($prices as $id => $value) {
        hms_execute($con, 'UPDATE lab_requests SET unit_price = ? WHERE id = ?', 'di', array($value, $id));
    }

    hms_log_audit(
        $con,
        'receptionist',
        $staffId,
        'investigation_priced',
        'lab_requests',
        $visitId,
        count($prices) . ' investigation line(s) priced at reception for ' . $patientName
            . ($patient['visit_number'] ? ' (visit ' . $patient['visit_number'] . ')' : '') . '.'
    );

    if (hms_post('action') === 'save_only') {
        hms_flash('success', 'Prices saved.');
        hms_redirect('investigation-price.php?visit_id=' . $visitId . '&patient_id=' . $patientId);
    }

    $invoice = hms_create_investigation_invoice($con, $patientId, $visitId, array_keys($prices));
    if (!$invoice) {
        hms_flash('danger', 'Prices were saved but the invoice could not be raised. Please try again.');
        hms_redirect('investigation-price.php?visit_id=' . $visitId . '&patient_id=' . $patientId);
    }

    hms_log_audit(
        $con,
        'receptionist',
        $staffId,
        'investigation_invoice_raised',
        'invoices',
        (int) $invoice['id'],
        'Investigation invoice ' . $invoice['invoice_no'] . ' raised at reception for ' . $patientName . '.'
    );
    hms_flash('success', 'Invoice ' . $invoice['invoice_no'] . ' raised for ' . hms_money($invoice['total']) . '. Take the payment below.');
    hms_redirect('investigation-payments.php');
}

$rows = hms_ix_price_rows($con, $visitId, $patientId);
if (!$rows) {
    hms_flash('info', 'Everything on that order has been invoiced already.');
    hms_redirect('investigation-payments.php');
}

$suggestedTotal = 0.0;
foreach ($rows as $row) {
    $suggestedTotal += hms_investigation_request_price($row);
}

hms_layout_header('Price Investigations', 'receptionist', 'investigation-payments');
?>
<div class="hms-page-title">
    <div>
        <h1>Price Investigations</h1>
        <p class="text-muted mb-0">
            <?php echo hms_e($patientName); ?> &mdash; <?php echo hms_e($patient['patient_number']); ?>
            <?php if ($patient['visit_number']) { ?>&middot; visit <?php echo hms_e($patient['visit_number']); ?><?php } ?>
        </p>
    </div>
    <a class="btn btn-outline-secondary" href="investigation-payments.php">
        <i class="bi bi-arrow-left me-1"></i>Back to Payments
    </a>
</div>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
        <div>
            <h2 class="h5 mb-1">What the doctor ordered</h2>
            <p class="text-muted mb-0">
                The doctor requests the work; the price is set here. A line already in the catalogue is filled in
                for you and can still be changed for this patient &mdash; the hospital price list is not altered.
            </p>
        </div>
        <div class="text-lg-end flex-shrink-0">
            <div class="text-muted small text-nowrap">Ordered by</div>
            <div class="fw-semibold text-nowrap"><?php echo hms_e($patient['doctorName'] ?: 'Not assigned'); ?></div>
        </div>
    </div>

    <form method="post">
        <?php echo hms_csrf_field(); ?>
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th>Investigation</th>
                        <th>Type</th>
                        <th>Priority</th>
                        <th class="text-end">Catalogue</th>
                        <th class="text-end" style="width: 170px;">Price to charge</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row) {
                    $id      = (int) $row['id'];
                    $label   = hms_investigation_label($row['test_name'], $row['variant_name']);
                    $known   = hms_investigation_request_price($row);
                    $catalog = ($row['variant_price'] !== null && $row['variant_price'] !== '')
                        ? (float) $row['variant_price']
                        : (float) $row['catalog_price'];
                ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?php echo hms_e($label); ?></div>
                            <?php if (!empty($row['category_name'])) { ?>
                                <div class="small text-muted"><?php echo hms_e($row['category_name']); ?></div>
                            <?php } ?>
                            <?php if (!empty($row['clinical_notes'])) { ?>
                                <div class="small text-muted fst-italic"><?php echo hms_e($row['clinical_notes']); ?></div>
                            <?php } ?>
                        </td>
                        <td class="small"><?php echo hms_e($row['modality']); ?></td>
                        <td>
                            <?php if ($row['priority'] !== 'Normal') { ?>
                                <span class="badge text-bg-warning"><?php echo hms_e($row['priority']); ?></span>
                            <?php } else { ?>
                                <span class="small text-muted">Normal</span>
                            <?php } ?>
                        </td>
                        <td class="text-end small">
                            <?php if ($catalog > 0) { ?>
                                <?php echo hms_e(hms_money($catalog)); ?>
                            <?php } else { ?>
                                <span class="text-danger">Not priced</span>
                            <?php } ?>
                        </td>
                        <td>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">$</span>
                                <input type="number" class="form-control text-end" name="price[<?php echo $id; ?>]"
                                       min="0.01" step="0.01" required
                                       value="<?php echo $known > 0 ? hms_e(number_format($known, 2, '.', '')) : ''; ?>"
                                       placeholder="0.00" data-ix-amount>
                            </div>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
                <tfoot>
                    <tr class="table-light">
                        <th colspan="4" class="text-end">Total</th>
                        <th class="text-end pe-2" id="ixPriceTotal"><?php echo hms_e(hms_money($suggestedTotal)); ?></th>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div class="d-flex flex-wrap gap-2 mt-3">
            <button class="btn btn-primary" type="submit" name="action" value="raise">
                <i class="bi bi-receipt me-1"></i>Save Prices &amp; Raise Invoice
            </button>
            <button class="btn btn-outline-secondary" type="submit" name="action" value="save_only">
                <i class="bi bi-save me-1"></i>Save Prices Only
            </button>
            <a class="btn btn-link" href="investigation-payments.php">Cancel</a>
        </div>
        <div class="form-text mt-2">
            Every line needs a price above zero &mdash; an invoice raised with a line at zero would silently leave
            that test off it, unpaid and unreachable by the laboratory.
        </div>
    </form>
</div>

<script>
(function () {
    var total = document.getElementById('ixPriceTotal');
    var inputs = Array.prototype.slice.call(document.querySelectorAll('[data-ix-amount]'));
    if (!total || !inputs.length) { return; }

    function recalc() {
        var sum = 0;
        inputs.forEach(function (input) {
            var value = parseFloat(input.value);
            if (!isNaN(value) && value > 0) { sum += value; }
        });
        total.textContent = sum.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    inputs.forEach(function (input) { input.addEventListener('input', recalc); });
    recalc();
})();
</script>
<?php hms_layout_footer(); ?>
