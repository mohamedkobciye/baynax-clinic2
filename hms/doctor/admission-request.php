<?php
/**
 * Doctor: Admission Request.
 *
 * The request is now sent from the Patient Admission Form, which carries the
 * diagnosis, ICD codes and the rest of the paper form alongside it. This page
 * only forwards old links (consultation "Admit", bookmarks) there.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$visitId = hms_int(hms_get('visit_id'));
hms_redirect($visitId > 0 ? 'admission-form.php?visit_id=' . $visitId : 'admission-forms.php');
