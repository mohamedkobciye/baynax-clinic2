<?php
/**
 * Doctor: Consultation.
 *
 * Prescribing used to live on its own screen (clinical-prescription.php). It is
 * merged into this page so the doctor assesses, prescribes and records the
 * clinical decision in one place, without navigating away and losing context.
 *
 * "History / Examination" and "Working / Final Diagnosis" have been removed from
 * this form - the patient's history is already captured in far more detail on
 * the Outpatient Form, and the doctor's assessment is recorded in Treatment Plan
 * and Doctor Notes. The two database columns are deliberately left in place and
 * are never overwritten here, so anything recorded before this change is kept.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$visitId = hms_int(hms_get('visit_id'));

$visit = hms_fetch_one(
    $con,
    'SELECT
        v.id AS visit_id, v.patient_id, v.visit_number, v.visit_type, v.priority,
        v.status AS visit_status, v.chief_complaint AS visit_complaint, v.visit_date,
        v.clinical_disposition, v.disposition_notes, v.referred_department_id, v.referred_doctor_id, v.disposition_by, v.disposition_at, v.follow_up_date,
        p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender,
        p.phone, p.blood_group, p.allergies, p.medical_history
     FROM patient_visits v
     JOIN patients p ON p.id = v.patient_id
     WHERE v.id = ? AND (v.doctor_id = ? OR v.doctor_id IS NULL)
     LIMIT 1',
    'ii',
    array($visitId, $doctorId)
);

if (!$visit) {
    hms_flash('danger', 'Visit not found or not assigned to you.');
    hms_redirect('queue.php');
}

$existing = hms_fetch_one($con, 'SELECT * FROM consultations WHERE visit_id = ? ORDER BY id DESC LIMIT 1', 'i', array($visitId));

/*
 * Is this patient currently occupying a bed?
 *
 * Only an inpatient is discharged. Discharge frees the bed, records the
 * discharge diagnosis and closes the admission - none of which this screen
 * does. "Patient Out" here only closes the outpatient visit, so an admitted
 * patient must be sent to the ward's own discharge instead of being quietly
 * marked finished while still lying in a bed.
 */
$activeAdmission = hms_fetch_one(
    $con,
    'SELECT id, status FROM admissions
     WHERE visit_id = ? AND status IN ("Admitted", "Transferred")
     ORDER BY id DESC LIMIT 1',
    'i',
    array($visitId)
);

$labRows = hms_fetch_all(
    $con,
    'SELECT
        lr.*,
        lt.name AS test_name,
        lt.sample_type,
        lt.price,
        lt.normal_range,
        lt.clinical_use,
        lt.turnaround_time,
        lc.name AS category_name,
        inv.invoice_no,
        inv.status AS invoice_status,
        res.result_value,
        res.remarks,
        res.approved_at AS result_approved_at
     FROM lab_requests lr
     JOIN lab_tests lt ON lt.id = lr.test_id
     LEFT JOIN lab_categories lc ON lc.id = lt.category_id
     LEFT JOIN invoices inv ON inv.id = lr.invoice_id
     LEFT JOIN lab_results res
        ON res.lab_request_id = lr.id
        AND res.approved_at IS NOT NULL
     WHERE lr.visit_id = ?
     ORDER BY lr.requested_at DESC, lr.id DESC',
    'i',
    array($visitId)
);

/* ------------------------------------------------------------------
 * Prescription, now written on this page instead of its own screen.
 * ------------------------------------------------------------------ */
$prescription = hms_fetch_one($con, 'SELECT * FROM prescriptions WHERE visit_id = ? ORDER BY id DESC LIMIT 1', 'i', array($visitId));
$prescriptionItems = $prescription
    ? hms_fetch_all($con, 'SELECT * FROM prescription_items WHERE prescription_id = ? ORDER BY id', 'i', array((int) $prescription['id']))
    : array();
