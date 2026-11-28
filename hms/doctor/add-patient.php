<?php
/**
 * Doctor-side patient registration has been discontinued. Reception is the
 * single place a new patient gets registered, so every patient goes through
 * the same check-in/consultation-fee flow. This stub is kept (instead of
 * deleting the file outright) so any old bookmark or link does not simply
 * 404 - it explains what to do instead and sends the doctor back to the
 * patient list.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

hms_flash('info', 'Adding patients from the doctor account is no longer available. Reception registers new patients when they arrive.');
hms_redirect('manage-patient.php');
