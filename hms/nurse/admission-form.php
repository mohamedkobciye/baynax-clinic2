<?php
/**
 * Nurse: the Patient Admission Form for one admission.
 *
 * The nurse completes the top half of the paper - marital status, where the
 * admission came from, referred, and next of kin / address when the patient
 * record is missing them. Ward/Bed and Time/Date of Admission are the bed the
 * patient was given, so they come from the admission itself. The doctor's
 * FOR HOSPITAL USE ONLY block is shown here read-only.
 */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$nurseId = (int) $_SESSION['id'];
$admissionId = hms_int(hms_get('admission_id'));
if ($admissionId <= 0) {
    hms_redirect('inpatient.php');
}

$form = hms_admission_form_by_admission($con, $admissionId, $nurseId);
if (!$form) {
    hms_flash('danger', 'That admission has no visit to build an admission form from.');
    hms_redirect('inpatient.php');
}
$self = 'admission-form.php?admission_id=' . $admissionId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    hms_admission_form_save_nurse($con, $form, $_POST, $nurseId);
    hms_log_audit($con, 'nurse', $nurseId, 'admission_form_nurse_saved', 'inpatient_admission_forms', (int) $form['id'], 'Nurse section of admission form ' . $form['form_no'] . ' saved.');
    if (hms_post('action') === 'print') {
        hms_redirect('admission-form-print.php?admission_id=' . $admissionId . '&autoprint=1');
    }
    hms_flash('success', 'Admission form saved.');
    hms_redirect($self);
}

$ctx = hms_admission_form_context($con, hms_admission_form_by_id($con, (int) $form['id']));
$form = $ctx;
$options = hms_admission_form_options();
$patient = $ctx['patient'];
$isActive = $ctx['admission'] && in_array((string) $ctx['admission']['status'], array('Admitted', 'Transferred'), true);

