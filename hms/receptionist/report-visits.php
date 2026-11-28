<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('receptionist','logout.php');

$columns = array('visit_number' => 'Visit','patient_number' => 'MRN','patient_name' => 'Patient','visit_type' => 'Type','status' => 'Status','created_at' => 'Created');
$rows = hms_fetch_all($con, 'SELECT v.visit_number,p.patient_number,CONCAT_WS(\' \',p.first_name,p.middle_name,p.last_name) patient_name,v.visit_type,v.status,v.created_at FROM patient_visits v JOIN patients p ON p.id=v.patient_id ORDER BY v.id DESC LIMIT 2000');
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('reception-visit-report.xls', 'Visit Report', $columns, $rows);
}
hms_report_page('Visit Report', 'Patient visits and reception check-in activity.', 'receptionist', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No records found.');
hms_report_end('?format=excel');
?>
