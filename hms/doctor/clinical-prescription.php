<?php
/**
 * Prescribing has been merged into the Consultation page, so the doctor
 * assesses, prescribes and records the clinical decision in one place instead
 * of moving between two screens. This stub is kept (instead of deleting the
 * file outright) so any old bookmark or link does not simply 404 - it sends
 * the doctor to the prescription section of the same visit's consultation.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$visitId = hms_int(hms_get('visit_id'));
if ($visitId <= 0) {
    hms_redirect('queue.php');
}

hms_redirect('consultation.php?visit_id=' . $visitId . '#prescription');
