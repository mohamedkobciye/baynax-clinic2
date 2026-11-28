<?php
/**
 * Doctor: the Outpatient Form.
 *
 * A digital version of the hospital's paper Outpatient Form. One record per
 * visit. The visit is only reachable once reception has settled the consultation
 * fee, matching the "Payment Confirmed" line on the paper original.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$visitId = hms_int(hms_get('visit_id'));
if ($visitId <= 0) {
    hms_redirect('outpatient-forms.php');
}

$visit = hms_fetch_one(
    $con,
    'SELECT v.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender, p.phone, p.address,
            p.allergies, p.blood_group, p.emergency_contact_name, p.emergency_contact_phone,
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
    hms_redirect('outpatient-forms.php');
}

/* Payment gate. */
if (!hms_visit_consultation_paid($con, $visitId)) {
    hms_flash('warning', 'The consultation fee for visit ' . $visit['visit_number'] . ' has not been received yet. Reception must take payment first.');
    hms_redirect('queue.php');
}

$checkboxFields = hms_outpatient_checkbox_fields();
$textFields = hms_outpatient_text_fields();
$enums = hms_outpatient_enums();
$groups = hms_outpatient_checkbox_groups();

$form = hms_fetch_one($con, 'SELECT * FROM outpatient_forms WHERE visit_id = ? LIMIT 1', 'i', array($visitId));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $submitAction = hms_post('action') === 'complete' ? 'complete' : 'draft';

    $data = array();
    foreach ($checkboxFields as $field) {
        $data[$field] = hms_post($field) !== '' ? 1 : 0;
    }
    foreach ($textFields as $field) {
        $value = trim((string) hms_post($field));
        if (isset($enums[$field]) && !in_array($value, $enums[$field], true)) {
            $value = '';
        }
        $data[$field] = $value;
    }

    /* LMP is a real date column; an empty or malformed value stores NULL. */
    $lmp = trim((string) hms_post('obs_lmp'));
    $data['obs_lmp'] = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $lmp) && strtotime($lmp) !== false) ? $lmp : null;

    $data['status'] = $submitAction === 'complete' ? 'Completed' : 'Draft';

    /* Clinic edition: nobody is admitted, so the admission fields stay empty. */
    if (hms_is_clinic()) {
        foreach (array('to_admit', 'admit_unit', 'admitting_doctor') as $admitField) {
            if (array_key_exists($admitField, $data)) {
                $data[$admitField] = '';
            }
        }
    }

    $columns = array_keys($data);
    $values = array_values($data);
    $types = '';
    foreach ($columns as $column) {
        $types .= in_array($column, $checkboxFields, true) ? 'i' : 's';
    }

    if ($form) {
        $set = array();
        foreach ($columns as $column) {
            $set[] = '`' . $column . '` = ?';
        }
        $set[] = '`doctor_id` = ?';
        $sqlTypes = $types . 'i';
        $sqlValues = $values;
        $sqlValues[] = $doctorId;

        if ($submitAction === 'complete') {
            $set[] = '`completed_at` = NOW()';
        }

        $sqlTypes .= 'i';
        $sqlValues[] = (int) $form['id'];
        hms_execute($con, 'UPDATE outpatient_forms SET ' . implode(', ', $set) . ' WHERE id = ?', $sqlTypes, $sqlValues);
        $formId = (int) $form['id'];
    } else {
        $columns[] = 'visit_id';
        $values[] = $visitId;
        $types .= 'i';
        $columns[] = 'patient_id';
        $values[] = (int) $visit['patient_id'];
        $types .= 'i';
        $columns[] = 'doctor_id';
        $values[] = $doctorId;
        $types .= 'i';
        $columns[] = 'created_by';
        $values[] = $doctorId;
        $types .= 'i';

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $columnList = '`' . implode('`, `', $columns) . '`';
        hms_execute($con, 'INSERT INTO outpatient_forms (' . $columnList . ') VALUES (' . $placeholders . ')', $types, $values);
        $formId = (int) mysqli_insert_id($con);

        if ($submitAction === 'complete' && $formId > 0) {
            hms_execute($con, 'UPDATE outpatient_forms SET completed_at = NOW() WHERE id = ?', 'i', array($formId));
        }
    }

    hms_log_audit($con, 'doctor', $doctorId, 'outpatient_form_saved', 'outpatient_forms', $formId, 'Outpatient form ' . strtolower($data['status']) . ' for visit ' . $visit['visit_number'] . '.');

    /* Move the visit along when the doctor marks the form complete, then
       send the doctor straight to Investigations - the natural next step. */
    /* "To Admit: Yes" opens the Patient Admission Form - the start of the
       inpatient journey - with everything this form already knows in it. */
    if (hms_inpatient_enabled() && $data['to_admit'] === 'Yes') {
        if ($submitAction === 'complete') {
            hms_execute($con, 'UPDATE patient_visits SET status = "With Doctor" WHERE id = ? AND status = "Waiting"', 'i', array($visitId));
        }
        hms_admission_form_ensure($con, $visitId, $doctorId, $doctorId);
        hms_flash('success', 'Outpatient form saved. Complete the admission form and send the admission request.');
        hms_redirect('admission-form.php?visit_id=' . $visitId);
    }

    if ($submitAction === 'complete') {
        hms_execute($con, 'UPDATE patient_visits SET status = "With Doctor" WHERE id = ? AND status = "Waiting"', 'i', array($visitId));
        hms_flash('success', 'Outpatient form completed for visit ' . $visit['visit_number'] . '.');
        hms_redirect('investigations.php?visit_id=' . $visitId);
    }
    hms_flash('success', 'Draft saved.');
    hms_redirect('outpatient-form.php?visit_id=' . $visitId);
}

