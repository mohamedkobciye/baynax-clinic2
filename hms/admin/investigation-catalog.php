<?php
/**
 * Admin: the investigation and procedure catalogue.
 *
 * The screen that decides what a doctor is allowed to order. Its main job is
 * pricing: the hospital's laboratory price list arrived with an empty price
 * column, and an entry priced at zero is deliberately not orderable, so this is
 * where those prices get filled in.
 *
 * Prices are edited as a grid and saved in one go, because typing 92 of them
 * one modal at a time would be miserable.
 */
session_start();
include 'include/config.php';
hms_require_role('admin', 'logout.php');
/* Manager reaches the admin area but only where it has been granted. */
hms_require_admin_access($con, 'investigations.catalog');

$adminId = (int) $_SESSION['id'];
$modalities = hms_investigation_modalities();
$modality = hms_valid_modality(hms_get('modality', 'Laboratory'));
$showOnly = hms_get('show', 'all');
if (!in_array($showOnly, array('all', 'unpriced', 'inactive'), true) ) {
    $showOnly = 'all';
}

$self = 'investigation-catalog.php?modality=' . urlencode($modality) . ($showOnly !== 'all' ? '&show=' . urlencode($showOnly) : '');

/* ------------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = (string) hms_post('action');

    /** Parse a money field. Returns null when it is not a usable number. */
    $money = function ($raw) {
        $raw = trim(str_replace(',', '', (string) $raw));
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        $value = round((float) $raw, 2);
        return $value < 0 ? null : $value;
    };

    if ($action === 'save_prices') {
        $changed = 0;
        $rejected = 0;

        /*
         * These two fields arrive as arrays (price[12], variant_price[7]), and
         * hms_post() casts whatever it finds to a string - an array would come
         * back as the literal "Array". So they are read from $_POST directly.
         */
        $postedPrices = (isset($_POST['price']) && is_array($_POST['price'])) ? $_POST['price'] : array();
        $postedVariantPrices = (isset($_POST['variant_price']) && is_array($_POST['variant_price'])) ? $_POST['variant_price'] : array();

        foreach ($postedPrices as $testId => $raw) {
            $testId = (int) $testId;
            if ($testId <= 0) {
                continue;
            }
            $value = $money($raw);
            if ($value === null) {
                if (trim((string) $raw) !== '') {
                    $rejected++;
                }
                continue;
            }
            $current = hms_scalar($con, 'SELECT price FROM lab_tests WHERE id = ?', 'i', array($testId));
            if ($current === null || abs((float) $current - $value) < 0.005) {
                continue;
            }
            hms_execute($con, 'UPDATE lab_tests SET price = ? WHERE id = ?', 'di', array($value, $testId));
            $changed++;
        }

        foreach ($postedVariantPrices as $variantId => $raw) {
            $variantId = (int) $variantId;
            if ($variantId <= 0) {
                continue;
            }
            $raw = trim((string) $raw);
            /* An empty variant price is meaningful: it means "inherit the test price". */
            if ($raw === '') {
                /* hms_execute() returns the affected-row count; the connection's
                   own counter reads -1 once the statement is closed. */
                if (hms_execute($con, 'UPDATE lab_test_variants SET price = NULL WHERE id = ? AND price IS NOT NULL', 'i', array($variantId)) > 0) {
                    $changed++;
                }
                continue;
            }
            $value = $money($raw);
            if ($value === null) {
                $rejected++;
                continue;
            }
            if (hms_execute($con, 'UPDATE lab_test_variants SET price = ? WHERE id = ?', 'di', array($value, $variantId)) > 0) {
                $changed++;
            }
        }

        hms_log_audit($con, 'admin', $adminId, 'investigation_prices_updated', 'lab_tests', null, $changed . ' catalogue prices updated in ' . $modality . '.');

        if ($rejected > 0) {
            hms_flash('warning', $changed . ' price' . ($changed === 1 ? '' : 's') . ' saved. ' . $rejected . ' ignored because they were not valid numbers.');
        } elseif ($changed > 0) {
            hms_flash('success', $changed . ' price' . ($changed === 1 ? '' : 's') . ' saved.');
        } else {
            hms_flash('info', 'No prices changed.');
        }
        hms_redirect($self);
    }

    if ($action === 'add_category') {
        $name = trim((string) hms_post('category_name'));
        $description = trim((string) hms_post('category_description'));
        if ($name === '') {
            hms_flash('danger', 'Give the category a name.');
            hms_redirect($self);
        }
        if (hms_fetch_one($con, 'SELECT id FROM lab_categories WHERE name = ? LIMIT 1', 's', array($name))) {
            hms_flash('danger', 'A category called "' . $name . '" already exists.');
            hms_redirect($self);
        }
        $next = (int) hms_scalar($con, 'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM lab_categories WHERE modality = ?', 's', array($modality));
        hms_execute(
            $con,
            'INSERT INTO lab_categories(name, modality, description, status, sort_order) VALUES(?, ?, ?, "Active", ?)',
            'sssi',
            array($name, $modality, $description, $next)
        );
        hms_log_audit($con, 'admin', $adminId, 'investigation_category_added', 'lab_categories', (int) mysqli_insert_id($con), $name . ' added to ' . $modality . '.');
        hms_flash('success', 'Category "' . $name . '" added.');
        hms_redirect($self);
    }

    if ($action === 'add_test') {
        $name = trim((string) hms_post('test_name'));
        $categoryId = hms_int(hms_post('test_category_id'));
        $price = $money(hms_post('test_price'));
        $tat = trim((string) hms_post('test_tat'));
        $period = trim((string) hms_post('test_period'));
        $sample = trim((string) hms_post('test_sample'));
        $container = trim((string) hms_post('test_container'));
        $use = trim((string) hms_post('test_use'));
        $prep = trim((string) hms_post('test_prep'));

        if ($name === '' || $categoryId <= 0) {
            hms_flash('danger', 'A name and a category are required.');
            hms_redirect($self);
        }
        if (hms_fetch_one($con, 'SELECT id FROM lab_tests WHERE name = ? LIMIT 1', 's', array($name))) {
            hms_flash('danger', 'A catalogue entry called "' . $name . '" already exists.');
            hms_redirect($self);
        }

        $next = (int) hms_scalar($con, 'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM lab_tests WHERE category_id = ?', 'i', array($categoryId));
        hms_execute(
            $con,
            'INSERT INTO lab_tests(category_id, modality, name, price, sample_type, status, clinical_use,
                                   specimen_container, turnaround_time, testing_period, prep_instructions, sort_order)
             VALUES(?, ?, ?, ?, ?, "Active", ?, ?, ?, ?, ?, ?)',
            'issdssssssi',
            array($categoryId, $modality, $name, $price === null ? 0.00 : $price, $sample, $use, $container, $tat, $period, $prep, $next)
        );
        hms_log_audit($con, 'admin', $adminId, 'investigation_test_added', 'lab_tests', (int) mysqli_insert_id($con), $name . ' added to ' . $modality . '.');
        hms_flash('success', '"' . $name . '" added to the catalogue.');
        hms_redirect($self);
    }

    if ($action === 'edit_test') {
        $testId = hms_int(hms_post('test_id'));
        $test = hms_fetch_one($con, 'SELECT * FROM lab_tests WHERE id = ? LIMIT 1', 'i', array($testId));
        if (!$test) {
            hms_flash('danger', 'That catalogue entry no longer exists.');
            hms_redirect($self);
        }

        $name = trim((string) hms_post('test_name'));
        if ($name === '') {
            hms_flash('danger', 'The name cannot be empty.');
            hms_redirect($self);
        }
        $clash = hms_fetch_one($con, 'SELECT id FROM lab_tests WHERE name = ? AND id <> ? LIMIT 1', 'si', array($name, $testId));
        if ($clash) {
            hms_flash('danger', 'Another catalogue entry is already called "' . $name . '".');
            hms_redirect($self);
        }

        $price = $money(hms_post('test_price'));
        hms_execute(
            $con,
            'UPDATE lab_tests
                SET name = ?, category_id = ?, price = ?, sample_type = ?, specimen_container = ?,
                    turnaround_time = ?, testing_period = ?, clinical_use = ?, normal_range = ?,
                    prep_instructions = ?, status = ?
              WHERE id = ?',
            /* name, category, price, sample, container, tat, period, use, range, prep, status, id */
            'sid' . str_repeat('s', 8) . 'i',
            array(
                $name,
                hms_int(hms_post('test_category_id')),
                $price === null ? (float) $test['price'] : $price,
                trim((string) hms_post('test_sample')),
                trim((string) hms_post('test_container')),
                trim((string) hms_post('test_tat')),
                trim((string) hms_post('test_period')),
                trim((string) hms_post('test_use')),
                trim((string) hms_post('test_range')),
                trim((string) hms_post('test_prep')),
                hms_post('test_status') === 'Inactive' ? 'Inactive' : 'Active',
                $testId
            )
        );
        hms_log_audit($con, 'admin', $adminId, 'investigation_test_updated', 'lab_tests', $testId, $name . ' updated.');
        hms_flash('success', '"' . $name . '" updated.');
        hms_redirect($self);
    }

    if ($action === 'add_variant') {
        $testId = hms_int(hms_post('test_id'));
        $name = trim((string) hms_post('variant_name'));
        $rawPrice = trim((string) hms_post('variant_price_new'));
        $notes = trim((string) hms_post('variant_notes'));

        $test = hms_fetch_one($con, 'SELECT id, name FROM lab_tests WHERE id = ? LIMIT 1', 'i', array($testId));
        if (!$test || $name === '') {
            hms_flash('danger', 'Choose a catalogue entry and give the option a name.');
            hms_redirect($self);
        }
        if (hms_fetch_one($con, 'SELECT id FROM lab_test_variants WHERE test_id = ? AND name = ? LIMIT 1', 'is', array($testId, $name))) {
            hms_flash('danger', '"' . $test['name'] . '" already has an option called "' . $name . '".');
            hms_redirect($self);
        }

        $next = (int) hms_scalar($con, 'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM lab_test_variants WHERE test_id = ?', 'i', array($testId));
        if ($rawPrice === '') {
            hms_execute(
                $con,
                'INSERT INTO lab_test_variants(test_id, name, price, notes, sort_order, status) VALUES(?, ?, NULL, ?, ?, "Active")',
                'issi',
                array($testId, $name, $notes, $next)
            );
        } else {
            $price = $money($rawPrice);
            if ($price === null) {
                hms_flash('danger', 'The option price must be a number, or left blank to use the test price.');
                hms_redirect($self);
            }
            hms_execute(
                $con,
                'INSERT INTO lab_test_variants(test_id, name, price, notes, sort_order, status) VALUES(?, ?, ?, ?, ?, "Active")',
                'isdsi',
                array($testId, $name, $price, $notes, $next)
            );
        }
        hms_log_audit($con, 'admin', $adminId, 'investigation_variant_added', 'lab_test_variants', (int) mysqli_insert_id($con), $name . ' added to ' . $test['name'] . '.');
        hms_flash('success', 'Option "' . $name . '" added to ' . $test['name'] . '.');
        hms_redirect($self);
    }

    if ($action === 'toggle_variant') {
        $variantId = hms_int(hms_post('variant_id'));
        $variant = hms_fetch_one($con, 'SELECT * FROM lab_test_variants WHERE id = ? LIMIT 1', 'i', array($variantId));
        if ($variant) {
            $next = (string) $variant['status'] === 'Active' ? 'Inactive' : 'Active';
            hms_execute($con, 'UPDATE lab_test_variants SET status = ? WHERE id = ?', 'si', array($next, $variantId));
            hms_flash('success', 'Option "' . $variant['name'] . '" is now ' . strtolower($next) . '.');
        }
        hms_redirect($self);
    }

    if ($action === 'toggle_test') {
        $testId = hms_int(hms_post('test_id'));
        $test = hms_fetch_one($con, 'SELECT * FROM lab_tests WHERE id = ? LIMIT 1', 'i', array($testId));
        if ($test) {
            $next = (string) $test['status'] === 'Active' ? 'Inactive' : 'Active';
            hms_execute($con, 'UPDATE lab_tests SET status = ? WHERE id = ?', 'si', array($next, $testId));
            hms_log_audit($con, 'admin', $adminId, 'investigation_test_toggled', 'lab_tests', $testId, $test['name'] . ' set ' . $next . '.');
            hms_flash('success', '"' . $test['name'] . '" is now ' . strtolower($next) . '.');
        }
        hms_redirect($self);
    }
}

