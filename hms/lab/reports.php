<?php
session_start();
include 'include/config.php';
hms_require_role('laboratory-technician', 'logout.php');
hms_redirect('../laboratory-technician/reports.php');
