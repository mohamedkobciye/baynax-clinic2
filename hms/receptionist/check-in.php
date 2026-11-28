<?php
/**
 * Reception outpatient intake.
 *
 * Captures the boxed reception block of the paper Outpatient Form (visit type,
 * department, next of kin) and the consultation fee, then raises a Pending
 * consultation invoice. The visit only reaches the doctor once that invoice is
 * settled on consultation-payment.php.
 */
session_start();
include 'include/config.php';
hms_require_role('receptionist', 'logout.php');

$staffId = (int) $_SESSION['id'];
$patientId = hms_int(hms_get('patient_id'));
if ($patientId <= 0) {
    hms_redirect('patients.php');
}

$patient = hms_fetch_one($con, 'SELECT * FROM patients WHERE id=?', 'i', array($patientId));
if (!$patient) {
    hms_flash('danger', 'Patient not found.');
    hms_redirect('patients.php');
}

/*
 * A patient may only have one visit running at a time.
 *
 * Check-in used to insert a visit unconditionally, so checking the same patient
 * in twice left two live visits on the doctor's queue - the same person showing
 * under both "Results Ready" and "Awaiting", which reads as a duplicate and
 * leaves the doctor guessing which one to work on. The earlier visit has to be
 * completed or cancelled before a new one opens.
 */
$openVisit = hms_fetch_one(
    $con,
    'SELECT id, visit_number, status, visit_date
     FROM patient_visits
     WHERE patient_id = ? AND status NOT IN ("Completed", "Cancelled")
     ORDER BY id DESC LIMIT 1',
    'i',
    array($patientId)
);

/* One shared list of doctors who are actually in service - staff members
   registered with the Doctor role appear here too (see
   hms_sync_staff_doctor in hms_helpers.php), and retired doctors drop out. */
