<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('admin', 'logout.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    hms_redirect('between-dates-reports.php');
}

hms_verify_csrf();
$fromDate = hms_post('fromdate');
$toDate = hms_post('todate');
$patients = array();
$generatedAt = date('Y-m-d H:i');

if ($fromDate !== '' && $toDate !== '') {
    $patients = hms_fetch_all(
        $con,
        'SELECT * FROM patients WHERE DATE(created_at) BETWEEN ? AND ? ORDER BY created_at DESC',
        'ss',
        array($fromDate, $toDate)
    );
}

$excelRows = array();
foreach ($patients as $patient) {
    $excelRows[] = array(
        'patient_number' => $patient['patient_number'] ?? '',
        'patient_name' => trim(($patient['first_name'] ?? '') . ' ' . ($patient['middle_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')),
        'phone' => $patient['phone'] ?? '',
        'gender' => $patient['gender'] ?? '',
        'created_at' => $patient['created_at'] ?? '',
        'updated_at' => $patient['updated_at'] ?? ''
    );
}
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('patient-date-report-' . $fromDate . '-to-' . $toDate . '.xls','Patient Registration Report - ' . $fromDate . ' to ' . $toDate,array('patient_number'=>'MRN','patient_name'=>'Patient','phone'=>'Contact','gender'=>'Gender','created_at'=>'Created','updated_at'=>'Updated'),$excelRows);
}

$malePatients = 0;
$femalePatients = 0;
foreach ($patients as $patient) {
    if (strcasecmp((string) $patient['gender'], 'male') === 0) {
        $malePatients++;
    }
    if (strcasecmp((string) $patient['gender'], 'female') === 0) {
        $femalePatients++;
    }
}

hms_layout_header('Patient Date Report', 'admin', 'reports');
?>
<div class="hms-page-title">
    <div>
        <h1>Patient Date Report</h1>
        <p class="text-muted mb-0">Report from <?php echo hms_e($fromDate); ?> to <?php echo hms_e($toDate); ?>.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-primary" href="?format=excel&fromdate=<?php echo urlencode($fromDate); ?>&todate=<?php echo urlencode($toDate); ?>"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Excel Report</a>
        <button class="btn btn-outline-primary" type="button" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print Report</button>
        <a class="btn btn-light" href="between-dates-reports.php">Change Dates</a>
    </div>
</div>

<div class="hms-report-header">
    <div class="hms-report-brand">
        <div class="d-flex align-items-center gap-3">
            <img class="hms-report-logo" src="../assets/images/baynax-logo.png" alt="<?php echo hms_e(HMS_BRAND_NAME); ?> logo">
            <div>
                <h2 class="h4 mb-1"><?php echo hms_e(strtoupper(HMS_BRAND_NAME)); ?></h2>
                <div class="text-muted"><?php echo hms_e(HMS_BRAND_SLOGAN); ?></div>
                <div class="small fw-semibold text-primary mt-1">Patient Registration Report</div>
            </div>
        </div>
        <div class="text-end">
            <div class="fw-semibold">Generated Report</div>
            <div class="text-muted small"><?php echo hms_e($generatedAt); ?></div>
        </div>
    </div>
    <div class="hms-report-meta">
        <div class="hms-report-meta-item">
            <span>Date Range</span>
            <strong><?php echo hms_e($fromDate); ?> to <?php echo hms_e($toDate); ?></strong>
        </div>
        <div class="hms-report-meta-item">
            <span>Total Patients</span>
            <strong><?php echo hms_e(count($patients)); ?></strong>
        </div>
        <div class="hms-report-meta-item">
            <span>Gender Summary</span>
            <strong><?php echo hms_e($malePatients); ?> Male / <?php echo hms_e($femalePatients); ?> Female</strong>
        </div>
    </div>
</div>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-md-row justify-content-between gap-3 mb-3">
        <h2 class="h5 mb-0">Patients</h2>
        <input type="search" class="form-control" style="max-width: 320px;" placeholder="Search report..." data-table-search="#reportTable">
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle" id="reportTable" data-sortable>
            <thead>
            <tr>
                <th data-sort>#</th>
                <th data-sort>MRN</th>
                <th data-sort>Patient</th>
                <th data-sort>Contact</th>
                <th data-sort>Gender</th>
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
                    <td><?php echo hms_e($patient['phone']); ?></td>
                    <td><?php echo hms_e($patient['gender']); ?></td>
                    <td><?php echo hms_e($patient['created_at']); ?></td>
                    <td><?php echo hms_e($patient['updated_at'] ?: 'Not updated'); ?></td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-outline-secondary" href="view-patient.php?viewid=<?php echo (int) $patient['id']; ?>"><i class="bi bi-eye"></i></a>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$patients) { ?>
                <tr><td colspan="8" class="text-center text-muted py-4">No patients found for this date range.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <div class="report-actions mt-4 pt-3 border-top d-flex justify-content-end gap-2 no-print">
        <button class="btn btn-primary" type="button" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        <a class="btn btn-success" href="?format=excel&fromdate=<?php echo urlencode($fromDate); ?>&todate=<?php echo urlencode($toDate); ?>"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Excel</a>
        <a class="btn btn-secondary" href="between-dates-reports.php"><i class="bi bi-arrow-left me-1"></i>Back</a>
    </div>
</div>
<?php hms_layout_footer(); ?>