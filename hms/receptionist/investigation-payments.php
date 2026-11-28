<?php
/**
 * Reception: every investigation and procedure invoice waiting to be settled.
 *
 * A doctor orders the work, the system raises one invoice, and it lands here.
 * Nothing reaches the laboratory or imaging worklist until the money is taken.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$filter = hms_get('status', 'pending');
if (!in_array($filter, array('pending', 'paid', 'all'), true)) {
    $filter = 'pending';
}

/*
 * Reception can raise the investigation invoice itself.
 *
 * Ordering and invoicing are two separate steps for the doctor: adding tests
 * writes lab_requests rows with no invoice, and a second click raises the
 * invoice. When that second click never happened the order existed but was
 * invisible here, because this screen lists invoices and there was none. Those
 * orders are now listed below, and reception can raise the invoice from here.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    if (hms_post('action') === 'raise_invoice') {
        $orderVisitId = hms_int(hms_post('visit_id'));
        $orderPatientId = hms_int(hms_post('patient_id'));

        $pending = hms_fetch_all(
            $con,
            'SELECT id FROM lab_requests
             WHERE visit_id = ? AND patient_id = ? AND (invoice_id IS NULL OR invoice_id = 0) AND status <> "Cancelled"',
            'ii',
            array($orderVisitId, $orderPatientId)
        );
        $ids = array();
        foreach ($pending as $row) {
            $ids[] = (int) $row['id'];
        }

        if (!$ids) {
            hms_flash('warning', 'That order has already been invoiced.');
        } else {
            $invoice = hms_create_investigation_invoice($con, $orderPatientId, $orderVisitId, $ids);
            if ($invoice) {
                hms_log_audit(
                    $con,
                    'receptionist',
                    (int) $_SESSION['id'],
                    'investigation_invoice_raised',
                    'invoices',
                    (int) $invoice['id'],
                    'Investigation invoice ' . $invoice['invoice_no'] . ' raised at reception for visit ' . $orderVisitId . '.'
                );
                hms_flash('success', 'Invoice ' . $invoice['invoice_no'] . ' raised for ' . hms_money($invoice['total']) . '. Take the payment below.');
            } else {
                hms_flash('danger', 'The invoice could not be raised - one or more items on that order still have no price. Use Set Prices to enter them.');
            }
        }
    }
    hms_redirect('investigation-payments.php');
}

/*
 * Investigations the doctor ordered but has not invoiced. Grouped per visit,
 * because that is how the invoice is raised - one invoice covering everything
 * still outstanding on the visit, exactly like the doctor's own button.
 */
$unbilledOrders = hms_fetch_all(
    $con,
    'SELECT r.visit_id, r.patient_id,
            COUNT(*) AS item_count,
            COALESCE(SUM(COALESCE(NULLIF(r.unit_price, 0), NULLIF(lv.price, 0), lt.price, 0)), 0) AS est_total,
            SUM(CASE WHEN COALESCE(NULLIF(r.unit_price, 0), NULLIF(lv.price, 0), lt.price, 0) <= 0 THEN 1 ELSE 0 END) AS unpriced_count,
            MAX(r.requested_at) AS last_requested,
            p.patient_number, p.first_name, p.middle_name, p.last_name,
            v.visit_number, doc.doctorName
     FROM lab_requests r
     JOIN lab_tests lt ON lt.id = r.test_id
     LEFT JOIN lab_test_variants lv ON lv.id = r.variant_id
     JOIN patients p ON p.id = r.patient_id
     LEFT JOIN patient_visits v ON v.id = r.visit_id
     LEFT JOIN doctors doc ON doc.id = v.doctor_id
     WHERE (r.invoice_id IS NULL OR r.invoice_id = 0) AND r.status <> "Cancelled"
     GROUP BY r.visit_id, r.patient_id, p.patient_number, p.first_name, p.middle_name, p.last_name,
              v.visit_number, doc.doctorName
     ORDER BY last_requested DESC
     LIMIT 100'
);

$where = '';
if ($filter === 'pending') {
    $where = ' AND i.status = "Pending"';
} elseif ($filter === 'paid') {
    $where = ' AND i.status = "Paid"';
}

