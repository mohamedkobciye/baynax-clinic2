<?php
/**
 * Doctor: the Patient Admission Form.
 *
 * Opened straight from the Outpatient Form when the doctor answers
 * "To Admit: Yes". The top of the paper is already known and is shown
 * read-only; the ward/bed and the nurse's details stay empty until the nurse
 * admits the patient to a bed. The doctor owns the FOR HOSPITAL USE ONLY
 * block, the obstetric data and the doctor in-charge signature, and sends the
 * admission request to billing from here.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$visitId = hms_int(hms_get('visit_id'));
if ($visitId <= 0) {
    hms_redirect('admission-forms.php');
}

$visit = hms_fetch_one(
    $con,
    'SELECT v.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.gender
     FROM patient_visits v JOIN patients p ON p.id = v.patient_id
     WHERE v.id = ? LIMIT 1',
    'i',
    array($visitId)
);
if (!$visit) {
    hms_flash('danger', 'Visit not found.');
    hms_redirect('admission-forms.php');
}
if (!hms_visit_consultation_paid($con, $visitId)) {
    hms_flash('warning', 'The consultation fee for visit ' . $visit['visit_number'] . ' has not been received yet. Reception must take payment first.');
    hms_redirect('queue.php');
}

$form = hms_admission_form_ensure($con, $visitId, $doctorId, $doctorId);
if (!$form) {
    hms_flash('danger', 'The admission form could not be opened for this visit.');
    hms_redirect('queue.php');
}
hms_admission_form_relink($con, $form);
$form = hms_admission_form_by_visit($con, $visitId);
$ctx = hms_admission_form_context($con, $form);

/*
 * Until the request is sent, the known facts follow their source: if the
 * doctor goes back and changes the unit or admitting doctor on the Outpatient
 * Form, this form follows. Once the request is out, the form is the record.
 */
if ($ctx['stage'] === 'Draft') {
    $pre = hms_admission_form_prefill($con, $visitId);
    if ($pre) {
        /* Only blanks are filled: once the doctor has chosen a value here, it stays. */
        $sync = array();
        foreach (array('previously_registered', 'department', 'consultant_doctor') as $field) {
            if (trim((string) $form[$field]) === '' && (string) $pre[$field] !== '') {
                $sync[$field] = $pre[$field];
            }
        }
        if (trim((string) $form['diagnosis_on_admission']) === '' && $pre['diagnosis_on_admission'] !== '') {
            $sync['diagnosis_on_admission'] = $pre['diagnosis_on_admission'];
        }
        hms_admission_form_update($con, (int) $form['id'], $sync);
        $form = hms_admission_form_by_visit($con, $visitId);
        $ctx = hms_admission_form_context($con, $form);
    }
}

