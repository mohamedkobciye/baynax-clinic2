<?php
session_start(); include 'include/config.php'; hms_require_role('receptionist','logout.php');
$staffName=hms_current_user_name($con,'receptionist');
$stats=array(
'patients'=>(int)hms_scalar($con,'SELECT COUNT(*) FROM patients'),
'today_visits'=>hms_table_exists($con,'patient_visits')?(int)hms_scalar($con,'SELECT COUNT(*) FROM patient_visits WHERE DATE(visit_date)=CURDATE()'):0,
'waiting'=>hms_table_exists($con,'patient_visits')?(int)hms_scalar($con,'SELECT COUNT(*) FROM patient_visits WHERE DATE(visit_date)=CURDATE() AND status="Waiting"'):0,
'urgent'=>hms_table_exists($con,'patient_visits')?(int)hms_scalar($con,'SELECT COUNT(*) FROM patient_visits WHERE DATE(visit_date)=CURDATE() AND priority IN ("Urgent","Critical") AND status NOT IN ("Completed","Cancelled")'):0);
hms_layout_header('Receptionist Dashboard','receptionist','dashboard');
?>
<div class="hms-page-title"><div><h1>Welcome, <?php echo hms_e($staffName); ?></h1><p class="text-muted mb-0">Patient registration, check-in and queue management.</p></div><a class="btn btn-primary" href="register-patient.php"><i class="bi bi-person-plus me-1"></i>Register Patient</a></div>
<div class="row g-3 mb-4"><?php foreach(array('patients'=>array('Patients','bi-people'),'today_visits'=>array("Today's Visits",'bi-calendar-day'),'waiting'=>array('Waiting','bi-hourglass-split'),'urgent'=>array('Urgent / Critical','bi-exclamation-triangle')) as $k=>$v){ ?><div class="col-12 col-sm-6 col-xl-3"><div class="hms-card hms-stat"><span class="icon"><i class="bi <?php echo hms_e($v[1]); ?>"></i></span><div class="value"><?php echo hms_e($stats[$k]); ?></div><div class="label"><?php echo hms_e($v[0]); ?></div></div></div><?php } ?></div>
<div class="hms-card p-4"><h2 class="h5">Quick Actions</h2><div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-primary" href="patients.php">Search Patient</a><a class="btn btn-outline-primary" href="register-patient.php">New Patient</a><a class="btn btn-outline-primary" href="check-in.php">Check-in</a></div></div>
<?php hms_layout_footer(); ?>
