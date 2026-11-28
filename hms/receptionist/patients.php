<?php
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');
hms_sync_module_permissions($con);
hms_require_permission($con, 'patients.view', 'logout.php');

$staffId = (int)$_SESSION['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    hms_verify_csrf();

    if ($_POST['action'] === 'delete') {
        hms_require_permission($con, 'patients.delete', 'patients.php');
        $patientId = hms_int(hms_post('patient_id'));

        if ($patientId > 0) {
            $patient = hms_fetch_one($con, 'SELECT patient_number, status FROM patients WHERE id=? LIMIT 1', 'i', array($patientId));
            if ($patient) {
                $newStatus = $patient['status'] === 'Active' ? 'Inactive' : 'Active';
                hms_execute($con, 'UPDATE patients SET status=? WHERE id=?', 'si', array($newStatus, $patientId));
                hms_log_audit(
                    $con,
                    'receptionist',
                    $staffId,
                    $newStatus === 'Inactive' ? 'patient_deactivated' : 'patient_reactivated',
                    'patients',
                    $patientId,
                    'Patient ' . $patient['patient_number'] . ' status changed to ' . $newStatus . '.'
                );
                hms_flash('success', 'Patient ' . ($newStatus === 'Inactive' ? 'deactivated' : 'reactivated') . ' successfully.');
            } else {
                hms_flash('danger', 'Patient not found.');
            }
        }
    }
    hms_redirect('patients.php');
}

$patients = hms_fetch_all(
    $con,
    'SELECT id, patient_number, first_name, middle_name, last_name, gender, age, phone, status, created_at
     FROM patients ORDER BY id DESC'
);

$totalPatients = count($patients);
$activePatients = 0;
$inactivePatients = 0;
$todayPatients = 0;
$today = date('Y-m-d');

foreach ($patients as $patient) {
    if ($patient['status'] === 'Active') {
        $activePatients++;
    } else {
        $inactivePatients++;
    }
    if (substr((string)$patient['created_at'], 0, 10) === $today) {
        $todayPatients++;
    }
}

