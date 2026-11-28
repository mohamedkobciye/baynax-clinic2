<?php
/**
 * Doctor: index of outpatient forms — drafts to finish, and completed history.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$filter = hms_get('filter', 'open');
if (!in_array($filter, array('open', 'draft', 'completed', 'all'), true)) {
    $filter = 'open';
}
$search = trim(hms_get('q'));

$where = array('(v.doctor_id = ? OR v.doctor_id IS NULL)');
$types = 'i';
$params = array($doctorId);

if ($search !== '') {
    $where[] = '(p.patient_number LIKE ? OR CONCAT_WS(" ", p.first_name, p.middle_name, p.last_name) LIKE ? OR v.visit_number LIKE ?)';
    $like = '%' . $search . '%';
    $types .= 'sss';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if ($filter === 'open') {
    $where[] = '(f.id IS NULL OR f.status = "Draft")';
    $where[] = 'v.status NOT IN ("Completed","Cancelled")';
} elseif ($filter === 'draft') {
    $where[] = 'f.status = "Draft"';
} elseif ($filter === 'completed') {
    $where[] = 'f.status = "Completed"';
}

/* Only visits whose consultation fee has cleared are actionable. */
$rows = hms_fetch_all(
    $con,
    'SELECT v.id, v.visit_number, v.visit_type, v.visit_date, v.status, v.priority, v.chief_complaint,
            p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender,
            d.name AS department_name,
            f.id AS form_id, f.status AS form_status, f.updated_at AS form_updated, f.completed_at,
            i.id AS consult_invoice_id, i.status AS consult_status, i.total_amount AS consult_amount
     FROM patient_visits v
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN departments d ON d.id = v.department_id
     LEFT JOIN outpatient_forms f ON f.visit_id = v.id
     LEFT JOIN invoices i ON i.id = v.consultation_invoice_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY v.visit_date DESC
     LIMIT 300',
    $types,
    $params
);

hms_layout_header('Outpatient Forms', 'doctor', 'outpatient');
?>
<div class="hms-page-title">
    <div>
        <h1>Outpatient Forms</h1>
        <p class="text-muted mb-0">Clinical forms for patients whose consultation fee has been received.</p>
    </div>
    <a class="btn btn-outline-secondary" href="queue.php"><i class="bi bi-person-lines-fill me-1"></i>Patient Queue</a>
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
                <option value="open"<?php echo $filter === 'open' ? ' selected' : ''; ?>>Needs a form</option>
                <option value="draft"<?php echo $filter === 'draft' ? ' selected' : ''; ?>>Drafts</option>
                <option value="completed"<?php echo $filter === 'completed' ? ' selected' : ''; ?>>Completed</option>
                <option value="all"<?php echo $filter === 'all' ? ' selected' : ''; ?>>All</option>
            </select>
        </div>
        <div class="col-sm-4">
            <button class="btn btn-outline-primary"><i class="bi bi-search me-1"></i>Search</button>
            <a class="btn btn-outline-secondary" href="outpatient-forms.php">Reset</a>
        </div>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead>
                <tr><th>Visit</th><th>Patient</th><th>Age/Gender</th><th>Department</th><th>Form</th><th>Fee</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r) {
                $name = trim($r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name']);
                $feePaid = (string) $r['consult_status'] === 'Paid'
                    || ($r['consult_invoice_id'] !== null && (float) $r['consult_amount'] <= 0);
                ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($r['visit_number']); ?></div>
                        <small class="text-muted"><?php echo hms_e(date('d M Y', strtotime($r['visit_date']))); ?></small>
                    </td>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($name); ?></div>
                        <small class="text-muted"><?php echo hms_e($r['patient_number']); ?></small>
                    </td>
                    <td><?php echo hms_e($r['age']); ?> / <?php echo hms_e($r['gender']); ?></td>
                    <td><?php echo hms_e($r['department_name'] ?: '—'); ?></td>
                    <td>
                        <?php if ((string) $r['form_status'] === 'Completed') { ?>
                            <span class="badge text-bg-success">Completed</span>
                        <?php } elseif ((string) $r['form_status'] === 'Draft') { ?>
                            <span class="badge text-bg-warning">Draft</span>
                        <?php } else { ?>
                            <span class="badge text-bg-secondary">Not started</span>
                        <?php } ?>
                    </td>
                    <td>
                        <?php echo $feePaid
                            ? '<span class="badge text-bg-success">Paid</span>'
                            : '<span class="badge text-bg-warning">Unpaid</span>'; ?>
                    </td>
                    <td class="text-end text-nowrap">
                        <?php if ($r['form_id']) { ?>
                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="outpatient-form-print.php?visit_id=<?php echo (int) $r['id']; ?>"><i class="bi bi-printer"></i></a>
                        <?php } ?>
                        <?php if ($feePaid) { ?>
                            <a class="btn btn-sm btn-primary" href="outpatient-form.php?visit_id=<?php echo (int) $r['id']; ?>">
                                <?php echo $r['form_id'] ? 'Open' : 'Start'; ?>
                            </a>
                        <?php } else { ?>
                            <button class="btn btn-sm btn-secondary" type="button" disabled title="Consultation fee not yet received"><i class="bi bi-lock"></i></button>
                        <?php } ?>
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