function nf_radio($form, $field, $choices)
{
    $out = '';
    foreach ($choices as $i => $choice) {
        $id = $field . '_' . $i;
        $out .= '<div class="form-check form-check-inline">'
            . '<input class="form-check-input" type="radio" name="' . hms_e($field) . '" id="' . hms_e($id) . '" value="' . hms_e($choice) . '"' . ((string) $form[$field] === $choice ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . hms_e($id) . '">' . hms_e($choice) . '</label></div>';
    }
    return $out;
}

function nf_ticks($value, $choices)
{
    $out = '';
    foreach ($choices as $choice) {
        $on = (string) $value === $choice;
        $out .= '<span class="me-3' . ($on ? ' fw-semibold' : ' text-muted') . '"><i class="bi ' . ($on ? 'bi-check-square-fill' : 'bi-square') . ' me-1"></i>' . hms_e($choice) . '</span>';
    }
    return $out;
}

hms_layout_header('Admission Form', 'nurse', 'inpatient');
?>
<style>
    .af-section { border-top: 3px solid #0f8a7e; }
    .af-section h2 { font-size: 15px; text-transform: uppercase; letter-spacing: .06em; color: #053b3a; margin: 0 0 14px; }
    .af-nurse { border-top-color: #1a7f45; }
    .af-hosp { border-top-color: #b42318; }
    .af-row { display: flex; gap: 10px; padding: 7px 0; border-bottom: 1px dashed #e3e8ef; }
    .af-row:last-child { border-bottom: 0; }
    .af-row .k { width: 190px; flex-shrink: 0; color: #52606d; font-size: 13px; }
    @media (max-width: 767px) { .af-row { flex-direction: column; gap: 2px; } .af-row .k { width: auto; } }
</style>

<div class="hms-page-title">
    <div>
        <h1>Patient Admission Form</h1>
        <p class="text-muted mb-0">
            <?php echo hms_e($ctx['form_no']); ?> &middot; <?php echo hms_e($ctx['patient_name']); ?>
            <span class="ms-2"><?php echo hms_admission_form_stage_badge($ctx['stage']); ?></span>
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a class="btn btn-outline-primary" href="initial-assessment.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-clipboard2-pulse me-1"></i>Initial Assessment</a>
        <a class="btn btn-dark" target="_blank" href="admission-form-print.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-printer me-1"></i>Print Admission Form</a>
        <?php if ($isActive) { ?>
            <a class="btn btn-outline-secondary" href="admission.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-arrow-left me-1"></i>Back to Patient</a>
        <?php } else { ?>
            <a class="btn btn-outline-secondary" href="inpatient.php"><i class="bi bi-arrow-left me-1"></i>Inpatients</a>
        <?php } ?>
    </div>
</div>

<div class="hms-card af-section p-4 mb-4">
    <h2>Admission</h2>
    <div class="row g-3">
        <div class="col-md-3"><div class="text-muted small">Previously Registered</div><div><?php echo nf_ticks($ctx['previously_registered'], $options['previously_registered']); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Patient ID</div><div class="fw-semibold"><?php echo hms_e($patient['patient_number'] ?? ''); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Ward / Bed Number</div><div class="fw-semibold"><?php echo hms_admission_form_ro($ctx['ward_bed'], 'No bed yet'); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Time / Date of Admission</div><div class="fw-semibold"><?php echo hms_admission_form_ro($ctx['admitted_at'] ? date('H:i, d M Y', strtotime($ctx['admitted_at'])) : '', 'Not admitted'); ?></div></div>
    </div>
    <hr>
    <div class="row g-3">
        <div class="col-md-4"><div class="text-muted small">Patient Name</div><div class="fw-semibold"><?php echo hms_e($ctx['patient_name']); ?></div></div>
        <div class="col-md-2"><div class="text-muted small">Age / Gender</div><div class="fw-semibold"><?php echo hms_e(trim(hms_admission_form_age($patient) . ' / ' . ($patient['gender'] ?? ''), ' /')); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Department of Admission</div><div><?php echo nf_ticks($ctx['department'], $options['department']); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Consultant Doctor</div><div class="fw-semibold"><?php echo hms_admission_form_ro($ctx['consultant_doctor']); ?></div></div>
    </div>
    <div class="form-text mt-2">Ward and bed change through <strong>Transfer</strong> on the patient screen, so the form always shows where the patient really is.</div>
</div>

<form method="post">
<?php echo hms_csrf_field(); ?>
<div class="hms-card af-section af-nurse p-4 mb-4">
    <h2>Nurse Section</h2>
    <div class="row g-3">
        <div class="col-lg-6">
            <label class="form-label d-block">Marital Status</label>
            <?php echo nf_radio($ctx, 'marital_status', $options['marital_status']); ?>
        </div>
        <div class="col-lg-6">
            <label class="form-label d-block">Admission From</label>
            <?php echo nf_radio($ctx, 'admission_from', $options['admission_from']); ?>
        </div>
        <div class="col-lg-6">
            <label class="form-label d-block">Referred</label>
            <?php echo nf_radio($ctx, 'referred', $options['referred']); ?>
        </div>
        <div class="col-12">
            <label class="form-label">Address</label>
            <textarea name="address" class="form-control" rows="2"><?php echo hms_e($ctx['address']); ?></textarea>
        </div>
        <div class="col-md-7">
            <label class="form-label">Next of Kin</label>
            <input type="text" name="next_of_kin" class="form-control" maxlength="160" value="<?php echo hms_e($ctx['next_of_kin']); ?>">
        </div>
        <div class="col-md-5">
            <label class="form-label">Number</label>
            <input type="text" name="next_of_kin_phone" class="form-control" maxlength="40" value="<?php echo hms_e($ctx['next_of_kin_phone']); ?>">
        </div>
    </div>
    <div class="form-text mt-2">
        Address and next of kin come from the patient record. If the record was empty, what you enter here is saved to it too.
        <?php if ($ctx['nurse_name'] !== '') { ?>
            Last completed by <?php echo hms_e($ctx['nurse_name']); ?> on <?php echo hms_e(date('d M Y H:i', strtotime($ctx['nurse_updated_at']))); ?>.
        <?php } ?>
    </div>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-success"><i class="bi bi-save me-1"></i>Save Nurse Section</button>
        <button class="btn btn-outline-dark" name="action" value="print"><i class="bi bi-printer me-1"></i>Save &amp; Print</button>
    </div>
</div>
</form>

<div class="hms-card af-section af-hosp p-4 mb-4">
    <h2>For Hospital Use Only <small class="text-muted text-lowercase fw-normal">(doctor)</small></h2>
    <div class="af-row"><div class="k">Diagnosis on Admission</div><div><?php echo hms_admission_form_ro($ctx['diagnosis_on_admission']); ?></div></div>
    <div class="af-row"><div class="k">Provisional Diagnosis</div><div><?php echo hms_admission_form_ro(trim($ctx['provisional_diagnosis'] . ($ctx['provisional_icd'] ? '  (ICD ' . $ctx['provisional_icd'] . ')' : ''))); ?></div></div>
    <div class="af-row"><div class="k">Differential Diagnosis</div><div><?php echo hms_admission_form_ro(trim($ctx['differential_diagnosis'] . ($ctx['differential_icd'] ? '  (ICD ' . $ctx['differential_icd'] . ')' : ''))); ?></div></div>
    <div class="af-row"><div class="k">Surgery</div><div><?php echo hms_admission_form_ro(trim($ctx['surgery'] . ($ctx['surgery_icd'] ? '  (ICD ' . $ctx['surgery_icd'] . ')' : '')), 'None'); ?></div></div>
    <div class="af-row"><div class="k">Anaesthesia / Date</div><div><?php echo hms_admission_form_ro(trim($ctx['anaesthesia_type'] . ($ctx['surgery_date'] ? ' · ' . date('d M Y', strtotime($ctx['surgery_date'])) : '')), '—'); ?></div></div>
    <div class="af-row"><div class="k">Date of Discharge</div><div><?php echo hms_admission_form_ro($ctx['discharged_at'] ? date('d M Y', strtotime($ctx['discharged_at'])) : '', 'On discharge'); ?></div></div>
    <div class="af-row"><div class="k">Days Hospitalised</div><div><?php echo hms_admission_form_ro($ctx['days_hospitalised'], 'On discharge'); ?></div></div>
    <div class="af-row"><div class="k">Outcome</div><div><?php echo hms_admission_form_ro($ctx['outcome'], 'Not yet'); ?></div></div>
    <div class="af-row"><div class="k">Doctor In-charge</div><div><?php echo $ctx['signed_by_name'] !== '' ? '<i class="bi bi-patch-check-fill text-success me-1"></i>' . hms_e($ctx['signed_by_name']) : '<span class="text-muted fst-italic">Not signed yet</span>'; ?></div></div>
</div>

<?php hms_layout_footer(); ?>
