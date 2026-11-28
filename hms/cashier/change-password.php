<?php
/**
 * Change my password - cashier desk.
 *
 * This folder is used by both the pharmacist and the cashier role, so it keeps
 * the same two-role gate as the rest of the folder rather than a single-role
 * check, and hands the renderer whichever role is actually signed in.
 */
session_start();
include 'include/config.php';
require_once __DIR__ . '/../include/change_password.php';

$cashierRole = isset($_SESSION['role']) ? (string) $_SESSION['role'] : '';
if (!in_array($cashierRole, array('pharmacist'), true)) {
    hms_redirect('logout.php');
}

hms_render_change_password($con, 'dashboard');