$invoices = hms_fetch_all(
    $con,
    'SELECT i.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.phone,
            v.visit_number, doc.doctorName,
            (SELECT COUNT(*) FROM lab_requests r WHERE r.invoice_id = i.id) AS item_count,
            (SELECT COALESCE(SUM(pay.amount), 0) FROM payments pay WHERE pay.invoice_id = i.id) AS paid_amount
     FROM invoices i
     JOIN patients p ON p.id = i.patient_id
     LEFT JOIN patient_visits v ON v.id = i.visit_id
     LEFT JOIN doctors doc ON doc.id = v.doctor_id
     WHERE EXISTS (
        SELECT 1 FROM invoice_items it
        WHERE it.invoice_id = i.id
          AND it.item_type IN ("Laboratory","Imaging","Functional","Interventional","Procedure")
     )' . $where . '
     ORDER BY FIELD(i.status, "Pending", "Paid", "Cancelled"), i.invoice_date DESC
     LIMIT 300'
);

$stats = array(
    'pending' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM invoices i WHERE i.status = "Pending" AND EXISTS (SELECT 1 FROM invoice_items it WHERE it.invoice_id = i.id AND it.item_type IN ("Laboratory","Imaging","Functional","Interventional","Procedure"))'),
    'pending_value' => (float) hms_scalar($con, 'SELECT COALESCE(SUM(i.total_amount), 0) FROM invoices i WHERE i.status = "Pending" AND EXISTS (SELECT 1 FROM invoice_items it WHERE it.invoice_id = i.id AND it.item_type IN ("Laboratory","Imaging","Functional","Interventional","Procedure"))'),
    'paid_today' => (int) hms_scalar($con, 'SELECT COUNT(DISTINCT i.id) FROM invoices i JOIN payments pay ON pay.invoice_id = i.id WHERE DATE(pay.paid_at) = CURDATE() AND EXISTS (SELECT 1 FROM invoice_items it WHERE it.invoice_id = i.id AND it.item_type IN ("Laboratory","Imaging","Functional","Interventional","Procedure"))'),
    'taken_today' => (float) hms_scalar($con, 'SELECT COALESCE(SUM(pay.amount), 0) FROM payments pay JOIN invoices i ON i.id = pay.invoice_id WHERE DATE(pay.paid_at) = CURDATE() AND EXISTS (SELECT 1 FROM invoice_items it WHERE it.invoice_id = i.id AND it.item_type IN ("Laboratory","Imaging","Functional","Interventional","Procedure"))')
);

hms_layout_header('Investigation Payments', 'receptionist', 'investigation-payments');
?>
<div class="hms-page-title">
    <div>
        <h1>Investigation Payments</h1>
        <p class="text-muted mb-0">Laboratory, imaging, functional, interventional and procedure charges ordered by the doctor.</p>
    </div>
    <div class="btn-group">
        <a class="btn btn-outline-secondary<?php echo $filter === 'pending' ? ' active' : ''; ?>" href="?status=pending">Awaiting Payment</a>
        <a class="btn btn-outline-secondary<?php echo $filter === 'paid' ? ' active' : ''; ?>" href="?status=paid">Paid</a>
        <a class="btn btn-outline-secondary<?php echo $filter === 'all' ? ' active' : ''; ?>" href="?status=all">All</a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-hourglass-split"></i></span><div class="value"><?php echo (int) $stats['pending']; ?></div><div class="label">Awaiting Payment</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-cash-stack"></i></span><div class="value"><?php echo hms_e(hms_money($stats['pending_value'])); ?></div><div class="label">Outstanding Value</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-check2-circle"></i></span><div class="value"><?php echo (int) $stats['paid_today']; ?></div><div class="label">Settled Today</div></div></div>
    <div class="col-md-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi bi-wallet2"></i></span><div class="value"><?php echo hms_e(hms_money($stats['taken_today'])); ?></div><div class="label">Taken Today</div></div></div>
</div>

