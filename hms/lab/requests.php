<?php
session_start();
include 'include/config.php';
hms_require_role('laboratory-technician', 'logout.php');

$labId = (int) $_SESSION['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = hms_post('action');
    $requestId = hms_int(hms_post('request_id'));
    $result = hms_post('result_value');
    $remarks = hms_post('remarks');

    $req = hms_fetch_one(
        $con,
        'SELECT lr.*, p.phone, p.patient_number, p.first_name, p.last_name,
                lt.name AS raw_test_name, lt.modality, tv.name AS variant_name, v.visit_number
         FROM lab_requests lr
         JOIN patients p ON p.id = lr.patient_id
         JOIN lab_tests lt ON lt.id = lr.test_id
         LEFT JOIN lab_test_variants tv ON tv.id = lr.variant_id
         LEFT JOIN patient_visits v ON v.id = lr.visit_id
         WHERE lr.id = ?
         LIMIT 1',
        'i',
        array($requestId)
    );

    if (!$req) {
        hms_flash('danger', 'Investigation request not found.');
        hms_redirect('requests.php');
    }

    /* Name including the variant, so audit trail and SMS say "CT Brain - With
       contrast" rather than just "CT Brain". */
    $req['test_name'] = hms_investigation_label($req['raw_test_name'], $req['variant_name']);

    if ($action === 'collect' && $req['status'] === 'Payment Approved') {
        hms_execute($con, 'UPDATE lab_requests SET status = "Sample Collected", sample_collected_at = NOW() WHERE id = ?', 'i', array($requestId));
        if (!empty($req['visit_id'])) {
            hms_execute($con, 'UPDATE patient_visits SET status = "In Laboratory" WHERE id = ?', 'i', array((int) $req['visit_id']));
        }
        hms_log_audit($con, 'laboratory-technician', $labId, 'sample_collected', 'lab_requests', $requestId, 'Sample collected for ' . $req['test_name']);
        hms_flash('success', 'Sample collected. Request moved to processing.');
    } elseif ($action === 'process' && $req['status'] === 'Sample Collected') {
        hms_execute($con, 'UPDATE lab_requests SET status = "Processing" WHERE id = ?', 'i', array($requestId));
        hms_log_audit($con, 'laboratory-technician', $labId, 'lab_processing_started', 'lab_requests', $requestId, 'Processing started for ' . $req['test_name']);
        hms_flash('success', 'Laboratory processing started.');
    } elseif ($action === 'result' && in_array($req['status'], array('Sample Collected', 'Processing', 'Result Entered', 'Approved', 'Reviewed'), true)) {
        /*
         * Tests that have a reporting template are entered parameter by
         * parameter, with the Low/Normal/High or Normal/Abnormal flag worked
         * out from the reference range rather than typed. The readable
         * summary those values produce is written into lab_results.result_value
         * as well, so the doctor's screens and the lab reports - which have
         * always read that one column - keep working untouched.
         *
         * A test with no template still gets the free-text box it always had.
         */
        $template = hms_lab_template_for_test($con, (int) $req['test_id']);
        if ($template) {
            if (!hms_lab_posted_has_value($con, $template, $_POST)) {
                hms_flash('danger', 'Enter at least one result value before saving.');
                hms_redirect('requests.php');
            }
            $result = hms_lab_save_result_values($con, $requestId, $template, $_POST);
        }

        $existingResult = hms_fetch_one($con, 'SELECT id FROM lab_results WHERE lab_request_id = ? ORDER BY id DESC LIMIT 1', 'i', array($requestId));
        if ($existingResult) {
            hms_execute($con, 'UPDATE lab_results SET result_value = ?, remarks = ? WHERE id = ?', 'ssi', array($result, $remarks, (int) $existingResult['id']));
        } else {
            hms_execute($con, 'INSERT INTO lab_results(lab_request_id, result_value, remarks) VALUES(?, ?, ?)', 'iss', array($requestId, $result, $remarks));
        }

        /*
         * A mistake can be spotted after the result has already gone to the
         * doctor (status Approved/Reviewed). In that case don't push the
         * request backwards through the pipeline - just correct the value in
         * place, log it distinctly, and tell the doctor to look again.
         * Anything still Sample Collected/Processing/Result Entered follows
         * the normal "save result" path, unchanged.
         */
        if (in_array($req['status'], array('Approved', 'Reviewed'), true)) {
            hms_log_audit($con, 'laboratory-technician', $labId, 'lab_result_corrected', 'lab_requests', $requestId, 'Result corrected after release for ' . $req['test_name']);
            if (!empty($req['doctor_id'])) {
                hms_notify($con, 'doctor', (int) $req['doctor_id'], 'Investigation result corrected', $req['test_name'] . ' result was corrected after release for visit ' . ($req['visit_number'] ?: '') . '. Please review the updated value.');
            }
            hms_flash('success', 'Result corrected. The doctor has been notified of the change.');
        } else {
            hms_execute($con, 'UPDATE lab_requests SET status = "Result Entered", result_entered_at = NOW() WHERE id = ?', 'i', array($requestId));
            hms_log_audit($con, 'laboratory-technician', $labId, 'lab_result_entered', 'lab_requests', $requestId, 'Result entered for ' . $req['test_name']);
            hms_flash('success', 'Result saved. Release it to the doctor after review.');
        }
    } elseif ($action === 'approve' && $req['status'] === 'Result Entered') {
        hms_execute($con, 'UPDATE lab_results SET approved_by = ?, approved_at = NOW() WHERE lab_request_id = ?', 'ii', array($labId, $requestId));
        hms_execute($con, 'UPDATE lab_requests SET status = "Approved", approved_at = NOW() WHERE id = ?', 'i', array($requestId));
        hms_update_visit_after_lab_release($con, (int) $req['visit_id']);
        if (!empty($req['doctor_id'])) {
            hms_notify($con, 'doctor', (int) $req['doctor_id'], 'Investigation result ready', $req['test_name'] . ' result is ready for visit ' . ($req['visit_number'] ?: ''));
        }
        if (!empty($req['phone'])) {
            hms_sms_send($con, $req['phone'], 'HMS: Your ' . $req['test_name'] . ' result is ready for doctor review. MRN ' . $req['patient_number'] . '.', (int) $req['patient_id']);
        }
        hms_log_audit($con, 'laboratory-technician', $labId, 'lab_result_released', 'lab_requests', $requestId, 'Result released to doctor.');
        hms_flash('success', 'Result released to the doctor.');
    } else {
        hms_flash('danger', 'This request is not in the correct status for that action.');
    }

    hms_redirect('requests.php');
}

