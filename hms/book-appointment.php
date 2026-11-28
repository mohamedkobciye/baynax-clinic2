<?php
/**
 * Online appointment booking has been discontinued. Visits are now
 * scheduled by reception when the patient arrives at the hospital.
 * This stub is kept (instead of deleting the file outright) so any
 * old bookmark or link does not simply 404 - it explains what to do
 * instead and sends the patient back to their dashboard.
 */
session_start();
include('include/config.php');
include('include/checklogin.php');
check_login();
hms_require_role('patient', 'logout.php');

hms_flash('info', 'Online appointment booking is no longer available. Please contact the hospital or visit reception to schedule a visit.');
hms_redirect('dashboard.php');
