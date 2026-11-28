<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('nurse','logout.php');

$columns = array('admission_no' => 'Admission','patient_number' => 'MRN','patient_name' => 'Patient','ward' => 'Ward','room_no' => 'Room','bed_no' => 'Bed','status' => 'Status');
$rows = hms_fetch_all($con, 'SELECT a.admission_no,p.patient_number,CONCAT_WS(\' \',p.first_name,p.middle_name,p.last_name) patient_name,w.name ward,r.room_no,b.bed_no,a.status FROM admissions a JOIN patients p ON p.id=a.patient_id LEFT JOIN wards w ON w.id=a.ward_id LEFT JOIN beds b ON b.id=a.bed_id LEFT JOIN rooms r ON r.id=b.room_id WHERE a.status IN (\'Admitted\',\'Transferred\') ORDER BY a.id DESC LIMIT 2000');
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('current-inpatients-report.xls', 'Current Inpatient Report', $columns, $rows);
}
hms_report_page('Current Inpatient Report', 'Current admissions and assigned beds.', 'nurse', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No records found.');
hms_report_end('?format=excel');
?>