$self = 'admission-form.php?visit_id=' . $visitId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = (string) hms_post('action');

    $data = hms_admission_form_clean(hms_admission_form_doctor_fields(), $_POST);
    hms_admission_form_update($con, (int) $form['id'], $data);

    /* The doctor may also complete or correct everything the nurse fills. */
    if (hms_post('top_section') === '1') {
        hms_admission_form_save_top($con, $form, $_POST, hms_admission_form_top_fields());
    }

    /* Ward / bed: give a cleared request a bed, or move an admitted patient. */
    $bedId = hms_int(hms_post('bed_id'));
    if ($bedId > 0) {
        $bedError = '';
        if ($ctx['stage'] === 'Awaiting Bed' && $ctx['request']) {
            $newAdmission = hms_admission_create_from_request($con, (int) $ctx['request']['id'], $bedId, $doctorId, 'doctor', $bedError);
            if ($newAdmission > 0) {
                hms_admission_form_relink($con, hms_admission_form_by_visit($con, $visitId));
                hms_flash('success', 'Patient admitted and the bed is now occupied.');
                hms_redirect($self);
            }
        } elseif ($ctx['stage'] === 'Admitted' && $ctx['admission'] && (int) $ctx['admission']['bed_id'] !== $bedId) {
            hms_inpatient_move_bed($con, (int) $ctx['admission']['id'], $bedId, trim((string) hms_post('bed_reason')) ?: 'Changed by doctor on admission form', $doctorId, $bedError);
        }
        if ($bedError !== '') {
            hms_flash('danger', $bedError);
            hms_redirect($self);
        }
    }

    /* Time / date of admission can be corrected once the patient is in a bed. */
    $admittedAt = trim((string) hms_post('admitted_at'));
    if ($ctx['admission'] && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $admittedAt) && strtotime($admittedAt) !== false) {
        $newTime = date('Y-m-d H:i:00', strtotime($admittedAt));
        if ($newTime !== date('Y-m-d H:i:00', strtotime($ctx['admission']['admitted_at']))) {
            hms_execute($con, 'UPDATE admissions SET admitted_at = ? WHERE id = ?', 'si', array($newTime, (int) $ctx['admission']['id']));
            hms_log_audit($con, 'doctor', $doctorId, 'admission_time_corrected', 'admissions', (int) $ctx['admission']['id'], 'Admission time set to ' . $newTime . '.');
        }
    }
    if ((int) $form['doctor_id'] <= 0) {
        hms_execute($con, 'UPDATE inpatient_admission_forms SET doctor_id = ? WHERE id = ?', 'ii', array($doctorId, (int) $form['id']));
    }

    if ($action === 'print') {
        hms_log_audit($con, 'doctor', $doctorId, 'admission_form_saved', 'inpatient_admission_forms', (int) $form['id'], 'Admission form ' . $form['form_no'] . ' saved for printing.');
        hms_redirect('admission-form-print.php?visit_id=' . $visitId . '&autoprint=1');
    }

    if ($action === 'sign') {
        hms_execute($con, 'UPDATE inpatient_admission_forms SET doctor_signed_by = ?, doctor_signed_at = NOW() WHERE id = ?', 'ii', array($doctorId, (int) $form['id']));
        hms_log_audit($con, 'doctor', $doctorId, 'admission_form_signed', 'inpatient_admission_forms', (int) $form['id'], 'Admission form ' . $form['form_no'] . ' signed by doctor in-charge.');
        hms_flash('success', 'Admission form saved and signed.');
        hms_redirect($self);
    }

    if ($action === 'request') {
        if ($ctx['request'] && (string) $ctx['request']['status'] !== 'Cancelled') {
            hms_flash('warning', 'An admission request has already been sent for this visit.');
            hms_redirect($self);
        }
        $diagnosis = trim((string) $data['diagnosis_on_admission']);
        $reason = trim((string) hms_post('reason'));
        $priority = (string) hms_post('priority', 'Normal');
        if (!in_array($priority, array('Normal', 'Urgent', 'Critical'), true)) {
            $priority = 'Normal';
        }
        $amount = max(0, (float) hms_post('admission_fee', '0'));
        $timing = (string) hms_post('payment_timing', 'Before Admission');
        if (!in_array($timing, hms_admission_payment_timings(), true)) {
            $timing = 'Before Admission';
        }

        if ($diagnosis === '') {
            hms_flash('danger', 'Write the Diagnosis on Admission before sending the request.');
            hms_redirect($self . '#hospital-use');
        }
        if ($reason === '') {
            hms_flash('danger', 'Write the clinical reason for admission.');
            hms_redirect($self . '#request');
        }

        $n = (int) hms_scalar($con, 'SELECT COUNT(*) + 1 FROM admission_requests WHERE DATE(requested_at) = CURDATE()');
        $requestNo = 'ADMREQ-' . date('Ymd') . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
        hms_execute(
            $con,
            'INSERT INTO admission_requests(request_no, patient_id, visit_id, doctor_id, diagnosis, reason, priority, status) VALUES(?, ?, ?, ?, ?, ?, ?, "Requested")',
            'siiisss',
            array($requestNo, (int) $visit['patient_id'], $visitId, $doctorId, $diagnosis, $reason, $priority)
        );
        $requestId = (int) mysqli_insert_id($con);

        if (hms_column_exists($con, 'admission_requests', 'payment_timing')) {
            hms_execute($con, 'UPDATE admission_requests SET payment_timing = ? WHERE id = ?', 'si', array($timing, $requestId));
        }

        /*
         * The fee is optional. With a fee paid before admission the request
         * waits at reception, as before. With no fee, or a fee to be paid at
         * discharge, the request is cleared for a bed straight away and any
         * invoice stays open until the patient goes home.
         */
        $invoice = $amount > 0 ? hms_create_admission_invoice($con, $visit['patient_id'], $visitId, 'Inpatient admission fee - ' . $requestNo, $amount) : null;
        if ($invoice) {
            hms_execute($con, 'UPDATE admission_requests SET invoice_id = ? WHERE id = ?', 'ii', array((int) $invoice['id'], $requestId));
        }
        $waitsForPayment = $invoice && $timing === 'Before Admission';
        if ($waitsForPayment) {
            hms_execute($con, 'UPDATE admission_requests SET status = "Payment Pending" WHERE id = ?', 'i', array($requestId));
        } else {
            hms_execute($con, 'UPDATE admission_requests SET status = "Paid" WHERE id = ?', 'i', array($requestId));
            hms_notify($con, 'nurse', null, 'Admission - bed needed', 'Admission ' . $requestNo . ' is cleared for a bed' . ($invoice ? ' (fee to be paid at discharge).' : '.'));
        }

        hms_execute($con, 'UPDATE inpatient_admission_forms SET admission_request_id = ?, doctor_id = ? WHERE id = ?', 'iii', array($requestId, $doctorId, (int) $form['id']));
        hms_execute($con, 'UPDATE patient_visits SET status = ?, doctor_id = ? WHERE id = ?', 'sii', array($waitsForPayment ? 'Awaiting Payment' : 'With Doctor', $doctorId, $visitId));
        if (hms_table_exists($con, 'outpatient_forms')) {
            hms_execute($con, 'UPDATE outpatient_forms SET to_admit = "Yes" WHERE visit_id = ?', 'i', array($visitId));
        }

        hms_log_audit($con, 'doctor', $doctorId, 'admission_requested', 'admission_requests', $requestId, 'Admission request ' . $requestNo . ' sent from admission form ' . $form['form_no'] . '.');
        if ($waitsForPayment) {
            hms_flash('success', 'Admission request ' . $requestNo . ' sent. Reception takes the admission fee, then the nurse assigns the ward and bed.');
        } elseif ($invoice) {
            hms_flash('success', 'Admission request ' . $requestNo . ' sent. The nurse can assign a bed now; the admission fee of ' . hms_money($amount) . ' is paid at discharge.');
        } else {
            hms_flash('success', 'Admission request ' . $requestNo . ' sent with no admission fee. The nurse can assign a bed now.');
        }
        hms_redirect($self);
    }

    hms_log_audit($con, 'doctor', $doctorId, 'admission_form_saved', 'inpatient_admission_forms', (int) $form['id'], 'Admission form ' . $form['form_no'] . ' saved.');
    hms_flash('success', 'Admission form saved.');
    hms_redirect($self);
}