hms_layout_header('Patients', 'receptionist', 'patients');
?>
<style>
.patient-hero {
    background: linear-gradient(135deg, #17324d 0%, #127c8a 100%);
    color: #fff;
    border-radius: 18px;
    padding: 26px;
    box-shadow: 0 14px 34px rgba(18, 124, 138, .18);
}
.patient-hero .hero-icon {
    width: 58px;
    height: 58px;
    border-radius: 16px;
    background: rgba(255,255,255,.14);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 28px;
}
.patient-stat {
    background: #fff;
    border: 1px solid var(--hms-line);
    border-radius: 14px;
    padding: 18px;
    height: 100%;
    box-shadow: 0 8px 24px rgba(16,24,40,.045);
}
.patient-stat .stat-icon {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #eef7f8;
    color: var(--hms-teal);
    font-size: 19px;
}
.patient-stat .number { font-size: 26px; font-weight: 800; line-height: 1; margin-top: 15px; }
.patient-stat .label { color: var(--hms-muted); margin-top: 6px; }
.patient-toolbar {
    border-bottom: 1px solid var(--hms-line);
    padding-bottom: 16px;
}
.patient-search {
    position: relative;
    min-width: 280px;
}
.patient-search i {
    position: absolute;
    left: 13px;
    top: 50%;
    transform: translateY(-50%);
    color: #98a2b3;
}
.patient-search input { padding-left: 39px; }
.patient-avatar {
    width: 40px;
    height: 40px;
    border-radius: 12px;
    background: #eef7f8;
    color: var(--hms-teal);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-weight: 800;
    flex: 0 0 auto;
}
.patient-name { min-width: 170px; }
.patient-table tbody tr { transition: background .15s ease, transform .15s ease; }
.patient-table tbody tr:hover { background: #fbfdfe; }
.patient-actions .btn { min-width: 36px; }
@media (max-width: 767.98px) {
    .patient-hero { padding: 20px; }
    .patient-search { min-width: 100%; }
    .patient-toolbar { align-items: stretch !important; }
}
</style>

<div class="patient-hero mb-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
        <div class="d-flex align-items-center gap-3">
            <div class="hero-icon"><i class="bi bi-people-fill"></i></div>
            <div>
                <div class="small text-white-50 text-uppercase fw-semibold mb-1">Reception · Patient Management</div>
                <h1 class="h3 fw-bold mb-1">Patient Center</h1>
                <p class="mb-0 text-white-50">Register, review, update and manage patient records from one place.</p>
            </div>
        </div>
        <?php if (hms_staff_can($con, 'receptionist', 'patients.create')) { ?>
            <a class="btn btn-light fw-semibold px-3" href="register-patient.php"><i class="bi bi-person-plus me-1"></i>Register Patient</a>
        <?php } ?>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3"><div class="patient-stat"><span class="stat-icon"><i class="bi bi-people"></i></span><div class="number"><?php echo $totalPatients; ?></div><div class="label">Total Patients</div></div></div>
    <div class="col-6 col-xl-3"><div class="patient-stat"><span class="stat-icon"><i class="bi bi-person-check"></i></span><div class="number"><?php echo $activePatients; ?></div><div class="label">Active Patients</div></div></div>
    <div class="col-6 col-xl-3"><div class="patient-stat"><span class="stat-icon"><i class="bi bi-person-plus"></i></span><div class="number"><?php echo $todayPatients; ?></div><div class="label">Registered Today</div></div></div>
    <div class="col-6 col-xl-3"><div class="patient-stat"><span class="stat-icon"><i class="bi bi-person-dash"></i></span><div class="number"><?php echo $inactivePatients; ?></div><div class="label">Inactive Records</div></div></div>
</div>

<div class="hms-card p-3 p-lg-4">
    <div class="patient-toolbar d-flex flex-column flex-lg-row justify-content-between gap-3">
        <div>
            <h2 class="h5 mb-1">Patient Register</h2>
            <p class="text-muted small mb-0">Search by MRN, patient name or phone number.</p>
        </div>
        <div class="d-flex flex-column flex-md-row gap-2">
            <div class="patient-search">
                <i class="bi bi-search"></i>
                <input type="search" id="patientSearch" class="form-control" placeholder="Search patients..." autocomplete="off">
            </div>
            <select id="statusFilter" class="form-select" style="min-width:150px;">
                <option value="">All Status</option>
                <option value="Active">Active</option>
                <option value="Inactive">Inactive</option>
            </select>
        </div>
    </div>

    <div class="table-responsive mt-3">
        <table class="table align-middle patient-table mb-0" id="patientTable">
            <thead>
                <tr>
                    <th>Patient</th>
                    <th>MRN</th>
                    <th>Age / Gender</th>
                    <th>Phone</th>
                    <th>Status</th>
                    <th>Registered</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($patients as $p) {
                $fullName = trim($p['first_name'] . ' ' . $p['middle_name'] . ' ' . $p['last_name']);
                $initials = strtoupper(substr((string)$p['first_name'], 0, 1) . substr((string)$p['last_name'], 0, 1));
            ?>
                <tr data-status="<?php echo hms_e($p['status']); ?>">
                    <td>
                        <div class="d-flex align-items-center gap-3">
                            <span class="patient-avatar"><?php echo hms_e($initials); ?></span>
                            <div class="patient-name">
                                <div class="fw-semibold"><?php echo hms_e($fullName); ?></div>
                                <div class="small text-muted"><?php echo hms_e($p['email'] ?? ''); ?></div>
                            </div>
                        </div>
                    </td>
                    <td><span class="badge rounded-pill text-bg-light border"><?php echo hms_e($p['patient_number']); ?></span></td>
                    <td><?php echo hms_e($p['age']); ?> <span class="text-muted">·</span> <?php echo hms_e($p['gender']); ?></td>
                    <td><?php echo hms_e($p['phone'] ?: 'Not provided'); ?></td>
                    <td><?php echo hms_status_badge($p['status']); ?></td>
                    <td class="text-muted small"><?php echo hms_e($p['created_at']); ?></td>
                    <td class="text-end patient-actions">
                        <div class="d-inline-flex gap-1">
                            <a class="btn btn-sm btn-outline-secondary" href="view-patient.php?viewid=<?php echo (int)$p['id']; ?>" title="View patient" aria-label="View patient"><i class="bi bi-eye"></i></a>
                            <?php if (hms_staff_can($con, 'receptionist', 'patients.edit')) { ?>
                                <a class="btn btn-sm btn-outline-primary" href="edit-patient.php?patient_id=<?php echo (int)$p['id']; ?>" title="Edit patient" aria-label="Edit patient"><i class="bi bi-pencil-square"></i></a>
                            <?php } ?>
                            <?php if (hms_staff_can($con, 'receptionist', 'patients.delete')) { ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('<?php echo $p['status'] === 'Active' ? 'Deactivate' : 'Reactivate'; ?> this patient record?');">
                                    <?php echo hms_csrf_field(); ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="patient_id" value="<?php echo (int)$p['id']; ?>">
                                    <button class="btn btn-sm <?php echo $p['status'] === 'Active' ? 'btn-outline-danger' : 'btn-outline-success'; ?>" title="<?php echo $p['status'] === 'Active' ? 'Deactivate' : 'Reactivate'; ?>" aria-label="<?php echo $p['status'] === 'Active' ? 'Deactivate' : 'Reactivate'; ?>">
                                        <i class="bi <?php echo $p['status'] === 'Active' ? 'bi-person-dash' : 'bi-person-check'; ?>"></i>
                                    </button>
                                </form>
                            <?php } ?>
                        </div>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$patients) { ?>
                <tr><td colspan="7" class="text-center text-muted py-5"><i class="bi bi-people fs-2 d-block mb-2"></i>No patient records found.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <div id="noSearchResults" class="text-center text-muted py-5 d-none">
        <i class="bi bi-search fs-2 d-block mb-2"></i>
        No patients match your search.
    </div>
</div>

<script>
(function () {
    const search = document.getElementById('patientSearch');
    const filter = document.getElementById('statusFilter');
    const table = document.getElementById('patientTable');
    const empty = document.getElementById('noSearchResults');
    if (!search || !filter || !table) return;

    function applyFilters() {
        const query = search.value.trim().toLowerCase();
        const status = filter.value;
        const rows = Array.from(table.querySelectorAll('tbody tr[data-status]'));
        let visible = 0;

        rows.forEach(function (row) {
            const matchesText = row.textContent.toLowerCase().includes(query);
            const matchesStatus = !status || row.dataset.status === status;
            const show = matchesText && matchesStatus;
            row.style.display = show ? '' : 'none';
            if (show) visible++;
        });

        empty.classList.toggle('d-none', visible !== 0 || rows.length === 0);
    }

    search.addEventListener('input', applyFilters);
    filter.addEventListener('change', applyFilters);
})();
</script>
<?php hms_layout_footer(); ?>
