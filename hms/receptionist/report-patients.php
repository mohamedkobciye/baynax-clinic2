<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('receptionist','logout.php');

$columns = array('patient_number' => 'MRN','patient_name' => 'Patient','gender' => 'Gender','phone' => 'Phone','created_at' => 'Registered');
$rows = hms_fetch_all($con, 'SELECT patient_number,CONCAT_WS(\' \',first_name,middle_name,last_name) patient_name,gender,phone,created_at FROM patients ORDER BY id DESC LIMIT 2000');
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('reception-patient-report.xls', 'Patient Report', $columns, $rows);
}
hms_report_page('Patient Report', 'Patients registered and available to reception.', 'receptionist', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No records found.');
hms_report_end('?format=excel');
?>