/*
 * The worklist covers every diagnostic modality, not just laboratory tests.
 * Procedures are excluded on purpose: they are performed by the clinician at
 * the point of care and complete as soon as they are paid for, so they would
 * only sit here forever with nothing to do.
 */
$diagnosticModalities = array('Laboratory', 'Imaging', 'Functional', 'Interventional');

$modalityFilter = hms_get('modality', 'all');
if (!in_array($modalityFilter, $diagnosticModalities, true)) {
    $modalityFilter = 'all';
}

$modalityWhere = '';
$modalityTypes = '';
$modalityParams = array();
if ($modalityFilter !== 'all') {
    $modalityWhere = ' AND lt.modality = ?';
    $modalityTypes = 's';
    $modalityParams = array($modalityFilter);
}

/*
 * The worklist can also be narrowed to one laboratory discipline -
 * haematology, biochemistry, parasitology, kidney function - so a bench
 * works its own list instead of the whole hospital's. The cards are only
 * meaningful for laboratory work, so they are shown on the Laboratory tab
 * and when no modality filter is set.
 */
$categoryId = hms_int(hms_get('category'));
if ($categoryId > 0) {
    $modalityWhere .= ' AND lt.category_id = ?';
    $modalityTypes .= 'i';
    $modalityParams[] = $categoryId;
}
$categoryName = $categoryId > 0 ? hms_lab_category_name($con, $categoryId) : '';
$showCategoryCards = in_array($modalityFilter, array('all', 'Laboratory'), true);

$activeStatuses = '"Payment Approved","Sample Collected","Processing","Result Entered"';
$diagnosticIn = '"' . implode('","', $diagnosticModalities) . '"';

$stats = array(
    'awaiting_payment' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests lr JOIN lab_tests lt ON lt.id = lr.test_id WHERE lr.status = "Payment Pending" AND lt.modality IN (' . $diagnosticIn . ')'),
    'ready_collection' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests lr JOIN lab_tests lt ON lt.id = lr.test_id WHERE lr.status = "Payment Approved" AND lt.modality IN (' . $diagnosticIn . ')'),
    'processing' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests lr JOIN lab_tests lt ON lt.id = lr.test_id WHERE lr.status IN ("Sample Collected","Processing") AND lt.modality IN (' . $diagnosticIn . ')'),
    'to_release' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests lr JOIN lab_tests lt ON lt.id = lr.test_id WHERE lr.status = "Result Entered" AND lt.modality IN (' . $diagnosticIn . ')')
);

