<?php
/** Reception's printable investigation invoice / receipt. */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

require_once __DIR__ . '/../include/investigation_invoice_print.php';

$invoiceId = hms_int(hms_get('invoice_id'));

hms_render_investigation_invoice(
    $con,
    $invoiceId,
    'investigation-payment.php?invoice_id=' . $invoiceId,
    hms_current_user_name($con, 'receptionist')
);
