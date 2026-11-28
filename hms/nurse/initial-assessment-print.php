<?php
/** Nurse: printable Initial Assessment and Plan of Care. */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$admissionId = hms_int(hms_get('admission_id'));
$assessment = $admissionId > 0 ? hms_assessment_by_admission($con, $admissionId) : null;
if (!$assessment) {
    hms_flash('warning', 'The doctor has not started the initial assessment for this admission yet.');
    hms_redirect('inpatient.php');
}
$ctx = hms_assessment_context($con, $assessment);
$backUrl = 'initial-assessment.php?admission_id=' . $admissionId;
include __DIR__ . '/../include/assessment_print.php';