/* Once the pharmacy has priced or dispensed it, the doctor can no longer edit it. */
$prescriptionEditable = (!$prescription || $prescription['status'] === 'Pending Payment');
$medicines = hms_fetch_all($con, 'SELECT id, name, generic_name, sale_price, stock_quantity, unit FROM medicines WHERE status = "Active" ORDER BY name');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();

    $action = hms_post('action', 'save');

    /* ==============================================================
     * Prescription submit - handled first, then returns.
     * ============================================================== */
    if ($action === 'save_prescription') {
        if (!$existing) {
            hms_flash('warning', 'Save the consultation before writing the prescription.');
            hms_redirect('consultation.php?visit_id=' . $visitId . '#prescription');
        }
        if (!$prescriptionEditable) {
            hms_flash('warning', 'This prescription has already reached the pharmacy and can no longer be edited.');
            hms_redirect('consultation.php?visit_id=' . $visitId . '#prescription');
        }

        $medNames = (isset($_POST['medicine_name']) && is_array($_POST['medicine_name'])) ? $_POST['medicine_name'] : array();
        $doses = (isset($_POST['dose']) && is_array($_POST['dose'])) ? $_POST['dose'] : array();
        $routes = (isset($_POST['route']) && is_array($_POST['route'])) ? $_POST['route'] : array();
        $freqs = (isset($_POST['frequency']) && is_array($_POST['frequency'])) ? $_POST['frequency'] : array();
        $durations = (isset($_POST['duration']) && is_array($_POST['duration'])) ? $_POST['duration'] : array();
        $qtys = (isset($_POST['quantity']) && is_array($_POST['quantity'])) ? $_POST['quantity'] : array();
        $instructions = (isset($_POST['instruction']) && is_array($_POST['instruction'])) ? $_POST['instruction'] : array();

        $valid = array();
        foreach ($medNames as $k => $medicineName) {
            $medicineName = trim(strip_tags((string) $medicineName));
            if ($medicineName === '') {
                continue;
            }
            $m = hms_fetch_one($con, 'SELECT id, name FROM medicines WHERE status = "Active" AND (name = ? OR generic_name = ?) LIMIT 1', 'ss', array($medicineName, $medicineName));
            if (!$m) {
                $m = hms_fetch_one($con, 'SELECT id, name FROM medicines WHERE status = "Active" AND (name LIKE ? OR generic_name LIKE ?) ORDER BY name LIMIT 1', 'ss', array($medicineName . '%', $medicineName . '%'));
            }
            if (!$m) {
                /*
                 * Not on the price list yet - the doctor can still prescribe it by
                 * name. It is added as a new, unpriced product so the pharmacy sees
                 * it and prices it when it has to bill or dispense, instead of the
                 * line being silently dropped.
                 */
                $newId = hms_add_custom_medicine($con, $medicineName);
                $m = array('id' => $newId, 'name' => $medicineName);
            }
            $valid[] = array(
                'medicine_id' => (int) $m['id'],
                'name' => $m['name'],
                'dose' => trim(strip_tags(isset($doses[$k]) ? $doses[$k] : '')),
                'route' => trim(strip_tags(isset($routes[$k]) ? $routes[$k] : '')),
                'frequency' => trim(strip_tags(isset($freqs[$k]) ? $freqs[$k] : '')),
                'duration' => trim(strip_tags(isset($durations[$k]) ? $durations[$k] : '')),
                'qty' => max(1, (int) (isset($qtys[$k]) ? $qtys[$k] : 1)),
                'instruction' => trim(strip_tags(isset($instructions[$k]) ? $instructions[$k] : '')),
            );
        }

        if (!$valid) {
            hms_flash('danger', 'Add at least one medicine before sending the prescription.');
            hms_redirect('consultation.php?visit_id=' . $visitId . '#prescription');
        }

        /*
         * The prescription carries the consultation's own record forward. The
         * diagnosis column is kept for the pharmacy's paperwork: it uses any
         * diagnosis already on file, and otherwise the chief complaint, which is
         * what this page still captures.
         */
        $rxDiagnosis = trim((string) $existing['diagnosis']) !== ''
            ? $existing['diagnosis']
            : (string) $existing['chief_complaint'];
        $rxTreatment = (string) $existing['treatment'];
        $rxNotes = (string) $existing['notes'];
        $rxFollow = (string) $existing['follow_up_date'];

        if (!$prescription) {
            hms_execute(
                $con,
                'INSERT INTO prescriptions(visit_id, appointment_id, doctor_id, patient_user_id, diagnosis, treatment, medicines, notes, followup_date, status)
                 VALUES(?, NULL, ?, NULL, ?, ?, ?, ?, NULLIF(?, ""), "Pending Payment")',
                'iisssss',
                array($visitId, $doctorId, $rxDiagnosis, $rxTreatment, '', $rxNotes, $rxFollow)
            );
            $prescriptionId = (int) mysqli_insert_id($con);
        } else {
            $prescriptionId = (int) $prescription['id'];
            hms_execute(
                $con,
                'UPDATE prescriptions SET diagnosis = ?, treatment = ?, notes = ?, followup_date = NULLIF(?, ""), status = "Pending Payment" WHERE id = ?',
                'ssssi',
                array($rxDiagnosis, $rxTreatment, $rxNotes, $rxFollow, $prescriptionId)
            );
        }

        hms_execute($con, 'DELETE FROM prescription_items WHERE prescription_id = ?', 'i', array($prescriptionId));
        foreach ($valid as $v) {
            hms_execute(
                $con,
                'INSERT INTO prescription_items(
                    prescription_id, medicine_id, medicine_name, dose, route,
                    frequency, duration, quantity, instruction, status
                ) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, "Pending")',
                'iisssssis',
                array(
                    $prescriptionId, $v['medicine_id'], $v['name'], $v['dose'], $v['route'],
                    $v['frequency'], $v['duration'], $v['qty'], $v['instruction']
                )
            );
        }

        /*
         * The doctor prescribes; the pharmacy prices. The prescription reaches the
         * pharmacy unbilled - the pharmacist confirms what is actually dispensed,
         * builds the invoice from the price list, takes payment and prints.
         */
        hms_execute($con, 'UPDATE prescriptions SET invoice_id = NULL, status = "Pending Payment" WHERE id = ?', 'i', array($prescriptionId));
        hms_execute($con, 'UPDATE patient_visits SET status = "Awaiting Payment", doctor_id = ? WHERE id = ?', 'ii', array($doctorId, $visitId));
        /* The pharmacy is the next pair of hands - tell them it has arrived
           rather than leaving them to refresh the billing queue. */
        $rxPatient = hms_fetch_one(
            $con,
            'SELECT p.patient_number, p.first_name, p.middle_name, p.last_name
               FROM patient_visits v JOIN patients p ON p.id = v.patient_id
              WHERE v.id = ? LIMIT 1',
            'i',
            array($visitId)
        );
        hms_notify(
            $con,
            'pharmacist',
            null,
            'New prescription to bill',
            ($rxPatient
                ? trim($rxPatient['first_name'] . ' ' . $rxPatient['middle_name'] . ' ' . $rxPatient['last_name'])
                  . ' (' . $rxPatient['patient_number'] . ')'
                : 'A patient')
            . ' - ' . count($valid) . ' item(s) waiting to be priced and dispensed.'
        );
        hms_log_audit($con, 'doctor', $doctorId, 'prescription_created', 'prescriptions', $prescriptionId, 'Prescription ' . $prescriptionId . ' sent to pharmacy for pricing, billing and dispensing.');
        hms_flash('success', 'Prescription sent to the pharmacy. The pharmacy will price it, take payment and dispense.');
        hms_redirect('queue.php');
    }

    /* ==============================================================
     * Consultation submit.
     * ============================================================== */
    $complaint = hms_post('chief_complaint');
    $treatment = hms_post('treatment');
    $notes = hms_post('notes');
    $follow = hms_post('follow_up_date');
    $disposition = hms_post('clinical_disposition', 'Pending');
    $dispositionNotes = hms_post('disposition_notes');
    $referredDepartment = hms_int(hms_post('referred_department_id'));
    $referredDoctor = hms_int(hms_post('referred_doctor_id'));

    if (!$existing) {
        /* history and diagnosis are no longer entered here - stored empty. */
        hms_execute(
            $con,
            'INSERT INTO consultations(visit_id, patient_id, doctor_id, chief_complaint, history, diagnosis, treatment, notes, follow_up_date)
             VALUES(?, ?, ?, ?, "", "", ?, ?, NULLIF(?, ""))',
            'iiissss',
            array($visitId, (int) $visit['patient_id'], $doctorId, $complaint, $treatment, $notes, $follow)
        );
    } else {
        /*
         * history and diagnosis are deliberately absent from this UPDATE. The
         * fields are gone from the form, so posting them would blank whatever a
         * doctor recorded before the change - leaving the columns untouched keeps
         * that history intact.
         */
        hms_execute(
            $con,
            'UPDATE consultations
             SET chief_complaint = ?, treatment = ?, notes = ?, follow_up_date = NULLIF(?, "")
             WHERE id = ?',
            'ssssi',
            array($complaint, $treatment, $notes, $follow, (int) $existing['id'])
        );
    }

    $allowedDispositions = array('Pending', 'Patient In', 'Patient Out', 'Refer', 'Follow-up');
    /* Clinic edition: no admissions, so "Patient In" is not a decision here.
       A patient who needs a bed is referred, with the reason in the notes. */
    if (hms_is_clinic()) {
        $allowedDispositions = array('Pending', 'Patient Out', 'Refer', 'Follow-up');
    }
    if (!in_array($disposition, $allowedDispositions, true)) {
        hms_flash('danger', 'Invalid clinical decision.');
        hms_redirect('consultation.php?visit_id=' . $visitId);
    }

    if ($disposition !== 'Pending') {
        if ($disposition === 'Refer' && $referredDepartment <= 0 && $referredDoctor <= 0) {
            hms_flash('danger', 'Select the department or doctor for referral.');
            hms_redirect('consultation.php?visit_id=' . $visitId);
        }
        if ($disposition === 'Follow-up' && $follow === '') {
            hms_flash('danger', 'Select a follow-up date.');
            hms_redirect('consultation.php?visit_id=' . $visitId);
        }

        hms_execute(
            $con,
            'UPDATE patient_visits
             SET clinical_disposition = ?, disposition_notes = ?,
                 referred_department_id = ?, referred_doctor_id = ?,
                 disposition_by = ?, disposition_at = NOW(),
                 follow_up_date = NULLIF(?, "")
             WHERE id = ?',
            'ssiiisi',
            array(
                $disposition,
                $dispositionNotes,
                $referredDepartment ?: null,
                $referredDoctor ?: null,
                $doctorId,
                $follow,
                $visitId
            )
        );
    }

    /*
     * Ordering labs/imaging/functional/interventional tests and procedures
     * happens in one place only: the Investigations page (its own screen,
     * reached from here or from the Outpatient Form).
     */

    if ($disposition === 'Patient In') {
        hms_flash('success', 'Patient marked for admission. Complete the admission request to continue.');
        hms_redirect('admission-request.php?visit_id=' . $visitId);
    }

    if ($disposition === 'Refer') {
        hms_execute(
            $con,
            'UPDATE patient_visits
             SET status = "Waiting", doctor_id = ?
             WHERE id = ?',
            'ii',
            array($referredDoctor > 0 ? $referredDoctor : null, $visitId)
        );
        hms_log_audit($con, 'doctor', $doctorId, 'patient_referred', 'patient_visits', $visitId, 'Patient referred to another department/doctor.');
        hms_flash('success', 'Patient referral saved and returned to the clinical queue.');
        hms_redirect('queue.php');
    }

    if ($disposition === 'Follow-up') {
        hms_execute(
            $con,
            'UPDATE patient_visits SET status = "Completed", doctor_id = ? WHERE id = ?',
            'ii',
            array($doctorId, $visitId)
        );
        hms_log_audit($con, 'doctor', $doctorId, 'patient_followup', 'patient_visits', $visitId, 'Outpatient visit closed with follow-up date ' . $follow . '.');
        hms_flash('success', 'Visit completed. The patient returns on ' . $follow . '.');
        hms_redirect('queue.php');
    }

    if ($disposition === 'Patient Out') {
        /*
         * An admitted patient cannot be sent home from here. Closing the visit
         * would leave the admission open and the bed still marked occupied -
         * the ward's discharge is what frees the bed and records the discharge
         * diagnosis. The old admission check only looked at admission_requests
         * that were still Requested/Payment Pending/Paid, so a patient who had
         * actually been admitted slipped straight through it.
         */
        if ($activeAdmission) {
            hms_flash('warning', 'This patient is admitted and occupying a bed. An inpatient is discharged from the ward - '
                . 'that is what frees the bed and records the discharge diagnosis. Closing the visit here would leave the admission open.');
            hms_redirect('consultation.php?visit_id=' . $visitId);
        }

        $openLabs = (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests WHERE visit_id = ? AND status NOT IN ("Reviewed","Cancelled")', 'i', array($visitId));
        $openRx = (int) hms_scalar($con, 'SELECT COUNT(*) FROM prescriptions WHERE visit_id = ? AND status IN ("Pending Payment","Paid","Partially Dispensed")', 'i', array($visitId));
        $openAdmission = (int) hms_scalar($con, 'SELECT COUNT(*) FROM admission_requests WHERE visit_id = ? AND status IN ("Requested","Payment Pending","Paid")', 'i', array($visitId));
        if ($openLabs > 0 || $openRx > 0 || $openAdmission > 0) {
            hms_flash('warning', 'This visit cannot be closed while laboratory, prescription, or admission workflow is still open.');
            hms_redirect('consultation.php?visit_id=' . $visitId);
        }
        hms_execute($con, 'UPDATE patient_visits SET status = "Completed", doctor_id = ? WHERE id = ?', 'ii', array($doctorId, $visitId));
        hms_log_audit($con, 'doctor', $doctorId, 'outpatient_visit_closed', 'patient_visits', $visitId, 'Outpatient visit closed by doctor - patient went home.');
        hms_flash('success', 'Visit completed. The patient can go home.');
        hms_redirect('queue.php');
    }

    if ($action === 'complete_visit') {
        $openLabs = (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_requests WHERE visit_id = ? AND status NOT IN ("Reviewed","Cancelled")', 'i', array($visitId));
        $openRx = (int) hms_scalar($con, 'SELECT COUNT(*) FROM prescriptions WHERE visit_id = ? AND status IN ("Pending Payment","Paid","Partially Dispensed")', 'i', array($visitId));
        $openAdmission = (int) hms_scalar($con, 'SELECT COUNT(*) FROM admission_requests WHERE visit_id = ? AND status IN ("Requested","Payment Pending","Paid")', 'i', array($visitId));
        if ($openLabs > 0 || $openRx > 0 || $openAdmission > 0) {
            hms_flash('warning', 'This visit cannot be completed while laboratory, prescription, or admission workflow is still open.');
        } else {
            hms_execute($con, 'UPDATE patient_visits SET status = "Completed", doctor_id = ? WHERE id = ?', 'ii', array($doctorId, $visitId));
            hms_log_audit($con, 'doctor', $doctorId, 'visit_completed', 'patient_visits', $visitId, 'Doctor completed the outpatient visit.');
            hms_flash('success', 'Outpatient visit completed.');
            hms_redirect('queue.php');
        }
        hms_redirect('consultation.php?visit_id=' . $visitId);
    }

    if ($action === 'review_results') {
        hms_execute(
            $con,
            'UPDATE lab_requests SET status = "Reviewed", doctor_reviewed_at = NOW() WHERE visit_id = ? AND status = "Approved"',
            'i',
            array($visitId)
        );
        hms_execute($con, 'UPDATE patient_visits SET status = "With Doctor", doctor_id = ? WHERE id = ?', 'ii', array($doctorId, $visitId));
        hms_log_audit($con, 'doctor', $doctorId, 'lab_results_reviewed', 'patient_visits', $visitId, 'Doctor reviewed laboratory results.');
        hms_flash('success', 'Lab results reviewed. Continue treatment, prescribe medicine, or complete the visit.');
        hms_redirect('consultation.php?visit_id=' . $visitId);
    }

    hms_execute($con, 'UPDATE patient_visits SET status = "With Doctor", doctor_id = ? WHERE id = ? AND status <> "Results Ready"', 'ii', array($doctorId, $visitId));
    hms_log_audit($con, 'doctor', $doctorId, 'consultation_saved', 'patient_visits', $visitId, 'Consultation saved.');
    hms_flash('success', 'Consultation saved.');
    hms_redirect('consultation.php?visit_id=' . $visitId);
}

$hasApprovedResults = false;
foreach ($labRows as $row) {
    if ($row['status'] === 'Approved') {
        $hasApprovedResults = true;
        break;
    }
}

$fullName = trim($visit['first_name'] . ' ' . $visit['middle_name'] . ' ' . $visit['last_name']);
hms_layout_header('Doctor Consultation', 'doctor', 'queue');
?>
<style>
    /* Medicine picker: shows the whole price list on focus, filters as you type. */
    .med-picker { position: relative; }
    .med-menu {
        position: absolute; z-index: 1060; top: calc(100% + 2px); left: 0; right: 0;
        max-height: 320px; overflow-y: auto; background: #fff;
        border: 1px solid #cbd5e1; border-radius: 10px;
        box-shadow: 0 16px 38px rgba(5,59,58, .16);
    }
    .med-option {
        display: block; width: 100%; text-align: left; border: 0; background: none;
        padding: 8px 12px; border-bottom: 1px solid #f1f5f9; line-height: 1.25;
    }
    .med-option:last-child { border-bottom: 0; }
    .med-option:hover, .med-option.active { background: #dff5ee; }
    .med-name { display: block; font-weight: 600; color: #053b3a; }
    .med-generic { display: block; font-size: .78rem; color: #52606d; }
    .med-meta { display: block; font-size: .76rem; color: #7b8794; font-variant-numeric: tabular-nums; }
    .med-empty { padding: 12px; font-size: .85rem; color: #52606d; }
</style>
<div class="hms-page-title">
    <div>
        <h1>Doctor Consultation</h1>
        <p class="text-muted mb-0">Assess the patient, review ordered investigations, prescribe medicine, and record the clinical decision.</p>
    </div>
    <a class="btn btn-light" href="queue.php"><i class="bi bi-arrow-left me-1"></i>Back to Queue</a>
</div>

<div class="row g-3">
    <div class="col-xl-4">
        <div class="hms-card p-4 mb-3">
            <div class="d-flex justify-content-between align-items-start gap-3">
                <div>
                    <h2 class="h5 mb-1"><?php echo hms_e($fullName); ?></h2>
                    <div class="text-muted"><?php echo hms_e($visit['patient_number']); ?> · <?php echo hms_e($visit['visit_number']); ?></div>
                </div>
                <?php echo hms_status_badge($visit['visit_status']); ?>
            </div>
            <dl class="row mt-3 mb-0">
                <dt class="col-5">Age / Gender</dt><dd class="col-7"><?php echo hms_e($visit['age']); ?> / <?php echo hms_e($visit['gender']); ?></dd>
                <dt class="col-5">Visit Type</dt><dd class="col-7"><?php echo hms_e($visit['visit_type']); ?></dd>
                <dt class="col-5">Priority</dt><dd class="col-7"><?php echo hms_e($visit['priority']); ?></dd>
                <dt class="col-5">Phone</dt><dd class="col-7"><?php echo hms_e($visit['phone']); ?></dd>
                <dt class="col-5">Blood Group</dt><dd class="col-7"><?php echo hms_e($visit['blood_group'] ?: 'Not recorded'); ?></dd>
                <dt class="col-5">Allergies</dt><dd class="col-7 text-danger"><?php echo hms_e($visit['allergies'] ?: 'None recorded'); ?></dd>
            </dl>
            <hr>
            <div class="small text-muted mb-1">Reception complaint</div>
            <div><?php echo nl2br(hms_e($visit['visit_complaint'] ?: 'Not recorded')); ?></div>
            <a class="btn btn-outline-secondary w-100 mt-3" href="view-patient.php?viewid=<?php echo (int) $visit['patient_id']; ?>">
                <i class="bi bi-file-medical me-1"></i>Full Medical Record
            </a>
        </div>

        <div class="hms-card p-4">
            <h2 class="h5 mb-3">Investigations &amp; Procedures</h2>
            <?php if (!$labRows) { ?>
                <div class="text-muted">Nothing ordered for this visit yet.</div>
            <?php } ?>
            <?php foreach ($labRows as $lab) { ?>
                <div class="border rounded p-3 mb-2">
                    <div class="d-flex justify-content-between gap-2">
                        <strong><?php echo hms_e($lab['test_name']); ?></strong>
                        <?php echo hms_status_badge($lab['status']); ?>
                    </div>
                    <div class="small text-muted mt-1">
                        <?php echo hms_e($lab['category_name'] ?: 'Laboratory'); ?> · <?php echo hms_e($lab['sample_type']); ?>
                    </div>
                    <div class="small text-muted">
                        Invoice: <?php echo hms_e($lab['invoice_no'] ?: 'Not generated'); ?>
                        <?php if ($lab['invoice_status']) { ?> · <?php echo hms_e($lab['invoice_status']); ?><?php } ?>
                    </div>
                    <?php if ($lab['result_value']) { ?>
                        <div class="mt-2 small"><strong>Result:</strong> <?php echo nl2br(hms_e($lab['result_value'])); ?></div>
                        <?php if ($lab['remarks']) { ?><div class="small"><strong>Remarks:</strong> <?php echo nl2br(hms_e($lab['remarks'])); ?></div><?php } ?>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>
    </div>

    <div class="col-xl-8">
        <div class="hms-card p-4">
            <form method="post">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="save">
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label">Chief Complaint</label>
                        <textarea name="chief_complaint" class="form-control" rows="2"><?php echo hms_e($existing['chief_complaint'] ?? $visit['visit_complaint']); ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Treatment Plan</label>
                        <textarea name="treatment" class="form-control" rows="3"><?php echo hms_e($existing['treatment'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Doctor Notes</label>
                        <textarea name="notes" class="form-control" rows="2"><?php echo hms_e($existing['notes'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label">Follow-up Date</label>
                        <input type="date" name="follow_up_date" class="form-control" value="<?php echo hms_e($existing['follow_up_date'] ?? ''); ?>">
                    </div>
                </div>

                <div class="card border-0 bg-light mt-4">
                    <div class="card-body">
                        <h2 class="h5 mb-2"><i class="bi bi-clipboard2-pulse me-1"></i>Clinical Decision</h2>
                        <p class="text-muted small">The doctor decides the patient's next clinical step after assessment.</p>
                        <?php if ($activeAdmission) { ?>
                            <div class="alert alert-info d-flex align-items-start gap-2 py-2">
                                <i class="bi bi-hospital mt-1"></i>
                                <div>
                                    <strong>This patient is admitted.</strong>
                                    An inpatient is discharged from the ward, not from here &mdash; that is what frees the bed
                                    and records the discharge diagnosis. "Patient Out" only closes an outpatient visit.
                                </div>
                            </div>
                        <?php } ?>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">Decision</label>
                                <select name="clinical_disposition" id="clinicalDisposition" class="form-select">
                                    <option value="Pending" <?php echo (($visit['clinical_disposition'] ?? 'Pending') === 'Pending') ? 'selected' : ''; ?>>Select / Continue Assessment</option>
                                    <?php if (hms_inpatient_enabled()) { ?>
                                    <option value="Patient In" <?php echo (($visit['clinical_disposition'] ?? '') === 'Patient In') ? 'selected' : ''; ?>>Patient In — Admission / Continued Care</option>
                                    <?php } ?>
                                    <option value="Patient Out" <?php echo (($visit['clinical_disposition'] ?? '') === 'Patient Out') ? 'selected' : ''; ?>>Patient Out — Visit Complete, Patient Goes Home</option>
                                    <option value="Refer" <?php echo (($visit['clinical_disposition'] ?? '') === 'Refer') ? 'selected' : ''; ?>>Refer — Another Department / Doctor</option>
                                    <option value="Follow-up" <?php echo (($visit['clinical_disposition'] ?? '') === 'Follow-up') ? 'selected' : ''; ?>>Follow-up — Return on Scheduled Date</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Decision Notes</label>
                                <textarea name="disposition_notes" class="form-control" rows="2"><?php echo hms_e($visit['disposition_notes'] ?? ''); ?></textarea>
                            </div>
                            <div class="col-md-6" id="refDepartmentWrap">
                                <label class="form-label">Refer to Department</label>
                                <select name="referred_department_id" class="form-select">
                                    <option value="0">Select Department</option>
                                    <?php
                                    $refDepartments = hms_fetch_all($con, 'SELECT id, name FROM departments WHERE status="Active" ORDER BY name');
                                    foreach ($refDepartments as $d) {
                                    ?>
                                        <option value="<?php echo (int)$d['id']; ?>" <?php echo ((int)($visit['referred_department_id'] ?? 0) === (int)$d['id']) ? 'selected' : ''; ?>><?php echo hms_e($d['name']); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-6" id="refDoctorWrap">
                                <label class="form-label">Refer to Doctor</label>
                                <select name="referred_doctor_id" class="form-select">
                                    <option value="0">Select Doctor</option>
                                    <?php
                                    $refDoctors = hms_active_doctors($con);
                                    foreach ($refDoctors as $d) {
                                    ?>
                                        <option value="<?php echo (int)$d['id']; ?>" <?php echo ((int)($visit['referred_doctor_id'] ?? 0) === (int)$d['id']) ? 'selected' : ''; ?>><?php echo hms_e($d['doctorName'].' - '.$d['specilization']); ?></option>
                                    <?php } ?>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <hr class="my-4">
                <div class="card border-0 bg-light mb-4">
                    <div class="card-body d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                        <div>
                            <h2 class="h6 mb-1"><i class="bi bi-clipboard2-pulse me-1"></i>Laboratory, Imaging &amp; Procedures</h2>
                            <p class="text-muted small mb-0">Order tests, imaging, functional/interventional studies and procedures from the Investigations page - everything for this visit is ordered and billed from that one place.</p>
                        </div>
                        <a class="btn btn-outline-primary text-nowrap" href="investigations.php?visit_id=<?php echo (int) $visitId; ?>">
                            <i class="bi bi-arrow-right-circle me-1"></i>Open Investigations
                        </a>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-2 mt-4">
                    <button class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Consultation</button>
                    <?php if ($existing) { ?>
                        <button class="btn btn-outline-success" name="action" value="complete_visit" formnovalidate><i class="bi bi-check-circle me-1"></i>Complete Outpatient Visit</button>
                        <?php if (hms_inpatient_enabled()) { ?>
                        <a class="btn btn-danger" href="admission-request.php?visit_id=<?php echo (int)$visitId; ?>"><i class="bi bi-hospital me-1"></i>Request Admission</a>
                        <?php } ?>
                    <?php } ?>
                    <?php if ($hasApprovedResults) { ?>
                        <button class="btn btn-success" name="action" value="review_results"><i class="bi bi-check2-circle me-1"></i>Mark Lab Results Reviewed</button>
                    <?php } ?>
                </div>
            </form>
        </div>

        <!-- ==========================================================
             Prescription - merged in from the old separate screen.
             Its own form, so sending to the pharmacy never depends on
             the consultation form validating, and vice versa.
             ========================================================== -->
        <div class="hms-card p-4 mt-3" id="prescription">
            <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                <div>
                    <h2 class="h5 mb-1"><i class="bi bi-prescription2 me-1"></i>Prescription</h2>
                    <p class="text-muted small mb-0">Prescribe the medicine and the quantity. The pharmacy prices it from its own price list, takes the payment at its counter and dispenses.</p>
                </div>
                <?php if ($prescription) { echo hms_status_badge($prescription['status']); } ?>
            </div>

            <?php if (!$existing) { ?>
                <div class="alert alert-warning mb-0">
                    <i class="bi bi-exclamation-triangle me-1"></i>Save the consultation first, then the prescription can be written here.
                </div>
            <?php } elseif (!$prescriptionEditable) { ?>
                <div class="alert alert-info">
                    <i class="bi bi-lock me-1"></i>This prescription has reached the pharmacy and can no longer be changed.
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Medicine</th><th>Dose</th><th>Qty</th><th>Route</th><th>Frequency</th><th>Duration</th><th>Instruction</th></tr></thead>
                        <tbody>
                        <?php foreach ($prescriptionItems as $it) { ?>
                            <tr>
                                <td class="fw-semibold"><?php echo hms_e($it['medicine_name']); ?></td>
                                <td><?php echo hms_e($it['dose'] ?: '—'); ?></td>
                                <td><?php echo (int) $it['quantity']; ?></td>
                                <td><?php echo hms_e($it['route'] ?: '—'); ?></td>
                                <td><?php echo hms_e($it['frequency'] ?: '—'); ?></td>
                                <td><?php echo hms_e($it['duration'] ?: '—'); ?></td>
                                <td><?php echo hms_e($it['instruction'] ?: '—'); ?></td>
                            </tr>
                        <?php } ?>
                        <?php if (!$prescriptionItems) { ?>
                            <tr><td colspan="7" class="text-center text-muted py-3">No medicine lines recorded.</td></tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } else { ?>
                <?php if ($visit['allergies']) { ?>
                    <div class="alert alert-danger py-2">
                        <i class="bi bi-exclamation-octagon me-1"></i><strong>Allergies:</strong> <?php echo hms_e($visit['allergies']); ?>
                    </div>
                <?php } ?>
                <form method="post" id="rxForm">
                    <?php echo hms_csrf_field(); ?>
                    <input type="hidden" name="action" value="save_prescription">
                    <div id="medicineRows">
                        <?php
                        /* Always render at least one blank row to type into. */
                        $rxRows = $prescriptionItems ? $prescriptionItems : array(null);
                        foreach ($rxRows as $it) {
                        ?>
                            <div class="border rounded p-3 mb-2 medicine-row">
                                <div class="row g-2">
                                    <div class="col-md-5">
                                        <label class="form-label">Medicine</label>
                                        <div class="med-picker">
                                            <input type="text" name="medicine_name[]" class="form-control medicine-input"
                                                   value="<?php echo hms_e($it ? $it['medicine_name'] : ''); ?>"
                                                   placeholder="Click to see the price list, or type a name"
                                                   autocomplete="off" role="combobox" aria-expanded="false" aria-autocomplete="list" required>
                                            <div class="med-menu" hidden></div>
                                        </div>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Dose</label>
                                        <input name="dose[]" class="form-control" value="<?php echo hms_e($it ? $it['dose'] : ''); ?>" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label">Qty</label>
                                        <input type="number" min="1" name="quantity[]" class="form-control" value="<?php echo $it ? (int) $it['quantity'] : 1; ?>" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label">Route</label>
                                        <input name="route[]" class="form-control" value="<?php echo hms_e($it ? $it['route'] : ''); ?>" placeholder="Oral">
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Frequency</label>
                                        <input name="frequency[]" class="form-control" value="<?php echo hms_e($it ? $it['frequency'] : ''); ?>" placeholder="3 times daily">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Duration</label>
                                        <input name="duration[]" class="form-control" value="<?php echo hms_e($it ? $it['duration'] : ''); ?>" placeholder="5 days">
                                    </div>
                                    <div class="col-md-5">
                                        <label class="form-label">Instruction</label>
                                        <input name="instruction[]" class="form-control" value="<?php echo hms_e($it ? $it['instruction'] : ''); ?>" placeholder="After food">
                                    </div>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                    <button type="button" class="btn btn-outline-secondary btn-sm mb-3" id="addMedicine"><i class="bi bi-plus"></i> Add Medicine</button>
                    <div class="text-muted small mb-3">
                        <?php echo count($medicines); ?> medicine<?php echo count($medicines) === 1 ? '' : 's'; ?> on the pharmacy price list.
                        Click the medicine box to browse them all, or type a name that is not listed yet.
                    </div>
                    <div class="alert alert-info">
                        The treatment plan, notes and follow-up date recorded in the consultation above are carried onto the prescription automatically.
                    </div>
                    <button class="btn btn-success"><i class="bi bi-send me-1"></i>Send Prescription to Pharmacy</button>
                </form>
            <?php } ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const decision = document.getElementById('clinicalDisposition');
    const dept = document.getElementById('refDepartmentWrap');
    const doc = document.getElementById('refDoctorWrap');
    if (decision) {
        const toggleReferral = function () {
            const show = decision.value === 'Refer';
            if (dept) dept.style.display = show ? '' : 'none';
            if (doc) doc.style.display = show ? '' : 'none';
        };
        decision.addEventListener('change', toggleReferral);
        toggleReferral();
    }

    const box = document.getElementById('medicineRows');
    const add = document.getElementById('addMedicine');
    if (box && add) {
        add.addEventListener('click', function () {
            const first = box.querySelector('.medicine-row');
            if (!first) return;
            const clone = first.cloneNode(true);
            clone.querySelectorAll('input').forEach(function (i) {
                i.value = (i.name === 'quantity[]') ? '1' : '';
            });
            /* A cloned row must not inherit the original's open dropdown. */
            const menu = clone.querySelector('.med-menu');
            if (menu) { menu.hidden = true; menu.innerHTML = ''; }
            box.appendChild(clone);
        });
    }

    /*
     * Medicine picker.
     *
     * This was a native <datalist>, which only reveals its options once the
     * doctor has typed a character or two - so the price list was effectively
     * invisible and you had to already know the medicine's name to find it.
     * This shows the whole list the moment the box is focused, narrows it as
     * you type, and still accepts a name that is not on the list at all
     * (the pharmacy prices those when it dispenses).
     */
    const MEDICINES = <?php echo json_encode(array_map(function ($m) {
        return array(
            'name' => $m['name'],
            'generic' => (string) $m['generic_name'],
            'price' => (float) $m['sale_price'],
            'stock' => (int) $m['stock_quantity'],
            'unit' => (string) $m['unit'],
        );
    }, $medicines), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    function medMenuFor(input) {
        const wrap = input.closest('.med-picker');
        return wrap ? wrap.querySelector('.med-menu') : null;
    }

    function renderMedMenu(input) {
        const menu = medMenuFor(input);
        if (!menu) return;
        const term = input.value.trim().toLowerCase();
        const matches = MEDICINES.filter(function (m) {
            if (term === '') return true;
            return m.name.toLowerCase().indexOf(term) !== -1
                || (m.generic && m.generic.toLowerCase().indexOf(term) !== -1);
        }).slice(0, 300);

        if (!MEDICINES.length) {
            menu.innerHTML = '<div class="med-empty">No medicines on the price list yet. Type the name and the pharmacy will price it.</div>';
        } else if (!matches.length) {
            menu.innerHTML = '<div class="med-empty">Nothing on the price list matches that. You can still prescribe it by name &mdash; the pharmacy will price it.</div>';
        } else {
            menu.innerHTML = matches.map(function (m) {
                const meta = [];
                if (m.price > 0) { meta.push(m.price.toFixed(2)); }
                meta.push('stock ' + m.stock + (m.unit ? ' ' + m.unit : ''));
                const generic = m.generic ? '<span class="med-generic">' + m.generic + '</span>' : '';
                return '<button type="button" class="med-option" data-name="' + m.name.replace(/"/g, '&quot;') + '">'
                    + '<span class="med-name">' + m.name + '</span>' + generic
                    + '<span class="med-meta">' + meta.join(' &middot; ') + '</span></button>';
            }).join('');
        }
        menu.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function closeMedMenu(input) {
        const menu = medMenuFor(input);
        if (menu) { menu.hidden = true; }
        input.setAttribute('aria-expanded', 'false');
    }

    function closeAllMedMenus() {
        document.querySelectorAll('.med-menu').forEach(function (m) { m.hidden = true; });
        document.querySelectorAll('.medicine-input').forEach(function (i) { i.setAttribute('aria-expanded', 'false'); });
    }

    /* Delegated, so rows added by "Add Medicine" work without re-binding. */
    document.addEventListener('focusin', function (e) {
        if (e.target.classList && e.target.classList.contains('medicine-input')) {
            closeAllMedMenus();
            renderMedMenu(e.target);
        }
    });
    document.addEventListener('input', function (e) {
        if (e.target.classList && e.target.classList.contains('medicine-input')) {
            renderMedMenu(e.target);
        }
    });
    document.addEventListener('mousedown', function (e) {
        const option = e.target.closest ? e.target.closest('.med-option') : null;
        if (option) {
            /* mousedown, not click - the input blurs before click would fire. */
            e.preventDefault();
            const wrap = option.closest('.med-picker');
            const input = wrap.querySelector('.medicine-input');
            input.value = option.getAttribute('data-name');
            closeMedMenu(input);
            input.focus();
            return;
        }
        if (!e.target.closest || !e.target.closest('.med-picker')) {
            closeAllMedMenus();
        }
    });
    document.addEventListener('keydown', function (e) {
        if (!e.target.classList || !e.target.classList.contains('medicine-input')) return;
        const menu = medMenuFor(e.target);
        if (!menu || menu.hidden) return;
        const options = Array.prototype.slice.call(menu.querySelectorAll('.med-option'));
        if (!options.length) return;
        const current = menu.querySelector('.med-option.active');
        let index = options.indexOf(current);

        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            index = (e.key === 'ArrowDown') ? index + 1 : index - 1;
            if (index < 0) { index = options.length - 1; }
            if (index >= options.length) { index = 0; }
            options.forEach(function (o) { o.classList.remove('active'); });
            options[index].classList.add('active');
            options[index].scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Enter' && current) {
            e.preventDefault();
            e.target.value = current.getAttribute('data-name');
            closeMedMenu(e.target);
        } else if (e.key === 'Escape') {
            closeMedMenu(e.target);
        }
    });
});
</script>
<?php hms_layout_footer(); ?>
