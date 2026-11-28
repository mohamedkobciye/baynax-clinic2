<?php
/**
 * Kept so older links and bookmarks keep working.
 *
 * Vitals, nursing notes, medication, transfer and discharge now all live on the
 * one admission screen rather than being split across two pages that both wrote
 * observations.
 */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$admissionId = hms_int(hms_get('admission_id'));
if ($admissionId > 0) {
    hms_redirect('admission.php?admission_id=' . $admissionId . '#vitals');
}
hms_redirect('inpatient.php');
