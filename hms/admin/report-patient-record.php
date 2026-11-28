<?php
/**
 * Administration: one patient's complete record - the same sheet the doctor
 * prints, rendered with the admin menu.
 *
 * Gated on the clinical reports permission as well as the admin area, so the
 * Manager's access to patient clinical detail stays something the super admin
 * can switch off from Roles & Permissions.
 */
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/report_helpers.php';
hms_require_role('admin', 'logout.php');
hms_require_admin_access($con, 'reports.clinical');

$hmsReportRole = 'admin';
require __DIR__ . '/../include/patient_record_report.php';
