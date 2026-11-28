<?php
/**
 * Retired: an old copy of consultation.php that nothing links to. Kept as a
 * redirect stub so an old bookmark still lands on the live consultation page.
 */
$visitId = isset($_GET['visit_id']) ? (int) $_GET['visit_id'] : 0;
header('Location: ' . ($visitId > 0 ? 'consultation.php?visit_id=' . $visitId : 'queue.php'));
exit;
