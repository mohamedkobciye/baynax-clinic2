<?php
/**
 * Nurse: one admitted patient.
 *
 * Everything about a patient in a bed on one screen - vitals and nursing notes
 * with their history, the doctor's medication orders and whether they have been
 * given, bed movement, and discharge.
 */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$nurseId = (int) $_SESSION['id'];
$admissionId = hms_int(hms_get('admission_id'));
if ($admissionId <= 0) {
    hms_redirect('inpatient.php');
}

$admission = hms_inpatient_admission($con, $admissionId);
if (!$admission) {
    hms_flash('danger', 'That admission is not currently active.');
    hms_redirect('inpatient.php');
}

$self = 'admission.php?admission_id=' . $admissionId;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = (string) hms_post('action');

    if ($action === 'observation') {
        $columns = array('patient_id', 'admission_id', 'temperature', 'blood_pressure', 'pulse', 'weight', 'height', 'notes', 'recorded_by');
        $values = array(
            (int) $admission['patient_id'], $admissionId,
            trim((string) hms_post('temperature')), trim((string) hms_post('blood_pressure')),
            trim((string) hms_post('pulse')), trim((string) hms_post('weight')),
            trim((string) hms_post('height')), trim((string) hms_post('notes')), $nurseId
        );
        /* patient_id, admission_id, six text vitals/notes, recorded_by */
        $types = 'ii' . str_repeat('s', 6) . 'i';

        /* The extra vitals only exist after the migration, so they are added
           only when the column is really there. */
        foreach (array('respiration', 'spo2', 'pain_score') as $extra) {
            if (hms_column_exists($con, 'nurse_notes', $extra)) {
                $columns[] = $extra;
                $values[] = trim((string) hms_post($extra));
                $types .= 's';
            }
        }

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        hms_execute($con, 'INSERT INTO nurse_notes(`' . implode('`, `', $columns) . '`) VALUES(' . $placeholders . ')', $types, $values);

        $note = trim((string) hms_post('notes'));
        if ($note !== '' && hms_table_exists($con, 'inpatient_progress_notes')) {
            hms_execute(
                $con,
                'INSERT INTO inpatient_progress_notes(admission_id, note_type, note, recorded_by) VALUES(?, "Nursing Note", ?, ?)',
                'isi',
                array($admissionId, $note, $nurseId)
            );
        }

        hms_log_audit($con, 'nurse', $nurseId, 'nursing_note_added', 'admissions', $admissionId, 'Nursing observation recorded.');
        hms_flash('success', 'Observation saved.');
        hms_redirect($self . '#vitals');
    }

    if ($action === 'administer') {
        $medicationId = hms_int(hms_post('medication_id'));
        $medication = hms_fetch_one(
            $con,
            'SELECT * FROM inpatient_medications WHERE id = ? AND admission_id = ? LIMIT 1',
            'ii',
            array($medicationId, $admissionId)
        );
        if (!$medication) {
            hms_flash('danger', 'That medication order is not on this admission.');
            hms_redirect($self . '#medication');
        }
        if ((string) $medication['status'] !== 'Ordered') {
            hms_flash('info', 'That order is already ' . strtolower($medication['status']) . '.');
            hms_redirect($self . '#medication');
        }

        hms_execute($con, 'UPDATE inpatient_medications SET status = "Administered" WHERE id = ?', 'i', array($medicationId));

        /* A drug given is a clinical event, so it belongs on the observation
           timeline as well as on the order. */
        if (hms_table_exists($con, 'inpatient_progress_notes')) {
            hms_execute(
                $con,
                'INSERT INTO inpatient_progress_notes(admission_id, note_type, note, recorded_by) VALUES(?, "Nursing Note", ?, ?)',
                'isi',
                array($admissionId, 'Administered ' . $medication['medicine_name'] . ' ' . trim((string) $medication['dose'] . ' ' . $medication['route']), $nurseId)
            );
        }

        hms_log_audit($con, 'nurse', $nurseId, 'medication_administered', 'inpatient_medications', $medicationId, $medication['medicine_name'] . ' administered.');
        hms_flash('success', $medication['medicine_name'] . ' marked as given.');
        hms_redirect($self . '#medication');
    }

    if ($action === 'transfer') {
        $error = '';
        if (hms_inpatient_move_bed($con, $admissionId, hms_int(hms_post('bed_id')), trim((string) hms_post('reason')), $nurseId, $error)) {
            hms_flash('success', 'Patient moved.');
        } else {
            hms_flash('danger', $error !== '' ? $error : 'The transfer could not be completed.');
        }
        hms_redirect($self);
    }

    if ($action === 'discharge') {
        $error = '';
        $data = array(
            'diagnosis' => hms_post('discharge_diagnosis'),
            'summary' => hms_post('discharge_summary'),
            'instructions' => hms_post('discharge_instructions'),
            'follow_up' => hms_post('follow_up_date')
        );
        if (hms_inpatient_discharge($con, $admissionId, $data, $nurseId, $error)) {
            /* The paper form's Outcome box; the doctor can still correct it. */
            $outcome = (string) hms_post('outcome');
            $admForm = hms_admission_form_by_admission($con, $admissionId, $nurseId);
            if ($admForm && in_array($outcome, hms_admission_form_options()['outcome'], true)) {
                hms_admission_form_update($con, (int) $admForm['id'], array('outcome' => $outcome));
            }
            hms_flash('success', 'Patient discharged and the bed is free again.');
            hms_redirect('inpatient.php');
        }
        hms_flash('danger', $error !== '' ? $error : 'The discharge could not be recorded.');
        hms_redirect($self);
    }
}

