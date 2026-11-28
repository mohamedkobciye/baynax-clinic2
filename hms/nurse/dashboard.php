<?php
/**
 * Nurse: the inpatient dashboard.
 *
 * Answers the questions a nurse actually asks at the start of a shift: how many
 * patients are in, where are they, is there a free bed, who came in today, and
 * who has not been observed for a while.
 */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$staffName = hms_current_user_name($con, 'nurse');
$stats = hms_inpatient_stats($con);
$wards = hms_inpatient_ward_breakdown($con);
$recent = hms_inpatient_admissions($con, 0, 8);

/* Patients with no observation in the last eight hours, longest first. This is
   the one thing on the page that is a task rather than a number. */
$overdue = hms_fetch_all(
    $con,
    'SELECT a.id, a.admission_no, p.patient_number, p.first_name, p.last_name,
            w.name AS ward_name, b.bed_no,
            (SELECT n.created_at FROM nurse_notes n WHERE n.admission_id = a.id ORDER BY n.id DESC LIMIT 1) AS last_observation
     FROM admissions a
     JOIN patients p ON p.id = a.patient_id
     LEFT JOIN wards w ON w.id = a.ward_id
     LEFT JOIN beds b ON b.id = a.bed_id
     WHERE a.status IN ("Admitted","Transferred")
     HAVING last_observation IS NULL OR last_observation < DATE_SUB(NOW(), INTERVAL 8 HOUR)
     ORDER BY last_observation IS NOT NULL, last_observation ASC
     LIMIT 8'
);

$dueMedication = 0;
if (hms_table_exists($con, 'inpatient_medications')) {
    $dueMedication = (int) hms_scalar(
        $con,
        'SELECT COUNT(*) FROM inpatient_medications m
          JOIN admissions a ON a.id = m.admission_id AND a.status IN ("Admitted","Transferred")
          WHERE m.status = "Ordered"'
    );
}

/* Ward cards get a colour each so the same ward reads the same everywhere. */
$wardTone = array(
    'Surgical Ward' => array('#0f8a7e', 'bi-scissors'),
    'Medical Ward' => array('#0b8a5f', 'bi-heart-pulse'),
    'Ob/Gyn Ward' => array('#b4308a', 'bi-gender-female'),
    'ICU' => array('#c2410c', 'bi-activity')
);

