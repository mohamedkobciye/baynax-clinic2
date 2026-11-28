<?php
/**
 * Printable consultation-fee invoice / receipt.
 * Standalone layout — deliberately not the dashboard chrome, so it prints clean.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$visitId = hms_int(hms_get('visit_id'));
if ($visitId <= 0) {
    hms_redirect('consultation-payments.php');
}

$visit = hms_fetch_one(
    $con,
    'SELECT v.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender, p.phone, p.address,
            p.emergency_contact_name, p.emergency_contact_phone,
            d.name AS department_name, doc.doctorName
     FROM patient_visits v
     JOIN patients p ON p.id = v.patient_id
     LEFT JOIN departments d ON d.id = v.department_id
     LEFT JOIN doctors doc ON doc.id = v.doctor_id
     WHERE v.id = ?',
    'i',
    array($visitId)
);
if (!$visit) {
    hms_flash('danger', 'Visit not found.');
    hms_redirect('consultation-payments.php');
}

$invoice = hms_visit_consultation_invoice($con, $visitId);
if (!$invoice) {
    hms_flash('danger', 'This visit has no consultation invoice.');
    hms_redirect('consultation-payment.php?visit_id=' . $visitId);
}

$items = hms_fetch_all($con, 'SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id', 'i', array((int) $invoice['id']));
$payments = hms_fetch_all($con, 'SELECT * FROM payments WHERE invoice_id = ? ORDER BY id', 'i', array((int) $invoice['id']));
$paid = hms_invoice_paid_amount($con, (int) $invoice['id']);
$balance = max(0, (float) $invoice['total_amount'] - $paid);
$isPaid = (string) $invoice['status'] === 'Paid' || $balance <= 0;

$cashier = hms_current_user_name($con, 'receptionist');
$patientName = trim($visit['first_name'] . ' ' . $visit['middle_name'] . ' ' . $visit['last_name']);
$assetBase = rtrim(dirname(rtrim(hms_base_url(), '/')), '/');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Consultation Invoice <?php echo hms_e($invoice['invoice_no']); ?></title>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; color: #0b2f2d; background: #f1f5f9; margin: 0; padding: 24px; font-size: 13px; }
    .sheet { background: #fff; max-width: 760px; margin: 0 auto; padding: 34px 38px; box-shadow: 0 10px 30px rgba(0,0,0,.08); }
    .top { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; border-bottom: 2px solid #0f8a7e; padding-bottom: 16px; }
    .brand h1 { margin: 0; font-size: 21px; color: #053b3a; letter-spacing: .5px; }
    .brand .tag { color: #52606d; font-size: 12px; margin-top: 2px; }
    .brand img { height: 54px; margin-bottom: 6px; display: block; }
    .doc { text-align: right; }
    .doc h2 { margin: 0 0 6px; font-size: 16px; color: #0f8a7e; text-transform: uppercase; letter-spacing: 1px; }
    .doc div { font-size: 12px; }
    .stamp { display: inline-block; margin-top: 8px; padding: 4px 12px; border-radius: 4px; font-weight: bold; font-size: 12px; letter-spacing: 1px; }
    .stamp.paid { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
    .stamp.due { background: #fef3c7; color: #b45309; border: 1px solid #fcd34d; }
    .grid { display: flex; gap: 28px; margin: 20px 0 6px; }
    .grid > div { flex: 1; }
    .grid h3 { font-size: 11px; text-transform: uppercase; letter-spacing: 1px; color: #0f8a7e; margin: 0 0 7px; }
    .row { display: flex; margin-bottom: 3px; }
    .row span:first-child { color: #52606d; width: 108px; flex: 0 0 108px; }
    .row span:last-child { font-weight: 600; }
    table { border-collapse: collapse; width: 100%; margin-top: 18px; }
    th { background: #0f8a7e; color: #fff; text-align: left; font-size: 12px; }
    th, td { border: 1px solid #cbd5e1; padding: 8px 10px; }
    td.num, th.num { text-align: right; }
    tfoot td { font-weight: bold; background: #f8fafc; }
    tfoot tr.total td { background: #ecf8f4; font-size: 15px; }
    .pay { margin-top: 18px; font-size: 12px; }
    .pay h3 { font-size: 11px; text-transform: uppercase; letter-spacing: 1px; color: #0f8a7e; margin: 0 0 6px; }
    .sign { display: flex; gap: 40px; margin-top: 44px; }
    .sign > div { flex: 1; border-top: 1px solid #94a3b8; padding-top: 6px; font-size: 12px; color: #52606d; }
    .foot { margin-top: 26px; text-align: center; color: #7b8794; font-size: 11px; border-top: 1px dashed #cbd5e1; padding-top: 12px; }
    .actions { max-width: 760px; margin: 0 auto 16px; text-align: right; }
    .actions button, .actions a { font: inherit; padding: 8px 16px; border-radius: 6px; border: 1px solid #0f8a7e; background: #0f8a7e; color: #fff; cursor: pointer; text-decoration: none; display: inline-block; }
    .actions a { background: #fff; color: #0f8a7e; }
    @media print {
        body { background: #fff; padding: 0; font-size: 12px; }
        .sheet { box-shadow: none; max-width: none; padding: 0; }
        .actions { display: none; }
    }
</style>
</head>
<body>

<div class="actions">
    <a href="consultation-payment.php?visit_id=<?php echo (int) $visitId; ?>">Back</a>
    <button type="button" onclick="window.print()">Print</button>
</div>

<div class="sheet">
    <div class="top">
        <div class="brand">
            <img src="<?php echo hms_e($assetBase . '/assets/images/baynax-logo-full.png'); ?>" alt="<?php echo hms_e(HMS_BRAND_NAME); ?>"
                 onerror="this.style.display='none'">
            <h1><?php echo hms_e(strtoupper(HMS_BRAND_NAME)); ?></h1>
            <div class="tag"><?php echo hms_e(HMS_BRAND_SLOGAN); ?></div>
        </div>
        <div class="doc">
            <h2>Consultation Invoice</h2>
            <div><strong><?php echo hms_e($invoice['invoice_no']); ?></strong></div>
            <div><?php echo hms_e(date('d M Y H:i', strtotime($invoice['invoice_date']))); ?></div>
            <div class="stamp <?php echo $isPaid ? 'paid' : 'due'; ?>"><?php echo $isPaid ? 'PAID' : 'PAYMENT DUE'; ?></div>
        </div>
    </div>

    <div class="grid">
        <div>
            <h3>Patient</h3>
            <div class="row"><span>Name</span><span><?php echo hms_e($patientName); ?></span></div>
            <div class="row"><span>Patient ID</span><span><?php echo hms_e($visit['patient_number']); ?></span></div>
            <div class="row"><span>Age / Gender</span><span><?php echo hms_e($visit['age']); ?> / <?php echo hms_e($visit['gender']); ?></span></div>
            <div class="row"><span>Mobile</span><span><?php echo hms_e($visit['phone'] ?: '—'); ?></span></div>
            <div class="row"><span>Address</span><span><?php echo hms_e($visit['address'] ?: '—'); ?></span></div>
        </div>
        <div>
            <h3>Visit</h3>
            <div class="row"><span>Visit No.</span><span><?php echo hms_e($visit['visit_number']); ?></span></div>
            <div class="row"><span>Visit Type</span><span><?php echo hms_e($visit['visit_type']); ?></span></div>
            <div class="row"><span>Date</span><span><?php echo hms_e(date('d M Y', strtotime($visit['visit_date']))); ?></span></div>
            <div class="row"><span>Department</span><span><?php echo hms_e($visit['department_name'] ?: '—'); ?></span></div>
            <div class="row"><span>Doctor</span><span><?php echo hms_e($visit['doctorName'] ?: 'To be assigned'); ?></span></div>
        </div>
    </div>

    <table>
        <thead>
            <tr><th style="width:52px;">#</th><th>Description</th><th class="num" style="width:70px;">Qty</th><th class="num" style="width:110px;">Unit Price</th><th class="num" style="width:120px;">Amount</th></tr>
        </thead>
        <tbody>
        <?php $n = 0; foreach ($items as $item) { $n++; ?>
            <tr>
                <td><?php echo hms_e($n); ?></td>
                <td><?php echo hms_e($item['description']); ?></td>
                <td class="num"><?php echo hms_e($item['quantity']); ?></td>
                <td class="num"><?php echo hms_e(hms_money($item['unit_price'])); ?></td>
                <td class="num"><?php echo hms_e(hms_money($item['total_price'])); ?></td>
            </tr>
        <?php } ?>
        <?php if (!$items) { ?>
            <tr><td colspan="5" style="text-align:center;color:#7b8794;">No line items.</td></tr>
        <?php } ?>
        </tbody>
        <tfoot>
            <tr class="total"><td colspan="4" class="num">Total</td><td class="num"><?php echo hms_e(hms_money($invoice['total_amount'])); ?></td></tr>
            <tr><td colspan="4" class="num">Paid</td><td class="num"><?php echo hms_e(hms_money($paid)); ?></td></tr>
            <tr><td colspan="4" class="num">Balance</td><td class="num"><?php echo hms_e(hms_money($balance)); ?></td></tr>
        </tfoot>
    </table>

    <?php if ($payments) { ?>
    <div class="pay">
        <h3>Payment Received</h3>
        <?php foreach ($payments as $p) { ?>
            <div>
                <?php echo hms_e(hms_money($p['amount'])); ?>
                by <?php echo hms_e($p['payment_method']); ?>
                on <?php echo hms_e(date('d M Y H:i', strtotime($p['paid_at']))); ?>
                <?php if (trim((string) $p['receipt_no']) !== '') { ?> &middot; Receipt <strong><?php echo hms_e($p['receipt_no']); ?></strong><?php } ?>
                <?php if (trim((string) $p['reference_no']) !== '') { ?> &middot; Ref <?php echo hms_e($p['reference_no']); ?><?php } ?>
            </div>
        <?php } ?>
    </div>
    <?php } ?>

    <div class="sign">
        <div>Cashier: <?php echo hms_e($cashier); ?></div>
        <div>Patient / Attendant Signature</div>
    </div>

    <div class="foot">
        Please present this invoice to the doctor. Retain it for your records.<br>
        Generated <?php echo hms_e(date('d M Y H:i')); ?>
    </div>
</div>

</body>
</html>
