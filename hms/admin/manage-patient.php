<?php
session_start();
include 'include/config.php';
hms_require_role('admin', 'logout.php');
/* Manager reaches the admin area but only where it has been granted. */
hms_require_admin_access($con, 'patients.view');

$adminId = (int) $_SESSION['id'];

if (isset($_POST['action']) && in_array($_POST['action'], array('deactivate', 'reactivate'), true)) {
    hms_verify_csrf();
    $patientId = hms_int(hms_post('patient_id'));
    $newStatus = $_POST['action'] === 'deactivate' ? 'Inactive' : 'Active';
    if ($patientId > 0) {
        hms_execute($con, 'UPDATE patients SET status = ? WHERE id = ?', 'si', array($newStatus, $patientId));
        hms_log_audit($con, 'admin', $adminId, 'patient_' . $_POST['action'], 'patients', $patientId, 'Patient status set to ' . $newStatus);
        hms_flash('success', 'Patient ' . ($newStatus === 'Inactive' ? 'deactivated' : 'reactivated') . '.');
    }
    hms_redirect('manage-patient.php');
}

$patients = hms_fetch_all($con, 'SELECT * FROM patients ORDER BY created_at DESC');

hms_layout_header('Manage Patients', 'admin', 'patients');
?>
<div class="hms-page-title">
    <div>
        <h1>Manage Patients</h1>
        <p class="text-muted mb-0">Review and manage all hospital patients.</p>
    </div>
    <div class="d-flex gap-2"><a class="btn btn-primary" href="register-patient.php"><i class="bi bi-person-plus me-1"></i>Add Patient</a><a class="btn btn-outline-primary" href="patient-search.php"><i class="bi bi-search me-1"></i>Advanced Search</a></div>
</div>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-md-row justify-content-between gap-3 mb-3">
        <h2 class="h5 mb-0">Patients</h2>
        <input type="search" class="form-control" style="max-width: 320px;" placeholder="Search patients..." data-table-search="#patientsTable">
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle" id="patientsTable" data-sortable>
            <thead>
            <tr>
                <th data-sort>#</th>
                <th data-sort>MRN</th>
                <th data-sort>Patient</th>
                <th data-sort>Age</th>
                <th data-sort>Contact</th>
                <th data-sort>Gender</th>
                <th data-sort>Status</th>
                <th data-sort>Created</th>
                <th data-sort>Updated</th>
                <th class="text-end">Action</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($patients as $index => $patient) { ?>
                <tr>
                    <td><?php echo $index + 1; ?></td>
                    <td><?php echo hms_e($patient['patient_number']); ?></td>
                    <td class="fw-semibold"><?php echo hms_e(trim($patient['first_name'] . ' ' . $patient['last_name'])); ?></td>
                    <td><?php echo hms_e($patient['age']); ?></td>
                    <td><?php echo hms_e($patient['phone']); ?></td>
                    <td><?php echo hms_e($patient['gender']); ?></td>
                    <td><span class="badge text-bg-<?php echo $patient['status'] === 'Active' ? 'success' : 'secondary'; ?>"><?php echo hms_e($patient['status']); ?></span></td>
                    <td><?php echo hms_e($patient['created_at']); ?></td>
                    <td><?php echo hms_e($patient['updated_at'] ?: 'Not updated'); ?></td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-outline-secondary" href="view-patient.php?viewid=<?php echo (int) $patient['id']; ?>" title="View"><i class="bi bi-eye"></i></a>
                        <a class="btn btn-sm btn-outline-primary" href="edit-patient.php?patient_id=<?php echo (int) $patient['id']; ?>" title="Edit"><i class="bi bi-pencil"></i></a>
                        <?php if ($patient['status'] === 'Active') { ?>
                            <form class="d-inline" method="post" onsubmit="return confirm('Deactivate this patient? Their record is kept, just hidden from active workflows.');">
                                <?php echo hms_csrf_field(); ?>
                                <input type="hidden" name="action" value="deactivate">
                                <input type="hidden" name="patient_id" value="<?php echo (int) $patient['id']; ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit" title="Deactivate"><i class="bi bi-trash"></i></button>
                            </form>
                        <?php } else { ?>
                            <form class="d-inline" method="post">
                                <?php echo hms_csrf_field(); ?>
                                <input type="hidden" name="action" value="reactivate">
                                <input type="hidden" name="patient_id" value="<?php echo (int) $patient['id']; ?>">
                                <button class="btn btn-sm btn-outline-success" type="submit" title="Reactivate"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$patients) { ?>
                <tr><td colspan="10" class="text-center text-muted py-4">No patients found.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php hms_layout_footer(); ?>