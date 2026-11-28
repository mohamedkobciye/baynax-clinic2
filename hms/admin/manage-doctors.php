<?php
session_start();
include 'include/config.php';
hms_require_role('admin', 'logout.php');
/* Manager reaches the admin area but only where it has been granted. */
hms_require_admin_access($con, 'doctors.view');

/*
 * The doctors registry.
 *
 * Two kinds of row live here. A doctor added straight from this page has their
 * own sign-in. A doctor hired through Staff Management with the Doctor role is
 * mirrored here automatically (hms_sync_staff_doctor in hms_helpers.php),
 * because every clinical record - visits, consultations, lab orders,
 * admissions - is keyed on doctors.id and the database enforces it. Those rows
 * are marked "From staff" below and are maintained from the staff record.
 *
 * A doctor who has treated anyone cannot be deleted: their name is attached to
 * real patient records. They are deactivated instead, which takes them off
 * reception's Doctor list and every other pick list while leaving the history
 * intact.
 */

function hms_doctor_reference_count($con, $doctorId)
{
    $sources = array(
        'patient_visits',
        'consultations',
        'lab_requests',
        'admissions'
    );

    $total = 0;
    foreach ($sources as $table) {
        if (hms_table_exists($con, $table)) {
            $total += (int) hms_scalar($con, 'SELECT COUNT(*) FROM `' . $table . '` WHERE doctor_id = ?', 'i', array($doctorId));
        }
    }

    return $total;
}

if (isset($_POST['delete'])) {
    hms_verify_csrf();
    $doctorId = hms_int(hms_post('id'));
    if ($doctorId > 0) {
        $used = hms_doctor_reference_count($con, $doctorId);
        if ($used > 0) {
            hms_execute($con, 'UPDATE doctors SET status = "Inactive" WHERE id = ?', 'i', array($doctorId));
            hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'doctor_deactivated', 'doctors', $doctorId, 'Doctor deactivated - patient records are attached to this doctor.');
            hms_flash('warning', 'This doctor is attached to ' . $used . ' patient record(s), so the record was kept and the doctor set to Inactive instead. They no longer appear when reception assigns a doctor.');
        } else {
            hms_execute($con, 'DELETE FROM doctors WHERE id = ?', 'i', array($doctorId));
            hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'doctor_deleted', 'doctors', $doctorId, 'Doctor deleted.');
            hms_flash('success', 'Doctor deleted successfully.');
        }
    }
    hms_redirect('manage-doctors.php');
}

if (isset($_POST['toggle_status'])) {
    hms_verify_csrf();
    $doctorId = hms_int(hms_post('id'));
    $next = hms_post('next_status') === 'Active' ? 'Active' : 'Inactive';
    if ($doctorId > 0) {
        hms_execute($con, 'UPDATE doctors SET status = ? WHERE id = ?', 'si', array($next, $doctorId));
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'doctor_status_changed', 'doctors', $doctorId, 'Doctor set to ' . $next . '.');
        hms_flash('success', $next === 'Active'
            ? 'Doctor reactivated. They can be assigned to patients again.'
            : 'Doctor set to Inactive. They no longer appear when a doctor is assigned.');
    }
    hms_redirect('manage-doctors.php');
}

$doctors = hms_fetch_all($con, 'SELECT * FROM doctors ORDER BY id DESC');
$activeCount = 0;
foreach ($doctors as $doctor) {
    if (!isset($doctor['status']) || $doctor['status'] === 'Active') {
        $activeCount++;
    }
}

hms_layout_header('Manage Doctors', 'admin', 'doctors');
?>
<div class="hms-page-title">
    <div>
        <h1>Manage Doctors</h1>
        <p class="text-muted mb-0">
            <?php echo (int) $activeCount; ?> of <?php echo count($doctors); ?> doctors are in service and can be assigned to patients.
        </p>
    </div>
    <a class="btn btn-primary" href="add-doctor.php"><i class="bi bi-person-plus me-1"></i>Add Doctor</a>
</div>

<div class="alert alert-light border d-flex gap-2 align-items-start">
    <i class="bi bi-info-circle mt-1"></i>
    <div>
        Doctors marked <span class="badge bg-secondary-subtle text-secondary-emphasis">From staff</span> were registered in
        Staff Management with the Doctor role; their name, department and phone are maintained from that staff record.
        Setting a doctor to Inactive takes them off reception's Doctor list without touching any patient history.
    </div>
</div>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-md-row justify-content-between gap-3 mb-3">
        <h2 class="h5 mb-0">Doctors</h2>
        <input type="search" class="form-control" style="max-width: 320px;" placeholder="Search doctors..." data-table-search="#doctorsTable">
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle" id="doctorsTable" data-sortable>
            <thead>
            <tr>
                <th data-sort>#</th>
                <th data-sort>Specialization</th>
                <th data-sort>Doctor</th>
                <th data-sort>Email</th>
                <th data-sort>Status</th>
                <th data-sort>Created</th>
                <th class="text-end">Action</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($doctors as $index => $doctor) {
                $status = isset($doctor['status']) && $doctor['status'] !== '' ? $doctor['status'] : 'Active';
                $fromStaff = !empty($doctor['staff_id']);
                ?>
                <tr class="<?php echo $status === 'Active' ? '' : 'table-light text-muted'; ?>">
                    <td><?php echo $index + 1; ?></td>
                    <td><?php echo hms_e($doctor['specilization']); ?></td>
                    <td class="fw-semibold">
                        <?php echo hms_e($doctor['doctorName']); ?>
                        <?php if ($fromStaff) { ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">From staff</span>
                        <?php } ?>
                    </td>
                    <td><?php echo hms_e($doctor['docEmail']); ?></td>
                    <td>
                        <span class="badge <?php echo $status === 'Active' ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis'; ?>">
                            <?php echo hms_e($status); ?>
                        </span>
                    </td>
                    <td><?php echo hms_e($doctor['creationDate']); ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-primary" href="edit-doctor.php?id=<?php echo (int) $doctor['id']; ?>"><i class="bi bi-pencil-square"></i></a>
                        <form method="post" class="d-inline">
                            <?php echo hms_csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo (int) $doctor['id']; ?>">
                            <input type="hidden" name="next_status" value="<?php echo $status === 'Active' ? 'Inactive' : 'Active'; ?>">
                            <button type="submit" name="toggle_status"
                                    class="btn btn-sm <?php echo $status === 'Active' ? 'btn-outline-secondary' : 'btn-outline-success'; ?>"
                                    title="<?php echo $status === 'Active' ? 'Take off the doctor list' : 'Put back on the doctor list'; ?>">
                                <i class="bi <?php echo $status === 'Active' ? 'bi-pause-circle' : 'bi-play-circle'; ?>"></i>
                            </button>
                        </form>
                        <form method="post" class="d-inline" onsubmit="return confirm('Delete this doctor? If patient records are already attached, they will be set to Inactive instead.');">
                            <?php echo hms_csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo (int) $doctor['id']; ?>">
                            <button type="submit" name="delete" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$doctors) { ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No doctors found.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php hms_layout_footer(); ?>
