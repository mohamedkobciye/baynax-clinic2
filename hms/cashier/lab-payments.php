<?php
/**
 * Retired screen - the cashier counter no longer exists.
 *
 * The hospital settled on two places where money is taken: reception handles
 * consultation, investigation and admission charges, and the pharmacy handles
 * medicine. This screen was the cashier's duplicate of that work, so it now
 * belongs to reception now, and a pharmacist landing here is sent to their
 * own counter.
 *
 * Kept as a stub so an old bookmark lands somewhere sensible instead of on a
 * second payment counter that nobody reconciles. Safe to delete.
 */
session_start();
include 'include/config.php';
hms_require_role('pharmacist', 'logout.php');
hms_redirect('../pharmacy/dashboard.php');
