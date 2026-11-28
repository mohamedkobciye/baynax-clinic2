<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('doctor','logout.php');

/*
 * "Stage" reads the pipeline in the same words the technician's worklist
 * uses - Collect, Process, Result, Release - naming whatever action is
 * still outstanding, rather than the raw internal status. "Status" is kept
 * alongside it for anyone who wants the exact underlying value.
 */
$columns = array(
    'request_no' => 'Request',
    'visit_number' => 'Visit',
    'patient_number' => 'MRN',
    'patient_name' => 'Patient',
    'modality' => 'Modality',
    'test_name' => 'Test / Procedure',
    'stage' => 'Stage',
    'status' => 'Status',
    'result_value' => 'Result',
    'requested_at' => 'Requested'
);

$rows = hms_fetch_all(
    $con,
    'SELECT
        CONCAT("INV-", LPAD(r.id, 6, "0")) AS request_no,
        v.visit_number,
        p.patient_number,
        CONCAT_WS(" ", p.first_name, p.middle_name, p.last_name) AS patient_name,
        t.modality,
        t.name AS test_name,
        r.status,
        res.result_value,
        r.requested_at
     FROM lab_requests r
     JOIN patients p ON p.id = r.patient_id
     JOIN lab_tests t ON t.id = r.test_id
     LEFT JOIN patient_visits v ON v.id = r.visit_id
     LEFT JOIN lab_results res ON res.id = (
         SELECT r2.id FROM lab_results r2 WHERE r2.lab_request_id = r.id ORDER BY r2.id DESC LIMIT 1
     )
     ORDER BY r.id DESC
     LIMIT 2000'
);
foreach ($rows as &$row) {
    $row['stage'] = hms_investigation_stage_label($row['status']);
}
unset($row);

if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('investigations-report.xls', 'Investigations Report', $columns, $rows);
}
hms_report_page('Investigations Report', 'All labs, imaging, functional, interventional and procedure orders, across every patient.', 'doctor', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No investigation orders found.');
hms_report_end('?format=excel');
?>
