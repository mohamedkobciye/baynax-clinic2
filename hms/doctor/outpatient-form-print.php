<?php
/**
 * Printable Outpatient Form — laid out to match the hospital's paper original,
 * including the reception block at the foot of page two.
 */
session_start();
include 'include/config.php';
hms_require_role('doctor', 'logout.php');

$visitId = hms_int(hms_get('visit_id'));
if ($visitId <= 0) {
    hms_redirect('outpatient-forms.php');
}

$visit = hms_fetch_one(
    $con,
    'SELECT v.*, p.patient_number, p.first_name, p.middle_name, p.last_name, p.age, p.gender, p.phone, p.address,
            p.emergency_contact_name, p.emergency_contact_phone,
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

$form = hms_fetch_one($con, 'SELECT * FROM outpatient_forms WHERE visit_id = ? LIMIT 1', 'i', array($visitId));
if (!$form) {
    hms_flash('warning', 'No outpatient form has been started for this visit yet.');
    hms_redirect('outpatient-form.php?visit_id=' . $visitId);
}

$kinRelationship = hms_column_exists($con, 'patients', 'emergency_contact_relationship')
    ? (string) hms_scalar($con, 'SELECT emergency_contact_relationship FROM patients WHERE id = ?', 'i', array((int) $visit['patient_id']))
    : '';

$invoice = hms_visit_consultation_invoice($con, $visitId);
$feePaid = hms_visit_consultation_paid($con, $visitId);
$groups = hms_outpatient_checkbox_groups();

$patientName = trim($visit['first_name'] . ' ' . $visit['middle_name'] . ' ' . $visit['last_name']);
$assetBase = rtrim(dirname(rtrim(hms_base_url(), '/')), '/');

/** A tick box that is filled when the field is set. */
function pf_box($form, $field, $label)
{
    $on = !empty($form[$field]);
    return '<span class="cb"><span class="box' . ($on ? ' on' : '') . '"></span>' . hms_e($label) . '</span>';
}

/** A value on a dotted rule, or the rule alone when empty. */
function pf_line($value)
{
    $value = trim((string) $value);
    return $value === '' ? '<span class="blank"></span>' : '<span class="val">' . nl2br(hms_e($value)) . '</span>';
}

function pf_inline($value, $width = '90px')
{
    $value = trim((string) $value);
    return '<span class="inline" style="min-width:' . hms_e($width) . '">' . ($value === '' ? '' : hms_e($value)) . '</span>';
}

function pf_yesno($form, $field, $option)
{
    return (string) ($form[$field] ?? '') === $option;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Outpatient Form — <?php echo hms_e($visit['visit_number']); ?></title>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; color: #000; background: #eef2f7; margin: 0; padding: 20px; font-size: 12px; line-height: 1.55; }
    .sheet { background: #fff; max-width: 800px; margin: 0 auto 18px; padding: 30px 36px; box-shadow: 0 8px 26px rgba(0,0,0,.09); }
    .hdr { text-align: center; border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 16px; }
    .hdr img { height: 46px; margin-bottom: 4px; }
    .hdr .org { font-size: 14px; font-weight: bold; letter-spacing: .5px; }
    .hdr .tag { font-size: 10px; color: #444; }
    h1 { text-align: center; font-size: 17px; letter-spacing: 1px; margin: 12px 0 18px; }
    .fld { margin-bottom: 7px; }
    .lbl { font-weight: bold; }
    .inline { display: inline-block; border-bottom: 1px dotted #333; padding: 0 4px; margin: 0 4px; min-height: 15px; }
    .blank { display: inline-block; border-bottom: 1px dotted #333; width: 100%; min-height: 15px; }
    .val { display: inline-block; }
    .cb { display: inline-block; margin-right: 14px; white-space: nowrap; }
    .box { display: inline-block; width: 10px; height: 10px; border: 1px solid #000; margin-right: 4px; vertical-align: -1px; }
    .box.on { background: #000; }
    .block { border: 1px solid #333; padding: 8px 10px; margin-top: 8px; min-height: 46px; }
    .sect { margin-top: 16px; padding-top: 10px; border-top: 1px solid #bbb; }
    .sect:first-of-type { border-top: 0; }
    .cols { display: flex; gap: 22px; }
    .cols > div { flex: 1; }
    .recep { border: 1px solid #000; padding: 10px 12px; margin-top: 22px; }
    .recep .fld { margin-bottom: 5px; }
    .sign { display: flex; gap: 34px; margin-top: 26px; }
    .sign > div { flex: 1; border-top: 1px solid #000; padding-top: 5px; font-size: 11px; }
    .meta { text-align: center; color: #666; font-size: 10px; margin-top: 20px; border-top: 1px dashed #aaa; padding-top: 8px; }
    .actions { max-width: 800px; margin: 0 auto 14px; text-align: right; }
    .actions button, .actions a { font: inherit; padding: 7px 15px; border-radius: 5px; border: 1px solid #0f8a7e; background: #0f8a7e; color: #fff; cursor: pointer; text-decoration: none; display: inline-block; }
    .actions a { background: #fff; color: #0f8a7e; }
    .stat { display: inline-block; padding: 2px 9px; border: 1px solid #000; font-size: 10px; font-weight: bold; letter-spacing: .5px; }
    @media print {
        body { background: #fff; padding: 0; font-size: 11px; }
        .sheet { box-shadow: none; max-width: none; padding: 0 0 14px; margin: 0; }
        .actions { display: none; }
        .page-break { page-break-before: always; }
    }
</style>
</head>
<body>

<div class="actions">
    <a href="outpatient-form.php?visit_id=<?php echo (int) $visitId; ?>">Back</a>
    <button type="button" onclick="window.print()">Print</button>
</div>

<div class="sheet">
    <div class="hdr">
        <img src="<?php echo hms_e($assetBase . '/assets/images/baynax-logo-full-light.png'); ?>" alt="" onerror="this.style.display='none'">
        <div class="org"><?php echo hms_e(strtoupper(HMS_BRAND_NAME)); ?></div>
        <div class="tag"><?php echo hms_e(HMS_BRAND_SLOGAN); ?></div>
    </div>

    <h1>OUTPATIENT FORM</h1>

    <div class="fld">
        <span class="lbl">Consultant Doctor:</span><?php echo pf_inline($form['consultant_doctor'], '230px'); ?>
        <span class="lbl">Department:</span>
        <span class="cb"><span class="box<?php echo (string) $form['department_unit'] === 'Surgical' ? ' on' : ''; ?>"></span>Surgical</span>
        <span class="cb"><span class="box<?php echo (string) $form['department_unit'] === 'Medical' ? ' on' : ''; ?>"></span>Medical</span>
        <span class="cb"><span class="box<?php echo (string) $form['department_unit'] === 'OBGYN' ? ' on' : ''; ?>"></span>OBGYN</span>
    </div>

    <div class="fld">
        <span class="lbl">Vitals:</span>
        Pulse:<?php echo pf_inline($form['vital_pulse'], '60px'); ?>
        BP:<?php echo pf_inline($form['vital_bp'], '70px'); ?>
        RR:<?php echo pf_inline($form['vital_rr'], '55px'); ?>
        SPO2:<?php echo pf_inline($form['vital_spo2'], '55px'); ?>
        Temp:<?php echo pf_inline($form['vital_temp'], '55px'); ?>
        Pain Score:<?php echo pf_inline($form['vital_pain_score'], '55px'); ?>
    </div>

    <div class="sect">
        <div class="lbl">Presenting Complaints:</div>
        <div class="block"><?php echo pf_line($form['presenting_complaints']); ?></div>
    </div>

    <div class="sect">
        <div class="fld">
            <span class="lbl">Medical History:</span>
            <?php foreach ($groups['medical_history']['fields'] as $field => $label) { echo pf_box($form, $field, $label); } ?>
        </div>
        <div class="fld"><span class="lbl">Details:</span></div>
        <div class="block"><?php echo pf_line($form['mh_details']); ?></div>

        <div class="fld" style="margin-top:8px;"><span class="lbl">Surgical History:</span></div>
        <div class="block"><?php echo pf_line($form['surgical_history']); ?></div>
    </div>

    <div class="sect">
        <div class="fld">
            G:<?php echo pf_inline($form['obs_g'], '40px'); ?>
            P:<?php echo pf_inline($form['obs_p'], '40px'); ?>
            A:<?php echo pf_inline($form['obs_a'], '40px'); ?>
            LMP:<?php echo pf_inline($form['obs_lmp'] ? date('d M Y', strtotime($form['obs_lmp'])) : '', '110px'); ?>
            GA:<?php echo pf_inline($form['obs_ga'], '80px'); ?>
            <span class="lbl">Menopause:</span>
            <span class="cb"><span class="box<?php echo pf_yesno($form, 'obs_menopause', 'Yes') ? ' on' : ''; ?>"></span>Yes</span>
            <span class="cb"><span class="box<?php echo pf_yesno($form, 'obs_menopause', 'No') ? ' on' : ''; ?>"></span>No</span>
        </div>
        <div class="fld"><span class="lbl">Obstetric History:</span></div>
        <div class="block"><?php echo pf_line($form['obstetric_history']); ?></div>
    </div>

    <div class="sect">
        <div class="fld">
            <span class="lbl">Family History:</span>
            <?php foreach ($groups['family_history']['fields'] as $field => $label) { echo pf_box($form, $field, $label); } ?>
        </div>
        <div class="fld"><span class="lbl">Other:</span></div>
        <div class="block"><?php echo pf_line($form['fh_other']); ?></div>
    </div>

    <div class="sect">
        <div class="fld">
            <span class="lbl">Nutritional Status &mdash; Diet:</span>
            <?php foreach ($groups['diet']['fields'] as $field => $label) { echo pf_box($form, $field, $label); } ?>
        </div>
        <div class="fld">
            <span class="lbl">Appetite:</span><?php echo pf_inline($form['appetite'], '90px'); ?>
            MAC:<?php echo pf_inline($form['anthro_mac'], '55px'); ?>
            TSF:<?php echo pf_inline($form['anthro_tsf'], '55px'); ?>
            BMI:<?php echo pf_inline($form['anthro_bmi'], '55px'); ?>
            Cachexia:<?php echo pf_inline($form['anthro_cachexia'], '70px'); ?>
        </div>
        <div class="fld">
            <span class="lbl">Recent Weight loss/Weight gain:</span><?php echo pf_inline($form['weight_change'], '90px'); ?>
        </div>
        <div class="fld"><span class="lbl">Dietary Requirements/Prescriptions:</span><?php echo pf_inline($form['dietary_requirements'], '330px'); ?></div>
        <div class="fld"><span class="lbl">Dietary Restrictions:</span><?php echo pf_inline($form['dietary_restrictions'], '380px'); ?></div>
        <div class="fld"><span class="lbl">Food/Drug Allergies:</span><?php echo pf_inline($form['food_drug_allergies'], '390px'); ?></div>
    </div>

    <div class="sect">
        <div class="lbl">Detailed History and Clinical Findings:</div>
        <div class="block" style="min-height:120px;"><?php echo pf_line($form['clinical_findings']); ?></div>
    </div>

    <div class="sect">
        <div class="lbl">Investigations:</div>
        <div class="fld" style="margin-top:6px;"><span class="lbl">Labs:</span></div>
        <div class="block"><?php echo pf_line($form['investigations_labs']); ?></div>
        <div class="fld" style="margin-top:8px;"><span class="lbl">Imaging:</span></div>
        <div class="block"><?php echo pf_line($form['investigations_imaging']); ?></div>
    </div>

    <div class="sect">
        <div class="fld">
            <span class="lbl">Plan of management:</span>
            <?php foreach ($groups['plan']['fields'] as $field => $label) { echo pf_box($form, $field, $label); } ?>
        </div>
        <?php if (trim((string) $form['plan_notes']) !== '') { ?>
            <div class="block"><?php echo pf_line($form['plan_notes']); ?></div>
        <?php } ?>
    </div>
</div>

<div class="sheet page-break">
    <?php if (hms_inpatient_enabled()) { ?>
    <div class="fld">
        <span class="lbl">To admit:</span>
        <span class="cb"><span class="box<?php echo pf_yesno($form, 'to_admit', 'Yes') ? ' on' : ''; ?>"></span>Yes</span>
        <span class="cb"><span class="box<?php echo pf_yesno($form, 'to_admit', 'No') ? ' on' : ''; ?>"></span>No</span>
        &nbsp;<span class="lbl">Unit:</span>
        <?php foreach (array('Surgical', 'Medical', 'Ob/Gyn', 'Ward', 'ICU') as $unit) { ?>
            <span class="cb"><span class="box<?php echo (string) $form['admit_unit'] === $unit ? ' on' : ''; ?>"></span><?php echo hms_e($unit); ?></span>
        <?php } ?>
    </div>

    <div class="fld" style="margin-top:16px;">
        <span class="lbl">Admitting doctor:</span><?php echo pf_inline($form['admitting_doctor'], '300px'); ?>
        <span class="lbl">Signature:</span><?php echo pf_inline('', '150px'); ?>
    </div>
    <?php } else { ?>
    <div class="fld">
        <span class="lbl">Doctor:</span><?php echo pf_inline($visit['doctorName'] ?? '', '300px'); ?>
        <span class="lbl">Signature:</span><?php echo pf_inline('', '150px'); ?>
    </div>
    <?php } ?>

    <div class="fld" style="margin-top:16px;">
        <span class="lbl">Payment Confirmed:</span>
        <span class="cb"><span class="box<?php echo $feePaid ? ' on' : ''; ?>"></span>Yes</span>
        <span class="cb"><span class="box<?php echo $feePaid ? '' : ' on'; ?>"></span>No</span>
        <?php if ($invoice) { ?>
            &nbsp;<span class="stat"><?php echo hms_e($invoice['invoice_no']); ?> &middot; <?php echo hms_e(hms_money($invoice['total_amount'])); ?></span>
        <?php } ?>
        &nbsp;<span class="lbl">Cashier's Signature:</span><?php echo pf_inline('', '140px'); ?>
    </div>

    <div class="recep">
        <div class="fld">
            <span class="lbl">Patient Name:</span><?php echo pf_inline($patientName, '250px'); ?>
            <span class="lbl">Patient ID:</span><?php echo pf_inline($visit['patient_number'], '110px'); ?>
            <span class="lbl">Age/Gender:</span><?php echo pf_inline(trim($visit['age'] . ' / ' . $visit['gender'], ' /'), '90px'); ?>
        </div>
        <div class="fld">
            <span class="lbl">Address:</span><?php echo pf_inline($visit['address'], '170px'); ?>
            <span class="lbl">Visit type:</span><?php echo pf_inline($visit['visit_type'], '100px'); ?>
            <span class="lbl">Date:</span><?php echo pf_inline(date('d M Y', strtotime($visit['visit_date'])), '100px'); ?>
            <span class="lbl">Department:</span><?php echo pf_inline($visit['department_name'], '110px'); ?>
        </div>
        <div class="fld">
            <span class="lbl">Next of Kin:</span><?php echo pf_inline($visit['emergency_contact_name'], '160px'); ?>
            <span class="lbl">Mobile Number:</span><?php echo pf_inline($visit['emergency_contact_phone'], '130px'); ?>
            <span class="lbl">Relationship:</span><?php echo pf_inline($kinRelationship, '130px'); ?>
        </div>
    </div>

    <div class="sign">
        <div>Doctor's Signature</div>
        <div>Date</div>
    </div>

    <div class="meta">
        Visit <?php echo hms_e($visit['visit_number']); ?> &middot;
        Form <?php echo hms_e($form['status']); ?>
        <?php if (!empty($form['completed_at'])) { ?>
            &middot; completed <?php echo hms_e(date('d M Y H:i', strtotime($form['completed_at']))); ?>
        <?php } ?>
        &middot; printed <?php echo hms_e(date('d M Y H:i')); ?>
    </div>
</div>

</body>
</html>
