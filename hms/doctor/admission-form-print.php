<?php
/** Doctor: printable Patient Admission Form. */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$visitId = hms_int(hms_get('visit_id'));
$form = $visitId > 0 ? hms_admission_form_by_visit($con, $visitId) : null;
if (!$form) {
    hms_flash('warning', 'No admission form has been started for this visit yet.');
    hms_redirect('admission-forms.php');
}
hms_admission_form_relink($con, $form);
$ctx = hms_admission_form_context($con, hms_admission_form_by_visit($con, $visitId));
$backUrl = 'admission-form.php?visit_id=' . $visitId;
include __DIR__ . '/../include/admission_form_print.php';