/** Current value of a field, falling back to a default for a brand-new form. */
function op_val($form, $field, $default = '')
{
    if (!$form || !array_key_exists($field, $form) || $form[$field] === null) {
        return $default;
    }
    return (string) $form[$field];
}

function op_checked($form, $field)
{
    return ($form && !empty($form[$field])) ? ' checked' : '';
}

function op_selected($form, $field, $option)
{
    return op_val($form, $field) === $option ? ' selected' : '';
}

/*
 * Where the vitals on screen came from.
 *
 * Reception records them at check-in, which opens this form as a draft with the
 * readings already in it. Saying so - and naming who took them and when - is
 * what lets the doctor treat them as someone else's measurement to verify
 * rather than as something they typed and forgot.
 */
$vitalsFromReception = false;
$vitalsRecordedBy = '';
$vitalsRecordedAt = '';
if ($form && !empty($form['vitals_recorded_at'])) {
    $vitalsFromReception = true;
    if (!empty($form['vitals_recorded_by'])) {
        $recorder = hms_fetch_one(
            $con,
            'SELECT first_name, last_name FROM staff WHERE id = ? LIMIT 1',
            'i',
            array((int) $form['vitals_recorded_by'])
        );
        if ($recorder) {
            $vitalsRecordedBy = trim($recorder['first_name'] . ' ' . $recorder['last_name']);
        }
    }
    $stamp = strtotime((string) $form['vitals_recorded_at']);
    if ($stamp) {
        $vitalsRecordedAt = date('d M, H:i', $stamp);
    }
}

$patientName = trim($visit['first_name'] . ' ' . $visit['middle_name'] . ' ' . $visit['last_name']);
$defaultConsultant = op_val($form, 'consultant_doctor', (string) $visit['doctorName']);
$defaultAdmitting = op_val($form, 'admitting_doctor', (string) $visit['doctorName']);
$isCompleted = op_val($form, 'status') === 'Completed';

