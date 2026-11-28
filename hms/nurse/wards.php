<?php
/**
 * Nurse: wards, rooms and beds.
 *
 * The physical hospital. A bed map per ward showing what is free, what is
 * occupied and by whom, plus full add/edit/retire for the structure itself.
 *
 * Deleting is deliberately not offered. A bed that has held a patient is part
 * of that patient's record, so structure is retired rather than removed.
 */
session_start();
include 'include/config.php';
hms_require_role('nurse', 'logout.php');

$nurseId = (int) $_SESSION['id'];
$wardId = hms_int(hms_get('ward_id'));
$self = 'wards.php' . ($wardId > 0 ? '?ward_id=' . $wardId : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = (string) hms_post('action');

    /** Parse a money field; null when unusable. */
    $money = function ($raw) {
        $raw = trim(str_replace(',', '', (string) $raw));
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        $value = round((float) $raw, 2);
        return $value < 0 ? null : $value;
    };

    if ($action === 'save_ward') {
        $id = hms_int(hms_post('ward_id_field'));
        $name = trim((string) hms_post('name'));
        $code = trim((string) hms_post('code'));
        $gender = hms_post('gender_type', 'Mixed');
        if (!in_array($gender, array('Mixed', 'Male', 'Female'), true)) {
            $gender = 'Mixed';
        }
        $floor = trim((string) hms_post('floor'));
        $status = hms_post('status') === 'Inactive' ? 'Inactive' : 'Active';

        if ($name === '') {
            hms_flash('danger', 'Give the ward a name.');
            hms_redirect($self);
        }
        $clash = $id > 0
            ? hms_fetch_one($con, 'SELECT id FROM wards WHERE name = ? AND id <> ? LIMIT 1', 'si', array($name, $id))
            : hms_fetch_one($con, 'SELECT id FROM wards WHERE name = ? LIMIT 1', 's', array($name));
        if ($clash) {
            hms_flash('danger', 'A ward called "' . $name . '" already exists.');
            hms_redirect($self);
        }

        if ($id > 0) {
            hms_execute(
                $con,
                'UPDATE wards SET name = ?, code = NULLIF(?, ""), gender_type = ?, floor = NULLIF(?, ""), status = ? WHERE id = ?',
                'sssssi',
                array($name, $code, $gender, $floor, $status, $id)
            );
            hms_flash('success', 'Ward "' . $name . '" updated.');
        } else {
            hms_execute(
                $con,
                'INSERT INTO wards(name, code, gender_type, floor, status) VALUES(?, NULLIF(?, ""), ?, NULLIF(?, ""), ?)',
                'sssss',
                array($name, $code, $gender, $floor, $status)
            );
            $id = (int) mysqli_insert_id($con);
            hms_flash('success', 'Ward "' . $name . '" created.');
        }
        hms_log_audit($con, 'nurse', $nurseId, 'ward_saved', 'wards', $id, $name . ' saved.');
        hms_redirect($self);
    }

    if ($action === 'save_room') {
        $id = hms_int(hms_post('room_id_field'));
        $roomNo = trim((string) hms_post('room_no'));
        $ward = hms_int(hms_post('room_ward_id'));
        $type = trim((string) hms_post('room_type'));
        $floor = trim((string) hms_post('room_floor'));
        $rate = $money(hms_post('daily_rate'));
        $status = hms_post('room_status') === 'Inactive' ? 'Inactive' : 'Active';

        if ($roomNo === '' || $ward <= 0) {
            hms_flash('danger', 'A room number and a ward are required.');
            hms_redirect($self);
        }
        $clash = $id > 0
            ? hms_fetch_one($con, 'SELECT id FROM rooms WHERE room_no = ? AND id <> ? LIMIT 1', 'si', array($roomNo, $id))
            : hms_fetch_one($con, 'SELECT id FROM rooms WHERE room_no = ? LIMIT 1', 's', array($roomNo));
        if ($clash) {
            hms_flash('danger', 'Room "' . $roomNo . '" already exists.');
            hms_redirect($self);
        }

        if ($id > 0) {
            $current = hms_fetch_one($con, 'SELECT daily_rate FROM rooms WHERE id = ? LIMIT 1', 'i', array($id));
            hms_execute(
                $con,
                'UPDATE rooms SET room_no = ?, ward_id = ?, room_type = NULLIF(?, ""), floor = NULLIF(?, ""), daily_rate = ?, status = ? WHERE id = ?',
                'sissdsi',
                array($roomNo, $ward, $type, $floor, $rate === null ? (float) $current['daily_rate'] : $rate, $status, $id)
            );
            hms_flash('success', 'Room ' . $roomNo . ' updated.');
        } else {
            hms_execute(
                $con,
                'INSERT INTO rooms(ward_id, room_no, room_type, floor, daily_rate, status) VALUES(?, ?, NULLIF(?, ""), NULLIF(?, ""), ?, ?)',
                'isssds',
                array($ward, $roomNo, $type, $floor, $rate === null ? 0.00 : $rate, $status)
            );
            $id = (int) mysqli_insert_id($con);

            /* Creating a room with beds in one step, because a room with no
               beds is useless and nobody wants to add six beds by hand. */
            $bedCount = (int) hms_post('bed_count');
            for ($i = 1; $i <= min(20, max(0, $bedCount)); $i++) {
                hms_execute($con, 'INSERT INTO beds(room_id, bed_no, status) VALUES(?, ?, "Available")', 'is', array($id, $roomNo . '-' . $i));
            }
            hms_flash('success', 'Room ' . $roomNo . ' created' . ($bedCount > 0 ? ' with ' . min(20, $bedCount) . ' beds.' : '.'));
        }
        hms_log_audit($con, 'nurse', $nurseId, 'room_saved', 'rooms', $id, 'Room ' . $roomNo . ' saved.');
        hms_redirect($self);
    }

    if ($action === 'add_beds') {
        $roomId = hms_int(hms_post('room_id'));
        $count = min(20, max(1, (int) hms_post('bed_count')));
        $room = hms_fetch_one($con, 'SELECT id, room_no FROM rooms WHERE id = ? LIMIT 1', 'i', array($roomId));
        if (!$room) {
            hms_flash('danger', 'That room no longer exists.');
            hms_redirect($self);
        }

        /* Continue the room's own numbering rather than restarting at 1. */
        $existing = (int) hms_scalar($con, 'SELECT COUNT(*) FROM beds WHERE room_id = ?', 'i', array($roomId));
        $added = 0;
        for ($i = 1; $i <= $count; $i++) {
            $bedNo = $room['room_no'] . '-' . ($existing + $i);
            if (hms_fetch_one($con, 'SELECT id FROM beds WHERE room_id = ? AND bed_no = ? LIMIT 1', 'is', array($roomId, $bedNo))) {
                continue;
            }
            hms_execute($con, 'INSERT INTO beds(room_id, bed_no, status) VALUES(?, ?, "Available")', 'is', array($roomId, $bedNo));
            $added++;
        }
        hms_log_audit($con, 'nurse', $nurseId, 'beds_added', 'rooms', $roomId, $added . ' beds added to room ' . $room['room_no'] . '.');
        hms_flash('success', $added . ' bed' . ($added === 1 ? '' : 's') . ' added to room ' . $room['room_no'] . '.');
        hms_redirect($self);
    }

    if ($action === 'bed_status') {
        $bedId = hms_int(hms_post('bed_id'));
        $status = hms_post('bed_status');
        if (!in_array($status, array('Available', 'Maintenance'), true)) {
            hms_flash('danger', 'A bed can only be set to Available or Maintenance here.');
            hms_redirect($self);
        }

        $bed = hms_fetch_one(
            $con,
            'SELECT b.id, b.bed_no, b.status,
                    (SELECT COUNT(*) FROM admissions a WHERE a.bed_id = b.id AND a.status IN ("Admitted","Transferred")) AS occupied_by
             FROM beds b WHERE b.id = ? LIMIT 1',
            'i',
            array($bedId)
        );
        if (!$bed) {
            hms_flash('danger', 'That bed no longer exists.');
            hms_redirect($self);
        }
        /* Never free or close a bed with a patient in it - discharge or
           transfer them first, so the two can never disagree. */
        if ((int) $bed['occupied_by'] > 0) {
            hms_flash('warning', 'Bed ' . $bed['bed_no'] . ' has a patient in it. Transfer or discharge them first.');
            hms_redirect($self);
        }

        hms_execute($con, 'UPDATE beds SET status = ?, notes = NULLIF(?, "") WHERE id = ?', 'ssi', array($status, trim((string) hms_post('bed_notes')), $bedId));
        hms_log_audit($con, 'nurse', $nurseId, 'bed_status_changed', 'beds', $bedId, 'Bed ' . $bed['bed_no'] . ' set ' . $status . '.');
        hms_flash('success', 'Bed ' . $bed['bed_no'] . ' is now ' . strtolower($status) . '.');
        hms_redirect($self);
    }

    if ($action === 'reconcile') {
        $fixed = hms_inpatient_reconcile_beds($con);
        hms_log_audit($con, 'nurse', $nurseId, 'beds_reconciled', 'beds', null, $fixed . ' bed statuses corrected.');
        hms_flash($fixed > 0 ? 'success' : 'info', $fixed > 0
            ? $fixed . ' bed status' . ($fixed === 1 ? '' : 'es') . ' corrected to match who is actually admitted.'
            : 'Every bed status already matches who is admitted.');
        hms_redirect($self);
    }
}

