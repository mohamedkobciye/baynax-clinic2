<?php
/**
 * Doctor: Initial Assessment and Doctor's Plan of Care.
 *
 * Opened from the Patient Admission Form once the patient has a bed. What the
 * hospital already knows - patient details, the vitals the nurse or reception
 * recorded, the Outpatient Form's histories, the admission diagnosis - is
 * already in the boxes; the doctor confirms or corrects it rather than writing
 * it twice. A change of plan later in the stay is added at the foot without
 * touching the original plan.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$doctorId = (int) $_SESSION['id'];
$admissionId = hms_int(hms_get('admission_id'));
if ($admissionId <= 0) {
    hms_redirect('admission-forms.php');
}

$admission = hms_fetch_one($con, 'SELECT * FROM admissions WHERE id = ? LIMIT 1', 'i', array($admissionId));
if (!$admission) {
    hms_flash('danger', 'That admission could not be found.');
    hms_redirect('admission-forms.php');
}

$assessment = hms_assessment_ensure($con, $admission, $doctorId);
if (!$assessment) {
    hms_flash('danger', 'The assessment could not be opened for this admission.');
    hms_redirect('admission-forms.php');
}

$self = 'initial-assessment.php?admission_id=' . $admissionId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = (string) hms_post('action');

    /* A change of plan is its own record; the assessment itself is untouched. */
    if ($action === 'change') {
        $planType = (string) hms_post('plan_type');
        if (!in_array($planType, hms_assessment_plan_types(), true)) {
            $planType = '';
        }
        $reason = trim((string) hms_post('reason'));
        if ($planType === '' || $reason === '') {
            hms_flash('danger', 'Choose what changed and write the reason for the change.');
            hms_redirect($self . '#changes');
        }
        $changeDate = trim((string) hms_post('change_date'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $changeDate) || strtotime($changeDate) === false) {
            $changeDate = date('Y-m-d');
        }
        hms_execute(
            $con,
            'INSERT INTO inpatient_care_plan_changes(assessment_id, admission_id, change_date, plan_type, reason, plan_medical, plan_surgical, plan_investigations, doctor_id)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iissssssi',
            array(
                (int) $assessment['id'], $admissionId, $changeDate, $planType, $reason,
                trim((string) hms_post('plan_medical')), trim((string) hms_post('plan_surgical')),
                trim((string) hms_post('plan_investigations')), $doctorId
            )
        );
        hms_log_audit($con, 'doctor', $doctorId, 'care_plan_changed', 'inpatient_assessments', (int) $assessment['id'], 'Change of ' . $planType . ' plan recorded.');
        hms_flash('success', 'Change of plan recorded.');
        hms_redirect($self . '#changes');
    }

    $data = hms_assessment_clean($_POST);
    $data['gcs_total'] = hms_assessment_gcs_total($data);
    $data['status'] = $action === 'draft' ? 'Draft' : 'Completed';
    hms_assessment_save($con, (int) $assessment['id'], $data);
    if ((int) $assessment['doctor_id'] <= 0) {
        hms_execute($con, 'UPDATE inpatient_assessments SET doctor_id = ? WHERE id = ?', 'ii', array($doctorId, (int) $assessment['id']));
    }

    if ($action === 'sign') {
        hms_execute($con, 'UPDATE inpatient_assessments SET doctor_signed_by = ?, doctor_signed_at = NOW() WHERE id = ?', 'ii', array($doctorId, (int) $assessment['id']));
        hms_log_audit($con, 'doctor', $doctorId, 'assessment_signed', 'inpatient_assessments', (int) $assessment['id'], 'Initial assessment ' . $assessment['assessment_no'] . ' signed.');
        hms_flash('success', 'Assessment saved and signed.');
        hms_redirect($self);
    }
    if ($action === 'print') {
        hms_redirect('initial-assessment-print.php?admission_id=' . $admissionId . '&autoprint=1');
    }

    hms_log_audit($con, 'doctor', $doctorId, 'assessment_saved', 'inpatient_assessments', (int) $assessment['id'], 'Initial assessment ' . $assessment['assessment_no'] . ' saved.');
    hms_flash('success', 'Assessment saved.');
    hms_redirect($self);
}

$ctx = hms_assessment_context($con, hms_assessment_by_admission($con, $admissionId));
$patient = $ctx['patient'];
$adm = $ctx['admission'];
$sections = hms_assessment_sections();
$gcsTotal = $ctx['gcs_total'] !== null && $ctx['gcs_total'] !== '' ? (int) $ctx['gcs_total'] : null;

