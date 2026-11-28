<?php
/**
 * Laboratory: All Tests & Results. The report itself is shared with the
 * administrator and the manager - see include/lab_requests_report.php.
 */
session_start();
include '../include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('laboratory-technician', 'logout.php');

$hmsReportRole = 'laboratory-technician';
require __DIR__ . '/../include/lab_requests_report.php';
