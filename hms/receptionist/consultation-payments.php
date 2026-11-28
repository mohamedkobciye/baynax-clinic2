<?php
/**
 * Reception: today's consultation fees — who has paid and who is still waiting.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$filter = hms_get('filter', 'unpaid');
if (!in_array($filter, array('unpaid', 'paid', 'all'), true)) {
    $filter = 'unpaid';
}
$search = trim(hms_get('q'));

$where = array();
$types = '';
$params = array();

if ($search !== '') {
    $where[] = '(p.patient_number LIKE ? OR CONCAT_WS(" ", p.first_name, p.middle_name, p.last_name) LIKE ? OR v.visit_number LIKE ?)';
    $like = '%' . $search . '%';
    $types .= 'sss';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
} else {
    /* Default view is today's desk work. */
    $where[] = 'DATE(v.visit_date) = CURDATE()';
}

if ($filter === 'unpaid') {
    $where[] = '(i.id IS NULL OR i.status <> "Paid")';
} elseif ($filter === 'paid') {
    $where[] = 'i.status = "Paid"';
}

$sql =
    'SELECT v.id, v.visit_number, v.visit_type, v.visit_date, v.status, v.priority,
            p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender,
            d.name AS department_name, doc.doctorName,
            i.id AS invoice_id, i.invoice_no, i.total_amount, i.status AS invoice_status
     FROM patient_visits v
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN departments d ON d.id = v.department_id
     LEFT JOIN doctors doc ON doc.id = v.doctor_id
     LEFT JOIN invoices i ON i.id = v.consultation_invoice_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY v.visit_date DESC
     LIMIT 300';

$rows = hms_fetch_all($con, $sql, $types, $params);

$dueToday = (int) hms_scalar($con, 'SELECT COUNT(*) FROM patient_visits v LEFT JOIN invoices i ON i.id = v.consultation_invoice_id WHERE DATE(v.visit_date)=CURDATE() AND (i.id IS NULL OR i.status <> "Paid")');
$paidToday = (int) hms_scalar($con, 'SELECT COUNT(*) FROM patient_visits v JOIN invoices i ON i.id = v.consultation_invoice_id WHERE DATE(v.visit_date)=CURDATE() AND i.status = "Paid"');
$collectedToday = (float) hms_scalar($con, 'SELECT COALESCE(SUM(i.total_amount),0) FROM patient_visits v JOIN invoices i ON i.id = v.consultation_invoice_id WHERE DATE(v.visit_date)=CURDATE() AND i.status = "Paid"');

hms_layout_header('Consultation Payments', 'receptionist', 'consultation-payments');
?>
<div class="hms-page-title">
    <div>
        <h1>Consultation Payments</h1>
        <p class="text-muted mb-0">Take the consultation fee before the patient goes through to the doctor.</p>
    </div>
    <a class="btn btn-primary" href="patients.php"><i class="bi bi-person-plus me-1"></i>Check in a Patient</a>
</div>

<div class="row g-3 mb-4">
    <div class="col-12 col-sm-4">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-hourglass-split"></i></span>
            <div class="value"><?php echo hms_e($dueToday); ?></div>
            <div class="label">Awaiting Payment Today</div>
        </div>
    </div>
    <div class="col-12 col-sm-4">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-check2-circle"></i></span>
            <div class="value"><?php echo hms_e($paidToday); ?></div>
            <div class="label">Paid Today</div>
        </div>
    </div>
    <div class="col-12 col-sm-4">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-cash-coin"></i></span>
            <div class="value"><?php echo hms_e(hms_money($collectedToday)); ?></div>
            <div class="label">Collected Today</div>
        </div>
    </div>
</div>

<div class="hms-card p-4">
    <form class="row g-2 align-items-end mb-3" method="get">
        <div class="col-sm-5">
            <label class="form-label">Search</label>
            <input type="text" name="q" class="form-control" value="<?php echo hms_e($search); ?>" placeholder="Patient name, patient ID or visit number">
        </div>
        <div class="col-sm-3">
            <label class="form-label">Show</label>
            <select name="filter" class="form-select">
                <option value="unpaid"<?php echo $filter === 'unpaid' ? ' selected' : ''; ?>>Unpaid</option>
                <option value="paid"<?php echo $filter === 'paid' ? ' selected' : ''; ?>>Paid</option>
                <option value="all"<?php echo $filter === 'all' ? ' selected' : ''; ?>>All</option>
            </select>
        </div>
        <div class="col-sm-4">
            <button class="btn btn-outline-primary"><i class="bi bi-search me-1"></i>Search</button>
            <a class="btn btn-outline-secondary" href="consultation-payments.php">Today</a>
        </div>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead>
                <tr><th>Visit</th><th>Patient</th><th>Age/Gender</th><th>Department</th><th>Fee</th><th>Payment</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r) {
                $name = trim($r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name']);
                $isPaid = (string) $r['invoice_status'] === 'Paid';
                ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($r['visit_number']); ?></div>
                        <small class="text-muted"><?php echo hms_e(date('d M H:i', strtotime($r['visit_date']))); ?> &middot; <?php echo hms_e($r['visit_type']); ?></small>
                    </td>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($name); ?></div>
                        <small class="text-muted"><?php echo hms_e($r['patient_number']); ?></small>
                    </td>
                    <td><?php echo hms_e($r['age']); ?> / <?php echo hms_e($r['gender']); ?></td>
                    <td><?php echo hms_e($r['department_name'] ?: '—'); ?></td>
                    <td><?php echo $r['invoice_id'] ? hms_e(hms_money($r['total_amount'])) : '<span class="text-muted">Not billed</span>'; ?></td>
                    <td>
                        <?php if ($isPaid) { ?>
                            <span class="badge text-bg-success">Paid</span>
                        <?php } elseif ($r['invoice_id']) { ?>
                            <span class="badge text-bg-warning">Pending</span>
                        <?php } else { ?>
                            <span class="badge text-bg-secondary">No invoice</span>
                        <?php } ?>
                    </td>
                    <td class="text-end">
                        <?php if ($isPaid) { ?>
                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="consultation-invoice.php?visit_id=<?php echo (int) $r['id']; ?>"><i class="bi bi-printer"></i></a>
                        <?php } ?>
                        <a class="btn btn-sm btn-primary" href="consultation-payment.php?visit_id=<?php echo (int) $r['id']; ?>">
                            <?php echo $isPaid ? 'View' : 'Take Payment'; ?>
                        </a>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$rows) { ?>
                <tr><td colspan="7" class="text-center text-muted py-4">Nothing to show.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php hms_layout_footer(); ?>
