<?php
session_start();
include 'include/config.php';
hms_require_role('admin', 'logout.php');
/* Manager reaches the admin area but only where it has been granted. */
hms_require_admin_access($con, 'inpatient.view');

$stats = array(
    'admitted' => (int) hms_scalar($con, "SELECT COUNT(*) FROM admissions WHERE status='Admitted'"),
    'transferred' => (int) hms_scalar($con, "SELECT COUNT(*) FROM admissions WHERE status='Transferred'"),
    'available_beds' => (int) hms_scalar($con, "SELECT COUNT(*) FROM beds WHERE status='Available'"),
    'occupied_beds' => (int) hms_scalar($con, "SELECT COUNT(*) FROM beds WHERE status='Occupied'"),
    'today_admissions' => (int) hms_scalar($con, "SELECT COUNT(*) FROM admissions WHERE DATE(admitted_at)=CURDATE()")
);
$rows = hms_fetch_all($con, "SELECT a.id,a.admission_no,a.admitted_at,a.status,a.admission_diagnosis,p.patient_number,p.first_name,p.last_name,d.doctorName,w.name ward,r.room_no,b.bed_no
FROM admissions a JOIN patients p ON p.id=a.patient_id LEFT JOIN doctors d ON d.id=a.doctor_id LEFT JOIN wards w ON w.id=a.ward_id LEFT JOIN beds b ON b.id=a.bed_id LEFT JOIN rooms r ON r.id=b.room_id
WHERE a.status IN ('Admitted','Transferred') ORDER BY a.admitted_at DESC LIMIT 50");
$wards = hms_fetch_all($con, "SELECT w.id,w.name,w.code,COUNT(b.id) beds,SUM(CASE WHEN b.status='Occupied' THEN 1 ELSE 0 END) occupied FROM wards w LEFT JOIN rooms r ON r.ward_id=w.id LEFT JOIN beds b ON b.room_id=r.id WHERE w.status='Active' GROUP BY w.id ORDER BY w.name");
hms_layout_header('Inpatient Management','admin','inpatient');
?>
<div class="hms-page-title"><div><h1>Inpatient Management</h1><p class="text-muted mb-0">Admissions, wards, beds, transfers and discharge workflow.</p></div><a class="btn btn-primary" href="../receptionist/inpatient-admit.php"><i class="bi bi-person-plus me-1"></i>New Admission</a></div>
<div class="row g-3 mb-4">
<?php foreach(array(array('admitted','Current Inpatients','bi-hospital'),array('today_admissions',"Today's Admissions",'bi-person-plus'),array('available_beds','Available Beds','bi-check-circle'),array('occupied_beds','Occupied Beds','bi-person-fill')) as $c){ ?><div class="col-12 col-sm-6 col-xl-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi <?php echo $c[2]; ?>"></i></span><div class="value"><?php echo (int)$stats[$c[0]]; ?></div><div class="label"><?php echo hms_e($c[1]); ?></div></div></div><?php } ?>
</div>
<div class="row g-3">
<div class="col-xl-8"><div class="hms-card p-3"><div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0">Current Inpatients</h2><a class="btn btn-sm btn-outline-primary" href="../receptionist/inpatient-admit.php">Admit Patient</a></div><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Admission</th><th>Patient</th><th>Ward / Bed</th><th>Doctor</th><th>Status</th><th>Date</th></tr></thead><tbody><?php if(!$rows){ ?><tr><td colspan="6" class="text-center text-muted py-4">No current inpatients.</td></tr><?php } foreach($rows as $r){ ?><tr><td><strong><?php echo hms_e($r['admission_no'] ?: ('ADM-'.$r['id'])); ?></strong></td><td><?php echo hms_e(trim($r['first_name'].' '.$r['last_name'])); ?><br><small class="text-muted"><?php echo hms_e($r['patient_number']); ?></small></td><td><?php echo hms_e($r['ward'] ?: 'Not assigned'); ?><br><small><?php echo hms_e($r['room_no'].' / '.$r['bed_no']); ?></small></td><td><?php echo hms_e($r['doctorName'] ?: 'Not assigned'); ?></td><td><span class="badge text-bg-primary"><?php echo hms_e($r['status']); ?></span></td><td><?php echo hms_e($r['admitted_at']); ?></td></tr><?php } ?></tbody></table></div></div></div>
<div class="col-xl-4"><div class="hms-card p-3"><h2 class="h5 mb-3">Ward Occupancy</h2><?php foreach($wards as $w){ $beds=(int)$w['beds']; $occ=(int)$w['occupied']; $pct=$beds?round($occ/$beds*100):0; ?><div class="mb-3"><div class="d-flex justify-content-between"><strong><?php echo hms_e($w['name']); ?></strong><span><?php echo $occ; ?>/<?php echo $beds; ?></span></div><div class="progress mt-2" style="height:7px"><div class="progress-bar" style="width:<?php echo $pct; ?>%"></div></div></div><?php } if(!$wards){ ?><p class="text-muted mb-0">Create wards and beds before admitting patients.</p><?php } ?><hr><a class="btn btn-outline-secondary w-100" href="crud.php?module=rooms">Manage Rooms & Beds</a></div></div>
</div>
<?php hms_layout_footer(); ?>