/* -------------------------------------------------------------------- reads */
$categories = hms_fetch_all(
    $con,
    'SELECT * FROM lab_categories WHERE modality = ? ORDER BY sort_order, name',
    's',
    array($modality)
);

$statusFilter = $showOnly === 'inactive' ? ' AND t.status = "Inactive"' : ' AND t.status = "Active"';
if ($showOnly === 'unpriced') {
    $statusFilter = ' AND t.status = "Active" AND t.price <= 0';
}

$tests = hms_fetch_all(
    $con,
    'SELECT t.*, c.name AS category_name, c.sort_order AS category_sort,
            (SELECT COUNT(*) FROM lab_requests r WHERE r.test_id = t.id) AS request_count
     FROM lab_tests t
     LEFT JOIN lab_categories c ON c.id = t.category_id
     WHERE t.modality = ?' . $statusFilter . '
     ORDER BY COALESCE(c.sort_order, 9999), c.name, t.sort_order, t.name',
    's',
    array($modality)
);

$variants = array();
if ($tests) {
    $ids = array();
    foreach ($tests as $test) {
        $ids[] = (int) $test['id'];
    }
    $rows = hms_fetch_all(
        $con,
        'SELECT * FROM lab_test_variants WHERE test_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY sort_order, name',
        str_repeat('i', count($ids)),
        $ids
    );
    foreach ($rows as $row) {
        $variants[(int) $row['test_id']][] = $row;
    }
}

