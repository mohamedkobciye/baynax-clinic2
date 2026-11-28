<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('doctor','logout.php');

$columns = array('visit_number' => 'Visit','patient_number' => 'MRN','patient_name' => 'Patient','diagnosis' => 'Diagnosis','created_at' => 'Date');
$rows = hms_fetch_all($con, 'SELECT v.visit_number,p.patient_number,CONCAT_WS(\' \',p.first_name,p.middle_name,p.last_name) patient_name,c.diagnosis,c.created_at FROM consultations c JOIN patient_visits v ON v.id=c.visit_id JOIN patients p ON p.id=v.patient_id ORDER BY c.id DESC LIMIT 2000');
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('clinical-visits-report.xls', 'Clinical Visit Report', $columns, $rows);
}
hms_report_page('Clinical Visit Report', 'Doctor consultations, diagnoses and clinical activity.', 'doctor', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No records found.');
hms_report_end('?format=excel');
?>
