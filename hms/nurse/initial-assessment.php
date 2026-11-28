<?php
/**
 * Nurse: the doctor's Initial Assessment and Plan of Care, read-only.
 *
 * The nurse needs to know the plan, the precautions and the investigations
 * asked for, so the whole form is here to read and to print. Only the doctor
 * writes to it, which is why nothing on this page is an input.
 */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$admissionId = hms_int(hms_get('admission_id'));
if ($admissionId <= 0) {
    hms_redirect('inpatient.php');
}

$admission = hms_fetch_one($con, 'SELECT * FROM admissions WHERE id = ? LIMIT 1', 'i', array($admissionId));
if (!$admission) {
    hms_flash('danger', 'That admission could not be found.');
    hms_redirect('inpatient.php');
}

$assessment = hms_assessment_by_admission($con, $admissionId);
$ctx = $assessment ? hms_assessment_context($con, $assessment) : null;
$isActive = in_array((string) $admission['status'], array('Admitted', 'Transferred'), true);

hms_layout_header('Initial Assessment', 'nurse', 'inpatient');

if (!$ctx) {
    ?>
    <div class="hms-page-title">
        <div><h1>Initial Assessment</h1></div>
        <a class="btn btn-outline-secondary" href="<?php echo $isActive ? 'admission.php?admission_id=' . (int) $admissionId : 'inpatient.php'; ?>"><i class="bi bi-arrow-left me-1"></i>Back</a>
    </div>
    <div class="hms-card p-4">
        <p class="mb-0 text-muted">The doctor has not started the initial assessment for this admission yet.</p>
    </div>
    <?php
    hms_layout_footer();
    return;
}

$patient = $ctx['patient'];
$adm = $ctx['admission'];
$sections = hms_assessment_sections();
$gcsTotal = $ctx['gcs_total'] !== null && $ctx['gcs_total'] !== '' ? (int) $ctx['gcs_total'] : null;
?>
<style>
    .ia-section { border-top: 3px solid #0f8a7e; }
    .ia-section h2 { font-size: 15px; text-transform: uppercase; letter-spacing: .06em; color: #053b3a; margin: 0 0 14px; }
    .ia-section.plan { border-top-color: #b42318; }
    .ia-item { padding: 6px 0; border-bottom: 1px dashed #e3e8ef; }
    .ia-item .k { font-size: 12px; color: #52606d; }
    .ia-group { font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: #52606d; margin: 10px 0 2px; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Initial Assessment &amp; Doctor's Plan of Care</h1>
        <p class="text-muted mb-0">
            <?php echo hms_e($ctx['assessment_no']); ?> &middot; <?php echo hms_e($ctx['patient_name']); ?> &middot; <?php echo hms_e($adm['admission_no']); ?>
            <span class="badge <?php echo (string) $ctx['status'] === 'Completed' ? 'text-bg-success' : 'text-bg-secondary'; ?> ms-2"><?php echo hms_e($ctx['status']); ?></span>
            <?php if ((int) $ctx['doctor_signed_by'] > 0) { ?><span class="badge text-bg-primary ms-1">Signed</span><?php } ?>
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a class="btn btn-dark" target="_blank" href="initial-assessment-print.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-printer me-1"></i>Print Assessment</a>
        <a class="btn btn-outline-secondary" href="<?php echo $isActive ? 'admission.php?admission_id=' . (int) $admissionId : 'inpatient.php'; ?>"><i class="bi bi-arrow-left me-1"></i>Back</a>
    </div>
</div>

<div class="alert alert-light border small">This is the doctor's assessment. You can read and print it; only the doctor can change it.</div>

<div class="hms-card p-4 mb-4">
    <div class="row g-3">
        <div class="col-md-3"><div class="text-muted small">Patient</div><div class="fw-semibold"><?php echo hms_e($ctx['patient_name']); ?></div></div>
        <div class="col-md-2"><div class="text-muted small">Patient ID</div><div class="fw-semibold"><?php echo hms_e($patient['patient_number'] ?? ''); ?></div></div>
        <div class="col-md-2"><div class="text-muted small">Age / Gender</div><div class="fw-semibold"><?php echo hms_e(trim(hms_assessment_age($patient) . ' / ' . ($patient['gender'] ?? ''), ' /')); ?></div></div>
        <div class="col-md-2"><div class="text-muted small">Ward / Bed</div><div class="fw-semibold"><?php echo hms_e(trim(($adm['ward_name'] ?: '') . ' / ' . ($adm['bed_no'] ?: ''), ' /') ?: '—'); ?></div></div>
        <div class="col-md-3"><div class="text-muted small">Doctor in Charge</div><div class="fw-semibold"><?php echo hms_e($ctx['signed_by_name'] ?: ($adm['doctorName'] ?: '—')); ?></div></div>
    </div>
</div>

<?php foreach ($sections as $key => $section) { ?>
    <div class="hms-card ia-section <?php echo $key === 'plan' ? 'plan' : ''; ?> p-4 mb-4">
        <h2><?php echo hms_e($section['title']); ?></h2>
        <div class="row g-2">
            <?php
            $lastGroup = '';
            foreach ($section['fields'] as $name => $meta) {
                $group = isset($meta['group']) ? $meta['group'] : '';
                if ($group !== $lastGroup && $group !== '') {
                    echo '<div class="col-12"><div class="ia-group">' . hms_e($group) . '</div></div>';
                }
                $lastGroup = $group;
                $col = isset($meta['col']) ? (int) $meta['col'] : 3;
                echo '<div class="col-12 col-md-6 col-lg-' . $col . '"><div class="ia-item">'
                    . ($meta['type'] === 'check' ? '' : '<div class="k">' . hms_e($meta['label']) . '</div>')
                    . '<div>' . hms_assessment_read_value($name, $meta, isset($ctx[$name]) ? $ctx[$name] : '', $gcsTotal) . '</div>'
                    . '</div></div>';
            }
            ?>
        </div>
    </div>
<?php } ?>

<div class="hms-card ia-section plan p-4 mb-4">
    <h2>Change of Plan of Care During Hospital Stay</h2>
    <?php foreach ($ctx['changes'] as $change) { ?>
        <div class="border rounded p-3 mb-3">
            <div class="d-flex justify-content-between flex-wrap">
                <div class="fw-semibold"><?php echo hms_e($change['plan_type']); ?> plan &middot; <?php echo hms_e($change['change_date'] ? date('d M Y', strtotime($change['change_date'])) : ''); ?></div>
                <div class="small text-muted"><?php echo hms_e($change['doctorName'] ?: ''); ?></div>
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
        <p class="text-muted mb-0">The plan has not changed since admission.</p>
    <?php } ?>
</div>

<?php hms_layout_footer(); ?>
