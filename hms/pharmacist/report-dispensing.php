<?php
session_start();
include '../include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('pharmacist','logout.php');

$columns = array('prescription_id' => 'Prescription','patient_number' => 'MRN','patient_name' => 'Patient','status' => 'Status','dispensed_at' => 'Date');
$rows = hms_fetch_all($con, 'SELECT pd.prescription_id,p.patient_number,CONCAT_WS(\' \',p.first_name,p.middle_name,p.last_name) patient_name,pd.status,pd.dispensed_at FROM pharmacy_dispensing pd JOIN patients p ON p.id=pd.patient_id ORDER BY pd.id DESC LIMIT 2000');
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('pharmacy-dispensing-report.xls', 'Dispensing Report', $columns, $rows);
}
hms_report_page('Dispensing Report', 'Pharmacy prescription dispensing history.', 'pharmacist', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No records found.');
hms_report_end('?format=excel');
?>