hms_layout_header('Nurse Dashboard', 'nurse', 'dashboard');
?>
<style>
    .nd-stat .value { font-size: 26px; }
    .nd-ward { border-top: 4px solid var(--tone, #0f8a7e); }
    .nd-ward h3 { font-size: 15px; margin: 0 0 2px; color: #053b3a; }
    .nd-ward .sub { font-size: 12px; color: #7b8794; margin-bottom: 12px; }
    .nd-ward .big { font-size: 30px; font-weight: 700; line-height: 1; color: var(--tone, #0f8a7e); }
    .nd-ward .beds { font-size: 12px; color: #52606d; }
    .nd-bar { height: 7px; border-radius: 4px; background: #e4e7eb; overflow: hidden; margin-top: 10px; }
    .nd-bar span { display: block; height: 100%; background: var(--tone, #0f8a7e); }
    .nd-meta { font-size: 12px; color: #7b8794; }
    .nd-full { color: #b91c1c; font-weight: 600; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Welcome, <?php echo hms_e($staffName); ?></h1>
        <p class="text-muted mb-0">Inpatient overview for <?php echo hms_e(date('l, d M Y')); ?></p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="wards.php"><i class="bi bi-building me-1"></i>Wards &amp; Beds</a>
        <a class="btn btn-primary" href="inpatient.php"><i class="bi bi-people me-1"></i>Inpatients</a>
    </div>
</div>

<!-- Hospital-wide -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-hospital"></i></span>
            <div class="value"><?php echo (int) $stats['inpatients']; ?></div>
            <div class="label">Total Inpatients</div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-person-fill"></i></span>
            <div class="value"><?php echo (int) $stats['occupied']; ?></div>
            <div class="label">Occupied Beds</div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-check-circle"></i></span>
            <div class="value"><?php echo (int) $stats['available']; ?></div>
            <div class="label">Available Beds</div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-pie-chart"></i></span>
            <div class="value"><?php echo (int) $stats['occupancy']; ?>%</div>
            <div class="label">Occupancy</div>
        </div>
    </div>
</div>

<!-- Movement and workload -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-box-arrow-in-right"></i></span>
            <div class="value"><?php echo (int) $stats['admitted_today']; ?></div>
            <div class="label">Admitted Today</div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-box-arrow-right"></i></span>
            <div class="value"><?php echo (int) $stats['discharged_today']; ?></div>
            <div class="label">Discharged Today</div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-hourglass-split"></i></span>
            <div class="value"><?php echo (int) $stats['awaiting_bed']; ?></div>
            <div class="label">Waiting for a Bed</div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="hms-card hms-stat nd-stat">
            <span class="icon"><i class="bi bi-tools"></i></span>
            <div class="value"><?php echo (int) $stats['maintenance']; ?></div>
            <div class="label">Beds in Maintenance</div>
        </div>
    </div>
</div>

<?php if ($stats['critical'] > 0 || $dueMedication > 0) { ?>
    <div class="row g-3 mb-4">
        <?php if ($stats['critical'] > 0) { ?>
            <div class="col-md-6">
                <div class="alert alert-danger d-flex align-items-center gap-2 mb-0">
                    <i class="bi bi-exclamation-octagon-fill"></i>
                    <div>
                        <strong><?php echo (int) $stats['critical']; ?> critical admission request<?php echo $stats['critical'] === 1 ? '' : 's'; ?></strong>
                        waiting for a bed.
                        <a href="../receptionist/inpatient-admit.php">Assign now</a>.
                    </div>
                </div>
            </div>
        <?php } ?>
        <?php if ($dueMedication > 0) { ?>
            <div class="col-md-6">
                <div class="alert alert-warning d-flex align-items-center gap-2 mb-0">
                    <i class="bi bi-capsule"></i>
                    <div><strong><?php echo (int) $dueMedication; ?> medication order<?php echo $dueMedication === 1 ? '' : 's'; ?></strong> not yet given.</div>
                </div>
            </div>
        <?php } ?>
    </div>
<?php } ?>

<!-- One card per ward -->
<h2 class="h5 mb-3">Wards</h2>
<div class="row g-3 mb-4">
    <?php foreach ($wards as $ward) {
        $tone = isset($wardTone[$ward['name']]) ? $wardTone[$ward['name']] : array('#52606d', 'bi-building');
        $beds = (int) $ward['occupied'] + (int) $ward['available'];
        $full = $beds > 0 && (int) $ward['available'] === 0;
    ?>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="hms-card nd-ward p-4 h-100" style="--tone: <?php echo hms_e($tone[0]); ?>;">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <h3><i class="bi <?php echo hms_e($tone[1]); ?> me-1"></i><?php echo hms_e($ward['name']); ?></h3>
                        <div class="sub">
                            <?php echo hms_e($ward['gender_type']); ?>
                            &middot; <?php echo (int) $ward['room_count']; ?> room<?php echo (int) $ward['room_count'] === 1 ? '' : 's'; ?>
                        </div>
                    </div>
                    <div class="text-end">
                        <div class="big"><?php echo (int) $ward['inpatients']; ?></div>
                        <div class="nd-meta">inpatients</div>
                    </div>
                </div>

                <div class="beds">
                    <?php echo (int) $ward['occupied']; ?> of <?php echo (int) $beds; ?> beds occupied
                    <?php if ((int) $ward['maintenance'] > 0) { ?>
                        &middot; <?php echo (int) $ward['maintenance']; ?> closed
                    <?php } ?>
                </div>
                <div class="nd-bar"><span style="width: <?php echo (int) $ward['occupancy']; ?>%;"></span></div>

                <div class="d-flex justify-content-between align-items-center mt-2">
                    <span class="nd-meta">
                        <?php if ($full) { ?>
                            <span class="nd-full">Ward full</span>
                        <?php } else { ?>
                            <?php echo (int) $ward['available']; ?> free
                        <?php } ?>
                        <?php if ((int) $ward['admitted_today'] > 0) { ?>
                            &middot; <?php echo (int) $ward['admitted_today']; ?> in today
                        <?php } ?>
                    </span>
                    <a class="btn btn-sm btn-outline-secondary" href="inpatient.php?ward_id=<?php echo (int) $ward['id']; ?>">View</a>
                </div>
            </div>
        </div>
    <?php } ?>

    <?php if (!$wards) { ?>
        <div class="col-12">
            <div class="hms-card p-4">
                <h3 class="h6">No wards set up yet</h3>
                <p class="text-muted mb-3">Create your wards, rooms and beds before patients can be admitted.</p>
                <a class="btn btn-primary" href="wards.php"><i class="bi bi-building me-1"></i>Set Up Wards</a>
            </div>
        </div>
    <?php } ?>
</div>

<div class="row g-3">
    <div class="col-xl-7">
        <div class="hms-card p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Recent Admissions</h2>
                <a class="btn btn-sm btn-outline-secondary" href="inpatient.php">All inpatients</a>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Patient</th><th>Ward / Bed</th><th>Doctor</th><th class="text-end">Day</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $row) { ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?php echo hms_e(trim($row['first_name'] . ' ' . $row['last_name'])); ?></div>
                                <small class="text-muted"><?php echo hms_e($row['patient_number']); ?> &middot; <?php echo hms_e($row['age']); ?>/<?php echo hms_e($row['gender']); ?></small>
                            </td>
                            <td>
                                <?php echo hms_e($row['ward_name'] ?: 'Unassigned'); ?><br>
                                <small class="text-muted"><?php echo hms_e(($row['room_no'] ?: '—') . ' / ' . ($row['bed_no'] ?: '—')); ?></small>
                            </td>
                            <td><?php echo hms_e($row['doctorName'] ?: 'Not assigned'); ?></td>
                            <td class="text-end"><?php echo (int) $row['days_in'] + 1; ?></td>
                            <td class="text-end">
                                <a class="btn btn-sm btn-primary" href="admission.php?admission_id=<?php echo (int) $row['id']; ?>">Open</a>
                            </td>
                        </tr>
                    <?php } ?>
                    <?php if (!$recent) { ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No patients are currently admitted.</td></tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-xl-5">
        <div class="hms-card p-4 h-100">
            <h2 class="h5 mb-1">Observations Due</h2>
            <p class="text-muted small">Nobody has recorded vitals for these patients in the last eight hours.</p>
            <?php foreach ($overdue as $row) { ?>
                <div class="d-flex justify-content-between align-items-center border-bottom py-2">
                    <div>
                        <div class="fw-semibold"><?php echo hms_e(trim($row['first_name'] . ' ' . $row['last_name'])); ?></div>
                        <small class="text-muted">
                            <?php echo hms_e($row['ward_name'] ?: 'Unassigned'); ?> &middot; Bed <?php echo hms_e($row['bed_no'] ?: '—'); ?>
                            &middot;
                            <?php if ($row['last_observation']) { ?>
                                last <?php echo hms_e(date('d M H:i', strtotime($row['last_observation']))); ?>
                            <?php } else { ?>
                                <span class="text-danger">never observed</span>
                            <?php } ?>
                        </small>
                    </div>
                    <a class="btn btn-sm btn-outline-primary" href="admission.php?admission_id=<?php echo (int) $row['id']; ?>#vitals">Record</a>
                </div>
            <?php } ?>
            <?php if (!$overdue) { ?>
                <div class="text-center text-muted py-4">
                    <i class="bi bi-check2-circle fs-3 d-block mb-2"></i>
                    Every inpatient has been observed in the last eight hours.
                </div>
            <?php } ?>
        </div>
    </div>
</div>
<?php hms_layout_footer(); ?>
