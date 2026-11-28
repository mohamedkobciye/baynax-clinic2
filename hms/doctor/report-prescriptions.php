<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('doctor','logout.php');

$columns = array('id' => 'Prescription','visit_number' => 'Visit','patient_number' => 'MRN','patient_name' => 'Patient','status' => 'Status','created_at' => 'Created');
$rows = hms_fetch_all($con, 'SELECT pr.id,v.visit_number,pt.patient_number,CONCAT_WS(\' \',pt.first_name,pt.middle_name,pt.last_name) patient_name,pr.status,pr.created_at FROM prescriptions pr JOIN patient_visits v ON v.id=pr.visit_id JOIN patients pt ON pt.id=v.patient_id ORDER BY pr.id DESC LIMIT 2000');
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('doctor-prescriptions-report.xls', 'Prescription Report', $columns, $rows);
}
hms_report_page('Prescription Report', 'Prescriptions created by doctors from clinical visits.', 'doctor', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No records found.');
hms_report_end('?format=excel');
?>
