<?php
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$search = '';
$patients = array();
$searched = false;

if (isset($_POST['search'])) {
    hms_verify_csrf();
    $searched = true;
    $search = hms_post('searchdata');
    $like = '%' . $search . '%';
    $patients = hms_fetch_all(
        $con,
        'SELECT * FROM patients WHERE first_name LIKE ? OR last_name LIKE ? OR phone LIKE ? OR patient_number LIKE ? ORDER BY created_at DESC',
        'ssss',
        array($like, $like, $like, $like)
    );
}

hms_layout_header('Search Patients', 'doctor', 'search');
?>
<div class="hms-page-title">
    <div>
        <h1>Search Patients</h1>
        <p class="text-muted mb-0">Find patients by name, mobile number, or MRN.</p>
    </div>
</div>

<div class="hms-card p-4 mb-4">
    <form method="post" class="row g-3 align-items-end">
        <?php echo hms_csrf_field(); ?>
        <div class="col-md-8">
            <label class="form-label" for="searchdata">Name, mobile number, or MRN</label>
            <input type="text" class="form-control" id="searchdata" name="searchdata" value="<?php echo hms_e($search); ?>" required>
        </div>
        <div class="col-md-4">
            <button type="submit" name="search" class="btn btn-primary w-100"><i class="bi bi-search me-1"></i>Search</button>
        </div>
    </form>
</div>

<?php if ($searched) { ?>
    <div class="hms-card p-4">
        <h2 class="h5 mb-3">Results for "<?php echo hms_e($search); ?>"</h2>
        <div class="table-responsive">
            <table class="table table-hover align-middle" data-sortable>
                <thead>
                <tr>
                    <th data-sort>#</th>
                    <th data-sort>MRN</th>
                    <th data-sort>Patient</th>
                    <th data-sort>Contact</th>
                    <th data-sort>Gender</th>
                    <th data-sort>Status</th>
                    <th data-sort>Created</th>
                    <th class="text-end">Action</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($patients as $index => $patient) { ?>
                    <tr>
                        <td><?php echo $index + 1; ?></td>
                        <td><?php echo hms_e($patient['patient_number']); ?></td>
                        <td class="fw-semibold"><?php echo hms_e(trim($patient['first_name'] . ' ' . $patient['last_name'])); ?></td>
                        <td><?php echo hms_e($patient['phone']); ?></td>
                        <td><?php echo hms_e($patient['gender']); ?></td>
                        <td><span class="badge text-bg-<?php echo $patient['status'] === 'Active' ? 'success' : 'secondary'; ?>"><?php echo hms_e($patient['status']); ?></span></td>
                        <td><?php echo hms_e($patient['created_at']); ?></td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-primary" href="edit-patient.php?editid=<?php echo (int) $patient['id']; ?>"><i class="bi bi-pencil-square"></i></a>
                            <a class="btn btn-sm btn-outline-secondary" href="view-patient.php?viewid=<?php echo (int) $patient['id']; ?>"><i class="bi bi-eye"></i></a>
                        </td>
                    </tr>
                <?php } ?>
                <?php if (!$patients) { ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">No patient matched this search.</td></tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
<?php } ?>
<?php hms_layout_footer(); ?>