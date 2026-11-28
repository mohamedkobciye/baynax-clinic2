<?php
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('nurse','logout.php');

$columns = array('ward' => 'Ward','room_no' => 'Room','bed_no' => 'Bed','status' => 'Status');
$rows = hms_fetch_all($con, 'SELECT w.name ward,r.room_no,b.bed_no,b.status FROM beds b JOIN rooms r ON r.id=b.room_id LEFT JOIN wards w ON w.id=r.ward_id ORDER BY w.name,r.room_no,b.bed_no LIMIT 2000');
if (isset($_GET['format']) && $_GET['format'] === 'excel') {
    hms_report_excel('bed-availability-report.xls', 'Bed Availability Report', $columns, $rows);
}
hms_report_page('Bed Availability Report', 'Ward, room and bed availability.', 'nurse', 'reports', '?format=excel');
hms_report_table($columns, $rows, 'No records found.');
hms_report_end('?format=excel');
?>