/* Per-tab counts so the technician can see where the work is sitting. */
$modalityCounts = array();
foreach ($diagnosticModalities as $key) {
    $modalityCounts[$key] = (int) hms_scalar(
        $con,
        'SELECT COUNT(*) FROM lab_requests lr JOIN lab_tests lt ON lt.id = lr.test_id
          WHERE lr.status IN (' . $activeStatuses . ') AND lt.modality = ?',
        's',
        array($key)
    );
}

$requests = hms_fetch_all(
    $con,
    'SELECT
        lr.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender, p.phone,
        lt.name AS test_name, lt.modality, lt.sample_type, lt.normal_range, lt.clinical_use,
        lt.specimen_container, lt.turnaround_time, lt.testing_period, lt.prep_instructions,
        lc.name AS category_name, d.doctorName, v.visit_number, inv.invoice_no,
        tv.name AS variant_name,
        res.result_value, res.remarks
     FROM lab_requests lr
     JOIN patients p ON p.id = lr.patient_id
     JOIN lab_tests lt ON lt.id = lr.test_id
     LEFT JOIN lab_categories lc ON lc.id = lt.category_id
     LEFT JOIN lab_test_variants tv ON tv.id = lr.variant_id
     LEFT JOIN doctors d ON d.id = lr.doctor_id
     LEFT JOIN patient_visits v ON v.id = lr.visit_id
     LEFT JOIN invoices inv ON inv.id = lr.invoice_id
     LEFT JOIN lab_results res ON res.id = (
        SELECT r2.id FROM lab_results r2 WHERE r2.lab_request_id = lr.id ORDER BY r2.id DESC LIMIT 1
     )
     WHERE lr.status IN (' . $activeStatuses . ')
       AND lt.modality IN (' . $diagnosticIn . ')' . $modalityWhere . '
     ORDER BY FIELD(lr.priority, "Critical", "Urgent", "Normal"), FIELD(lr.status, "Payment Approved", "Sample Collected", "Processing", "Result Entered"), lr.id DESC',
    $modalityTypes,
    $modalityParams
);

/*
 * Group the active worklist into clear status categories, newest request
 * first within each, so the technician can see at a glance what's awaiting
 * collection, what's being processed, and what's ready to release.
 */
$byStatus = array('Payment Approved' => array(), 'Sample Collected' => array(), 'Processing' => array(), 'Result Entered' => array());
foreach ($requests as $r) {
    if (isset($byStatus[$r['status']])) {
        $byStatus[$r['status']][] = $r;
    }
}
$readyForCollection = $byStatus['Payment Approved'];
$inProcessing = array_merge($byStatus['Sample Collected'], $byStatus['Processing']);
$readyToRelease = $byStatus['Result Entered'];

$released = hms_fetch_all(
    $con,
    'SELECT lr.*, p.patient_number, p.first_name, p.last_name, lt.name AS test_name, lt.modality,
            tv.name AS variant_name, d.doctorName, res.result_value, res.remarks
     FROM lab_requests lr
     JOIN patients p ON p.id = lr.patient_id
     JOIN lab_tests lt ON lt.id = lr.test_id
     LEFT JOIN lab_test_variants tv ON tv.id = lr.variant_id
     LEFT JOIN doctors d ON d.id = lr.doctor_id
     LEFT JOIN lab_results res ON res.id = (
        SELECT r2.id FROM lab_results r2 WHERE r2.lab_request_id = lr.id ORDER BY r2.id DESC LIMIT 1
     )
     WHERE lr.status IN ("Approved","Reviewed")
       AND lt.modality IN (' . $diagnosticIn . ')
     ORDER BY COALESCE(lr.approved_at, lr.updated_at, lr.requested_at) DESC
     LIMIT 12'
);

hms_layout_header('Investigation Worklist', 'laboratory-technician', 'laboratory');
?>
<div class="hms-page-title">
    <div>
        <h1>Investigation Worklist</h1>
        <p class="text-muted mb-0">Laboratory, imaging, functional and interventional work, once reception has taken the payment.</p>
    </div>
    <a class="btn btn-outline-primary" href="catalog.php"><i class="bi bi-journal-medical me-1"></i>Test Catalog</a>
</div>