$grouped = array();
foreach ($tests as $test) {
    $key = $test['category_name'] !== null && $test['category_name'] !== '' ? $test['category_name'] : 'Uncategorised';
    $grouped[$key][] = $test;
}

$counts = array();
foreach (array_keys($modalities) as $key) {
    $counts[$key] = array(
        'total' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_tests WHERE modality = ? AND status = "Active"', 's', array($key)),
        'unpriced' => (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_tests WHERE modality = ? AND status = "Active" AND price <= 0', 's', array($key))
    );
}
$unpricedTotal = 0;
foreach ($counts as $row) {
    $unpricedTotal += $row['unpriced'];
}

hms_layout_header('Investigation Catalogue', 'admin', 'investigations');
?>
<style>
    .cat-price { width: 110px; text-align: right; font-variant-numeric: tabular-nums; }
    .cat-price.is-zero { border-color: #dc3545; background: #fff5f5; }
    .cat-variant td { background: #f8fafc; }
    .cat-variant .name { padding-left: 26px; color: #52606d; }
    .cat-meta { font-size: 12px; color: #7b8794; }
    .cat-sticky { position: sticky; bottom: 0; background: #fff; border-top: 1px solid #dee2e6; padding: 12px 0; z-index: 5; }
</style>

<div class="hms-page-title">
    <div>
        <h1>Investigation Catalogue</h1>
        <p class="text-muted mb-0">Everything a doctor can order, and what it costs.</p>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addCategory"><i class="bi bi-folder-plus me-1"></i>New Category</button>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addTest"><i class="bi bi-plus-lg me-1"></i>New Entry</button>
    </div>
</div>

<?php if ($unpricedTotal > 0) { ?>
    <div class="alert alert-warning d-flex align-items-start gap-2">
        <i class="bi bi-exclamation-triangle-fill mt-1"></i>
        <div>
            <strong><?php echo (int) $unpricedTotal; ?> entries across the catalogue have no price</strong>
            and cannot be ordered by a doctor. Type the prices into the grid below and press
            <em>Save Prices</em>. Leaving one at zero keeps it deliberately unorderable rather
            than letting a patient through the payment gate for nothing.
        </div>
    </div>
<?php } ?>

<ul class="nav nav-tabs mb-3">
    <?php foreach ($modalities as $key => $meta) { ?>
        <li class="nav-item">
            <a class="nav-link<?php echo $key === $modality ? ' active' : ''; ?>"
               href="investigation-catalog.php?modality=<?php echo urlencode($key); ?>">
                <i class="bi <?php echo hms_e($meta['icon']); ?> me-1"></i><?php echo hms_e($meta['label']); ?>
                <span class="badge text-bg-light border ms-1"><?php echo (int) $counts[$key]['total']; ?></span>
                <?php if ($counts[$key]['unpriced'] > 0) { ?>
                    <span class="badge text-bg-danger ms-1"><?php echo (int) $counts[$key]['unpriced']; ?></span>
                <?php } ?>
            </a>
        </li>
    <?php } ?>
</ul>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
        <div>
            <h2 class="h5 mb-1"><?php echo hms_e($modalities[$modality]['label']); ?></h2>
            <p class="text-muted mb-0"><?php echo hms_e($modalities[$modality]['blurb']); ?></p>
        </div>
        <div class="btn-group align-self-start">
            <a class="btn btn-outline-secondary btn-sm<?php echo $showOnly === 'all' ? ' active' : ''; ?>" href="investigation-catalog.php?modality=<?php echo urlencode($modality); ?>">Active</a>
            <a class="btn btn-outline-secondary btn-sm<?php echo $showOnly === 'unpriced' ? ' active' : ''; ?>" href="investigation-catalog.php?modality=<?php echo urlencode($modality); ?>&show=unpriced">Unpriced</a>
            <a class="btn btn-outline-secondary btn-sm<?php echo $showOnly === 'inactive' ? ' active' : ''; ?>" href="investigation-catalog.php?modality=<?php echo urlencode($modality); ?>&show=inactive">Inactive</a>
        </div>
    </div>

    <form method="post">
        <?php echo hms_csrf_field(); ?>
        <input type="hidden" name="action" value="save_prices">

        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th class="text-end" style="width:130px;">Price</th>
                        <th style="width:130px;">Turnaround</th>
                        <th style="width:170px;">Available</th>
                        <th style="width:150px;">Sample</th>
                        <th class="text-end" style="width:150px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($grouped as $categoryName => $categoryTests) { ?>
                    <tr class="table-primary">
                        <td colspan="6" class="fw-semibold"><?php echo hms_e($categoryName); ?></td>
                    </tr>
                    <?php foreach ($categoryTests as $test) {
                        $testId = (int) $test['id'];
                        $zero = (float) $test['price'] <= 0;
                    ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?php echo hms_e($test['name']); ?></div>
                                <?php if (trim((string) $test['clinical_use']) !== '') { ?>
                                    <div class="cat-meta"><?php echo hms_e($test['clinical_use']); ?></div>
                                <?php } ?>
                                <?php if ((int) $test['request_count'] > 0) { ?>
                                    <div class="cat-meta"><?php echo (int) $test['request_count']; ?> request<?php echo (int) $test['request_count'] === 1 ? '' : 's'; ?> on record</div>
                                <?php } ?>
                            </td>
                            <td class="text-end">
                                <input type="text" inputmode="decimal"
                                       class="form-control form-control-sm cat-price<?php echo $zero ? ' is-zero' : ''; ?>"
                                       name="price[<?php echo $testId; ?>]"
                                       value="<?php echo hms_e(number_format((float) $test['price'], 2, '.', '')); ?>">
                            </td>
                            <td class="cat-meta"><?php echo hms_e($test['turnaround_time'] ?: '—'); ?></td>
                            <td class="cat-meta"><?php echo hms_e($test['testing_period'] ?: '—'); ?></td>
                            <td class="cat-meta"><?php echo hms_e($test['sample_type'] ?: '—'); ?></td>
                            <td class="text-end">
                                <?php
                                /* One shared modal is populated from these attributes. Rendering a
                                   modal per test pushed this page past 800 KB on the laboratory tab. */
                                $testJson = hms_e(json_encode(array(
                                    'id' => $testId,
                                    'name' => (string) $test['name'],
                                    'price' => number_format((float) $test['price'], 2, '.', ''),
                                    'category_id' => (int) $test['category_id'],
                                    'status' => (string) $test['status'],
                                    'tat' => (string) $test['turnaround_time'],
                                    'period' => (string) $test['testing_period'],
                                    'sample' => (string) $test['sample_type'],
                                    'container' => (string) $test['specimen_container'],
                                    'range' => (string) $test['normal_range'],
                                    'use' => (string) $test['clinical_use'],
                                    'prep' => (string) $test['prep_instructions']
                                )));
                                ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary"
                                        data-edit-test="<?php echo $testJson; ?>" title="Edit">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-primary"
                                        data-add-variant="<?php echo $testJson; ?>" title="Add option">
                                    <i class="bi bi-plus-slash-minus"></i>
                                </button>
                            </td>
                        </tr>
                        <?php foreach (isset($variants[$testId]) ? $variants[$testId] : array() as $variant) {
                            $variantId = (int) $variant['id'];
                            $inherits = $variant['price'] === null || $variant['price'] === '';
                        ?>
                            <tr class="cat-variant<?php echo (string) $variant['status'] === 'Inactive' ? ' opacity-50' : ''; ?>">
                                <td class="name">
                                    <i class="bi bi-arrow-return-right me-1"></i><?php echo hms_e($variant['name']); ?>
                                    <?php if ((string) $variant['status'] === 'Inactive') { ?>
                                        <span class="badge text-bg-secondary ms-1">Inactive</span>
                                    <?php } ?>
                                </td>
                                <td class="text-end">
                                    <input type="text" inputmode="decimal"
                                           class="form-control form-control-sm cat-price"
                                           name="variant_price[<?php echo $variantId; ?>]"
                                           placeholder="<?php echo hms_e(number_format((float) $test['price'], 2, '.', '')); ?>"
                                           value="<?php echo $inherits ? '' : hms_e(number_format((float) $variant['price'], 2, '.', '')); ?>">
                                </td>
                                <td colspan="3" class="cat-meta">
                                    <?php echo $inherits ? 'Blank means it costs the same as the test above.' : hms_e($variant['notes'] ?: ''); ?>
                                </td>
                                <td class="text-end">
                                    <button type="submit" form="variantToggle<?php echo $variantId; ?>"
                                            class="btn btn-sm btn-outline-secondary" title="<?php echo (string) $variant['status'] === 'Active' ? 'Deactivate' : 'Activate'; ?>">
                                        <i class="bi <?php echo (string) $variant['status'] === 'Active' ? 'bi-eye-slash' : 'bi-eye'; ?>"></i>
                                    </button>
                                </td>
                            </tr>
                        <?php } ?>
                    <?php } ?>
                <?php } ?>

                <?php if (!$tests) { ?>
                    <tr><td colspan="6" class="text-center text-muted py-4">Nothing in this view.</td></tr>
                <?php } ?>
                </tbody>
            </table>
        </div>

        <?php if ($tests) { ?>
            <div class="cat-sticky d-flex flex-wrap gap-2 align-items-center">
                <button class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Prices</button>
                <span class="text-muted small">
                    Edit any number of prices, then save once. A test priced 0.00 stays unorderable.
                    An option left blank costs the same as its parent test.
                </span>
            </div>
        <?php } ?>
    </form>
</div>

<?php /* Toggle forms live outside the price form, since HTML forms cannot nest. */ ?>
<?php foreach ($variants as $testVariants) {
    foreach ($testVariants as $variant) { ?>
        <form method="post" id="variantToggle<?php echo (int) $variant['id']; ?>" class="d-none">
            <?php echo hms_csrf_field(); ?>
            <input type="hidden" name="action" value="toggle_variant">
            <input type="hidden" name="variant_id" value="<?php echo (int) $variant['id']; ?>">
        </form>
<?php }
} ?>

<!-- Edit / add-option modals: one of each, populated by JS from the row buttons -->
<div class="modal fade" id="editTest" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">Edit: <span data-edit-title></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="edit_test">
                <input type="hidden" name="test_id" value="">
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label">Name</label>
                        <input type="text" name="test_name" class="form-control" required maxlength="160">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Price</label>
                        <input type="text" inputmode="decimal" name="test_price" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Category</label>
                        <select name="test_category_id" class="form-select">
                            <?php foreach ($categories as $category) { ?>
                                <option value="<?php echo (int) $category['id']; ?>"><?php echo hms_e($category['name']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Status</label>
                        <select name="test_status" class="form-select">
                            <option value="Active">Active &mdash; doctors can order it</option>
                            <option value="Inactive">Inactive &mdash; hidden from ordering</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Turnaround Time</label>
                        <input type="text" name="test_tat" class="form-control" maxlength="80">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Testing Period</label>
                        <input type="text" name="test_period" class="form-control" maxlength="120">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Sample Type</label>
                        <input type="text" name="test_sample" class="form-control" maxlength="80">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Specimen Container</label>
                        <input type="text" name="test_container" class="form-control" maxlength="120">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Reference Range</label>
                        <input type="text" name="test_range" class="form-control" maxlength="160">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Clinical Use</label>
                        <input type="text" name="test_use" class="form-control">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Patient Preparation</label>
                        <input type="text" name="test_prep" class="form-control"
                               placeholder="e.g. Fast 8 hours before the sample is taken">
                        <div class="form-text">Printed on the patient's invoice, so they know what to do before attending.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="addVariant" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">Add Option: <span data-variant-title></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="add_variant">
                <input type="hidden" name="test_id" value="">
                <div class="mb-3">
                    <label class="form-label">Option Name</label>
                    <input type="text" name="variant_name" class="form-control" required maxlength="160"
                           placeholder="e.g. With contrast, PA and Lateral, Left knee">
                </div>
                <div class="mb-3">
                    <label class="form-label">Price</label>
                    <input type="text" inputmode="decimal" name="variant_price_new" class="form-control">
                    <div class="form-text">Leave blank to charge the same as the test itself.</div>
                </div>
                <div>
                    <label class="form-label">Note</label>
                    <input type="text" name="variant_notes" class="form-control" maxlength="255">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary">Add Option</button>
            </div>
        </form>
    </div>
</div>

<!-- New category -->
<div class="modal fade" id="addCategory" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">New <?php echo hms_e($modalities[$modality]['label']); ?> Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="add_category">
                <div class="mb-3">
                    <label class="form-label">Name</label>
                    <input type="text" name="category_name" class="form-control" required maxlength="120">
                </div>
                <div>
                    <label class="form-label">Description</label>
                    <input type="text" name="category_description" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary">Add Category</button>
            </div>
        </form>
    </div>
</div>

<!-- New entry -->
<div class="modal fade" id="addTest" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="post">
            <div class="modal-header">
                <h5 class="modal-title">New <?php echo hms_e($modalities[$modality]['label']); ?> Entry</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="add_test">
                <?php if (!$categories) { ?>
                    <div class="alert alert-warning mb-0">Create a category first.</div>
                <?php } else { ?>
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label">Name</label>
                            <input type="text" name="test_name" class="form-control" required maxlength="160">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Price</label>
                            <input type="text" inputmode="decimal" name="test_price" class="form-control" placeholder="0.00">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Category</label>
                            <select name="test_category_id" class="form-select" required>
                                <?php foreach ($categories as $category) { ?>
                                    <option value="<?php echo (int) $category['id']; ?>"><?php echo hms_e($category['name']); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Turnaround Time</label>
                            <input type="text" name="test_tat" class="form-control" maxlength="80" placeholder="1 Hour">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Testing Period</label>
                            <input type="text" name="test_period" class="form-control" maxlength="120" placeholder="Sat - Thu (8AM-8PM)">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Sample Type</label>
                            <input type="text" name="test_sample" class="form-control" maxlength="80">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Specimen Container</label>
                            <input type="text" name="test_container" class="form-control" maxlength="120">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Clinical Use</label>
                            <input type="text" name="test_use" class="form-control">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Patient Preparation</label>
                            <input type="text" name="test_prep" class="form-control">
                        </div>
                    </div>
                <?php } ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary"<?php echo $categories ? '' : ' disabled'; ?>>Add Entry</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var editModalEl = document.getElementById('editTest');
    var variantModalEl = document.getElementById('addVariant');
    if (!editModalEl || !variantModalEl || typeof bootstrap === 'undefined') { return; }

    var editModal = new bootstrap.Modal(editModalEl);
    var variantModal = new bootstrap.Modal(variantModalEl);

    function set(form, name, value) {
        var field = form.querySelector('[name="' + name + '"]');
        if (field) { field.value = value === null || value === undefined ? '' : value; }
    }

    document.querySelectorAll('[data-edit-test]').forEach(function (button) {
        button.addEventListener('click', function () {
            var test = JSON.parse(button.getAttribute('data-edit-test'));
            var form = editModalEl.querySelector('form');
            editModalEl.querySelector('[data-edit-title]').textContent = test.name;
            set(form, 'test_id', test.id);
            set(form, 'test_name', test.name);
            set(form, 'test_price', test.price);
            set(form, 'test_category_id', test.category_id);
            set(form, 'test_status', test.status);
            set(form, 'test_tat', test.tat);
            set(form, 'test_period', test.period);
            set(form, 'test_sample', test.sample);
            set(form, 'test_container', test.container);
            set(form, 'test_range', test.range);
            set(form, 'test_use', test.use);
            set(form, 'test_prep', test.prep);
            editModal.show();
        });
    });

    document.querySelectorAll('[data-add-variant]').forEach(function (button) {
        button.addEventListener('click', function () {
            var test = JSON.parse(button.getAttribute('data-add-variant'));
            var form = variantModalEl.querySelector('form');
            variantModalEl.querySelector('[data-variant-title]').textContent = test.name;
            set(form, 'test_id', test.id);
            set(form, 'variant_name', '');
            set(form, 'variant_price_new', '');
            set(form, 'variant_notes', '');
            var price = form.querySelector('[name="variant_price_new"]');
            if (price) { price.placeholder = test.price; }
            variantModal.show();
        });
    });
})();
</script>

<?php hms_layout_footer(); ?>