hms_layout_header('Outpatient Form', 'doctor', 'outpatient');
?>
<style>
    .op-section { border-top: 3px solid #0f8a7e; }
    .op-section h2 { font-size: 15px; text-transform: uppercase; letter-spacing: .06em; color: #053b3a; margin: 0 0 14px; }
    .op-check { display: inline-flex; align-items: center; gap: 6px; margin: 0 16px 8px 0; white-space: nowrap; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Outpatient Form</h1>
        <p class="text-muted mb-0">
            Visit <?php echo hms_e($visit['visit_number']); ?> &mdash; <?php echo hms_e($patientName); ?>
            <span class="badge text-bg-success ms-2">Consultation Paid</span>
            <?php if ($isCompleted) { ?><span class="badge text-bg-primary ms-1">Completed</span><?php } ?>
        </p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-success" href="investigations.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-clipboard2-pulse me-1"></i>Investigations</a>
        <?php if (hms_inpatient_enabled() && op_val($form, 'to_admit') === 'Yes') { ?>
            <a class="btn btn-danger" href="admission-form.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-file-earmark-medical me-1"></i>Admission Form</a>
        <?php } ?>
        <?php if ($form) { ?>
            <a class="btn btn-outline-secondary" target="_blank" href="outpatient-form-print.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-printer me-1"></i>Print</a>
        <?php } ?>
        <a class="btn btn-outline-secondary" href="queue.php"><i class="bi bi-arrow-left me-1"></i>Queue</a>
    </div>
</div>

<div class="hms-card p-4 mb-4">
    <div class="row g-3">
        <div class="col-md-3"><div class="text-muted small">Patient</div><div class="fw-semibold"><?php echo hms_e($patientName); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Patient ID</div><div class="fw-semibold"><?php echo hms_e($visit['patient_number']); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Age / Gender</div><div class="fw-semibold"><?php echo hms_e($visit['age']); ?> / <?php echo hms_e($visit['gender']); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Known Allergies</div><div class="fw-semibold text-danger"><?php echo hms_e($visit['allergies'] ?: 'None recorded'); ?></div></div>
    </div>
    <?php if (trim((string) $visit['chief_complaint']) !== '') { ?>
        <hr>
        <div class="text-muted small">Reception noted</div>
        <div><?php echo hms_e($visit['chief_complaint']); ?></div>
    <?php } ?>
</div>

<form method="post">
<?php echo hms_csrf_field(); ?>

<!-- Header -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Consultation</h2>
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label">Consultant Doctor</label>
            <input type="text" name="consultant_doctor" class="form-control" value="<?php echo hms_e($defaultConsultant); ?>">
        </div>
        <div class="col-md-6">
            <label class="form-label">Department</label>
            <select name="department_unit" class="form-select">
                <option value="">Select</option>
                <?php foreach (array('Surgical', 'Medical', 'OBGYN') as $unit) { ?>
                    <option value="<?php echo hms_e($unit); ?>"<?php echo op_selected($form, 'department_unit', $unit); ?>><?php echo hms_e($unit); ?></option>
                <?php } ?>
            </select>
        </div>
    </div>
</div>

<!-- Vitals -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Vitals</h2>
    <?php if ($vitalsFromReception) { ?>
        <div class="alert alert-info d-flex align-items-start gap-2 py-2">
            <i class="bi bi-clipboard2-check mt-1"></i>
            <div>
                <strong>Recorded at reception<?php
                    echo $vitalsRecordedBy !== '' ? ' by ' . hms_e($vitalsRecordedBy) : '';
                    echo $vitalsRecordedAt !== '' ? ' at ' . hms_e($vitalsRecordedAt) : '';
                ?>.</strong>
                Check them against the patient and correct anything that has changed &mdash; what you save here is what the record keeps.
            </div>
        </div>
    <?php } ?>
    <div class="row g-3">
        <?php foreach (hms_outpatient_vital_fields() as $field => $vital) { ?>
            <div class="col-6 col-md-2">
                <label class="form-label"><?php echo hms_e($vital['label']); ?></label>
                <input type="text" name="<?php echo hms_e($field); ?>" class="form-control" placeholder="<?php echo hms_e($vital['placeholder']); ?>" value="<?php echo hms_e(op_val($form, $field)); ?>">
            </div>
        <?php } ?>
    </div>
</div>

<!-- Complaints + history -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Presenting Complaints &amp; History</h2>
    <div class="mb-3">
        <label class="form-label">Presenting Complaints</label>
        <textarea name="presenting_complaints" class="form-control" rows="3" placeholder="e.g. Fever and cough for 3 days, worsening at night. Write what the patient tells you, in their own words if needed."><?php echo hms_e(op_val($form, 'presenting_complaints')); ?></textarea>
    </div>

    <label class="form-label">Medical History</label>
    <div class="mb-2">
        <?php foreach ($groups['medical_history']['fields'] as $field => $label) { ?>
            <label class="op-check">
                <input type="checkbox" class="form-check-input" name="<?php echo hms_e($field); ?>" value="1"<?php echo op_checked($form, $field); ?>>
                <?php echo hms_e($label); ?>
            </label>
        <?php } ?>
    </div>
    <div class="mb-3">
        <label class="form-label">Details</label>
        <textarea name="mh_details" class="form-control" rows="2" placeholder="e.g. Diabetes for 5 years, on Metformin; hypertension controlled with medication. Write 'None known' if nothing to add."><?php echo hms_e(op_val($form, 'mh_details')); ?></textarea>
    </div>
    <div>
        <label class="form-label">Surgical History</label>
        <textarea name="surgical_history" class="form-control" rows="2" placeholder="e.g. Appendectomy 2019, Caesarean section 2021 - or 'None known'"><?php echo hms_e(op_val($form, 'surgical_history')); ?></textarea>
    </div>
</div>

<!-- Obstetric -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Obstetric &amp; Gynaecological</h2>
    <div class="row g-3 mb-3">
        <div class="col-4 col-md-1"><label class="form-label" title="Gravida - number of pregnancies">G</label><input type="text" name="obs_g" class="form-control" placeholder="e.g. 3" title="Gravida - number of pregnancies" value="<?php echo hms_e(op_val($form, 'obs_g')); ?>"></div>
        <div class="col-4 col-md-1"><label class="form-label" title="Para - number of births">P</label><input type="text" name="obs_p" class="form-control" placeholder="e.g. 2" title="Para - number of births" value="<?php echo hms_e(op_val($form, 'obs_p')); ?>"></div>
        <div class="col-4 col-md-1"><label class="form-label" title="Abortions/miscarriages">A</label><input type="text" name="obs_a" class="form-control" placeholder="e.g. 0" title="Abortions/miscarriages" value="<?php echo hms_e(op_val($form, 'obs_a')); ?>"></div>
        <div class="col-md-3"><label class="form-label">LMP</label><input type="date" name="obs_lmp" class="form-control" value="<?php echo hms_e(op_val($form, 'obs_lmp')); ?>"></div>
        <div class="col-md-3"><label class="form-label" title="Gestational Age">GA</label><input type="text" name="obs_ga" class="form-control" placeholder="e.g. 28 weeks" title="Gestational Age" value="<?php echo hms_e(op_val($form, 'obs_ga')); ?>"></div>
        <div class="col-md-3">
            <label class="form-label">Menopause</label>
            <select name="obs_menopause" class="form-select">
                <option value="">—</option>
                <option value="Yes"<?php echo op_selected($form, 'obs_menopause', 'Yes'); ?>>Yes</option>
                <option value="No"<?php echo op_selected($form, 'obs_menopause', 'No'); ?>>No</option>
            </select>
        </div>
    </div>
    <label class="form-label">Obstetric History</label>
    <textarea name="obstetric_history" class="form-control" rows="2" placeholder="e.g. Two prior normal vaginal deliveries, no complications - or 'None known'"><?php echo hms_e(op_val($form, 'obstetric_history')); ?></textarea>
</div>

<!-- Family history -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Family History</h2>
    <div class="mb-3">
        <?php foreach ($groups['family_history']['fields'] as $field => $label) { ?>
            <label class="op-check">
                <input type="checkbox" class="form-check-input" name="<?php echo hms_e($field); ?>" value="1"<?php echo op_checked($form, $field); ?>>
                <?php echo hms_e($label); ?>
            </label>
        <?php } ?>
    </div>
    <label class="form-label">Other</label>
    <textarea name="fh_other" class="form-control" rows="2" placeholder="e.g. Mother has diabetes, father had a heart attack at 55 - or 'None known'"><?php echo hms_e(op_val($form, 'fh_other')); ?></textarea>
</div>

<!-- Nutrition -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Nutritional Status</h2>
    <label class="form-label">Diet</label>
    <div class="mb-3">
        <?php foreach ($groups['diet']['fields'] as $field => $label) { ?>
            <label class="op-check">
                <input type="checkbox" class="form-check-input" name="<?php echo hms_e($field); ?>" value="1"<?php echo op_checked($form, $field); ?>>
                <?php echo hms_e($label); ?>
            </label>
        <?php } ?>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-md-3">
            <label class="form-label">Appetite</label>
            <select name="appetite" class="form-select">
                <option value="">—</option>
                <?php foreach (array('Normal', 'Increased', 'Decreased') as $option) { ?>
                    <option value="<?php echo hms_e($option); ?>"<?php echo op_selected($form, 'appetite', $option); ?>><?php echo hms_e($option); ?></option>
                <?php } ?>
            </select>
        </div>
        <div class="col-6 col-md-2"><label class="form-label" title="Mid-Arm Circumference">MAC</label><input type="text" name="anthro_mac" class="form-control" placeholder="e.g. 24 cm" title="Mid-Arm Circumference" value="<?php echo hms_e(op_val($form, 'anthro_mac')); ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label" title="Triceps Skinfold Thickness">TSF</label><input type="text" name="anthro_tsf" class="form-control" placeholder="e.g. 12 mm" title="Triceps Skinfold Thickness" value="<?php echo hms_e(op_val($form, 'anthro_tsf')); ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label" title="Body Mass Index">BMI</label><input type="text" name="anthro_bmi" class="form-control" placeholder="e.g. 22.5" title="Body Mass Index" value="<?php echo hms_e(op_val($form, 'anthro_bmi')); ?>"></div>
        <div class="col-6 col-md-3"><label class="form-label">Cachexia</label><input type="text" name="anthro_cachexia" class="form-control" placeholder="e.g. None / Mild / Moderate / Severe" value="<?php echo hms_e(op_val($form, 'anthro_cachexia')); ?>"></div>
        <div class="col-md-3">
            <label class="form-label">Recent Weight Loss / Gain</label>
            <select name="weight_change" class="form-select">
                <option value="">—</option>
                <?php foreach (array('None', 'Loss', 'Gain') as $option) { ?>
                    <option value="<?php echo hms_e($option); ?>"<?php echo op_selected($form, 'weight_change', $option); ?>><?php echo hms_e($option); ?></option>
                <?php } ?>
            </select>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-md-4"><label class="form-label">Dietary Requirements / Prescriptions</label><textarea name="dietary_requirements" class="form-control" rows="2" placeholder="e.g. Diabetic diet, low salt, soft food - or 'None'"><?php echo hms_e(op_val($form, 'dietary_requirements')); ?></textarea></div>
        <div class="col-md-4"><label class="form-label">Dietary Restrictions</label><textarea name="dietary_restrictions" class="form-control" rows="2" placeholder="e.g. No dairy, no shellfish - or 'None'"><?php echo hms_e(op_val($form, 'dietary_restrictions')); ?></textarea></div>
        <div class="col-md-4"><label class="form-label">Food / Drug Allergies</label><textarea name="food_drug_allergies" class="form-control" rows="2" placeholder="e.g. Penicillin, peanuts, latex - or 'None known'"><?php echo hms_e(op_val($form, 'food_drug_allergies')); ?></textarea></div>
    </div>
</div>

<!-- Findings + investigations -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Findings &amp; Investigations</h2>
    <div class="mb-3">
        <label class="form-label">Detailed History and Clinical Findings</label>
        <textarea name="clinical_findings" class="form-control" rows="6" placeholder="e.g. On examination: alert and oriented, chest clear, heart sounds normal, abdomen soft and non-tender. Describe what you observed and any relevant history in plain language."><?php echo hms_e(op_val($form, 'clinical_findings')); ?></textarea>
    </div>
    <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Laboratory Notes</label><textarea name="investigations_labs" class="form-control" rows="3" placeholder="Free-text notes on lab work — outside results, previous tests, interpretation."><?php echo hms_e(op_val($form, 'investigations_labs')); ?></textarea></div>
        <div class="col-md-6"><label class="form-label">Imaging Notes</label><textarea name="investigations_imaging" class="form-control" rows="3" placeholder="Free-text notes on imaging — outside films, previous reports, interpretation."><?php echo hms_e(op_val($form, 'investigations_imaging')); ?></textarea></div>
    </div>
    <div class="form-text mt-2">
        These two boxes are for notes only. To actually <strong>order</strong> a test or procedure and have it
        billed, use the <a href="investigations.php?visit_id=<?php echo (int) $visitId; ?>">Investigations</a> page.
    </div>
</div>

<!-- Plan + admission (admission part is hospital edition only) -->
<div class="hms-card op-section p-4 mb-4">
    <h2>Plan of Management</h2>
    <div class="mb-3">
        <?php foreach ($groups['plan']['fields'] as $field => $label) { ?>
            <label class="op-check">
                <input type="checkbox" class="form-check-input" name="<?php echo hms_e($field); ?>" value="1"<?php echo op_checked($form, $field); ?>>
                <?php echo hms_e($label); ?>
            </label>
        <?php } ?>
    </div>
    <div class="mb-4">
        <label class="form-label">Plan Notes</label>
        <textarea name="plan_notes" class="form-control" rows="3" placeholder="e.g. Start Amoxicillin 500mg 3x daily for 5 days, review in 1 week, advise rest and fluids."><?php echo hms_e(op_val($form, 'plan_notes')); ?></textarea>
    </div>

    <?php if (hms_inpatient_enabled()) { ?>
    <div class="row g-3">
        <div class="col-md-3">
            <label class="form-label">To Admit</label>
            <select name="to_admit" class="form-select">
                <option value="">—</option>
                <option value="Yes"<?php echo op_selected($form, 'to_admit', 'Yes'); ?>>Yes</option>
                <option value="No"<?php echo op_selected($form, 'to_admit', 'No'); ?>>No</option>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label">Unit</label>
            <select name="admit_unit" class="form-select">
                <option value="">—</option>
                <?php foreach (array('Surgical', 'Medical', 'Ob/Gyn', 'Ward', 'ICU') as $option) { ?>
                    <option value="<?php echo hms_e($option); ?>"<?php echo op_selected($form, 'admit_unit', $option); ?>><?php echo hms_e($option); ?></option>
                <?php } ?>
            </select>
        </div>
        <div class="col-md-5">
            <label class="form-label">Admitting Doctor</label>
            <input type="text" name="admitting_doctor" class="form-control" value="<?php echo hms_e($defaultAdmitting); ?>">
        </div>
    </div>
    <div class="form-text mt-2">Choosing <strong>Yes</strong> and saving opens the <strong>Patient Admission Form</strong>, already filled in from this form.</div>
    <?php if (op_val($form, 'to_admit') === 'Yes') { ?>
        <a class="btn btn-danger btn-sm mt-2" href="admission-form.php?visit_id=<?php echo (int) $visitId; ?>"><i class="bi bi-file-earmark-medical me-1"></i>Open Admission Form</a>
    <?php } ?>
    <?php } ?>
</div>

<div class="hms-card p-4 mb-4 d-flex flex-wrap gap-2">
    <button class="btn btn-outline-primary" type="submit" name="action" value="draft"><i class="bi bi-save me-1"></i>Save Draft</button>
    <button class="btn btn-primary" type="submit" name="action" value="complete"><i class="bi bi-check2-circle me-1"></i>Save &amp; Mark Complete</button>
    <a class="btn btn-outline-secondary ms-auto" href="consultation.php?visit_id=<?php echo (int) $visitId; ?>">Go to Consultation</a>
</div>

</form>

<?php hms_layout_footer(); ?>
