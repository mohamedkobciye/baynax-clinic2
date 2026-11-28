<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('doctor','logout.php');

$columns = array(
    'visit_number' => 'Visit',
    'patient_number' => 'MRN',
    'patient_name' => 'Patient',
    'department_unit' => 'Unit',
    'consultant_doctor' => 'Consultant',
    'status' => 'Form Status',
    'visit_date' => 'Visit Date'
);

$rows = hms_fetch_all(
    $con,
    'SELECT
        v.visit_number,
        p.patient_number,
        CONCAT_WS(" ", p.first_name, p.middle_name, p.last_name) AS patient_name,
        f.department_unit,
        f.consultant_doctor,
        f.status,
        v.visit_date
     FROM outpatient_forms f
     JOIN patient_visits v ON v.id = f.visit_id
     JOIN patients p ON p.id = v.patient_id
     ORDER BY f.id DESC
     LIMIT 2000'
);

if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('outpatient-forms-report.xls', 'Outpatient Forms Report', $columns, $rows);
}
hms_report_page('Outpatient Forms Report', 'Outpatient forms across every patient and doctor.', 'doctor', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No outpatient forms found.');
hms_report_end('?format=excel');
?>