hms_layout_header('Initial Assessment', 'doctor', 'admission-request');
?>
<style>
    .ia-section { border-top: 3px solid #0f8a7e; }
    .ia-section h2 { font-size: 15px; text-transform: uppercase; letter-spacing: .06em; color: #053b3a; margin: 0 0 14px; }
    .ia-section.plan { border-top-color: #b42318; }
    .ia-group { font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: #52606d; margin: 8px 0 2px; }
    .ia-known { background: #f3fbf8; border: 1px solid #d7e6ff; border-radius: 8px; padding: 12px 14px; }
    .ia-known .k { font-size: 12px; color: #52606d; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Initial Assessment &amp; Doctor's Plan of Care</h1>
        <p class="text-muted mb-0">
            <?php echo hms_e($ctx['assessment_no']); ?> &middot; <?php echo hms_e($ctx['patient_name']); ?> &middot;
            <?php echo hms_e($adm['admission_no']); ?>
            <span class="badge <?php echo (string) $ctx['status'] === 'Completed' ? 'text-bg-success' : 'text-bg-secondary'; ?> ms-2"><?php echo hms_e($ctx['status']); ?></span>
            <?php if ((int) $ctx['doctor_signed_by'] > 0) { ?><span class="badge text-bg-primary ms-1">Signed</span><?php } ?>
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a class="btn btn-dark" target="_blank" href="initial-assessment-print.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-printer me-1"></i>Print Assessment</a>
        <?php if ((int) $adm['visit_id'] > 0) { ?>
            <a class="btn btn-outline-secondary" href="admission-form.php?visit_id=<?php echo (int) $adm['visit_id']; ?>"><i class="bi bi-file-earmark-medical me-1"></i>Admission Form</a>
        <?php } ?>
        <a class="btn btn-outline-secondary" href="admission-forms.php"><i class="bi bi-arrow-left me-1"></i>Admissions</a>
    </div>
</div>

<?php if (trim((string) ($patient['allergies'] ?? '')) !== '') { ?>
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-octagon-fill"></i>
        <div><strong>Known allergies:</strong> <?php echo hms_e($patient['allergies']); ?></div>
    </div>
<?php } ?>

<!-- Already known: never typed twice -->
<div class="ia-known mb-4">
    <div class="row g-3">
        <div class="col-md-3"><div class="k">Patient Name</div><div class="fw-semibold"><?php echo hms_e($ctx['patient_name']); ?></div></div>
        <div class="col-md-2"><div class="k">Patient ID</div><div class="fw-semibold"><?php echo hms_e($patient['patient_number'] ?? ''); ?></div></div>
        <div class="col-md-2"><div class="k">Age / Gender</div><div class="fw-semibold"><?php echo hms_e(trim(hms_assessment_age($patient) . ' / ' . ($patient['gender'] ?? ''), ' /')); ?></div></div>
        <div class="col-md-2"><div class="k">Marital Status</div><div class="fw-semibold"><?php echo hms_e($ctx['marital_status'] ?: '—'); ?></div></div>
        <div class="col-md-3"><div class="k">Ward / Bed</div><div class="fw-semibold"><?php echo hms_e(trim(($adm['ward_name'] ?: '') . ' / ' . ($adm['bed_no'] ?: ''), ' /') ?: '—'); ?></div></div>
        <div class="col-md-7"><div class="k">Address</div><div class="fw-semibold"><?php echo hms_e($patient['address'] ?? '') ?: '—'; ?></div></div>
        <div class="col-md-5"><div class="k">Admitted</div><div class="fw-semibold"><?php echo hms_e(date('d M Y H:i', strtotime($adm['admitted_at']))); ?> &middot; <?php echo hms_e($adm['doctorName'] ?: ''); ?></div></div>
    </div>
    <div class="form-text mt-2">From the patient record and the Patient Admission Form. Change them there, not here.</div>
</div>

<form method="post">
<?php echo hms_csrf_field(); ?>

<?php foreach ($sections as $key => $section) { ?>
    <div class="hms-card ia-section <?php echo $key === 'plan' ? 'plan' : ''; ?> p-4 mb-4" id="sec-<?php echo hms_e($key); ?>">
        <h2><?php echo hms_e($section['title']); ?></h2>
        <div class="row g-3">
            <?php
            $lastGroup = '';
            foreach ($section['fields'] as $name => $meta) {
                $group = isset($meta['group']) ? $meta['group'] : '';
                if ($group !== $lastGroup && $group !== '') {
                    echo '<div class="col-12"><div class="ia-group">' . hms_e($group) . '</div></div>';
                }
                $lastGroup = $group;
                echo hms_assessment_input($name, $meta, isset($ctx[$name]) ? $ctx[$name] : '', $gcsTotal);
            }
            ?>
        </div>
    </div>
<?php } ?>

<div class="hms-card p-4 mb-4">
    <div class="row g-3 align-items-center">
        <div class="col-md-6">
            <div class="text-muted small">Doctor in Charge</div>
            <?php if ((int) $ctx['doctor_signed_by'] > 0) { ?>
                <div class="fw-semibold"><i class="bi bi-patch-check-fill text-success me-1"></i><?php echo hms_e($ctx['signed_by_name']); ?></div>
                <div class="small text-muted">Signed <?php echo hms_e(date('d M Y H:i', strtotime($ctx['doctor_signed_at']))); ?></div>
            <?php } else { ?>
                <div class="text-muted fst-italic">Not signed yet</div>
            <?php } ?>
        </div>
    </div>
    <hr>
    <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-outline-primary" type="submit" name="action" value="draft"><i class="bi bi-save me-1"></i>Save Draft</button>
        <button class="btn btn-primary" type="submit" name="action" value="complete"><i class="bi bi-check2-circle me-1"></i>Save &amp; Mark Complete</button>
        <button class="btn btn-outline-success" type="submit" name="action" value="sign"><i class="bi bi-pen me-1"></i>Save &amp; Sign</button>
        <button class="btn btn-outline-dark" type="submit" name="action" value="print"><i class="bi bi-printer me-1"></i>Save &amp; Print</button>
    </div>
</div>

</form>

<!-- Change of plan during the stay -->
<div class="hms-card ia-section plan p-4 mb-4" id="changes">
    <h2>Change of Plan of Care During Hospital Stay</h2>

    <?php foreach ($ctx['changes'] as $change) { ?>
        <div class="border rounded p-3 mb-3">
            <div class="d-flex justify-content-between flex-wrap">
                <div class="fw-semibold"><?php echo hms_e($change['plan_type']); ?> plan &middot; <?php echo hms_e($change['change_date'] ? date('d M Y', strtotime($change['change_date'])) : ''); ?></div>
                <div class="small text-muted"><?php echo hms_e($change['doctorName'] ?: ''); ?> &middot; <?php echo hms_e(date('d M Y H:i', strtotime($change['created_at']))); ?></div>
            </div>
            <div class="mt-2"><span class="text-muted small">Reason</span><div><?php echo nl2br(hms_e($change['reason'])); ?></div></div>
            <div class="row g-3 mt-1">
                <div class="col-md-4"><span class="text-muted small">Medical</span><div><?php echo nl2br(hms_e($change['plan_medical'])) ?: '—'; ?></div></div>
                <div class="col-md-4"><span class="text-muted small">Surgical</span><div><?php echo nl2br(hms_e($change['plan_surgical'])) ?: '—'; ?></div></div>
                <div class="col-md-4"><span class="text-muted small">Investigations</span><div><?php echo nl2br(hms_e($change['plan_investigations'])) ?: '—'; ?></div></div>
            </div>
        </div>
    <?php } ?>
    <?php if (!$ctx['changes']) { ?>
        <p class="text-muted">The plan has not changed since admission.</p>
    <?php } ?>

    <form method="post" class="border-top pt-3">
        <?php echo hms_csrf_field(); ?>
        <input type="hidden" name="action" value="change">
        <div class="row g-3">
            <div class="col-md-3">
                <label class="form-label">Date of Change</label>
                <input type="date" name="change_date" class="form-control" value="<?php echo hms_e(date('Y-m-d')); ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Change of Plan</label>
                <select name="plan_type" class="form-select">
                    <option value="">—</option>
                    <?php foreach (hms_assessment_plan_types() as $type) { ?>
                        <option value="<?php echo hms_e($type); ?>"><?php echo hms_e($type); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label">Reason for Change</label>
                <input type="text" name="reason" class="form-control" maxlength="255" placeholder="Why is the plan changing?">
            </div>
            <div class="col-md-4"><label class="form-label">Plan for Medical Management</label><textarea name="plan_medical" class="form-control" rows="3"></textarea></div>
            <div class="col-md-4"><label class="form-label">Plan for Surgical Management</label><textarea name="plan_surgical" class="form-control" rows="3"></textarea></div>
            <div class="col-md-4"><label class="form-label">Investigations Required</label><textarea name="plan_investigations" class="form-control" rows="3"></textarea></div>
        </div>
        <button class="btn btn-danger mt-3"><i class="bi bi-plus-circle me-1"></i>Record Change of Plan</button>
    </form>
</div>

<?php echo hms_assessment_gcs_script(); ?>
<?php hms_layout_footer(); ?>
