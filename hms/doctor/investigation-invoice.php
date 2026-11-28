<?php
/** Doctor's copy of the printable investigation invoice. */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

require_once __DIR__ . '/../include/investigation_invoice_print.php';

$invoiceId = hms_int(hms_get('invoice_id'));
$invoice = hms_fetch_one($con, 'SELECT visit_id FROM invoices WHERE id = ? LIMIT 1', 'i', array($invoiceId));
$back = $invoice && !empty($invoice['visit_id'])
    ? 'outpatient-form.php?visit_id=' . (int) $invoice['visit_id'] . '#investigations'
    : 'queue.php';

hms_render_investigation_invoice($con, $invoiceId, $back, hms_current_user_name($con, 'doctor'));