$observations = hms_inpatient_observations($con, $admissionId);
$medications = hms_inpatient_medications($con, $admissionId);
$transfers = hms_inpatient_transfers($con, $admissionId);
$beds = hms_inpatient_available_beds($con);

$hasExtraVitals = hms_column_exists($con, 'nurse_notes', 'spo2');
$admissionFormRow = hms_admission_form_by_admission($con, $admissionId, $nurseId);
$admissionFormOutcome = $admissionFormRow ? (string) $admissionFormRow['outcome'] : '';
$admissionFeeDue = hms_admission_fee_due_for_admission($con, $admissionId);
$patientName = trim($admission['first_name'] . ' ' . $admission['middle_name'] . ' ' . $admission['last_name']);
$pendingMeds = 0;
foreach ($medications as $medication) {
    if ((string) $medication['status'] === 'Ordered') {
        $pendingMeds++;
    }
}

hms_layout_header('Inpatient: ' . $patientName, 'nurse', 'inpatient');
?>
<style>
    .ad-band { border-top: 4px solid #0f8a7e; }
    .ad-meta { font-size: 12px; color: #7b8794; }
    .ad-vital { border: 1px solid #dbe3ec; border-radius: 8px; padding: 10px 12px; margin-bottom: 10px; }
    .ad-vital .when { font-size: 12px; color: #7b8794; margin-bottom: 6px; }
    .ad-vital dl { display: flex; flex-wrap: wrap; gap: 4px 18px; margin: 0; font-size: 13px; }
    .ad-vital dl div { display: flex; gap: 5px; }
    .ad-vital dt { color: #52606d; font-weight: 500; }
    .ad-vital dd { margin: 0; font-weight: 600; }
</style>

<div class="hms-page-title">
    <div>
        <h1><?php echo hms_e($patientName); ?></h1>
        <p class="text-muted mb-0">
            <?php echo hms_e($admission['patient_number']); ?> &middot;
            <?php echo hms_e($admission['ward_name'] ?: 'Unassigned'); ?> &middot;
            Room <?php echo hms_e($admission['room_no'] ?: '—'); ?> &middot;
            Bed <?php echo hms_e($admission['bed_no'] ?: '—'); ?> &middot;
            Day <?php echo (int) $admission['days_in'] + 1; ?>
        </p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-primary" href="admission-form.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-file-earmark-medical me-1"></i>Admission Form</a>
        <a class="btn btn-outline-primary" href="initial-assessment.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-clipboard2-pulse me-1"></i>Initial Assessment</a>
        <a class="btn btn-outline-dark" target="_blank" href="admission-form-print.php?admission_id=<?php echo (int) $admissionId; ?>"><i class="bi bi-printer me-1"></i>Print Form</a>
        <button class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#transferModal"><i class="bi bi-arrow-left-right me-1"></i>Transfer</button>
        <button class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#dischargeModal"><i class="bi bi-box-arrow-right me-1"></i>Discharge</button>
        <a class="btn btn-outline-secondary" href="inpatient.php"><i class="bi bi-arrow-left me-1"></i>Inpatients</a>
    </div>
</div>

<?php if (trim((string) $admission['allergies']) !== '') { ?>
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-octagon-fill"></i>
        <div><strong>Known allergies:</strong> <?php echo hms_e($admission['allergies']); ?></div>
    </div>
<?php } ?>

<div class="row g-3 mb-4">
    <div class="col-lg-4">
        <div class="hms-card ad-band p-4 h-100">
            <h2 class="h5 mb-3">Patient</h2>
            <div><strong>Age / Gender:</strong> <?php echo hms_e($admission['age']); ?> / <?php echo hms_e($admission['gender']); ?></div>
            <div><strong>Blood Group:</strong> <?php echo hms_e($admission['blood_group'] ?: '—'); ?></div>
            <div><strong>Mobile:</strong> <?php echo hms_e($admission['phone'] ?: '—'); ?></div>
            <div><strong>Next of Kin:</strong> <?php echo hms_e($admission['emergency_contact_name'] ?: '—'); ?>
                <?php if (trim((string) $admission['emergency_contact_phone']) !== '') { ?>
                    (<?php echo hms_e($admission['emergency_contact_phone']); ?>)
                <?php } ?>
            </div>
            <hr>
            <div><strong>Admission:</strong> <?php echo hms_e($admission['admission_no'] ?: 'ADM-' . $admissionId); ?></div>
            <div><strong>Admitted:</strong> <?php echo hms_e(date('d M Y H:i', strtotime($admission['admitted_at']))); ?></div>
            <div><strong>Doctor:</strong> <?php echo hms_e($admission['doctorName'] ?: 'Not assigned'); ?></div>
            <div><strong>Diagnosis:</strong> <?php echo hms_e($admission['admission_diagnosis'] ?: '—'); ?></div>
            <?php if ($admissionFeeDue['total'] > 0) { ?>
                <div><strong>Admission Fee:</strong>
                    <?php echo $admissionFeeDue['due'] > 0
                        ? '<span class="badge text-bg-warning">Due ' . hms_e(hms_money($admissionFeeDue['due'])) . '</span>'
                        : '<span class="badge text-bg-success">Paid</span>'; ?>
                </div>
            <?php } ?>
            <?php if ((float) $admission['daily_rate'] > 0) { ?>
                <div><strong>Daily Rate:</strong> <?php echo hms_e(hms_money($admission['daily_rate'])); ?></div>
            <?php } ?>
        </div>
    </div>

    <div class="col-lg-8" id="vitals">
        <div class="hms-card p-4 h-100">
            <h2 class="h5 mb-3">Record Observation</h2>
            <form method="post">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="observation">
                <div class="row g-3">
                    <div class="col-6 col-md-3"><label class="form-label">Temperature</label><input name="temperature" class="form-control" placeholder="37.0 °C"></div>
                    <div class="col-6 col-md-3"><label class="form-label">Blood Pressure</label><input name="blood_pressure" class="form-control" placeholder="120/80"></div>
                    <div class="col-6 col-md-3"><label class="form-label">Pulse</label><input name="pulse" class="form-control" placeholder="bpm"></div>
                    <?php if ($hasExtraVitals) { ?>
                        <div class="col-6 col-md-3"><label class="form-label">Respiration</label><input name="respiration" class="form-control" placeholder="/min"></div>
                        <div class="col-6 col-md-3"><label class="form-label">SpO2</label><input name="spo2" class="form-control" placeholder="%"></div>
                        <div class="col-6 col-md-3"><label class="form-label">Pain Score</label><input name="pain_score" class="form-control" placeholder="0-10"></div>
                    <?php } ?>
                    <div class="col-6 col-md-3"><label class="form-label">Weight</label><input name="weight" class="form-control" placeholder="kg"></div>
                    <div class="col-6 col-md-3"><label class="form-label">Height</label><input name="height" class="form-control" placeholder="cm"></div>
                    <div class="col-12">
                        <label class="form-label">Nursing Note</label>
                        <textarea name="notes" class="form-control" rows="3" placeholder="Condition, care given, anything the next shift needs to know..."></textarea>
                    </div>
                </div>
                <button class="btn btn-primary mt-3"><i class="bi bi-save me-1"></i>Save Observation</button>
            </form>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-7">
        <div class="hms-card p-4 mb-3">
            <h2 class="h5 mb-3">Observation History</h2>
            <?php foreach ($observations as $note) { ?>
                <div class="ad-vital">
                    <div class="when"><?php echo hms_e(date('d M Y H:i', strtotime($note['created_at']))); ?></div>
                    <dl>
                        <div><dt>Temp</dt><dd><?php echo hms_e($note['temperature'] ?: '—'); ?></dd></div>
                        <div><dt>BP</dt><dd><?php echo hms_e($note['blood_pressure'] ?: '—'); ?></dd></div>
                        <div><dt>Pulse</dt><dd><?php echo hms_e($note['pulse'] ?: '—'); ?></dd></div>
                        <?php if ($hasExtraVitals) { ?>
                            <div><dt>Resp</dt><dd><?php echo hms_e(isset($note['respiration']) && $note['respiration'] !== '' ? $note['respiration'] : '—'); ?></dd></div>
                            <div><dt>SpO2</dt><dd><?php echo hms_e(isset($note['spo2']) && $note['spo2'] !== '' ? $note['spo2'] : '—'); ?></dd></div>
                            <div><dt>Pain</dt><dd><?php echo hms_e(isset($note['pain_score']) && $note['pain_score'] !== '' ? $note['pain_score'] : '—'); ?></dd></div>
                        <?php } ?>
                        <div><dt>Weight</dt><dd><?php echo hms_e($note['weight'] ?: '—'); ?></dd></div>
                    </dl>
                    <?php if (trim((string) $note['notes']) !== '') { ?>
                        <div class="mt-2"><?php echo nl2br(hms_e($note['notes'])); ?></div>
                    <?php } ?>
                </div>
            <?php } ?>
            <?php if (!$observations) { ?>
                <p class="text-muted mb-0">No observations recorded yet.</p>
            <?php } ?>
        </div>
    </div>

    <div class="col-xl-5">
        <div class="hms-card p-4 mb-3" id="medication">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Medication</h2>
                <?php if ($pendingMeds > 0) { ?>
                    <span class="badge text-bg-warning"><?php echo (int) $pendingMeds; ?> to give</span>
                <?php } ?>
            </div>
            <?php foreach ($medications as $medication) { ?>
                <div class="d-flex justify-content-between align-items-start border-bottom py-2">
                    <div>
                        <div class="fw-semibold"><?php echo hms_e($medication['medicine_name']); ?></div>
                        <div class="ad-meta">
                            <?php
                            $bits = array_filter(array(
                                trim((string) $medication['dose']),
                                trim((string) $medication['route']),
                                trim((string) $medication['frequency']),
                                trim((string) $medication['duration'])
                            ), function ($v) { return $v !== ''; });
                            echo hms_e($bits ? implode(' · ', $bits) : 'No directions recorded');
                            ?>
                        </div>
                    </div>
                    <div class="text-end">
                        <?php if ((string) $medication['status'] === 'Ordered') { ?>
                            <form method="post">
                                <?php echo hms_csrf_field(); ?>
                                <input type="hidden" name="action" value="administer">
                                <input type="hidden" name="medication_id" value="<?php echo (int) $medication['id']; ?>">
                                <button class="btn btn-sm btn-outline-success"><i class="bi bi-check2 me-1"></i>Given</button>
                            </form>
                        <?php } elseif ((string) $medication['status'] === 'Administered') { ?>
                            <span class="badge text-bg-success">Given</span>
                        <?php } else { ?>
                            <span class="badge text-bg-secondary">Stopped</span>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>
            <?php if (!$medications) { ?>
                <p class="text-muted mb-0">The doctor has not ordered any inpatient medication for this admission.</p>
            <?php } ?>
        </div>

        <div class="hms-card p-4">
            <h2 class="h5 mb-3">Bed Movement</h2>
            <div class="d-flex justify-content-between border-bottom py-2">
                <div>
                    <div class="fw-semibold">Admitted</div>
                    <div class="ad-meta"><?php echo hms_e($admission['ward_name'] ?: 'Ward'); ?> &middot; Bed <?php echo hms_e($admission['bed_no'] ?: '—'); ?></div>
                </div>
                <div class="ad-meta"><?php echo hms_e(date('d M H:i', strtotime($admission['admitted_at']))); ?></div>
            </div>
            <?php foreach ($transfers as $transfer) { ?>
                <div class="d-flex justify-content-between border-bottom py-2">
                    <div>
                        <div class="fw-semibold">
                            <?php echo hms_e(($transfer['from_bed'] ?: '—') . ' → ' . ($transfer['to_bed'] ?: '—')); ?>
                        </div>
                        <div class="ad-meta">
                            <?php echo hms_e($transfer['to_ward'] ?: ''); ?>
                            <?php if (trim((string) $transfer['reason']) !== '') { ?> &middot; <?php echo hms_e($transfer['reason']); ?><?php } ?>
                        </div>
                    </div>
                    <div class="ad-meta"><?php echo hms_e(date('d M H:i', strtotime($transfer['transferred_at']))); ?></div>
                </div>
            <?php } ?>
            <?php if (!$transfers) { ?>
                <p class="text-muted small mb-0 mt-2">No transfers on this admission.</p>
            <?php } ?>
        </div>
    </div>
</div>

<!-- Transfer -->
<div class="modal fade" id="transferModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">Transfer <?php echo hms_e($patientName); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="transfer">
                <?php if (!$beds) { ?>
                    <div class="alert alert-warning mb-0">There are no free beds anywhere in the hospital right now.</div>
                <?php } else { ?>
                    <div class="mb-3">
                        <label class="form-label">Move to</label>
                        <select name="bed_id" class="form-select" required>
                            <option value="">Select a free bed</option>
                            <?php foreach ($beds as $bed) { ?>
                                <option value="<?php echo (int) $bed['id']; ?>">
                                    <?php echo hms_e(($bed['ward_name'] ?: 'Ward') . ' — Room ' . $bed['room_no'] . ' — Bed ' . $bed['bed_no']); ?>
                                </option>
                            <?php } ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label">Reason</label>
                        <input type="text" name="reason" class="form-control" maxlength="255" placeholder="Step-down from ICU, isolation, patient request...">
                    </div>
                    <div class="alert alert-light border mt-3 mb-0 small">
                        The current bed is freed and the new one marked occupied in the same step,
                        so occupancy can never drift.
                    </div>
                <?php } ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary"<?php echo $beds ? '' : ' disabled'; ?>>Move Patient</button>
            </div>
        </form>
    </div>
</div>

<!-- Discharge -->
<div class="modal fade" id="dischargeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">Discharge <?php echo hms_e($patientName); ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="discharge">
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label">Discharge Diagnosis</label>
                        <input type="text" name="discharge_diagnosis" class="form-control"
                               value="<?php echo hms_e($admission['admission_diagnosis']); ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Summary</label>
                        <textarea name="discharge_summary" class="form-control" rows="3" placeholder="Course in hospital, treatment given, condition on discharge..."></textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Instructions for the Patient</label>
                        <textarea name="discharge_instructions" class="form-control" rows="3" placeholder="Medication to continue, wound care, warning signs to return for..."></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Outcome</label>
                        <select name="outcome" class="form-select">
                            <option value="">—</option>
                            <?php foreach (hms_admission_form_options()['outcome'] as $option) { ?>
                                <option value="<?php echo hms_e($option); ?>"<?php echo (string) $admissionFormOutcome === $option ? ' selected' : ''; ?>><?php echo hms_e($option); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Follow-up Date</label>
                        <input type="date" name="follow_up_date" class="form-control">
                    </div>
                </div>
                <?php if ($admissionFeeDue['due'] > 0) { ?>
                    <div class="alert alert-danger mt-3 mb-0">
                        <i class="bi bi-cash-coin me-1"></i>
                        Admission fee not paid yet: <strong><?php echo hms_e(hms_money($admissionFeeDue['due'])); ?></strong>
                        (<?php echo hms_e($admissionFeeDue['invoice_no']); ?>). Send the patient or family to reception
                        (<em>Admission Payments</em>) to pay before they leave.
                    </div>
                <?php } ?>
                <div class="alert alert-warning mt-3 mb-0">
                    Discharging frees bed <strong><?php echo hms_e($admission['bed_no'] ?: '—'); ?></strong> immediately.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-danger">Discharge Patient</button>
            </div>
        </form>
    </div>
</div>
<?php hms_layout_footer(); ?>
