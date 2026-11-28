<?php
/** Printable pharmacy invoice / receipt. */
session_start();
include 'include/config.php';
hms_require_role('pharmacist', 'logout.php');

require_once __DIR__ . '/../include/pharmacy_invoice_print.php';

$invoiceId = hms_int(hms_get('invoice_id'));
$rx = hms_pharmacy_invoice_prescription($con, $invoiceId);
$back = $rx ? 'bill.php?prescription_id=' . (int) $rx['id'] : 'billing.php';

hms_render_medicine_invoice($con, $invoiceId, $back, hms_current_user_name($con, 'pharmacist'));