$options = hms_admission_form_options();
$patient = $ctx['patient'];
$adm = $ctx['admission'];
$req = $ctx['request'];
$isFemale = isset($patient['gender']) && (string) $patient['gender'] === 'Female';
$showObstetric = $isFemale || (string) $form['department'] === 'OBGYN' || (string) $form['obs_delivery_type'] !== '' || (string) $form['obs_birth_outcome'] !== '';

function af_sel($form, $field, $option)
{
    return (string) $form[$field] === $option ? ' selected' : '';
}

function af_radio($form, $field, $choices)
{
    $out = '';
    foreach ($choices as $i => $choice) {
        $id = 'af_' . $field . '_' . $i;
        $out .= '<div class="form-check form-check-inline">'
            . '<input class="form-check-input" type="radio" name="' . hms_e($field) . '" id="' . hms_e($id) . '" value="' . hms_e($choice) . '"' . ((string) $form[$field] === $choice ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . hms_e($id) . '">' . hms_e($choice) . '</label></div>';
    }
    return $out;
}

$freeBeds = ($ctx['stage'] === 'Awaiting Bed' || $ctx['stage'] === 'Admitted') ? hms_inpatient_available_beds($con) : array();

function af_ticks($value, $choices)
{
    $out = '';
    foreach ($choices as $choice) {
        $on = (string) $value === $choice;
        $out .= '<span class="af-tick' . ($on ? ' on' : '') . '"><i class="bi ' . ($on ? 'bi-check-square-fill' : 'bi-square') . '"></i>' . hms_e($choice) . '</span>';
    }
    return $out;
}

hms_layout_header('Admission Form', 'doctor', 'admission-request');
?>
<style>
    .af-section { border-top: 3px solid #0f8a7e; }
    .af-section h2 { font-size: 15px; text-transform: uppercase; letter-spacing: .06em; color: #053b3a; margin: 0 0 14px; }
    .af-hosp { border-top-color: #b42318; }
    .af-hosp h2 { color: #7a1a12; }
    .af-strip { display: grid; grid-template-columns: repeat(4, 1fr); border: 1px solid #cfd8e3; border-radius: 8px; overflow: hidden; }
    .af-strip > div { padding: 10px 14px; border-right: 1px solid #cfd8e3; }
    .af-strip > div:last-child { border-right: 0; }
    .af-strip .k { font-size: 12px; color: #52606d; }
    .af-tick { display: inline-flex; align-items: center; gap: 5px; margin-right: 14px; white-space: nowrap; color: #7b8794; }
    .af-tick.on { color: #053b3a; font-weight: 600; }
    .af-row { display: flex; gap: 10px; padding: 7px 0; border-bottom: 1px dashed #e3e8ef; }
    .af-row:last-child { border-bottom: 0; }
    .af-row .k { width: 170px; flex-shrink: 0; color: #52606d; font-size: 13px; }
    .af-who { font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; padding: 2px 8px; border-radius: 10px; }
    .af-who.sys { background: #eef2f7; color: #52606d; }
    .af-who.nurse { background: #e7f6ec; color: #1a7f45; }
    .af-who.doc { background: #fdecea; color: #b42318; }
    @media (max-width: 767px) { .af-strip { grid-template-columns: 1fr 1fr; } .af-strip > div:nth-child(2) { border-right: 0; } .af-row { flex-direction: column; gap: 2px; } .af-row .k { width: auto; } }
</style>

<div class="hms-page-title">
    <div>
        <h1>Patient Admission Form</h1>
        <p class="text-muted mb-0">
            <?php echo hms_e($form['form_no'] ?: 'IAF-' . $form['id']); ?> &middot;
            Visit <?php echo hms_e($visit['visit_number']); ?> &middot; <?php echo hms_e($ctx['patient_name']); ?>
            <span class="ms-2"><?php echo hms_admission_form_stage_badge($ctx['stage']); ?></span>
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($ctx['admission']) { ?>
            <a class="btn btn-danger" href="initial-assessment.php?admission_id=<?php echo (int) $ctx['admission']['id']; ?>"><i class="bi bi-clipboard2-pulse me-1"></i>Initial Assessment</a>
        <?php } ?>
        <a class="btn btn-dark" target="_blank" href="admission-form-print.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-printer me-1"></i>Print Admission Form</a>
        <a class="btn btn-outline-secondary" href="outpatient-form.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-clipboard2-heart me-1"></i>Outpatient Form</a>
        <a class="btn btn-outline-secondary" href="admission-forms.php"><i class="bi bi-arrow-left me-1"></i>Admissions</a>
    </div>
</div>

<?php if (trim((string) ($patient['allergies'] ?? '')) !== '') { ?>
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-octagon-fill"></i>
        <div><strong>Known allergies:</strong> <?php echo hms_e($patient['allergies']); ?></div>
    </div>
<?php } ?>

<div class="alert alert-light border small d-flex flex-wrap gap-3 align-items-center">
    <span>Everything below is editable by you &mdash; the nurse normally completes the patient details and bed.</span>
</div>

<form method="post">
<?php echo hms_csrf_field(); ?>
<input type="hidden" name="top_section" value="1">

<!-- Header strip: the doctor can complete or correct every field -->
<div class="hms-card af-section p-4 mb-4">
    <h2>Patient</h2>
    <div class="af-strip mb-3">
        <div>
            <div class="k">Previously Registered</div>
            <div class="mt-1"><?php echo af_radio($form, 'previously_registered', $options['previously_registered']); ?></div>
        </div>
        <div>
            <div class="k">Patient ID <span class="af-who sys">System</span></div>
            <div class="fw-semibold mt-1"><?php echo hms_e($patient['patient_number'] ?? ''); ?></div>
        </div>
        <div>
            <div class="k">Ward / Bed Number</div>
            <div class="mt-1">
                <?php if ($ctx['stage'] === 'Awaiting Bed' || $ctx['stage'] === 'Admitted') { ?>
                    <select name="bed_id" class="form-select form-select-sm">
                        <option value=""><?php echo $ctx['ward_bed'] !== '' ? hms_e($ctx['ward_bed']) . ' (current)' : 'Choose a bed…'; ?></option>
                        <?php foreach ($freeBeds as $bed) { ?>
                            <option value="<?php echo (int) $bed['id']; ?>"><?php echo hms_e(($bed['ward_name'] ?: 'Ward') . ' / Room ' . $bed['room_no'] . ' / Bed ' . $bed['bed_no']); ?></option>
                        <?php } ?>
                    </select>
                    <?php if ($ctx['stage'] === 'Admitted') { ?>
                        <input type="text" name="bed_reason" class="form-control form-control-sm mt-1" maxlength="255" placeholder="Reason, if moving bed">
                    <?php } ?>
                <?php } else { ?>
                    <?php echo hms_admission_form_ro($ctx['ward_bed'], $ctx['stage'] === 'Discharged' ? '—' : 'Available once the request is cleared'); ?>
                <?php } ?>
            </div>
        </div>
        <div>
            <div class="k">Time / Date of Admission</div>
            <div class="mt-1">
                <?php if ($ctx['admission']) { ?>
                    <input type="datetime-local" name="admitted_at" class="form-control form-control-sm" value="<?php echo hms_e(date('Y-m-d\TH:i', strtotime($ctx['admitted_at']))); ?>">
                <?php } else { ?>
                    <?php echo hms_admission_form_ro('', 'Set when the bed is assigned'); ?>
                <?php } ?>
            </div>
        </div>
    </div>
    <div class="af-row"><div class="k">Patient Name</div><div><?php echo hms_admission_form_ro($ctx['patient_name']); ?> <a class="small ms-2" href="edit-patient.php?editid=<?php echo (int) $form['patient_id']; ?>">Edit patient record</a></div></div>
    <div class="af-row"><div class="k">Age / Gender</div><div><?php echo hms_admission_form_ro(trim(hms_admission_form_age($patient) . ' / ' . ($patient['gender'] ?? ''), ' /')); ?></div></div>

    <div class="row g-3 mt-1">
        <div class="col-lg-6">
            <label class="form-label d-block">Marital Status</label>
            <?php echo af_radio($form, 'marital_status', $options['marital_status']); ?>
        </div>
        <div class="col-lg-6">
            <label class="form-label d-block">Admission From</label>
            <?php echo af_radio($form, 'admission_from', $options['admission_from']); ?>
        </div>
        <div class="col-lg-6">
            <label class="form-label d-block">Referred</label>
            <?php echo af_radio($form, 'referred', $options['referred']); ?>
        </div>
        <div class="col-lg-6">
            <label class="form-label d-block">Department of Admission</label>
            <?php echo af_radio($form, 'department', $options['department']); ?>
        </div>
        <div class="col-lg-6">
            <label class="form-label">Address</label>
            <textarea name="address" class="form-control" rows="2"><?php echo hms_e($form['address']); ?></textarea>
        </div>
        <div class="col-lg-6">
            <label class="form-label">Consultant Doctor</label>
            <input type="text" name="consultant_doctor" class="form-control" maxlength="160" value="<?php echo hms_e($form['consultant_doctor']); ?>">
        </div>
        <div class="col-md-7 col-lg-4">
            <label class="form-label">Next of Kin</label>
            <input type="text" name="next_of_kin" class="form-control" maxlength="160" value="<?php echo hms_e($form['next_of_kin']); ?>">
        </div>
        <div class="col-md-5 col-lg-2">
            <label class="form-label">Number</label>
            <input type="text" name="next_of_kin_phone" class="form-control" maxlength="40" value="<?php echo hms_e($form['next_of_kin_phone']); ?>">
        </div>
    </div>
    <div class="form-text mt-2">
        Prefilled from the patient record and Outpatient Form. The nurse normally completes this part when giving the bed,
        but you can fill in or correct any field here.
        <?php if ($ctx['nurse_name'] !== '') { ?>Last completed by nurse <?php echo hms_e($ctx['nurse_name']); ?>.<?php } ?>
    </div>
</div>


<!-- For hospital use only -->
<div class="hms-card af-section af-hosp p-4 mb-4" id="hospital-use">
    <h2>For Hospital Use Only <span class="af-who doc ms-2">Doctor</span></h2>
    <div class="mb-3">
        <label class="form-label">Diagnosis on Admission <span class="text-danger">*</span></label>
        <textarea name="diagnosis_on_admission" class="form-control" rows="2" placeholder="e.g. Acute appendicitis"><?php echo hms_e($form['diagnosis_on_admission']); ?></textarea>
    </div>
    <div class="row g-3 mb-3">
        <div class="col-md-9"><label class="form-label">Provisional Diagnosis</label><input type="text" name="provisional_diagnosis" class="form-control" value="<?php echo hms_e($form['provisional_diagnosis']); ?>"></div>
        <div class="col-md-3"><label class="form-label">ICD Code</label><input type="text" name="provisional_icd" class="form-control" maxlength="40" placeholder="e.g. K35.8" value="<?php echo hms_e($form['provisional_icd']); ?>"></div>
        <div class="col-md-9"><label class="form-label">Differential Diagnosis</label><input type="text" name="differential_diagnosis" class="form-control" value="<?php echo hms_e($form['differential_diagnosis']); ?>"></div>
        <div class="col-md-3"><label class="form-label">ICD Code</label><input type="text" name="differential_icd" class="form-control" maxlength="40" value="<?php echo hms_e($form['differential_icd']); ?>"></div>
        <div class="col-md-9"><label class="form-label">Surgery (if any)</label><input type="text" name="surgery" class="form-control" placeholder="e.g. Laparoscopic appendicectomy" value="<?php echo hms_e($form['surgery']); ?>"></div>
        <div class="col-md-3"><label class="form-label">ICD Code</label><input type="text" name="surgery_icd" class="form-control" maxlength="40" value="<?php echo hms_e($form['surgery_icd']); ?>"></div>
        <div class="col-md-6"><label class="form-label">Anaesthesia Type</label><input type="text" name="anaesthesia_type" class="form-control" maxlength="80" placeholder="e.g. General / Spinal / Local" value="<?php echo hms_e($form['anaesthesia_type']); ?>"></div>
        <div class="col-md-3"><label class="form-label">Date</label><input type="date" name="surgery_date" class="form-control" value="<?php echo hms_e($form['surgery_date']); ?>"></div>
    </div>
    <div class="row g-3 mb-3">
        <div class="col-md-3">
            <label class="form-label">Date of Discharge</label>
            <div class="form-control bg-light"><?php echo $ctx['discharged_at'] ? hms_e(date('d M Y', strtotime($ctx['discharged_at']))) : '<span class="text-muted">On discharge</span>'; ?></div>
        </div>
        <div class="col-md-3">
            <label class="form-label">Days Hospitalised</label>
            <div class="form-control bg-light"><?php echo $ctx['days_hospitalised'] !== '' ? hms_e($ctx['days_hospitalised']) : '<span class="text-muted">On discharge</span>'; ?></div>
        </div>
        <div class="col-md-6">
            <label class="form-label">Outcome</label>
            <select name="outcome" class="form-select">
                <option value="">— Not yet —</option>
                <?php foreach ($options['outcome'] as $option) { ?>
                    <option value="<?php echo hms_e($option); ?>"<?php echo af_sel($form, 'outcome', $option); ?>><?php echo hms_e($option); ?></option>
                <?php } ?>
            </select>
        </div>
    </div>
    <div class="form-text">Date of discharge and days hospitalised fill themselves in when the nurse discharges the patient.</div>
</div>

<!-- Obstetric data -->
<div class="hms-card af-section af-hosp p-4 mb-4">
    <div class="d-flex justify-content-between align-items-center">
        <h2 class="mb-0">Obstetric Data <span class="af-who doc ms-2">Doctor</span></h2>
        <?php if (!$showObstetric) { ?>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#obsBody">Show</button>
        <?php } ?>
    </div>
    <div id="obsBody" class="collapse<?php echo $showObstetric ? ' show' : ''; ?>">
        <div class="row g-3 mt-1">
            <div class="col-md-3">
                <label class="form-label">Delivery</label>
                <select name="obs_delivery_type" class="form-select">
                    <option value="">—</option>
                    <?php foreach ($options['obs_delivery_type'] as $option) { ?>
                        <option value="<?php echo hms_e($option); ?>"<?php echo af_sel($form, 'obs_delivery_type', $option); ?>><?php echo hms_e($option); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Birth</label>
                <select name="obs_birth_outcome" class="form-select">
                    <option value="">—</option>
                    <?php foreach ($options['obs_birth_outcome'] as $option) { ?>
                        <option value="<?php echo hms_e($option); ?>"<?php echo af_sel($form, 'obs_birth_outcome', $option); ?>><?php echo hms_e($option); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-md-3"><label class="form-label">Date</label><input type="date" name="obs_delivery_date" class="form-control" value="<?php echo hms_e($form['obs_delivery_date']); ?>"></div>
            <div class="col-md-3">
                <label class="form-label">Baby</label>
                <select name="obs_baby_sex" class="form-select">
                    <option value="">—</option>
                    <?php foreach ($options['obs_baby_sex'] as $option) { ?>
                        <option value="<?php echo hms_e($option); ?>"<?php echo af_sel($form, 'obs_baby_sex', $option); ?>><?php echo hms_e($option); ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>
    </div>
</div>

<!-- Admission request -->
<div class="hms-card af-section p-4 mb-4" id="request">
    <h2>Admission Request</h2>
    <?php if ($req && (string) $req['status'] !== 'Cancelled') { ?>
        <div class="row g-3">
            <div class="col-md-3"><div class="text-muted small">Request</div><div class="fw-semibold"><?php echo hms_e($req['request_no']); ?></div></div>
            <div class="col-md-3"><div class="text-muted small">Priority</div><div><?php echo hms_status_badge($req['priority']); ?></div></div>
            <div class="col-md-3"><div class="text-muted small">Status</div><div><?php echo hms_status_badge($req['status']); ?></div></div>
            <div class="col-md-3"><div class="text-muted small">Admission Fee</div><div class="fw-semibold"><?php echo $req['invoice_no'] ? hms_e($req['invoice_no'] . ' · ' . hms_money($req['total_amount'])) . ' ' . hms_admission_payment_badge($con, $req) : 'No fee'; ?></div></div>
            <div class="col-12"><div class="text-muted small">Clinical Reason</div><div><?php echo nl2br(hms_e($req['reason'])); ?></div></div>
        </div>
        <div class="form-text mt-2">
            <?php if ($ctx['stage'] === 'Awaiting Payment') { ?>Waiting for reception to take the admission fee.<?php } ?>
            <?php if ($ctx['stage'] === 'Awaiting Bed') { ?>Cleared &mdash; waiting for the nurse to assign a ward and bed.<?php } ?>
            <?php if ($ctx['stage'] === 'Admitted') { ?>Admitted <?php echo hms_e($adm['admission_no']); ?>.<?php } ?>
            <?php if ($ctx['stage'] === 'Discharged') { ?>Discharged.<?php } ?>
        </div>
    <?php } else { ?>
        <div class="row g-3">
            <div class="col-md-3">
                <label class="form-label">Priority</label>
                <select name="priority" class="form-select">
                    <option>Normal</option><option>Urgent</option><option>Critical</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Admission Fee <span class="text-muted small">(optional)</span></label>
                <input type="number" step="0.01" min="0" name="admission_fee" class="form-control" placeholder="0.00">
            </div>
            <div class="col-md-6">
                <label class="form-label d-block">When is the fee paid?</label>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="payment_timing" id="payBefore" value="Before Admission" checked>
                    <label class="form-check-label" for="payBefore">Before admission</label>
                </div>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="payment_timing" id="payLater" value="At Discharge">
                    <label class="form-check-label" for="payLater">Later, at discharge</label>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label">Clinical Reason for Admission</label>
                <textarea name="reason" class="form-control" rows="2" placeholder="Why does this patient need inpatient care?"></textarea>
            </div>
        </div>
        <div class="alert alert-warning mt-3 mb-0 small">
            <strong>Before admission:</strong> reception takes the fee first, then the nurse assigns the bed.
            <strong>At discharge</strong>, or with no fee: the nurse can assign a bed straight away and the fee stays on the
            patient's account until discharge.
        </div>
    <?php } ?>
</div>

<!-- Sign-off -->
<div class="hms-card p-4 mb-4">
    <div class="row g-3 align-items-center">
        <div class="col-md-6">
            <div class="text-muted small">Doctor In-charge</div>
            <?php if ((int) $form['doctor_signed_by'] > 0) { ?>
                <div class="fw-semibold"><i class="bi bi-patch-check-fill text-success me-1"></i><?php echo hms_e($ctx['signed_by_name']); ?></div>
                <div class="small text-muted">Signed <?php echo hms_e(date('d M Y H:i', strtotime($form['doctor_signed_at']))); ?></div>
            <?php } else { ?>
                <div class="text-muted fst-italic">Not signed yet</div>
            <?php } ?>
        </div>
        <div class="col-md-6">
            <div class="text-muted small">Director</div>
            <div class="text-muted fst-italic">Signed on the printed copy</div>
        </div>
    </div>
    <hr>
    <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-outline-primary" type="submit" name="action" value="save"><i class="bi bi-save me-1"></i>Save</button>
        <button class="btn btn-outline-success" type="submit" name="action" value="sign"><i class="bi bi-pen me-1"></i>Save &amp; Sign</button>
        <button class="btn btn-outline-dark" type="submit" name="action" value="print"><i class="bi bi-printer me-1"></i>Save &amp; Print</button>
        <?php if (!$req || (string) $req['status'] === 'Cancelled') { ?>
            <button class="btn btn-danger ms-auto" type="submit" name="action" value="request"><i class="bi bi-hospital me-1"></i>Save &amp; Send Admission Request</button>
        <?php } ?>
    </div>
</div>

</form>

<?php hms_layout_footer(); ?>
