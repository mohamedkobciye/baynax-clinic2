<?php
/** Nurse: printable Patient Admission Form. */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$admissionId = hms_int(hms_get('admission_id'));
$form = $admissionId > 0 ? hms_admission_form_by_admission($con, $admissionId, (int) $_SESSION['id']) : null;
if (!$form) {
    hms_flash('warning', 'No admission form could be found for that admission.');
    hms_redirect('inpatient.php');
}
$ctx = hms_admission_form_context($con, hms_admission_form_by_id($con, (int) $form['id']));
$backUrl = 'admission-form.php?admission_id=' . $admissionId;
include __DIR__ . '/../include/admission_form_print.php';
