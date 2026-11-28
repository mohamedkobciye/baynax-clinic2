<?php
/**
 * Doctor: the Investigations and Procedures panel.
 *
 * Rendered underneath the outpatient form. Two functions, so the panel can be
 * dropped into any screen that has a visit:
 *
 *   hms_investigations_handle_post()  called before any output
 *   hms_investigations_render()       called where the panel should appear
 *
 * Ordering is deliberately two-stage. The doctor builds up a list of requests,
 * then raises one invoice for the lot. That gives the patient a single piece of
 * paper to take to reception instead of one per test, and it matches how the
 * consultation fee already works.
 */

if (!function_exists('hms_investigations_handle_post')) {
    /**
     * Handle an investigation action. Returns true when it consumed the request
     * (in which case it has already redirected).
     */
    function hms_investigations_handle_post($con, $visit, $doctorId, $redirectTo)
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return false;
        }
        $action = (string) hms_post('ix_action');
        if ($action === '') {
            return false;
        }

        hms_verify_csrf();

        $visitId = (int) $visit['id'];
        $patientId = (int) $visit['patient_id'];

        if ($action === 'order') {
            $testId = hms_int(hms_post('ix_test_id'));
            $variantId = hms_int(hms_post('ix_variant_id'));
            $priority = (string) hms_post('ix_priority');
            $notes = (string) hms_post('ix_notes');
            /* The doctor never prices anything - reception does, at the
               payment counter. Anything the catalogue cannot price is
               ordered at 0.00 and priced there. */
            $overridePrice = null;

            if ($testId <= 0) {
                hms_flash('warning', 'Choose a test or procedure before adding it to the order.');
                hms_redirect($redirectTo);
            }

            $error = '';
            $requestId = hms_order_investigation($con, $visitId, $patientId, $doctorId, $testId, $variantId, $priority, $notes, $error, $overridePrice);
            if ($requestId <= 0) {
                hms_flash('danger', $error !== '' ? $error : 'That request could not be added.');
                hms_redirect($redirectTo);
            }

            $test = hms_investigation_test($con, $testId);
            $variant = $variantId > 0 ? hms_investigation_variant($con, $variantId, $testId) : null;
            $label = hms_investigation_label($test['name'], $variant ? $variant['name'] : '');

            hms_log_audit($con, 'doctor', $doctorId, 'investigation_ordered', 'lab_requests', $requestId, $label . ' ordered for visit ' . $visit['visit_number'] . '.');
            hms_flash('success', $label . ' added to the order.');
            hms_redirect($redirectTo);
        }

        /*
         * Laboratory tests are ticked in bulk rather than added one at a time.
         * A doctor ordering a work-up wants a full blood count, a renal panel
         * and a serology screen together; making that three round trips
         * through a category dropdown was the slowest part of the screen.
         *
         * Each test still goes through hms_order_investigation(), so pricing,
         * duplicate checks and the audit trail behave exactly as they do for a
         * single order - this only changes how many are sent at once.
         */
        if ($action === 'order_many') {
            $testIds = isset($_POST['ix_tests']) && is_array($_POST['ix_tests']) ? $_POST['ix_tests'] : array();
            /* Imaging and interventional tests carry an option - contrast or
               not, the view, the region - chosen per ticked row. */
            $variants = isset($_POST['ix_variant']) && is_array($_POST['ix_variant']) ? $_POST['ix_variant'] : array();
            $priority = (string) hms_post('ix_priority');
            $notes = (string) hms_post('ix_notes');

            if (!$testIds) {
                hms_flash('warning', 'Tick at least one test before adding it to the order.');
                hms_redirect($redirectTo);
            }

            $added = array();
            $failed = array();
            foreach ($testIds as $rawId) {
                $testId = (int) $rawId;
                if ($testId <= 0) {
                    continue;
                }

                $overridePrice = null; /* reception prices it */
                $variantId = isset($variants[$testId]) ? (int) $variants[$testId] : 0;

                $error = '';
                $requestId = hms_order_investigation($con, $visitId, $patientId, $doctorId, $testId, $variantId, $priority, $notes, $error, $overridePrice);
                $test = hms_investigation_test($con, $testId);
                $variant = $variantId > 0 ? hms_investigation_variant($con, $variantId, $testId) : null;
                $label = $test
                    ? hms_investigation_label($test['name'], $variant ? $variant['name'] : '')
                    : ('Test #' . $testId);

                if ($requestId > 0) {
                    $added[] = $label;
                    hms_log_audit($con, 'doctor', $doctorId, 'investigation_ordered', 'lab_requests', $requestId, $label . ' ordered for visit ' . $visit['visit_number'] . '.');
                } else {
                    $failed[] = $label . ($error !== '' ? ' (' . $error . ')' : '');
                }
            }

            /* Say exactly what happened. A partial success is the common case -
               one test of five is already on the order - and silently dropping
               it would leave the doctor thinking it was requested. */
            if ($added && !$failed) {
                hms_flash('success', count($added) . ' test(s) added to the order: ' . implode(', ', $added) . '.');
            } elseif ($added && $failed) {
                hms_flash('warning', count($added) . ' added (' . implode(', ', $added) . '). Not added: ' . implode('; ', $failed) . '.');
            } else {
                hms_flash('danger', 'Nothing was added. ' . implode('; ', $failed));
            }

            hms_redirect($redirectTo);
        }

        /*
         * Procedures are typed by hand rather than picked from a list - wound
         * suturing, dressings, and the like are priced case by case, not from
         * a fixed catalogue. This still creates a normal catalogue entry
         * behind the scenes (see hms_add_custom_procedure) so billing works
         * exactly the same way as every other investigation.
         */
        if ($action === 'order_custom') {
            $name = trim((string) hms_post('ix_custom_name'));
            $priority = (string) hms_post('ix_priority');
            $notes = (string) hms_post('ix_notes');

            if ($name === '') {
                hms_flash('warning', 'Type what the procedure is before adding it to the order.');
                hms_redirect($redirectTo);
            }

            /* Created unpriced on purpose. A typed procedure is priced case by
               case and that call belongs to reception, so the catalogue entry
               starts at 0.00 and the price is taken at the payment counter. */
            $testId = hms_add_custom_procedure($con, $name, 0.0);

            $error = '';
            $requestId = hms_order_investigation($con, $visitId, $patientId, $doctorId, $testId, 0, $priority, $notes, $error);
            if ($requestId <= 0) {
                hms_flash('danger', $error !== '' ? $error : 'That procedure could not be added.');
                hms_redirect($redirectTo);
            }

            hms_log_audit($con, 'doctor', $doctorId, 'investigation_ordered', 'lab_requests', $requestId, $name . ' (typed by doctor) ordered for visit ' . $visit['visit_number'] . '.');
            hms_flash('success', $name . ' added to the order.');
            hms_redirect($redirectTo);
        }

        if ($action === 'remove') {
            $requestId = hms_int(hms_post('ix_request_id'));
            $row = hms_fetch_one(
                $con,
                'SELECT r.*, t.name AS test_name FROM lab_requests r JOIN lab_tests t ON t.id = r.test_id WHERE r.id = ? AND r.visit_id = ? LIMIT 1',
                'ii',
                array($requestId, $visitId)
            );

            if (!$row) {
                hms_flash('danger', 'That request is not on this visit.');
                hms_redirect($redirectTo);
            }
            /* Once an invoice exists the patient may already have paid, so the
               doctor can no longer quietly delete the line. */
            if (!empty($row['invoice_id'])) {
                hms_flash('warning', 'That request has already been invoiced. Ask reception to cancel the invoice instead.');
                hms_redirect($redirectTo);
            }

            hms_execute($con, 'DELETE FROM lab_requests WHERE id = ?', 'i', array($requestId));
            hms_log_audit($con, 'doctor', $doctorId, 'investigation_removed', 'lab_requests', $requestId, $row['test_name'] . ' removed from visit ' . $visit['visit_number'] . ' before invoicing.');
            hms_flash('success', $row['test_name'] . ' removed from the order.');
            hms_redirect($redirectTo);
        }

        if ($action === 'invoice') {
            $pending = hms_fetch_all(
                $con,
                'SELECT id FROM lab_requests WHERE visit_id = ? AND (invoice_id IS NULL OR invoice_id = 0) AND status <> "Cancelled"',
                'i',
                array($visitId)
            );
            $ids = array();
            foreach ($pending as $row) {
                $ids[] = (int) $row['id'];
            }

            if (!$ids) {
                hms_flash('warning', 'There is nothing waiting to be invoiced.');
                hms_redirect($redirectTo);
            }

            $invoice = hms_create_investigation_invoice($con, $patientId, $visitId, $ids);
            if (!$invoice) {
                hms_flash('danger', 'The invoice could not be raised. Check that every item on the order has a price.');
                hms_redirect($redirectTo);
            }

            hms_log_audit($con, 'doctor', $doctorId, 'investigation_invoice_raised', 'invoices', (int) $invoice['id'], 'Investigation invoice ' . $invoice['invoice_no'] . ' raised for visit ' . $visit['visit_number'] . '.');
            hms_flash('success', 'Invoice ' . $invoice['invoice_no'] . ' raised for ' . hms_money($invoice['total']) . '. Send the patient to reception to pay.');
            hms_redirect($redirectTo);
        }

        return false;
    }
}

