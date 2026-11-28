<?php
/**
 * Nurse: current inpatients.
 *
 * The ward round list. Filterable by ward, and flags anyone who has not been
 * observed in the last eight hours so nobody is quietly missed.
 */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$wardId = hms_int(hms_get('ward_id'));
$search = trim((string) hms_get('q'));

$rows = hms_inpatient_admissions($con, $wardId);

if ($search !== '') {
    $needle = mb_strtolower($search);
    $rows = array_values(array_filter($rows, function ($row) use ($needle) {
        $haystack = mb_strtolower(
            $row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name'] . ' ' .
            $row['patient_number'] . ' ' . $row['admission_no'] . ' ' . $row['bed_no'] . ' ' . $row['room_no']
        );
        return strpos($haystack, $needle) !== false;
    }));
}

$wards = hms_inpatient_ward_breakdown($con);
$selected = $wardId > 0 ? hms_fetch_one($con, 'SELECT name FROM wards WHERE id = ? LIMIT 1', 'i', array($wardId)) : null;

hms_layout_header('Inpatients', 'nurse', 'inpatient');
?>
<style>
    .ip-overdue { color: #b91c1c; font-weight: 600; }
    .ip-meta { font-size: 12px; color: #7b8794; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Inpatients<?php echo $selected ? ' &mdash; ' . hms_e($selected['name']) : ''; ?></h1>
        <p class="text-muted mb-0"><?php echo count($rows); ?> patient<?php echo count($rows) === 1 ? '' : 's'; ?> currently admitted.</p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="wards.php"><i class="bi bi-building me-1"></i>Wards &amp; Beds</a>
        <a class="btn btn-primary" href="../receptionist/inpatient-admit.php"><i class="bi bi-person-plus me-1"></i>Admit Patient</a>
    </div>
</div>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
        <ul class="nav nav-pills">
            <li class="nav-item"><a class="nav-link<?php echo $wardId === 0 ? ' active' : ''; ?>" href="inpatient.php">All</a></li>
            <?php foreach ($wards as $w) { ?>
                <li class="nav-item">
                    <a class="nav-link<?php echo $wardId === (int) $w['id'] ? ' active' : ''; ?>" href="inpatient.php?ward_id=<?php echo (int) $w['id']; ?>">
                        <?php echo hms_e($w['name']); ?>
                        <span class="badge text-bg-light border ms-1"><?php echo (int) $w['inpatients']; ?></span>
                    </a>
                </li>
            <?php } ?>
        </ul>
        <form method="get" class="d-flex gap-2" style="max-width:380px;">
            <?php if ($wardId > 0) { ?><input type="hidden" name="ward_id" value="<?php echo (int) $wardId; ?>"><?php } ?>
            <input type="search" name="q" class="form-control" placeholder="Name, MRN, bed..." value="<?php echo hms_e($search); ?>">
            <button class="btn btn-outline-secondary">Search</button>
        </form>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Patient</th>
                    <th>Admission</th>
                    <th>Ward / Room / Bed</th>
                    <th>Doctor</th>
                    <th>Last Observation</th>
                    <th class="text-end">Day</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row) {
                $last = $row['last_observation'];
                $overdue = !$last || strtotime($last) < strtotime('-8 hours');
            ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e(trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name'])); ?></div>
                        <div class="ip-meta">
                            <?php echo hms_e($row['patient_number']); ?> &middot; <?php echo hms_e($row['age']); ?>/<?php echo hms_e($row['gender']); ?>
                            <?php if (trim((string) $row['blood_group']) !== '') { ?> &middot; <?php echo hms_e($row['blood_group']); ?><?php } ?>
                        </div>
                        <?php if (trim((string) $row['allergies']) !== '') { ?>
                            <div class="ip-meta text-danger"><i class="bi bi-exclamation-triangle me-1"></i><?php echo hms_e($row['allergies']); ?></div>
                        <?php } ?>
                    </td>
                    <td>
                        <?php echo hms_e($row['admission_no'] ?: 'ADM-' . $row['id']); ?><br>
                        <span class="ip-meta"><?php echo hms_e(date('d M Y H:i', strtotime($row['admitted_at']))); ?></span>
                    </td>
                    <td>
                        <?php echo hms_e($row['ward_name'] ?: 'Unassigned'); ?><br>
                        <span class="ip-meta"><?php echo hms_e(($row['room_no'] ?: '—') . ' / ' . ($row['bed_no'] ?: '—')); ?></span>
                    </td>
                    <td><?php echo hms_e($row['doctorName'] ?: 'Not assigned'); ?></td>
                    <td>
                        <?php if ($last) { ?>
                            <span class="<?php echo $overdue ? 'ip-overdue' : ''; ?>"><?php echo hms_e(date('d M H:i', strtotime($last))); ?></span>
                        <?php } else { ?>
                            <span class="ip-overdue">Never</span>
                        <?php } ?>
                    </td>
                    <td class="text-end"><?php echo (int) $row['days_in'] + 1; ?></td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-primary" href="admission.php?admission_id=<?php echo (int) $row['id']; ?>">Open</a>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$rows) { ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No patients match this view.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php hms_layout_footer(); ?>
