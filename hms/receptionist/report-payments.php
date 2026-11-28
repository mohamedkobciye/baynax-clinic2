<?php
/**
 * Retired page - reception no longer reads hospital money.
 *
 * The Billing & Finance reports left reception on 2026-09-07. Only this stub
 * remains, so an old bookmark or a typed URL lands quietly on Patient Reports
 * instead of a finance screen that would refuse it by name. The live copies of
 * these reports are the admin and cashier ones; nothing here is shared with
 * them. Safe to delete outright once no old links point here.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');
hms_redirect('reports.php');
