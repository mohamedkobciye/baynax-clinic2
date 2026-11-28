<?php
session_start();
include 'include/config.php';
hms_require_role('laboratory-technician', 'logout.php');

$staffName = hms_current_user_name($con, 'laboratory-technician');
$stats = array(
    'lab_tests' => hms_table_exists($con, 'lab_tests') ? (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_tests WHERE status="Active"') : 0,
    'awaiting_payment' => hms_table_exists($con, 'lab_requests') ? (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests WHERE status="Payment Pending"') : 0,
    'ready_collection' => hms_table_exists($con, 'lab_requests') ? (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests WHERE status="Payment Approved"') : 0,
    'processing' => hms_table_exists($con, 'lab_requests') ? (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests WHERE status IN ("Sample Collected","Processing","Result Entered")') : 0,
    'released_today' => 0
);
if (hms_table_exists($con, 'lab_requests')) {
    if (hms_column_exists($con, 'lab_requests', 'approved_at')) {
        $stats['released_today'] = (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests WHERE status IN ("Approved","Reviewed") AND DATE(approved_at)=CURDATE()');
    } else {
        $stats['released_today'] = (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests WHERE status IN ("Approved","Reviewed") AND DATE(updated_at)=CURDATE()');
    }
}

$readyRequests = hms_fetch_all(
    $con,
    'SELECT lr.*, p.patient_number, p.first_name, p.middle_name, p.last_name, lt.name AS test_name, d.doctorName
     FROM lab_requests lr
     JOIN patients p ON p.id = lr.patient_id
     JOIN lab_tests lt ON lt.id = lr.test_id
     LEFT JOIN doctors d ON d.id = lr.doctor_id
     WHERE lr.status IN ("Payment Approved","Sample Collected","Processing","Result Entered")
     ORDER BY FIELD(lr.priority,"Critical","Urgent","Normal"), lr.requested_at ASC
     LIMIT 10'
);

hms_layout_header('Laboratory Dashboard', 'laboratory-technician', 'dashboard');
?>
<div class="hms-page-title">
    <div>
        <h1>Welcome, <?php echo hms_e($staffName); ?></h1>
        <p class="text-muted mb-0">Laboratory sample collection, processing, result entry and doctor release.</p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-primary" href="catalog.php"><i class="bi bi-journal-medical me-1"></i>Catalog</a>
        <a class="btn btn-primary" href="requests.php"><i class="bi bi-clipboard2-pulse me-1"></i>Worklist</a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-journal-medical"></i></span>
            <div class="value"><?php echo hms_e($stats['lab_tests']); ?></div>
            <div class="label">Active Tests</div>
        </div>
    </div>
    <div class="col-6 col-xl">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-lock"></i></span>
            <div class="value"><?php echo hms_e($stats['awaiting_payment']); ?></div>
            <div class="label">Awaiting Cashier</div>
        </div>
    </div>
    <div class="col-6 col-xl">
        <a class="hms-card hms-stat d-block text-reset" href="requests.php">
            <span class="icon"><i class="bi bi-droplet"></i></span>
            <div class="value"><?php echo hms_e($stats['ready_collection']); ?></div>
            <div class="label">Ready for Sample</div>
        </a>
    </div>
    <div class="col-6 col-xl">
        <a class="hms-card hms-stat d-block text-reset" href="requests.php">
            <span class="icon"><i class="bi bi-activity"></i></span>
            <div class="value"><?php echo hms_e($stats['processing']); ?></div>
            <div class="label">In Lab Workflow</div>
        </a>
    </div>
    <div class="col-6 col-xl">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-send-check"></i></span>
            <div class="value"><?php echo hms_e($stats['released_today']); ?></div>
            <div class="label">Released Today</div>
        </div>
    </div>
</div>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
        <div>
            <h2 class="h5 mb-1">Current Laboratory Work</h2>
            <p class="text-muted mb-0">Requests appear here only after cashier approves payment.</p>
        </div>
        <a class="btn btn-outline-primary" href="requests.php">Open Full Worklist</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Patient</th><th>Test</th><th>Doctor</th><th>Priority</th><th>Status</th><th>Requested</th></tr></thead>
            <tbody>
            <?php foreach ($readyRequests as $r) {
                $patientName = trim($r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name']);
            ?>
                <tr>
                    <td><?php echo hms_e($patientName); ?><br><small class="text-muted"><?php echo hms_e($r['patient_number']); ?></small></td>
                    <td><?php echo hms_e($r['test_name']); ?></td>
                    <td><?php echo hms_e($r['doctorName'] ?: 'Not assigned'); ?></td>
                    <td><?php echo hms_e($r['priority']); ?></td>
                    <td><?php echo hms_status_badge($r['status']); ?></td>
                    <td><?php echo hms_e($r['requested_at']); ?></td>
                </tr>
            <?php } ?>
            <?php if (!$readyRequests) { ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No cashier-approved lab requests are waiting.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php hms_layout_footer(); ?>