<ul class="nav nav-pills mb-3">
    <li class="nav-item">
        <a class="nav-link<?php echo $modalityFilter === 'all' ? ' active' : ''; ?>" href="requests.php<?php echo $categoryId > 0 ? '?category=' . (int) $categoryId : ''; ?>">
            All
            <span class="badge text-bg-light border ms-1"><?php echo (int) array_sum($modalityCounts); ?></span>
        </a>
    </li>
    <?php $modalityMeta = hms_investigation_modalities(); foreach ($diagnosticModalities as $key) { ?>
        <li class="nav-item">
            <a class="nav-link<?php echo $modalityFilter === $key ? ' active' : ''; ?>" href="requests.php?modality=<?php echo urlencode($key); ?><?php echo $categoryId > 0 ? '&amp;category=' . (int) $categoryId : ''; ?>">
                <i class="bi <?php echo hms_e($modalityMeta[$key]['icon']); ?> me-1"></i><?php echo hms_e($modalityMeta[$key]['label']); ?>
                <span class="badge text-bg-light border ms-1"><?php echo (int) $modalityCounts[$key]; ?></span>
            </a>
        </li>
    <?php } ?>
</ul>

<?php if ($showCategoryCards) {
    hms_lab_render_category_cards(
        $con,
        'requests.php',
        $categoryId,
        'Laboratory',
        $modalityFilter !== 'all' ? array('modality' => $modalityFilter) : array()
    );
} ?>
<?php if ($categoryName !== '') { ?>
    <div class="alert alert-light border d-flex justify-content-between align-items-center py-2">
        <span>Showing <strong><?php echo hms_e($categoryName); ?></strong> only.</span>
        <a class="btn btn-sm btn-outline-secondary" href="requests.php<?php echo $modalityFilter !== 'all' ? '?modality=' . urlencode($modalityFilter) : ''; ?>">Show all tests</a>
    </div>
<?php } ?>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-lock"></i></span><div class="value"><?php echo (int) $stats['awaiting_payment']; ?></div><div class="label">Awaiting Payment</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-droplet"></i></span><div class="value"><?php echo (int) $stats['ready_collection']; ?></div><div class="label">Ready for Collection</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-activity"></i></span><div class="value"><?php echo (int) $stats['processing']; ?></div><div class="label">In Processing</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-send-check"></i></span><div class="value"><?php echo (int) $stats['to_release']; ?></div><div class="label">Ready to Release</div></div></div>
</div>

