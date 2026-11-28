<?php
session_start();
include 'include/config.php';
hms_require_role('pharmacist','logout.php');
$pharmacistId=(int)$_SESSION['id'];


if($_SERVER['REQUEST_METHOD']==='POST'){
    hms_verify_csrf();
    $invoiceId=hms_int(hms_post('invoice_id'));
    $method=hms_post('payment_method','Cash');
    $ref=hms_post('reference_no');
    $notes=hms_post('notes');
    $method=hms_normalize_payment_method($method);
    $invoice=hms_fetch_one($con,'SELECT i.*,p.patient_number,p.first_name,p.middle_name,p.last_name FROM invoices i JOIN invoice_items ii ON ii.invoice_id=i.id AND ii.item_type="Medicine" JOIN patients p ON p.id=i.patient_id WHERE i.id=? AND i.status="Pending" LIMIT 1','i',array($invoiceId));
    if(!$invoice || !hms_pharmacy_mark_paid($con,$invoiceId,$pharmacistId,$method,$ref,$notes)){
        hms_flash('danger','Medicine payment could not be approved.');
        hms_redirect('medicine-payments.php');
    }
    if(!empty($invoice['visit_id'])){
        hms_execute($con,'UPDATE patient_visits SET status="Awaiting Payment" WHERE id=? AND status IN ("Awaiting Payment","With Doctor","Waiting")','i',array((int)$invoice['visit_id']));
    }
    hms_flash('success','Payment received. Prescription is now ready for dispensing.');
    hms_redirect('medicine-payments.php');
}

$pending=hms_fetch_all($con,'SELECT i.*,p.patient_number,p.first_name,p.middle_name,p.last_name,GROUP_CONCAT(ii.description ORDER BY ii.id SEPARATOR ", ") items FROM invoices i JOIN invoice_items ii ON ii.invoice_id=i.id AND ii.item_type="Medicine" JOIN patients p ON p.id=i.patient_id WHERE i.status="Pending" GROUP BY i.id ORDER BY i.invoice_date ASC');
$recent=hms_fetch_all($con,'SELECT i.*,p.patient_number,p.first_name,p.middle_name,p.last_name,GROUP_CONCAT(ii.description ORDER BY ii.id SEPARATOR ", ") items,(SELECT py.payment_method FROM payments py WHERE py.invoice_id=i.id ORDER BY py.id DESC LIMIT 1) payment_method FROM invoices i JOIN invoice_items ii ON ii.invoice_id=i.id AND ii.item_type="Medicine" JOIN patients p ON p.id=i.patient_id WHERE i.status="Paid" GROUP BY i.id ORDER BY i.invoice_date DESC LIMIT 15');

hms_layout_header('Pharmacy Billing & Payments','pharmacist','pharmacy-billing');
?>
<div class="hms-page-title"><div><h1>Pharmacy Billing & Payments</h1><p class="text-muted mb-0">Receive medicine payment at pharmacy, then release the prescription for dispensing.</p></div><div class="d-flex gap-2"><a class="btn btn-outline-primary" href="billing.php">Billing Queue</a><a class="btn btn-outline-secondary" href="prescriptions.php">Dispensing Queue</a></div></div>
<div class="row g-3 mb-4"><div class="col-md-6"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-receipt"></i></span><div class="value"><?php echo count($pending); ?></div><div class="label">Pending Pharmacy Bills</div></div></div><div class="col-md-6"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-cash-coin"></i></span><div class="value"><?php echo count($recent); ?></div><div class="label">Recent Paid Bills</div></div></div></div>
<div class="hms-card p-4 mb-4"><h2 class="h5 mb-3">Pending Medicine Bills</h2><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Invoice</th><th>Patient</th><th>Medicines</th><th>Amount</th><th class="text-end">Action</th></tr></thead><tbody>
<?php foreach($pending as $i){?><tr><td><strong><?php echo hms_e($i['invoice_no']); ?></strong></td><td><?php echo hms_e(trim($i['first_name'].' '.$i['middle_name'].' '.$i['last_name'])); ?><br><small class="text-muted"><?php echo hms_e($i['patient_number']); ?></small></td><td><?php echo hms_e($i['items']); ?></td><td><strong>$<?php echo hms_e(hms_money($i['total_amount'])); ?></strong></td><td class="text-end"><a class="btn btn-sm btn-outline-secondary" target="_blank" href="medicine-invoice.php?invoice_id=<?php echo (int)$i['id']; ?>" title="Print invoice"><i class="bi bi-printer"></i></a> <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#pay<?php echo (int)$i['id']; ?>">Receive Payment</button></td></tr><?php } ?>
<?php if(!$pending){?><tr><td colspan="5" class="text-center text-muted py-4">No medicine bills are waiting for payment.</td></tr><?php } ?></tbody></table></div></div>
<div class="hms-card p-4"><h2 class="h5 mb-3">Recently Paid Pharmacy Bills</h2><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Invoice</th><th>Patient</th><th>Items</th><th>Total</th><th>Method</th><th>Status</th><th class="text-end">Receipt</th></tr></thead><tbody>
<?php foreach($recent as $i){?><tr><td><?php echo hms_e($i['invoice_no']); ?></td><td><?php echo hms_e(trim($i['first_name'].' '.$i['middle_name'].' '.$i['last_name'])); ?></td><td><?php echo hms_e($i['items']); ?></td><td>$<?php echo hms_e(hms_money($i['total_amount'])); ?></td><td><?php echo hms_e($i['payment_method'] ?: '—'); ?></td><td><?php echo hms_status_badge($i['status']); ?></td><td class="text-end"><a class="btn btn-sm btn-outline-secondary" target="_blank" href="medicine-invoice.php?invoice_id=<?php echo (int)$i['id']; ?>"><i class="bi bi-printer"></i></a></td></tr><?php } ?><?php if(!$recent){?><tr><td colspan="7" class="text-center text-muted">No paid pharmacy bills yet.</td></tr><?php } ?></tbody></table></div></div>
<?php foreach($pending as $i){?><div class="modal fade" id="pay<?php echo (int)$i['id']; ?>" tabindex="-1"><div class="modal-dialog"><form method="post" class="modal-content"><div class="modal-header"><h5 class="modal-title">Payment <?php echo hms_e($i['invoice_no']); ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><?php echo hms_csrf_field(); ?><input type="hidden" name="invoice_id" value="<?php echo (int)$i['id']; ?>"><div class="alert alert-info">Amount due: <strong>$<?php echo hms_e(hms_money($i['total_amount'])); ?></strong></div><label class="form-label">Payment Type</label><?php hms_render_payment_method_select(); ?><?php hms_render_reference_field(); ?><label class="form-label mt-3">Notes</label><textarea name="notes" class="form-control" rows="2"></textarea></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success"><i class="bi bi-check-circle me-1"></i>Confirm Payment</button></div></form></div></div><?php } ?>
<?php hms_reference_toggle_script(); ?>
<?php hms_layout_footer(); ?>
