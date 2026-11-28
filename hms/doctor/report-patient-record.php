<?php
/**
 * Doctor: one patient's complete record. The report itself is shared with the
 * administrator and the manager - see include/patient_record_report.php.
 */
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('doctor', 'logout.php');

$hmsReportRole = 'doctor';
require __DIR__ . '/../include/patient_record_report.php';