if (!function_exists('hms_investigations_render')) {
    function hms_investigations_render($con, $visit)
    {
        $visitId = (int) $visit['id'];

        $modalities = hms_investigation_modalities();
        $diagnostic = array('Laboratory', 'Imaging', 'Functional', 'Interventional');

        /* One catalogue payload drives every dropdown on the page. */
        $payload = array();
        foreach (array_keys($modalities) as $modality) {
            $catalog = hms_investigation_catalog($con, $modality);
            $categories = array();
            foreach ($catalog as $category) {
                $tests = array();
                foreach ($category['tests'] as $test) {
                    $price = (float) $test['price'];
                    $variants = array();
                    foreach ($test['variants'] as $variant) {
                        $variants[] = array(
                            'id' => (int) $variant['id'],
                            'name' => (string) $variant['name'],
                            'price' => ($variant['price'] === null || $variant['price'] === '') ? null : (float) $variant['price']
                        );
                    }
                    $tests[] = array(
                        'id' => (int) $test['id'],
                        'name' => (string) $test['name'],
                        'price' => $price,
                        'tat' => (string) $test['turnaround_time'],
                        'period' => (string) $test['testing_period'],
                        'sample' => (string) $test['sample_type'],
                        'container' => (string) $test['specimen_container'],
                        'use' => (string) $test['clinical_use'],
                        'prep' => (string) $test['prep_instructions'],
                        'variants' => $variants
                    );
                }
                /* The count travels with the name so the category dropdown
                   reads the same way as the laboratory's category cards -
                   "Haematology and Blood Transfusion (17)" - and the doctor
                   can see how much sits behind each discipline. */
                $categories[] = array(
                    'name' => (string) $category['name'],
                    'label' => (string) $category['name'] . ' (' . count($tests) . ')',
                    'description' => (string) $category['description'],
                    'tests' => $tests
                );
            }
            $payload[$modality] = $categories;
        }

        $requests = hms_investigation_requests($con, $visitId);
        $unbilled = array();
        $billed = array();
        $unbilledTotal = 0.0;
        foreach ($requests as $row) {
            if (empty($row['invoice_id'])) {
                $unbilled[] = $row;
                $unbilledTotal += hms_investigation_request_price($row);
            } else {
                $billed[] = $row;
            }
        }
        $invoices = hms_visit_investigation_invoices($con, $visitId);
?>
<style>
    .ix-section { border-top: 3px solid #0b8a5f; }
    .ix-section h2 { font-size: 15px; text-transform: uppercase; letter-spacing: .06em; color: #053b3a; margin: 0 0 4px; }
    .ix-section .ix-sub { color: #52606d; font-size: 12px; margin-bottom: 16px; }
    .ix-tabs .nav-link { color: #334e68; font-weight: 600; }
    .ix-tabs .nav-link.active { color: #0b8a5f; border-color: #dee2e6 #dee2e6 #fff; }
    .ix-meta { font-size: 12px; color: #52606d; }
    .ix-meta strong { color: #334e68; }
    .ix-price { font-variant-numeric: tabular-nums; }
    .ix-order-total { font-size: 18px; font-weight: 700; color: #053b3a; }
</style>

<div class="hms-card ix-section p-4 mb-4" id="investigations">
    <h2>Investigations</h2>
    <div class="ix-sub">
        Order laboratory tests, imaging, functional studies and interventional tests for this visit.
        Everything ordered here is billed on one invoice that the patient settles at reception, which is
        also where the price is set - you order the work, reception prices it.
    </div>

    <ul class="nav nav-tabs ix-tabs mb-3" role="tablist">
        <?php $first = true; foreach ($diagnostic as $modality) { $meta = $modalities[$modality]; ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?php echo $first ? ' active' : ''; ?>" data-bs-toggle="tab"
                        data-bs-target="#ixTab<?php echo hms_e($modality); ?>" type="button" role="tab">
                    <i class="bi <?php echo hms_e($meta['icon']); ?> me-1"></i><?php echo hms_e($meta['label']); ?>
                </button>
            </li>
        <?php $first = false; } ?>
    </ul>

    <div class="tab-content">
        <?php $first = true; foreach ($diagnostic as $modality) { $meta = $modalities[$modality]; ?>
            <div class="tab-pane fade<?php echo $first ? ' show active' : ''; ?>" id="ixTab<?php echo hms_e($modality); ?>" role="tabpanel">
                <p class="text-muted small"><?php echo hms_e($meta['blurb']); ?></p>
                <?php
                /*
                 * Laboratory work is ordered as ticked panels; imaging,
                 * functional and interventional stay on the one-at-a-time
                 * picker they have always used, which is what the hospital
                 * asked for. The picker below handles options and unpriced
                 * tests too, so any of these tabs can be switched over by
                 * calling it here instead.
                 */
                if ($modality === 'Laboratory') {
                    hms_investigations_multi_picker($con, $modality, $visit);
                } else {
                    hms_investigations_order_form($modality);
                }
                ?>
            </div>
        <?php $first = false; } ?>
    </div>
</div>

<div class="hms-card ix-section p-4 mb-4" id="procedures" style="border-top-color:#b45309;">
    <h2>Procedures</h2>
    <div class="ix-sub">
        For a patient who needs treatment rather than a diagnostic test &mdash; wound suturing, dressing,
        a plaster cast, catheterisation. A procedure is billed the same way, but once it is paid for it is
        complete: it does not go to a department worklist.
    </div>
    <?php hms_investigations_order_form('Procedure'); ?>
</div>

<div class="hms-card p-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
        <div>
            <h2 class="h5 mb-1">This Visit's Order</h2>
            <p class="text-muted mb-0 small">Items are removable until the invoice is raised.</p>
        </div>
        <?php if ($unbilled) { ?>
            <div class="text-end">
                <div class="text-muted small">Waiting to be invoiced</div>
                <div class="ix-order-total"><?php echo hms_e(hms_money($unbilledTotal)); ?></div>
            </div>
        <?php } ?>
    </div>

    <?php if ($unbilled) { ?>
        <?php
        /*
         * Adding a test does not send it anywhere on its own - reception only
         * sees the order once the invoice is raised. Saying so here, next to
         * the items themselves, stops an order sitting unnoticed on this page
         * while everyone waits for the patient to turn up at the lab.
         */
        ?>
        <div class="alert alert-warning d-flex align-items-start gap-2">
            <i class="bi bi-exclamation-triangle-fill mt-1"></i>
            <div>
                <strong><?php echo count($unbilled); ?> item<?php echo count($unbilled) === 1 ? ' is' : 's are'; ?> not sent to reception yet.</strong>
                Adding a test only puts it on this order. Reception cannot see it, and the department will not start
                work, until you press <em>Raise Invoice &amp; Send to Reception</em> below.
            </div>
        </div>
    <?php } ?>

    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Type</th>
                    <th>Priority</th>
                    <th class="text-end">Price</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($unbilled as $row) { ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e(hms_investigation_label($row['test_name'], $row['variant_name'])); ?></div>
                        <div class="ix-meta">
                            <?php echo hms_e($row['category_name'] ?: 'Uncategorised'); ?>
                            <?php if (trim((string) $row['turnaround_time']) !== '' && $row['turnaround_time'] !== 'Not set') { ?>
                                &middot; <strong>TAT</strong> <?php echo hms_e($row['turnaround_time']); ?>
                            <?php } ?>
                        </div>
                        <?php if (trim((string) $row['clinical_notes']) !== '') { ?>
                            <div class="ix-meta fst-italic"><?php echo hms_e($row['clinical_notes']); ?></div>
                        <?php } ?>
                        <?php if (trim((string) $row['prep_instructions']) !== '') { ?>
                            <div class="ix-meta text-warning-emphasis"><i class="bi bi-info-circle me-1"></i><?php echo hms_e($row['prep_instructions']); ?></div>
                        <?php } ?>
                    </td>
                    <td><span class="badge text-bg-light border"><?php echo hms_e($row['modality']); ?></span></td>
                    <td><?php echo hms_e($row['priority']); ?></td>
                    <td class="text-end ix-price"><?php echo hms_e(hms_money(hms_investigation_request_price($row))); ?></td>
                    <td><span class="badge text-bg-secondary">Not invoiced</span></td>
                    <td class="text-end">
                        <form method="post" class="d-inline">
                            <?php echo hms_csrf_field(); ?>
                            <input type="hidden" name="ix_action" value="remove">
                            <input type="hidden" name="ix_request_id" value="<?php echo (int) $row['id']; ?>">
                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php } ?>

            <?php foreach ($billed as $row) { ?>
                <tr class="table-light">
                    <td>
                        <div class="fw-semibold"><?php echo hms_e(hms_investigation_label($row['test_name'], $row['variant_name'])); ?></div>
                        <div class="ix-meta">
                            <?php echo hms_e($row['category_name'] ?: 'Uncategorised'); ?>
                            &middot; Invoice <?php echo hms_e($row['invoice_no']); ?>
                        </div>
                        <?php
                        /*
                         * A structured result is shown as the parameter table
                         * the laboratory reported, with its flags, so the
                         * doctor sees at a glance what is out of range instead
                         * of reading one run-on line. Tests reported as free
                         * text still show that text, exactly as before.
                         */
                        $abnormal = hms_lab_abnormal_count($con, (int) $row['id']);
                        if (hms_lab_saved_values($con, (int) $row['id'])) { ?>
                            <details class="mt-1">
                                <summary class="ix-meta text-success-emphasis" style="cursor:pointer;">
                                    <i class="bi bi-check2-circle me-1"></i>Result ready
                                    <?php if ($abnormal > 0) { ?>
                                        <span class="badge bg-danger-subtle text-danger-emphasis ms-1"><?php echo (int) $abnormal; ?> out of range</span>
                                    <?php } else { ?>
                                        <span class="badge bg-success-subtle text-success-emphasis ms-1">All within range</span>
                                    <?php } ?>
                                </summary>
                                <?php hms_lab_render_result_table($con, (int) $row['id']); ?>
                            </details>
                        <?php } elseif (trim((string) $row['result_value']) !== '') { ?>
                            <div class="ix-meta text-success-emphasis"><i class="bi bi-check2-circle me-1"></i><?php echo hms_e($row['result_value']); ?></div>
                        <?php } ?>
                        <?php if (in_array($row['status'], array('Approved', 'Reviewed'), true) && $row['modality'] === 'Laboratory') { ?>
                            <a class="ix-meta d-inline-block mt-1" href="../laboratory-technician/print-result.php?id=<?php echo (int) $row['id']; ?>" target="_blank">
                                <i class="bi bi-printer me-1"></i>Print this result
                            </a>
                        <?php } ?>
                    </td>
                    <td><span class="badge text-bg-light border"><?php echo hms_e($row['modality']); ?></span></td>
                    <td><?php echo hms_e($row['priority']); ?></td>
                    <td class="text-end ix-price"><?php echo hms_e(hms_money(hms_investigation_request_price($row))); ?></td>
                    <td>
                        <?php echo hms_status_badge($row['status']); ?>
                        <?php if (!in_array($row['status'], array('Approved', 'Reviewed', 'Cancelled'), true)) { ?>
                            <div class="ix-meta">Next: <?php echo hms_e(hms_investigation_stage_label($row['status'])); ?></div>
                        <?php } ?>
                    </td>
                    <td class="text-end text-muted small">Invoiced</td>
                </tr>
            <?php } ?>

            <?php if (!$requests) { ?>
                <tr><td colspan="6" class="text-center text-muted py-4">Nothing ordered for this visit yet.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>

    <?php if ($unbilled) { ?>
        <form method="post" class="mt-3 d-flex flex-wrap gap-2 align-items-center">
            <?php echo hms_csrf_field(); ?>
            <input type="hidden" name="ix_action" value="invoice">
            <button class="btn btn-success">
                <i class="bi bi-receipt me-1"></i>Raise Invoice &amp; Send to Reception
            </button>
            <span class="text-muted small">
                Raises one invoice for <?php echo count($unbilled); ?> item<?php echo count($unbilled) === 1 ? '' : 's'; ?>
                totalling <?php echo hms_e(hms_money($unbilledTotal)); ?>.
                The work only reaches the department after reception takes the payment.
            </span>
        </form>
    <?php } ?>

    <?php if ($invoices) { ?>
        <hr class="my-4">
        <h3 class="h6 mb-3">Investigation Invoices</h3>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Invoice</th><th>Raised</th><th class="text-end">Total</th><th>Status</th><th class="text-end">Print</th></tr></thead>
                <tbody>
                <?php foreach ($invoices as $invoice) { ?>
                    <tr>
                        <td class="fw-semibold"><?php echo hms_e($invoice['invoice_no']); ?></td>
                        <td><?php echo hms_e(date('d M Y H:i', strtotime($invoice['invoice_date']))); ?></td>
                        <td class="text-end ix-price"><?php echo hms_e(hms_money($invoice['total_amount'])); ?></td>
                        <td>
                            <?php if ((string) $invoice['status'] === 'Paid') { ?>
                                <span class="badge text-bg-success">Paid</span>
                            <?php } elseif ((string) $invoice['status'] === 'Cancelled') { ?>
                                <span class="badge text-bg-secondary">Cancelled</span>
                            <?php } else { ?>
                                <span class="badge text-bg-warning">Awaiting payment</span>
                            <?php } ?>
                        </td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-secondary" target="_blank"
                               href="investigation-invoice.php?invoice_id=<?php echo (int) $invoice['id']; ?>">
                                <i class="bi bi-printer"></i>
                            </a>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } ?>
</div>

<script>
(function () {
    var CATALOG = <?php echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    function money(v) { return Number(v).toFixed(2); }

    document.querySelectorAll('[data-ix-form]').forEach(function (form) {
        var modality = form.getAttribute('data-ix-form');
        var categories = CATALOG[modality] || [];
        var catSel = form.querySelector('[data-ix-category]');
        var testSel = form.querySelector('[data-ix-test]');
        var variantWrap = form.querySelector('[data-ix-variant-wrap]');
        var variantSel = form.querySelector('[data-ix-variant]');
        var info = form.querySelector('[data-ix-info]');
        var submit = form.querySelector('[data-ix-submit]');

        categories.forEach(function (category, index) {
            var option = document.createElement('option');
            option.value = String(index);
            option.textContent = category.label || category.name;
            catSel.appendChild(option);
        });

        function currentTest() {
            var category = categories[Number(catSel.value)];
            if (!category) { return null; }
            return category.tests[Number(testSel.value)] || null;
        }

        function currentVariant() {
            var test = currentTest();
            if (!test || !variantSel.value) { return null; }
            return test.variants[Number(variantSel.value)] || null;
        }

        function fillTests() {
            testSel.innerHTML = '<option value="">Select a test</option>';
            var category = categories[Number(catSel.value)];
            if (category) {
                category.tests.forEach(function (test, index) {
                    var option = document.createElement('option');
                    option.value = String(index);
                    option.dataset.testId = test.id;
                    if (test.price <= 0 && !test.variants.length) {
                        option.textContent = test.name + '  (priced at reception)';
                    } else {
                        option.textContent = test.name + '  —  ' + money(test.price);
                    }
                    testSel.appendChild(option);
                });
            }
            fillVariants();
        }

        function fillVariants() {
            variantSel.innerHTML = '';
            var test = currentTest();
            if (!test || !test.variants.length) {
                variantWrap.classList.add('d-none');
                variantSel.removeAttribute('required');
                describe();
                return;
            }
            variantWrap.classList.remove('d-none');
            variantSel.setAttribute('required', 'required');
            var placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = 'Select an option';
            variantSel.appendChild(placeholder);
            test.variants.forEach(function (variant, index) {
                var option = document.createElement('option');
                option.value = String(index);
                option.dataset.variantId = variant.id;
                var price = (variant.price === null) ? test.price : variant.price;
                option.textContent = variant.name + '  —  ' + money(price);
                variantSel.appendChild(option);
            });
            describe();
        }

        function updateSubmitState() {
            var test = currentTest();
            if (!test) { submit.disabled = true; return; }
            var variant = currentVariant();
            var needsVariant = test.variants.length > 0;
            if (needsVariant && !variant) { submit.disabled = true; return; }
            /* Price is never a reason to block the order - reception sets it. */
            submit.disabled = false;
        }

        function describe() {
            var test = currentTest();
            if (!test) {
                info.innerHTML = '';
                form.querySelector('[name="ix_test_id"]').value = '';
                form.querySelector('[name="ix_variant_id"]').value = '';
                submit.disabled = true;
                return;
            }

            var variant = currentVariant();
            var needsVariant = test.variants.length > 0;
            var price = variant ? (variant.price === null ? test.price : variant.price) : test.price;
            var priceKnown = !(needsVariant && !variant);

            form.querySelector('[name="ix_test_id"]').value = test.id;
            form.querySelector('[name="ix_variant_id"]').value = variant ? variant.id : '';

            updateSubmitState();

            var bits = [];
            bits.push('<span class="badge text-bg-primary">' + (priceKnown && price <= 0 ? 'Priced at reception' : money(price)) + '</span>');
            if (test.tat && test.tat !== 'Not set') { bits.push('<strong>TAT</strong> ' + test.tat); }
            if (test.period && test.period !== 'Not set') { bits.push('<strong>Available</strong> ' + test.period); }
            if (test.sample && test.sample !== 'Not applicable' && test.sample !== 'Not set') {
                bits.push('<strong>Sample</strong> ' + test.sample);
            }
            if (test.container && test.container !== 'Not applicable' && test.container !== 'Not set') {
                bits.push('<strong>Container</strong> ' + test.container);
            }
            var html = bits.join(' &middot; ');
            if (test.use) { html += '<div class="mt-1">' + test.use + '</div>'; }
            if (test.prep) {
                html += '<div class="mt-1 text-warning-emphasis"><i class="bi bi-info-circle"></i> ' + test.prep + '</div>';
            }
            if (needsVariant && !variant) {
                html += '<div class="mt-1 text-danger">Choose an option above before adding this to the order.</div>';
            }
            info.innerHTML = html;
        }

        catSel.addEventListener('change', fillTests);
        testSel.addEventListener('change', fillVariants);
        variantSel.addEventListener('change', describe);

        fillTests();
    });
})();
</script>
<?php
    }
}

if (!function_exists('hms_investigations_multi_picker')) {
    /**
     * The bulk order picker: one panel per category, ticked in bulk.
     *
     * A doctor ordering a work-up wants several things at once - a blood
     * count, a renal panel, a chest film - and going back through a category
     * dropdown for each one was the slowest part of this screen. Here each
     * category opens to its own list with a checkbox against every test, and
     * one button sends everything ticked, across every category, together.
     *
     * Categories come from the catalogue, so a discipline the hospital adds
     * later appears here on its own without a code change.
     *
     * Two things a checkbox alone cannot express, handled per row:
     *   - a test with options (contrast or not, the view, the region) reveals
     *     its option list when ticked, and will not submit without a choice
     *   - a test with no catalogue price reveals a price box, likewise
     *     required, because the order is refused without one
     */
    function hms_investigations_multi_picker($con, $modality, $visit)
    {
        $catalog = hms_investigation_catalog($con, $modality);
        if (!$catalog) {
            echo '<div class="alert alert-light border mb-0">Nothing is configured for this section yet.</div>';

            return;
        }

        /*
         * What is already on this visit's order.
         *
         * Ticking a list is much easier to double-order than picking one test
         * at a time was: the doctor cannot see the order while scrolling the
         * checkboxes. A plain test already ordered is shown ticked and locked;
         * for a test with options only the options already ordered are locked,
         * because a second view or the contrast study after the plain one is a
         * normal thing to ask for.
         */
        $orderedTests = array();
        $orderedVariants = array();
        foreach (hms_investigation_requests($con, (int) $visit['id']) as $row) {
            if ($row['status'] === 'Cancelled') {
                continue;
            }
            $orderedTests[(int) $row['test_id']] = true;
            if (!empty($row['variant_id'])) {
                $orderedVariants[(int) $row['test_id']][(int) $row['variant_id']] = true;
            }
        }

        $formId = 'ixMulti' . preg_replace('/[^A-Za-z]/', '', $modality);
        ?>
        <form method="post" id="<?php echo hms_e($formId); ?>" data-ix-multi>
            <?php echo hms_csrf_field(); ?>
            <input type="hidden" name="ix_action" value="order_many">

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div class="text-muted small">
                    Open a category and tick everything this patient needs. They are added to the order together.
                </div>
                <input type="search" class="form-control" style="max-width:280px;"
                       placeholder="Search all tests..." data-ix-search>
            </div>

            <div class="accordion mb-3">
                <?php foreach ($catalog as $category) {
                    $catSlug = $formId . 'Cat' . (int) $category['id'];
                    ?>
                    <div class="accordion-item" data-ix-group>
                        <h3 class="accordion-header" id="<?php echo $catSlug; ?>Head">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                    data-bs-target="#<?php echo $catSlug; ?>Body" aria-expanded="false">
                                <span class="fw-semibold"><?php echo hms_e($category['name']); ?></span>
                                <span class="badge text-bg-light border ms-2"><?php echo count($category['tests']); ?> tests</span>
                                <span class="badge bg-primary ms-2 d-none" data-ix-group-count>0 selected</span>
                            </button>
                        </h3>
                        <div id="<?php echo $catSlug; ?>Body" class="accordion-collapse collapse"
                             aria-labelledby="<?php echo $catSlug; ?>Head">
                            <div class="accordion-body">
                                <div class="row g-2">
                                    <?php foreach ($category['tests'] as $test) {
                                        $testId = (int) $test['id'];
                                        $price = (float) $test['price'];
                                        $fieldId = $formId . 'T' . $testId;
                                        $variants = isset($test['variants']) ? $test['variants'] : array();

                                        /* Locked only when there is nothing left to choose:
                                           a plain test already ordered. */
                                        $locked = isset($orderedTests[$testId]) && !$variants;
                                        ?>
                                        <div class="col-md-6" data-ix-item>
                                            <div class="border rounded p-2 h-100 <?php echo $locked ? 'bg-light' : ''; ?>">
                                                <div class="form-check mb-0">
                                                    <input class="form-check-input" type="checkbox" value="<?php echo $testId; ?>"
                                                           name="ix_tests[]" id="<?php echo $fieldId; ?>" data-ix-check
                                                           <?php echo $locked ? 'checked disabled' : ''; ?>>
                                                    <label class="form-check-label w-100" for="<?php echo $fieldId; ?>">
                                                        <span class="fw-semibold" data-ix-name><?php echo hms_e($test['name']); ?></span>
                                                        <?php if ($locked) { ?>
                                                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Already on the order</span>
                                                        <?php } elseif (isset($orderedTests[$testId])) { ?>
                                                            <span class="badge bg-info-subtle text-info-emphasis ms-1">Some options already ordered</span>
                                                        <?php } ?>
                                                        <span class="ix-meta d-block">
                                                            <?php echo $price > 0 ? hms_e(hms_money($price)) : '<span class="text-warning-emphasis">No price set</span>'; ?>
                                                            <?php if (!empty($test['turnaround_time'])) { ?>
                                                                &middot; <?php echo hms_e($test['turnaround_time']); ?>
                                                            <?php } ?>
                                                            <?php if (!empty($test['sample_type'])) { ?>
                                                                &middot; <?php echo hms_e($test['sample_type']); ?>
                                                            <?php } ?>
                                                        </span>
                                                    </label>
                                                </div>

                                                <?php if ($variants && !$locked) { ?>
                                                    <div class="mt-2 d-none" data-ix-variant-box>
                                                        <select class="form-select form-select-sm" name="ix_variant[<?php echo $testId; ?>]">
                                                            <option value="">Choose an option...</option>
                                                            <?php foreach ($variants as $variant) {
                                                                $variantId = (int) $variant['id'];
                                                                $taken = isset($orderedVariants[$testId][$variantId]);
                                                                $variantPrice = ($variant['price'] === null || $variant['price'] === '') ? $price : (float) $variant['price'];
                                                                ?>
                                                                <option value="<?php echo $variantId; ?>" <?php echo $taken ? 'disabled' : ''; ?>>
                                                                    <?php echo hms_e($variant['name']); ?>
                                                                    <?php echo $variantPrice > 0 ? ' - ' . hms_e(hms_money($variantPrice)) : ''; ?>
                                                                    <?php echo $taken ? ' (already ordered)' : ''; ?>
                                                                </option>
                                                            <?php } ?>
                                                        </select>
                                                        <div class="form-text">Contrast, view or region.</div>
                                                    </div>
                                                <?php } ?>
                                            </div>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>

            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label" for="<?php echo $formId; ?>Pri">Priority</label>
                    <select class="form-select" id="<?php echo $formId; ?>Pri" name="ix_priority">
                        <option value="Normal">Normal</option>
                        <option value="Urgent">Urgent</option>
                        <option value="Critical">Critical</option>
                    </select>
                </div>
                <div class="col-md-9">
                    <label class="form-label" for="<?php echo $formId; ?>Notes">Clinical indication</label>
                    <input type="text" class="form-control" id="<?php echo $formId; ?>Notes" name="ix_notes"
                           maxlength="500" placeholder="Why these are being requested - applies to everything ticked">
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                <button class="btn btn-outline-primary" data-ix-multi-submit disabled>
                    <i class="bi bi-plus-lg me-1"></i>Add selected to order
                    (<span data-ix-total>0</span>)
                </button>
                <button type="button" class="btn btn-link btn-sm text-decoration-none d-none" data-ix-clear>
                    Clear selection
                </button>
            </div>
        </form>

        <script>
        (function () {
            /* Scoped to this form by id: the page carries one of these per
               modality tab, and a document-wide selector would wire them all
               to the first one's buttons. */
            const form = document.getElementById(<?php echo json_encode($formId); ?>);
            if (!form) return;

            const submit = form.querySelector('[data-ix-multi-submit]');
            const total = form.querySelector('[data-ix-total]');
            const clear = form.querySelector('[data-ix-clear]');
            const search = form.querySelector('[data-ix-search]');

            function refresh() {
                let count = 0;

                form.querySelectorAll('[data-ix-group]').forEach(function (group) {
                    /* :not(:disabled) - a test already on the order shows
                       ticked but is not part of this submission. */
                    const checked = group.querySelectorAll('[data-ix-check]:checked:not(:disabled)').length;
                    count += checked;
                    const badge = group.querySelector('[data-ix-group-count]');
                    if (badge) {
                        badge.textContent = checked + ' selected';
                        badge.classList.toggle('d-none', checked === 0);
                    }
                });

                total.textContent = count;
                submit.disabled = count === 0;
                clear.classList.toggle('d-none', count === 0);
            }

            /*
             * A ticked row asks for whatever it still needs - the option, and
             * only then. It is made required while ticked: the server refuses
             * an order missing one, and before this the doctor found that out
             * only afterwards, in a message saying three of five went through.
             * Price is never asked for here; reception sets it.
             */
            function toggleExtras(box, on) {
                const item = box.closest('[data-ix-item]');
                if (!item) return;

                item.querySelectorAll('[data-ix-variant-box]').forEach(function (wrap) {
                    wrap.classList.toggle('d-none', !on);
                    const field = wrap.querySelector('select, input');
                    if (!field) return;
                    field.required = on;
                    if (!on) field.value = '';
                });
            }

            form.addEventListener('change', function (e) {
                if (!e.target.matches('[data-ix-check]')) return;
                toggleExtras(e.target, e.target.checked);
                refresh();
            });

            /* A required field inside a shut category would block submit with
               no visible reason, so anything still empty is revealed first. */
            form.addEventListener('submit', function () {
                form.querySelectorAll('[data-ix-variant-box] select[required]').forEach(function (field) {
                    if (field.value !== '') return;
                    const group = field.closest('[data-ix-group]');
                    const item = field.closest('[data-ix-item]');
                    if (item) item.hidden = false;
                    if (!group) return;
                    group.hidden = false;
                    const body = group.querySelector('.accordion-collapse');
                    const button = group.querySelector('.accordion-button');
                    if (body) body.classList.add('show');
                    if (button) button.classList.remove('collapsed');
                });
            });

            clear.addEventListener('click', function () {
                form.querySelectorAll('[data-ix-check]:checked:not(:disabled)').forEach(function (box) {
                    box.checked = false;
                    toggleExtras(box, false);
                });
                refresh();
            });

            /*
             * Searching has to reach inside a shut category, or a test the
             * doctor knows exists becomes unfindable. Any category holding a
             * match is opened; a ticked test is never hidden, so nothing can
             * be submitted that the doctor can no longer see.
             */
            if (search) {
                search.addEventListener('input', function () {
                    const query = search.value.trim().toLowerCase();

                    form.querySelectorAll('[data-ix-group]').forEach(function (group) {
                        let hasMatch = false;

                        group.querySelectorAll('[data-ix-item]').forEach(function (item) {
                            const name = item.querySelector('[data-ix-name]');
                            const checked = item.querySelector('[data-ix-check]').checked;
                            const match = query === '' || (name && name.textContent.toLowerCase().indexOf(query) !== -1);
                            item.hidden = !match && !checked;
                            if (match) hasMatch = true;
                        });

                        group.hidden = query !== '' && !hasMatch;

                        const body = group.querySelector('.accordion-collapse');
                        const button = group.querySelector('.accordion-button');
                        if (query === '' || !body || !button) return;
                        if (hasMatch) {
                            body.classList.add('show');
                            button.classList.remove('collapsed');
                        }
                    });
                });
            }

            refresh();
        })();
        </script>
        <?php
    }
}

if (!function_exists('hms_investigations_order_form')) {
    /** The category / test / option picker for one modality. */
    function hms_investigations_order_form($modality)
    {
        $id = preg_replace('/[^A-Za-z]/', '', $modality);

        /*
         * Procedures are typed by hand, not picked from a catalogue - the
         * hospital doesn't keep a fixed price list for "wound suturing" the
         * way it does for a lab test, since the price varies case by case.
         */
        if ($modality === 'Procedure') {
?>
<form method="post">
    <?php echo hms_csrf_field(); ?>
    <input type="hidden" name="ix_action" value="order_custom">

    <div class="row g-3">
        <div class="col-md-9">
            <label class="form-label" for="ixProcName">Procedure</label>
            <input type="text" class="form-control" id="ixProcName" name="ix_custom_name"
                   maxlength="255" placeholder="e.g. Wound suturing, dressing change, plaster cast" required>
            <div class="form-text">Reception prices it when the patient pays.</div>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="ixProcPri">Priority</label>
            <select class="form-select" id="ixProcPri" name="ix_priority">
                <option value="Normal">Normal</option>
                <option value="Urgent">Urgent</option>
                <option value="Critical">Critical</option>
            </select>
        </div>
        <div class="col-md-12">
            <label class="form-label" for="ixProcNotes">Clinical indication</label>
            <input type="text" class="form-control" id="ixProcNotes" name="ix_notes"
                   maxlength="500" placeholder="Why this is being done">
        </div>
    </div>

    <div class="mt-3">
        <button class="btn btn-outline-primary" type="submit">
            <i class="bi bi-plus-lg me-1"></i>Add to Order
        </button>
    </div>
</form>
<?php
            return;
        }
?>
<form method="post" data-ix-form="<?php echo hms_e($modality); ?>">
    <?php echo hms_csrf_field(); ?>
    <input type="hidden" name="ix_action" value="order">
    <input type="hidden" name="ix_test_id" value="">
    <input type="hidden" name="ix_variant_id" value="">

    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label" for="ixCat<?php echo hms_e($id); ?>">Category</label>
            <select class="form-select" id="ixCat<?php echo hms_e($id); ?>" data-ix-category>
                <option value="">Select a category</option>
            </select>
        </div>
        <div class="col-md-5">
            <label class="form-label" for="ixTest<?php echo hms_e($id); ?>">
                <?php echo $modality === 'Procedure' ? 'Procedure' : 'Test'; ?>
            </label>
            <select class="form-select" id="ixTest<?php echo hms_e($id); ?>" data-ix-test>
                <option value="">Select a category first</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="ixPri<?php echo hms_e($id); ?>">Priority</label>
            <select class="form-select" id="ixPri<?php echo hms_e($id); ?>" name="ix_priority">
                <option value="Normal">Normal</option>
                <option value="Urgent">Urgent</option>
                <option value="Critical">Critical</option>
            </select>
        </div>

        <div class="col-md-6 d-none" data-ix-variant-wrap>
            <label class="form-label" for="ixVar<?php echo hms_e($id); ?>">Option</label>
            <select class="form-select" id="ixVar<?php echo hms_e($id); ?>" data-ix-variant></select>
            <div class="form-text">e.g. contrast or non-contrast, the view, or the region.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="ixNotes<?php echo hms_e($id); ?>">Clinical indication</label>
            <input type="text" class="form-control" id="ixNotes<?php echo hms_e($id); ?>" name="ix_notes"
                   maxlength="500" placeholder="Why this is being requested">
        </div>
    </div>

    <div class="ix-meta mt-3" data-ix-info></div>

    <div class="mt-3">
        <button class="btn btn-outline-primary" data-ix-submit disabled>
            <i class="bi bi-plus-lg me-1"></i>Add to Order
        </button>
    </div>
</form>
<?php
    }
}