$wards = hms_inpatient_ward_breakdown($con, true);
$allWards = hms_fetch_all($con, 'SELECT id, name, status FROM wards ORDER BY name');
$bedMap = hms_inpatient_bed_map($con, $wardId);
$rooms = hms_fetch_all(
    $con,
    'SELECT r.*, w.name AS ward_name,
            (SELECT COUNT(*) FROM beds b WHERE b.room_id = r.id) AS bed_count
     FROM rooms r LEFT JOIN wards w ON w.id = r.ward_id
     ' . ($wardId > 0 ? 'WHERE r.ward_id = ' . (int) $wardId : '') . '
     ORDER BY w.name, r.room_no'
);

/* Group the bed map by ward then room, for rendering. */
$grouped = array();
foreach ($bedMap as $bed) {
    $ward = $bed['ward_name'] !== null && $bed['ward_name'] !== '' ? $bed['ward_name'] : 'Unassigned';
    $grouped[$ward][$bed['room_no']][] = $bed;
}

$selectedWard = $wardId > 0 ? hms_fetch_one($con, 'SELECT * FROM wards WHERE id = ? LIMIT 1', 'i', array($wardId)) : null;

hms_layout_header('Wards & Beds', 'nurse', 'wards');
?>
<style>
    .bm-room { border: 1px solid #dbe3ec; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
    .bm-room h4 { font-size: 13px; margin: 0 0 10px; color: #053b3a; text-transform: uppercase; letter-spacing: .05em; }
    .bm-beds { display: flex; flex-wrap: wrap; gap: 8px; }
    .bm-bed { border-radius: 8px; padding: 8px 10px; min-width: 132px; font-size: 12px; border: 1px solid transparent; }
    .bm-bed .no { font-weight: 700; display: block; }
    .bm-bed.free { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
    .bm-bed.busy { background: #effaf6; border-color: #bfdbfe; color: #1e3a8a; }
    .bm-bed.closed { background: #f4f4f5; border-color: #d4d4d8; color: #52525b; }
    .bm-bed a { color: inherit; text-decoration: underline; }
    .ward-pill .nav-link { color: #334e68; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Wards &amp; Beds</h1>
        <p class="text-muted mb-0">The physical hospital: which beds exist, where they are, and who is in them.</p>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#roomModal" data-room-new><i class="bi bi-door-open me-1"></i>New Room</button>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#wardModal" data-ward-new><i class="bi bi-building-add me-1"></i>New Ward</button>
    </div>
</div>

<ul class="nav nav-pills ward-pill mb-3">
    <li class="nav-item"><a class="nav-link<?php echo $wardId === 0 ? ' active' : ''; ?>" href="wards.php">All Wards</a></li>
    <?php foreach ($wards as $w) { ?>
        <li class="nav-item">
            <a class="nav-link<?php echo $wardId === (int) $w['id'] ? ' active' : ''; ?>" href="wards.php?ward_id=<?php echo (int) $w['id']; ?>">
                <?php echo hms_e($w['name']); ?>
                <span class="badge text-bg-light border ms-1"><?php echo (int) $w['occupied']; ?>/<?php echo (int) $w['occupied'] + (int) $w['available']; ?></span>
                <?php if ((string) $w['status'] !== 'Active') { ?><span class="badge text-bg-secondary ms-1">Retired</span><?php } ?>
            </a>
        </li>
    <?php } ?>
</ul>

<!-- Ward summary -->
<div class="hms-card p-4 mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0">Ward Summary</h2>
        <form method="post" onsubmit="return confirm('Recheck every bed against who is actually admitted and correct any mismatch?');">
            <?php echo hms_csrf_field(); ?>
            <input type="hidden" name="action" value="reconcile">
            <button class="btn btn-sm btn-outline-secondary" title="Fix beds whose status disagrees with the admissions record">
                <i class="bi bi-arrow-repeat me-1"></i>Recheck Bed Status
            </button>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr><th>Ward</th><th>Code</th><th>Gender</th><th>Floor</th><th class="text-end">Rooms</th><th class="text-end">Beds</th><th class="text-end">Occupied</th><th class="text-end">Free</th><th class="text-end">Closed</th><th>Status</th><th class="text-end"></th></tr>
            </thead>
            <tbody>
            <?php foreach ($wards as $w) {
                $json = hms_e(json_encode(array(
                    'id' => (int) $w['id'], 'name' => (string) $w['name'], 'code' => (string) $w['code'],
                    'gender_type' => (string) $w['gender_type'], 'floor' => (string) $w['floor'], 'status' => (string) $w['status']
                )));
            ?>
                <tr<?php echo (string) $w['status'] !== 'Active' ? ' class="opacity-50"' : ''; ?>>
                    <td class="fw-semibold"><?php echo hms_e($w['name']); ?></td>
                    <td><?php echo hms_e($w['code'] ?: '—'); ?></td>
                    <td><?php echo hms_e($w['gender_type']); ?></td>
                    <td><?php echo hms_e($w['floor'] ?: '—'); ?></td>
                    <td class="text-end"><?php echo (int) $w['room_count']; ?></td>
                    <td class="text-end"><?php echo (int) $w['bed_count']; ?></td>
                    <td class="text-end"><?php echo (int) $w['occupied']; ?></td>
                    <td class="text-end"><?php echo (int) $w['available']; ?></td>
                    <td class="text-end"><?php echo (int) $w['maintenance']; ?></td>
                    <td><?php echo (string) $w['status'] === 'Active' ? '<span class="badge text-bg-success">Active</span>' : '<span class="badge text-bg-secondary">Retired</span>'; ?></td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-outline-secondary" data-ward-edit="<?php echo $json; ?>"><i class="bi bi-pencil"></i></button>
                    </td>
                </tr>
            <?php } ?>
            <?php if (!$wards) { ?>
                <tr><td colspan="11" class="text-center text-muted py-4">No wards yet. Create one to get started.</td></tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Bed map -->
<div class="hms-card p-4 mb-4">
    <h2 class="h5 mb-1">Bed Map<?php echo $selectedWard ? ' &mdash; ' . hms_e($selectedWard['name']) : ''; ?></h2>
    <p class="text-muted small">
        <span class="bm-bed free d-inline-block px-2 py-0">Free</span>
        <span class="bm-bed busy d-inline-block px-2 py-0 ms-1">Occupied</span>
        <span class="bm-bed closed d-inline-block px-2 py-0 ms-1">Maintenance</span>
    </p>

    <?php foreach ($grouped as $wardName => $roomsInWard) { ?>
        <?php if ($wardId === 0) { ?><h3 class="h6 mt-3"><?php echo hms_e($wardName); ?></h3><?php } ?>
        <?php foreach ($roomsInWard as $roomNo => $beds) { ?>
            <div class="bm-room">
                <div class="d-flex justify-content-between align-items-center">
                    <h4>Room <?php echo hms_e($roomNo); ?>
                        <span class="text-muted fw-normal text-lowercase"><?php echo hms_e($beds[0]['room_type'] ?: ''); ?></span>
                    </h4>
                    <form method="post" class="d-flex gap-1 align-items-center">
                        <?php echo hms_csrf_field(); ?>
                        <input type="hidden" name="action" value="add_beds">
                        <input type="hidden" name="room_id" value="<?php echo (int) $beds[0]['room_id']; ?>">
                        <input type="number" name="bed_count" class="form-control form-control-sm" style="width:70px;" min="1" max="20" value="1">
                        <button class="btn btn-sm btn-outline-secondary">Add beds</button>
                    </form>
                </div>
                <div class="bm-beds">
                    <?php foreach ($beds as $bed) {
                        $class = (string) $bed['status'] === 'Occupied' ? 'busy' : ((string) $bed['status'] === 'Maintenance' ? 'closed' : 'free');
                    ?>
                        <div class="bm-bed <?php echo $class; ?>">
                            <span class="no"><?php echo hms_e($bed['bed_no']); ?></span>
                            <?php if ((string) $bed['status'] === 'Occupied' && $bed['admission_id']) { ?>
                                <a href="admission.php?admission_id=<?php echo (int) $bed['admission_id']; ?>">
                                    <?php echo hms_e(trim($bed['first_name'] . ' ' . $bed['last_name'])); ?>
                                </a><br>
                                <?php echo hms_e($bed['age']); ?>/<?php echo hms_e($bed['gender']); ?>
                            <?php } elseif ((string) $bed['status'] === 'Maintenance') { ?>
                                Maintenance
                                <form method="post" class="mt-1">
                                    <?php echo hms_csrf_field(); ?>
                                    <input type="hidden" name="action" value="bed_status">
                                    <input type="hidden" name="bed_id" value="<?php echo (int) $bed['id']; ?>">
                                    <input type="hidden" name="bed_status" value="Available">
                                    <button class="btn btn-sm btn-outline-secondary py-0 px-1">Reopen</button>
                                </form>
                            <?php } else { ?>
                                Free
                                <form method="post" class="mt-1">
                                    <?php echo hms_csrf_field(); ?>
                                    <input type="hidden" name="action" value="bed_status">
                                    <input type="hidden" name="bed_id" value="<?php echo (int) $bed['id']; ?>">
                                    <input type="hidden" name="bed_status" value="Maintenance">
                                    <button class="btn btn-sm btn-outline-secondary py-0 px-1">Close</button>
                                </form>
                            <?php } ?>
                        </div>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>
    <?php } ?>

    <?php if (!$grouped) { ?>
        <p class="text-muted mb-0">No beds in this view. Create a room to add beds.</p>
    <?php } ?>
</div>

<!-- Rooms -->
<div class="hms-card p-4">
    <h2 class="h5 mb-3">Rooms</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th>Room</th><th>Ward</th><th>Type</th><th>Floor</th><th class="text-end">Beds</th><th class="text-end">Daily Rate</th><th>Status</th><th class="text-end"></th></tr></thead>
            <tbody>
            <?php foreach ($rooms as $room) {
                $json = hms_e(json_encode(array(
                    'id' => (int) $room['id'], 'room_no' => (string) $room['room_no'], 'ward_id' => (int) $room['ward_id'],
                    'room_type' => (string) $room['room_type'], 'floor' => (string) $room['floor'],
                    'daily_rate' => number_format((float) $room['daily_rate'], 2, '.', ''), 'status' => (string) $room['status']
                )));
            ?>
                <tr<?php echo (string) $room['status'] !== 'Active' ? ' class="opacity-50"' : ''; ?>>
                    <td class="fw-semibold"><?php echo hms_e($room['room_no']); ?></td>
                    <td><?php echo hms_e($room['ward_name'] ?: 'Unassigned'); ?></td>
                    <td><?php echo hms_e($room['room_type'] ?: '—'); ?></td>
                    <td><?php echo hms_e($room['floor'] ?: '—'); ?></td>
                    <td class="text-end"><?php echo (int) $room['bed_count']; ?></td>
                    <td class="text-end"><?php echo hms_e(hms_money($room['daily_rate'])); ?></td>
                    <td><?php echo (string) $room['status'] === 'Active' ? '<span class="badge text-bg-success">Active</span>' : '<span class="badge text-bg-secondary">Closed</span>'; ?></td>
                    <td class="text-end"><button class="btn btn-sm btn-outline-secondary" data-room-edit="<?php echo $json; ?>"><i class="bi bi-pencil"></i></button></td>
                </tr>
            <?php } ?>
            <?php if (!$rooms) { ?><tr><td colspan="8" class="text-center text-muted py-4">No rooms yet.</td></tr><?php } ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Ward modal -->
<div class="modal fade" id="wardModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title"><span data-ward-title>New Ward</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="save_ward">
                <input type="hidden" name="ward_id_field" value="">
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label">Ward Name</label>
                        <input type="text" name="name" class="form-control" required maxlength="120" placeholder="Surgical Ward">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Code</label>
                        <input type="text" name="code" class="form-control" maxlength="40" placeholder="SUR">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Admits</label>
                        <select name="gender_type" class="form-select">
                            <option value="Mixed">Mixed</option>
                            <option value="Male">Male only</option>
                            <option value="Female">Female only</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Floor</label>
                        <input type="text" name="floor" class="form-control" maxlength="40" placeholder="First Floor">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <option value="Active">Active &mdash; can admit patients</option>
                            <option value="Inactive">Retired &mdash; no new admissions</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary">Save Ward</button>
            </div>
        </form>
    </div>
</div>

<!-- Room modal -->
<div class="modal fade" id="roomModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title"><span data-room-title>New Room</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="save_room">
                <input type="hidden" name="room_id_field" value="">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Room Number</label>
                        <input type="text" name="room_no" class="form-control" required maxlength="50" placeholder="S-105">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Ward</label>
                        <select name="room_ward_id" class="form-select" required>
                            <?php foreach ($allWards as $w) { ?>
                                <option value="<?php echo (int) $w['id']; ?>"<?php echo $wardId === (int) $w['id'] ? ' selected' : ''; ?>>
                                    <?php echo hms_e($w['name']); ?><?php echo (string) $w['status'] !== 'Active' ? ' (retired)' : ''; ?>
                                </option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Room Type</label>
                        <input type="text" name="room_type" class="form-control" maxlength="80" placeholder="General, Private, Isolation...">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Floor</label>
                        <input type="text" name="room_floor" class="form-control" maxlength="40">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Daily Rate</label>
                        <input type="text" inputmode="decimal" name="daily_rate" class="form-control" placeholder="0.00">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Status</label>
                        <select name="room_status" class="form-select">
                            <option value="Active">Active</option>
                            <option value="Inactive">Closed</option>
                        </select>
                    </div>
                    <div class="col-12" data-bed-count-wrap>
                        <label class="form-label">Create beds</label>
                        <input type="number" name="bed_count" class="form-control" min="0" max="20" value="4">
                        <div class="form-text">Beds are numbered from the room number, so Room S-105 gets S-105-1, S-105-2 and so on.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary">Save Room</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    if (typeof bootstrap === 'undefined') { return; }

    function filler(modalEl) {
        var form = modalEl.querySelector('form');
        return function (name, value) {
            var field = form.querySelector('[name="' + name + '"]');
            if (field) { field.value = (value === null || value === undefined) ? '' : value; }
        };
    }

    var wardEl = document.getElementById('wardModal');
    var roomEl = document.getElementById('roomModal');
    var wardModal = new bootstrap.Modal(wardEl);
    var roomModal = new bootstrap.Modal(roomEl);
    var setWard = filler(wardEl);
    var setRoom = filler(roomEl);

    document.querySelectorAll('[data-ward-new]').forEach(function (b) {
        b.addEventListener('click', function () {
            wardEl.querySelector('[data-ward-title]').textContent = 'New Ward';
            ['ward_id_field', 'name', 'code', 'floor'].forEach(function (f) { setWard(f, ''); });
            setWard('gender_type', 'Mixed');
            setWard('status', 'Active');
        });
    });

    document.querySelectorAll('[data-ward-edit]').forEach(function (b) {
        b.addEventListener('click', function () {
            var w = JSON.parse(b.getAttribute('data-ward-edit'));
            wardEl.querySelector('[data-ward-title]').textContent = 'Edit ' + w.name;
            setWard('ward_id_field', w.id);
            setWard('name', w.name);
            setWard('code', w.code);
            setWard('gender_type', w.gender_type);
            setWard('floor', w.floor);
            setWard('status', w.status);
            wardModal.show();
        });
    });

    document.querySelectorAll('[data-room-new]').forEach(function (b) {
        b.addEventListener('click', function () {
            roomEl.querySelector('[data-room-title]').textContent = 'New Room';
            ['room_id_field', 'room_no', 'room_type', 'room_floor'].forEach(function (f) { setRoom(f, ''); });
            setRoom('daily_rate', '');
            setRoom('room_status', 'Active');
            setRoom('bed_count', '4');
            roomEl.querySelector('[data-bed-count-wrap]').classList.remove('d-none');
        });
    });

    document.querySelectorAll('[data-room-edit]').forEach(function (b) {
        b.addEventListener('click', function () {
            var r = JSON.parse(b.getAttribute('data-room-edit'));
            roomEl.querySelector('[data-room-title]').textContent = 'Edit Room ' + r.room_no;
            setRoom('room_id_field', r.id);
            setRoom('room_no', r.room_no);
            setRoom('room_ward_id', r.ward_id);
            setRoom('room_type', r.room_type);
            setRoom('room_floor', r.floor);
            setRoom('daily_rate', r.daily_rate);
            setRoom('room_status', r.status);
            /* Beds are added from the bed map on an existing room, not here. */
            roomEl.querySelector('[data-bed-count-wrap]').classList.add('d-none');
            roomModal.show();
        });
    });
})();
</script>
<?php hms_layout_footer(); ?>