<?php
/** Renders one status category's worklist rows. Newest request is already first in $rows. */
function lab_render_worklist_rows($rows)
{
    foreach ($rows as $r) {
        $patientName = trim($r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name']);
        ?>
        <tr>
            <td>
                <div class="fw-semibold"><?php echo hms_e($patientName); ?></div>
                <small class="text-muted"><?php echo hms_e($r['patient_number']); ?> · <?php echo hms_e($r['age']); ?>/<?php echo hms_e($r['gender']); ?></small>
            </td>
            <td>
                <strong><?php echo hms_e(hms_investigation_label($r['test_name'], $r['variant_name'])); ?></strong><br>
                <small class="text-muted">
                    <?php echo hms_e($r['category_name'] ?: 'Uncategorised'); ?>
                    <?php if ($r['sample_type'] && $r['sample_type'] !== 'Not applicable') { ?> · <?php echo hms_e($r['sample_type']); ?><?php } ?>
                    <?php if ($r['specimen_container'] && $r['specimen_container'] !== 'Not applicable') { ?> · <?php echo hms_e($r['specimen_container']); ?><?php } ?>
                </small>
                <?php if ($r['normal_range']) { ?><br><small>Ref: <?php echo hms_e($r['normal_range']); ?></small><?php } ?>
                <?php if (!empty($r['clinical_notes'])) { ?><br><small class="fst-italic"><?php echo hms_e($r['clinical_notes']); ?></small><?php } ?>
            </td>
            <td><span class="badge text-bg-light border"><?php echo hms_e($r['modality']); ?></span></td>
            <td>
                <?php echo hms_e($r['doctorName'] ?: 'Not assigned'); ?><br>
                <small class="text-muted"><?php echo hms_e($r['visit_number'] ?: 'No visit'); ?> · <?php echo hms_e($r['invoice_no'] ?: 'No invoice'); ?></small>
            </td>
            <td><?php echo hms_e($r['priority']); ?></td>
            <td><?php echo hms_status_badge($r['status']); ?></td>
            <td><?php echo hms_e($r['requested_at']); ?></td>
            <td>
                <?php if ($r['status'] === 'Payment Approved') { ?>
                    <form method="post" class="d-inline">
                        <?php echo hms_csrf_field(); ?>
                        <input type="hidden" name="request_id" value="<?php echo (int) $r['id']; ?>">
                        <input type="hidden" name="action" value="collect">
                        <button class="btn btn-sm btn-outline-primary"><i class="bi bi-droplet me-1"></i>Collect</button>
                    </form>
                <?php } elseif ($r['status'] === 'Sample Collected') { ?>
                    <form method="post" class="d-inline">
                        <?php echo hms_csrf_field(); ?>
                        <input type="hidden" name="request_id" value="<?php echo (int) $r['id']; ?>">
                        <input type="hidden" name="action" value="process">
                        <button class="btn btn-sm btn-outline-primary"><i class="bi bi-activity me-1"></i>Process</button>
                    </form>
                <?php } elseif ($r['status'] === 'Processing') { ?>
                    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#result<?php echo (int) $r['id']; ?>">
                        <i class="bi bi-pencil-square me-1"></i>Enter Result
                    </button>
                <?php } elseif ($r['status'] === 'Result Entered') { ?>
                    <div class="d-inline-flex gap-1">
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#result<?php echo (int) $r['id']; ?>">
                            <i class="bi bi-pencil-square me-1"></i>Edit
                        </button>
                        <form method="post" class="d-inline">
                            <?php echo hms_csrf_field(); ?>
                            <input type="hidden" name="request_id" value="<?php echo (int) $r['id']; ?>">
                            <input type="hidden" name="action" value="approve">
                            <button class="btn btn-sm btn-success"><i class="bi bi-send-check me-1"></i>Release</button>
                        </form>
                    </div>
                <?php } ?>
            </td>
        </tr>
        <?php
    }
}

/** Renders one category card: heading, count badge, search box, and its worklist table. */
function lab_render_worklist_category($title, $icon, $badgeClass, $rows, $tableId, $emptyText)
{
    ?>
    <div class="hms-card p-4 mb-4">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-3">
            <div class="d-flex align-items-center gap-2">
                <h2 class="h5 mb-0"><i class="bi <?php echo hms_e($icon); ?> me-1"></i><?php echo hms_e($title); ?></h2>
                <span class="badge <?php echo hms_e($badgeClass); ?>"><?php echo count($rows); ?></span>
            </div>
            <input type="search" class="form-control" style="max-width: 260px;" placeholder="Search this list..." data-table-search="#<?php echo hms_e($tableId); ?>">
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle" id="<?php echo hms_e($tableId); ?>" data-sortable>
                <thead>
                    <tr>
                        <th>Patient</th>
                        <th>Test</th>
                        <th>Type</th>
                        <th>Doctor / Visit</th>
                        <th>Priority</th>
                        <th>Status</th>
                        <th>Requested</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                lab_render_worklist_rows($rows);
                if (!$rows) { ?>
                    <tr><td colspan="8" class="text-center text-muted py-4"><?php echo hms_e($emptyText); ?></td></tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
}
?>

<div class="mb-3">
    <h2 class="h4 mb-1">Awaiting</h2>
    <p class="text-muted mb-0">Collect the sample or perform the study, process it, then enter the result. Newest request first in each group.</p>
</div>

<?php
lab_render_worklist_category('Ready for Collection', 'bi-droplet', 'text-bg-primary', $readyForCollection, 'labWorklist-collection', 'Nothing waiting on sample collection.');
lab_render_worklist_category('In Processing', 'bi-activity', 'text-bg-info', $inProcessing, 'labWorklist-processing', 'Nothing being processed right now.');
lab_render_worklist_category('Ready to Release', 'bi-send-check', 'text-bg-warning', $readyToRelease, 'labWorklist-release', 'No results waiting to be released.');
?>

<div class="hms-card p-4">
    <h2 class="h5 mb-3">Released Results</h2>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Patient</th><th>Test</th><th>Type</th><th>Doctor</th><th>Status</th><th>Released</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($released as $r) { ?>
                <tr>
                    <td><?php echo hms_e(trim($r['first_name'] . ' ' . $r['last_name'])); ?><br><small class="text-muted"><?php echo hms_e($r['patient_number']); ?></small></td>
                    <td><?php echo hms_e(hms_investigation_label($r['test_name'], $r['variant_name'])); ?></td>
                    <td><span class="badge text-bg-light border"><?php echo hms_e($r['modality']); ?></span></td>
                    <td><?php echo hms_e($r['doctorName'] ?: 'Not assigned'); ?></td>
                    <td><?php echo hms_status_badge($r['status']); ?></td>
                    <td><?php echo hms_e($r['approved_at'] ?: $r['updated_at']); ?></td>
                    <td class="d-flex gap-2">
                        <a class="btn btn-sm btn-outline-primary" href="../laboratory-technician/print-result.php?id=<?php echo (int) $r['id']; ?>" target="_blank" title="Print this result">
                            <i class="bi bi-printer me-1"></i>Print
                        </a>
                        <button class="btn btn-sm btn-outline-warning" type="button" data-bs-toggle="modal" data-bs-target="#editReleased<?php echo (int) $r['id']; ?>" title="Fix a mistake in this result">
                            <i class="bi bi-pencil-square me-1"></i>Edit
                        </button>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$released) { ?><tr><td colspan="7" class="text-center text-muted py-4">No released results yet.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<?php foreach ($requests as $r) {
    if (!in_array($r['status'], array('Processing', 'Result Entered'), true)) {
        continue;
    }
    $isEditingSaved = $r['status'] === 'Result Entered';
?>
<?php $tpl = hms_lab_template_for_test($con, (int) $r['test_id']); ?>
<div class="modal fade" id="result<?php echo (int) $r['id']; ?>" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog <?php echo $tpl ? 'modal-xl' : ''; ?> modal-dialog-scrollable">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title"><?php echo $isEditingSaved ? 'Edit Result' : 'Enter Result'; ?>: <?php echo hms_e($r['test_name']); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="request_id" value="<?php echo (int) $r['id']; ?>">
                <input type="hidden" name="action" value="result">
                <?php if (!$tpl && ($r['normal_range'] || $r['clinical_use'])) { ?>
                    <div class="alert alert-light border">
                        <?php if ($r['normal_range']) { ?><div><strong>Reference:</strong> <?php echo hms_e($r['normal_range']); ?></div><?php } ?>
                        <?php if ($r['clinical_use']) { ?><div><strong>Clinical use:</strong> <?php echo hms_e($r['clinical_use']); ?></div><?php } ?>
                    </div>
                <?php } ?>
                <?php if ($tpl) {
                    hms_lab_render_result_form($con, $tpl, (int) $r['id']);
                } else { ?>
                    <label class="form-label">Result</label>
                    <textarea name="result_value" class="form-control" rows="5" required><?php echo hms_e($r['result_value'] ?? ''); ?></textarea>
                <?php } ?>
                <label class="form-label mt-3">Remarks / Interpretation</label>
                <textarea name="remarks" class="form-control" rows="3"><?php echo hms_e($r['remarks'] ?? ''); ?></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary"><?php echo $isEditingSaved ? 'Save Correction' : 'Save Result'; ?></button>
            </div>
        </form>
    </div>
</div>
<?php } ?>

<?php foreach ($released as $r) { ?>
<?php $tpl = hms_lab_template_for_test($con, (int) $r['test_id']); ?>
<div class="modal fade" id="editReleased<?php echo (int) $r['id']; ?>" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog <?php echo $tpl ? 'modal-xl' : ''; ?> modal-dialog-scrollable">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">Correct Released Result: <?php echo hms_e(hms_investigation_label($r['test_name'], $r['variant_name'])); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="request_id" value="<?php echo (int) $r['id']; ?>">
                <input type="hidden" name="action" value="result">
                <div class="alert alert-warning">
                    <i class="bi bi-exclamation-triangle me-1"></i>This result was already released to <?php echo hms_e($r['doctorName'] ?: 'the doctor'); ?>. Saving a correction here will notify the doctor again so they can review the updated value.
                </div>
                <?php if ($tpl) {
                    hms_lab_render_result_form($con, $tpl, (int) $r['id']);
                } else { ?>
                    <label class="form-label">Result</label>
                    <textarea name="result_value" class="form-control" rows="5" required><?php echo hms_e($r['result_value'] ?? ''); ?></textarea>
                <?php } ?>
                <label class="form-label mt-3">Remarks / Interpretation</label>
                <textarea name="remarks" class="form-control" rows="3"><?php echo hms_e($r['remarks'] ?? ''); ?></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-warning">Save Correction</button>
            </div>
        </form>
    </div>
</div>
<?php } ?>
<?php hms_lab_template_script(); ?>
<?php hms_layout_footer(); ?>
