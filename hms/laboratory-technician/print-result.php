<?php
session_start();
include '../include/config.php';

/*
 * A single test's result, printed the way the hospital's own paper forms
 * read: letterhead, patient/specimen details, the reported parameters
 * against their reference range, a comment box and a sign-off line.
 *
 * Both the laboratory technician who reported the result and the doctor
 * who ordered it need to reach this page, so it is gated on either role
 * (an admin-equivalent role always passes too) rather than the single
 * 'laboratory-technician' role every other page in this folder uses.
 */
hms_require_any_role(array('laboratory-technician', 'doctor'), 'logout.php');

$requestId = hms_int(hms_get('id'));
if ($requestId <= 0) {
    hms_redirect('reports.php');
}

$request = hms_fetch_one(
    $con,
    'SELECT
        lr.id, lr.test_id, lr.status, lr.requested_at, lr.sample_collected_at, lr.result_entered_at, lr.approved_at,
        CONCAT("LAB-", LPAD(lr.id, 6, "0")) AS request_no,
        v.id AS visit_id, v.visit_number,
        p.patient_number, p.age, p.gender, p.phone,
        CONCAT_WS(" ", p.first_name, p.middle_name, p.last_name) AS patient_name,
        lt.name AS raw_test_name, lt.sample_type, lt.normal_range,
        tv.name AS variant_name,
        d.doctorName,
        res.result_value, res.remarks
     FROM lab_requests lr
     JOIN patients p ON p.id = lr.patient_id
     JOIN lab_tests lt ON lt.id = lr.test_id
     LEFT JOIN lab_test_variants tv ON tv.id = lr.variant_id
     LEFT JOIN doctors d ON d.id = lr.doctor_id
     LEFT JOIN patient_visits v ON v.id = lr.visit_id
     LEFT JOIN lab_results res ON res.id = (
         SELECT r2.id FROM lab_results r2 WHERE r2.lab_request_id = lr.id ORDER BY r2.id DESC LIMIT 1
     )
     WHERE lr.id = ?
     LIMIT 1',
    'i',
    array($requestId)
);

if (!$request) {
    hms_flash('warning', 'That laboratory result could not be found.');
    hms_redirect('reports.php');
}

$request['test_name'] = hms_investigation_label($request['raw_test_name'], $request['variant_name']);
$template = hms_lab_template_for_test($con, (int) $request['test_id']);

$role = isset($_SESSION['role']) ? $_SESSION['role'] : 'laboratory-technician';
$backUrl = 'report-requests.php';
if ($role === 'doctor') {
    $backUrl = !empty($request['visit_id'])
        ? '../doctor/investigations.php?visit_id=' . (int) $request['visit_id']
        : '../doctor/queue.php';
}

hms_layout_header('Print Lab Result', $role, '');
hms_lab_print_styles();
?>
<div class="hms-page-title no-print">
    <div>
        <h1>Print Laboratory Result</h1>
        <p class="text-muted mb-0"><?php echo hms_e($request['test_name']); ?> &mdash; <?php echo hms_e(trim($request['patient_name'])); ?></p>
    </div>
</div>

<?php hms_lab_render_print_sheet($con, $request, $template); ?>

<div class="report-actions mt-4 pt-3 border-top d-flex justify-content-end gap-2 no-print">
    <button type="button" class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
    <a class="btn btn-secondary" href="<?php echo hms_e($backUrl); ?>"><i class="bi bi-arrow-left me-1"></i>Back</a>
</div>
<?php hms_layout_footer(); ?>