<?php if ($unbilledOrders) { ?>
    <div class="hms-card p-4 mb-4 border-warning">
        <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
            <div>
                <h2 class="h5 mb-1"><i class="bi bi-exclamation-triangle text-warning me-1"></i>Ordered &mdash; no invoice raised yet</h2>
                <p class="text-muted mb-0">
                    The doctor orders the work; reception sets the price. Anything the catalogue cannot price arrives
                    here with no amount on it &mdash; open <strong>Set Prices</strong>, enter what the patient pays,
                    and the invoice is raised in the same step. Nothing reaches the department until it is settled.
                </p>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Patient</th>
                        <th>Visit / Doctor</th>
                        <th>Ordered</th>
                        <th class="text-end">Items</th>
                        <th class="text-end">Estimated Total</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($unbilledOrders as $order) {
                    $orderName = trim($order['first_name'] . ' ' . $order['middle_name'] . ' ' . $order['last_name']);
                    $hasUnpriced = (int) $order['unpriced_count'] > 0;
                ?>
                    <tr>
                        <td>
                            <div><?php echo hms_e($orderName); ?></div>
                            <small class="text-muted"><?php echo hms_e($order['patient_number']); ?></small>
                        </td>
                        <td>
                            <div><?php echo hms_e($order['visit_number'] ?: 'No visit'); ?></div>
                            <small class="text-muted"><?php echo hms_e($order['doctorName'] ?: 'Not assigned'); ?></small>
                        </td>
                        <td><small class="text-muted"><?php echo hms_e(date('d M Y H:i', strtotime($order['last_requested']))); ?></small></td>
                        <td class="text-end"><?php echo (int) $order['item_count']; ?></td>
                        <td class="text-end">
                            <?php echo hms_e(hms_money($order['est_total'])); ?>
                            <?php if ($hasUnpriced) { ?>
                                <div><small class="text-danger"><?php echo (int) $order['unpriced_count']; ?> item(s) still need a price</small></div>
                            <?php } ?>
                        </td>
                        <td class="text-end">
                            <?php $priceUrl = 'investigation-price.php?visit_id=' . (int) $order['visit_id']
                                            . '&amp;patient_id=' . (int) $order['patient_id']; ?>
                            <?php if ($hasUnpriced) { ?>
                                <a class="btn btn-sm btn-warning" href="<?php echo $priceUrl; ?>">
                                    <i class="bi bi-tag me-1"></i>Set Prices
                                </a>
                            <?php } else { ?>
                                <form method="post" class="d-inline">
                                    <?php echo hms_csrf_field(); ?>
                                    <input type="hidden" name="action" value="raise_invoice">
                                    <input type="hidden" name="visit_id" value="<?php echo (int) $order['visit_id']; ?>">
                                    <input type="hidden" name="patient_id" value="<?php echo (int) $order['patient_id']; ?>">
                                    <button class="btn btn-sm btn-warning"><i class="bi bi-receipt me-1"></i>Raise Invoice</button>
                                </form>
                                <a class="btn btn-sm btn-link" href="<?php echo $priceUrl; ?>">Change prices</a>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
<?php } ?>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
        <div>
            <h2 class="h5 mb-1">Invoices</h2>
            <p class="text-muted mb-0">Take the payment, then print the receipt for the patient to carry to the department.</p>
        </div>
        <input type="search" class="form-control" style="max-width: 320px;" placeholder="Search invoices..." data-table-search="#ixInvoices">
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle" id="ixInvoices" data-sortable>
            <thead>
                <tr>
                    <th>Invoice</th>
                    <th>Patient</th>
                    <th>Visit / Doctor</th>
                    <th class="text-end">Items</th>
                    <th class="text-end">Total</th>
                    <th class="text-end">Balance</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($invoices as $invoice) {
                $patientName = trim($invoice['first_name'] . ' ' . $invoice['middle_name'] . ' ' . $invoice['last_name']);
                $balance = max(0, (float) $invoice['total_amount'] - (float) $invoice['paid_amount']);
            ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo hms_e($invoice['invoice_no']); ?></div>
                        <small class="text-muted"><?php echo hms_e(date('d M Y H:i', strtotime($invoice['invoice_date']))); ?></small>
                    </td>
                    <td>
                        <div><?php echo hms_e($patientName); ?></div>
                        <small class="text-muted"><?php echo hms_e($invoice['patient_number']); ?></small>
                    </td>
                    <td>
                        <div><?php echo hms_e($invoice['visit_number'] ?: 'No visit'); ?></div>
                        <small class="text-muted"><?php echo hms_e($invoice['doctorName'] ?: 'Not assigned'); ?></small>
                    </td>
                    <td class="text-end"><?php echo (int) $invoice['item_count']; ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($invoice['total_amount'])); ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($balance)); ?></td>
                    <td>
                        <?php if ((string) $invoice['status'] === 'Paid') { ?>
                            <span class="badge text-bg-success">Paid</span>
                        <?php } elseif ((string) $invoice['status'] === 'Cancelled') { ?>
                            <span class="badge text-bg-secondary">Cancelled</span>
                        <?php } else { ?>
                            <span class="badge text-bg-warning">Awaiting payment</span>
                        <?php } ?>
                    </td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-primary" href="investigation-payment.php?invoice_id=<?php echo (int) $invoice['id']; ?>">
                            <?php echo (string) $invoice['status'] === 'Paid' ? 'View' : 'Take Payment'; ?>
                        </a>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$invoices) { ?>
                <tr><td colspan="8" class="text-center text-muted py-4">No investigation invoices in this view.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<?php hms_layout_footer(); ?>