$doctors = hms_active_doctors($con);
$departments = hms_fetch_all($con, 'SELECT id,name FROM departments WHERE status="Active" ORDER BY name');
$hasRelationship = hms_column_exists($con, 'patients', 'emergency_contact_relationship');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();

    /* Re-checked on POST, not just hidden in the form, so a stale tab cannot
       slip a second visit through. */
    if ($openVisit) {
        hms_flash('warning', 'This patient already has an open visit (' . $openVisit['visit_number']
            . ', ' . $openVisit['status'] . '). Finish or cancel that visit before checking them in again.');
        hms_redirect('check-in.php?patient_id=' . $patientId);
    }

    $visitType = hms_post('visit_type', 'Outpatient');
    if (!in_array($visitType, array('Outpatient', 'Emergency'), true)) {
        $visitType = 'Outpatient';
    }
    $priority = hms_post('priority', 'Normal');
    if (!in_array($priority, array('Normal', 'Urgent', 'Critical'), true)) {
        $priority = 'Normal';
    }
    $doctor = hms_int(hms_post('doctor_id'));
    $dept = hms_int(hms_post('department_id'));
    $complaint = hms_post('chief_complaint');

    $kinName = trim(hms_post('kin_name'));
    $kinPhone = trim(hms_post('kin_phone'));
    $kinRelation = trim(hms_post('kin_relationship'));

    $feeRaw = str_replace(',', '', trim(hms_post('consultation_fee')));
    $fee = is_numeric($feeRaw) ? round((float) $feeRaw, 2) : -1;

    $errors = array();
    if ($fee < 0) {
        $errors[] = 'Enter the consultation fee as a number (use 0 for an exempt visit).';
    }

    if ($errors) {
        hms_flash('danger', implode(' ', $errors));
    } else {
        /* Keep the patient's next-of-kin details current from this visit. */
        if ($hasRelationship) {
            hms_execute(
                $con,
                'UPDATE patients SET emergency_contact_name=?, emergency_contact_phone=?, emergency_contact_relationship=? WHERE id=?',
                'sssi',
                array($kinName, $kinPhone, $kinRelation, $patientId)
            );
        } else {
            hms_execute(
                $con,
                'UPDATE patients SET emergency_contact_name=?, emergency_contact_phone=? WHERE id=?',
                'ssi',
                array($kinName, $kinPhone, $patientId)
            );
        }

        $next = (int) hms_scalar($con, 'SELECT COUNT(*)+1 FROM patient_visits WHERE DATE(visit_date)=CURDATE()');
        $visitNo = 'V-' . date('Ymd') . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);

        hms_execute(
            $con,
            "INSERT INTO patient_visits(patient_id,visit_number,visit_type,department_id,doctor_id,priority,status,clinical_disposition,chief_complaint,created_by)
             VALUES(?,?,?,?,?,?,'Awaiting Payment','Pending',?,?)",
            'issiissi',
            array($patientId, $visitNo, $visitType, $dept ?: null, $doctor ?: null, $priority, $complaint, $staffId)
        );
        $visitId = (int) mysqli_insert_id($con);

        /*
         * Vitals taken at the desk open the visit's Outpatient Form as a draft,
         * so the doctor finds them already filled in instead of asking the
         * patient to be measured a second time. Only written when something was
         * actually recorded - an empty vitals block leaves the form uncreated,
         * exactly as before, and the doctor starts it themselves.
         */
        $vitalValues = array();
        foreach (hms_outpatient_vital_columns() as $vitalField) {
            $vitalValues[$vitalField] = trim((string) hms_post($vitalField));
        }
        if (implode('', $vitalValues) !== '') {
            $vitalColumns = array_keys($vitalValues);
            $insertColumns = array_merge(
                array('visit_id', 'patient_id', 'created_by', 'status'),
                $vitalColumns,
                array('vitals_recorded_by', 'vitals_recorded_role')
            );
            $insertValues = array_merge(
                array($visitId, $patientId, $staffId, 'Draft'),
                array_values($vitalValues),
                array($staffId, 'receptionist')
            );
            $insertTypes = 'iiis' . str_repeat('s', count($vitalColumns)) . 'is';

            $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
            $columnList = '`' . implode('`, `', $insertColumns) . '`';
            hms_execute(
                $con,
                'INSERT INTO outpatient_forms (' . $columnList . ', vitals_recorded_at) VALUES (' . $placeholders . ', NOW())',
                $insertTypes,
                $insertValues
            );
            hms_log_audit($con, 'receptionist', $staffId, 'vitals_recorded', 'patient_visits', $visitId, 'Vitals recorded at reception for visit ' . $visitNo . '.');
        }

        $invoiceId = hms_create_consultation_invoice($con, $patientId, $visitId, $fee, 'Consultation Fee - ' . $visitNo);

        hms_log_audit($con, 'receptionist', $staffId, 'patient_checkin', 'patient_visits', $patientId, 'Visit ' . $visitNo . ' created. Consultation fee ' . hms_money($fee) . '.');

        /*
         * Tell the doctor a patient has been put on their name. The visit is
         * still "Awaiting Payment" at this point and does not reach the queue
         * until the fee is settled, so the alert says so rather than promising
         * a patient the doctor cannot open yet. A second alert follows from
         * consultation-payment.php once the visit is actually released.
         *
         * Addressed to the named doctor when check-in chose one, otherwise to
         * every doctor, since anyone may pick the visit up.
         */
        $checkinName = trim($patient['first_name'] . ' ' . $patient['middle_name'] . ' ' . $patient['last_name']);
        hms_notify(
            $con,
            'doctor',
            $doctor ? (int) $doctor : null,
            'New patient assigned to you',
            $checkinName . ' (' . $patient['patient_number'] . ') - visit ' . $visitNo
                . ', ' . $priority . '. Awaiting consultation payment.'
        );

        if ($invoiceId <= 0) {
            hms_flash('warning', 'Visit ' . $visitNo . ' was created, but the consultation invoice could not be raised. Please raise it from Consultation Payments.');
            hms_redirect('consultation-payments.php');
        }

        hms_flash('success', 'Patient checked in. Visit ' . $visitNo . '. Now take the consultation fee.');
        hms_redirect('consultation-payment.php?visit_id=' . $visitId);
    }
}

$patientName = trim($patient['first_name'] . ' ' . $patient['middle_name'] . ' ' . $patient['last_name']);
hms_layout_header('Patient Check-in', 'receptionist', 'visits');
?>
<div class="hms-page-title">
    <div>
        <h1>Patient Check-in</h1>
        <p class="text-muted mb-0">Outpatient intake. The doctor is unlocked once the consultation fee is paid.</p>
    </div>
    <a class="btn btn-outline-secondary" href="patients.php"><i class="bi bi-arrow-left me-1"></i>Back to Patients</a>
