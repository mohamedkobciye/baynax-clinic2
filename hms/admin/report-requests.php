<?php
/**
 * Administration: All Tests & Results - the same laboratory report the
 * technician reads, rendered with the admin menu.
 *
 * The Manager reaches the admin area but only where it has been granted, so
 * the laboratory reports permission is checked as well; a full administrator
 * passes that check unconditionally.
 */
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('admin', 'logout.php');
hms_require_admin_access($con, 'reports.laboratory');

$hmsReportRole = 'admin';
require __DIR__ . '/../include/lab_requests_report.php';
