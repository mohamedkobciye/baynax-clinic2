<?php
/**
 * Retired screen - the cashier counter no longer exists.
 *
 * This was the cashier's copy of a billing report. The pharmacy has its own
 * full set of these under pharmacy/, scoped to medicine money, and reception
 * and the administrators cover the rest, so this copy has no distinct reader.
 *
 * Kept as a stub so an old bookmark still lands somewhere. Safe to delete.
 */
session_start();
include 'include/config.php';
hms_require_role('pharmacist', 'logout.php');
hms_redirect('../pharmacy/reports.php');