</div>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="hms-card p-4">
            <h2 class="h5 mb-1"><?php echo hms_e($patientName); ?></h2>
            <div class="text-muted mb-3"><?php echo hms_e($patient['patient_number']); ?></div>
            <div><strong>Age:</strong> <?php echo hms_e($patient['age']); ?></div>
            <div><strong>Gender:</strong> <?php echo hms_e($patient['gender']); ?></div>
            <div><strong>Phone:</strong> <?php echo hms_e($patient['phone']); ?></div>
            <div><strong>Address:</strong> <?php echo hms_e($patient['address'] ?: '—'); ?></div>
            <div><strong>Allergies:</strong> <?php echo hms_e($patient['allergies'] ?: 'None recorded'); ?></div>
        </div>
    </div>

    <div class="col-lg-8">
        <?php if ($openVisit) { ?>
            <div class="hms-card p-4">
                <div class="alert alert-warning mb-3">
                    <h2 class="h6"><i class="bi bi-exclamation-triangle-fill me-1"></i>This patient already has an open visit</h2>
                    <p class="mb-2">
                        Visit <strong><?php echo hms_e($openVisit['visit_number']); ?></strong>
                        (<?php echo hms_e($openVisit['status']); ?>, opened
                        <?php echo hms_e(date('d M Y', strtotime($openVisit['visit_date']))); ?>) is still running.
                    </p>
                    <p class="mb-0">
                        Checking in again would put the same patient on the doctor's queue twice. Continue with the
                        visit already open, or have the doctor complete it first.
                    </p>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-primary" href="consultation-payment.php?visit_id=<?php echo (int) $openVisit['id']; ?>">
                        <i class="bi bi-cash-coin me-1"></i>Go to that visit's payment
                    </a>
                    <a class="btn btn-outline-secondary" href="patients.php"><i class="bi bi-people me-1"></i>Back to Patients</a>
                </div>
            </div>
        <?php } else { ?>
        <div class="hms-card p-4">
            <form method="post">
                <?php echo hms_csrf_field(); ?>

                <h2 class="h6 text-uppercase text-muted mb-3">Visit</h2>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">Visit Type</label>
                        <select name="visit_type" class="form-select">
                            <option value="Outpatient">Outpatient</option>
                            <option value="Emergency">Emergency</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Priority</label>
                        <select name="priority" class="form-select">
                            <option>Normal</option>
                            <option>Urgent</option>
                            <option>Critical</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Department</label>
                        <select name="department_id" class="form-select">
                            <option value="0">Select</option>
                            <?php foreach ($departments as $d) { ?>
                                <option value="<?php echo (int) $d['id']; ?>"><?php echo hms_e($d['name']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Doctor</label>
                        <select name="doctor_id" class="form-select">
                            <option value="0">Assign later</option>
                            <?php foreach ($doctors as $d) { ?>
                                <option value="<?php echo (int) $d['id']; ?>"><?php echo hms_e($d['doctorName'] . ' - ' . $d['specilization']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Consultation Fee <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="number" step="0.01" min="0" name="consultation_fee" class="form-control" placeholder="0.00" required>
                        </div>
                        <div class="form-text">Enter 0 for an exempt visit. An invoice is raised immediately.</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Chief Complaint</label>
                        <textarea name="chief_complaint" class="form-control" rows="3" placeholder="Reason for today's visit"></textarea>
                    </div>
                </div>

                <hr class="my-4">
                <h2 class="h6 text-uppercase text-muted mb-3">Vitals</h2>
                <p class="text-muted small mb-3">
                    Taken at the desk before the patient goes in. These appear already filled on the doctor's
                    Outpatient Form, so nobody has to measure twice. Leave blank if the doctor will take them.
                </p>
                <div class="row g-3">
                    <?php foreach (hms_outpatient_vital_fields() as $vitalField => $vital) { ?>
                        <div class="col-6 col-md-3">
                            <label class="form-label" for="<?php echo hms_e($vitalField); ?>"><?php echo hms_e($vital['label']); ?></label>
                            <input type="text" class="form-control" id="<?php echo hms_e($vitalField); ?>"
                                   name="<?php echo hms_e($vitalField); ?>"
                                   placeholder="<?php echo hms_e($vital['placeholder']); ?>">
                        </div>
                    <?php } ?>
                </div>

                <hr class="my-4">
                <h2 class="h6 text-uppercase text-muted mb-3">Next of Kin</h2>
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="form-label">Next of Kin</label>
                        <input type="text" name="kin_name" class="form-control" value="<?php echo hms_e($patient['emergency_contact_name']); ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Mobile Number</label>
                        <input type="tel" name="kin_phone" class="form-control" value="<?php echo hms_e($patient['emergency_contact_phone']); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Relationship</label>
                        <input type="text" name="kin_relationship" class="form-control" value="<?php echo hms_e($hasRelationship ? ($patient['emergency_contact_relationship'] ?? '') : ''); ?>" placeholder="e.g. Spouse">
                    </div>
                </div>

                <button class="btn btn-primary mt-4"><i class="bi bi-check2-circle me-1"></i>Check in &amp; Raise Invoice</button>
            </form>
        </div>
        <?php } ?>
    </div>
</div>
<?php hms_layout_footer(); ?>
