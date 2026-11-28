<?php
session_start();
include 'include/config.php';
hms_require_role('laboratory-technician', 'logout.php');

/*
 * The catalogue is browsed by bench, not scrolled.
 *
 * The laboratory works in four disciplines - Hematology, Biochemistry, Kidney
 * Function and Parasitology - so the page is four headings. Clicking one drops
 * down that discipline's tests and leaves the others shut, instead of putting
 * two hundred rows on the screen at once.
 *
 * The other diagnostic modalities the technician also runs (imaging, functional
 * and interventional) keep their own catalogues underneath, one section per
 * modality, so nothing on the worklist is missing from this page.
 */

$openCategoryId = hms_int(hms_get('category'));

$labCategories = hms_lab_categories($con, 'Laboratory');

$tests = hms_fetch_all(
    $con,
    'SELECT lt.*, lc.name AS category_name, lc.id AS cat_id, lt.modality
     FROM lab_tests lt
     LEFT JOIN lab_categories lc ON lc.id = lt.category_id
     WHERE lt.status = "Active"
     ORDER BY lt.name'
);

/* Laboratory tests keyed by category id; everything else by modality. */
$labTests = array();
$otherTests = array();
foreach ($tests as $test) {
    if ($test['modality'] === 'Laboratory') {
        $labTests[(int) $test['cat_id']][] = $test;
    } else {
        $otherTests[$test['modality']][] = $test;
    }
}

$labCount = 0;
foreach ($labTests as $rows) {
    $labCount += count($rows);
}

/* Open the first discipline by default, or the one that was linked to. */
if ($openCategoryId <= 0 && $labCategories) {
    $openCategoryId = (int) $labCategories[0]['id'];
}

hms_layout_header('Laboratory Test Catalog', 'laboratory-technician', 'catalog');
?>
<div class="hms-page-title">
    <div>
        <h1>Laboratory Test Catalog</h1>
        <p class="text-muted mb-0">Click a discipline to open its test list.</p>
    </div>
    <a class="btn btn-light" href="requests.php"><i class="bi bi-arrow-left me-1"></i>Back to Worklist</a>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-journal-medical"></i></span>
            <div class="value"><?php echo (int) $labCount; ?></div>
            <div class="label">Laboratory Tests</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-folder2-open"></i></span>
            <div class="value"><?php echo count($labCategories); ?></div>
            <div class="label">Disciplines</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="hms-card hms-stat">
            <span class="icon"><i class="bi bi-cash-stack"></i></span>
            <div class="value">$<?php echo hms_e(hms_money(hms_scalar($con, 'SELECT COALESCE(AVG(price),0) FROM lab_tests WHERE status="Active" AND modality="Laboratory"'))); ?></div>
            <div class="label">Average Test Price</div>
        </div>
    </div>
</div>

<div class="hms-card p-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between gap-2 mb-3">
        <div>
            <h2 class="h5 mb-1">Tests by discipline</h2>
            <p class="text-muted mb-0">Hematology, Biochemistry, Kidney Function and Parasitology.</p>
        </div>
        <input type="search" id="catalogSearch" class="form-control" style="max-width: 320px;"
               placeholder="Search test, sample or diagnosis...">
    </div>

    <div class="accordion" id="catalogAccordion">
        <?php foreach ($labCategories as $index => $category) {
            $catId = (int) $category['id'];
            $rows = isset($labTests[$catId]) ? $labTests[$catId] : array();
            $isOpen = ($catId === $openCategoryId);
            ?>
            <div class="accordion-item catalog-category" data-category="<?php echo $catId; ?>">
                <h3 class="accordion-header" id="catHead<?php echo $catId; ?>">
                    <button class="accordion-button <?php echo $isOpen ? '' : 'collapsed'; ?>" type="button"
                            data-bs-toggle="collapse" data-bs-target="#catBody<?php echo $catId; ?>"
                            aria-expanded="<?php echo $isOpen ? 'true' : 'false'; ?>" aria-controls="catBody<?php echo $catId; ?>">
                        <i class="bi <?php echo hms_e(hms_lab_category_icon($category['name'])); ?> me-2"></i>
                        <span class="fw-semibold"><?php echo hms_e($category['name']); ?></span>
                        <span class="badge text-bg-light border ms-2"><?php echo count($rows); ?> tests</span>
                    </button>
                </h3>
                <div id="catBody<?php echo $catId; ?>" class="accordion-collapse collapse <?php echo $isOpen ? 'show' : ''; ?>"
                     aria-labelledby="catHead<?php echo $catId; ?>" data-bs-parent="#catalogAccordion">
                    <div class="accordion-body">
                        <?php if (!empty($category['description'])) { ?>
                            <p class="text-muted small"><?php echo hms_e($category['description']); ?></p>
                        <?php } ?>
                        <?php if ($rows) { ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle catalog-table">
                                    <thead>
                                    <tr>
                                        <th>Test</th>
                                        <th>Sample / Container</th>
                                        <th>Reference</th>
                                        <th>Clinical Use</th>
                                        <th>Turnaround</th>
                                        <th>Price</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($rows as $test) { ?>
                                        <tr class="catalog-row">
                                            <td>
                                                <strong><?php echo hms_e($test['name']); ?></strong>
                                                <?php if (!empty($test['template_id'])) { ?>
                                                    <span class="badge bg-success-subtle text-success-emphasis ms-1"
                                                          title="Reported on a structured form with reference ranges">Form</span>
                                                <?php } ?>
                                            </td>
                                            <td>
                                                <?php echo hms_e($test['sample_type'] ?: 'Not set'); ?>
                                                <?php if ($test['specimen_container']) { ?><br><small class="text-muted"><?php echo hms_e($test['specimen_container']); ?></small><?php } ?>
                                            </td>
                                            <td><?php echo hms_e($test['normal_range'] ?: 'Report based'); ?></td>
                                            <td><?php echo hms_e($test['clinical_use'] ?: 'General diagnostic use'); ?></td>
                                            <td><?php echo hms_e($test['turnaround_time'] ?: 'Same day'); ?></td>
                                            <td>$<?php echo hms_e(hms_money($test['price'])); ?></td>
                                        </tr>
                                    <?php } ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php } else { ?>
                            <div class="text-muted small">No active tests in this discipline yet.</div>
                        <?php } ?>
                    </div>
                </div>
            </div>
        <?php } ?>
        <?php if (!$labCategories) { ?>
            <div class="text-center text-muted py-4">No active laboratory tests configured.</div>
        <?php } ?>
    </div>
</div>

<?php if ($otherTests) { ?>
    <div class="hms-card p-4 mt-3">
        <h2 class="h5 mb-1">Other diagnostics</h2>
        <p class="text-muted">Imaging, functional and interventional work the laboratory also handles.</p>
        <div class="accordion" id="otherAccordion">
            <?php $meta = hms_investigation_modalities(); foreach ($otherTests as $modality => $rows) { $slug = preg_replace('/[^A-Za-z]/', '', $modality); ?>
                <div class="accordion-item catalog-category">
                    <h3 class="accordion-header" id="modHead<?php echo $slug; ?>">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                data-bs-target="#modBody<?php echo $slug; ?>" aria-expanded="false">
                            <i class="bi <?php echo hms_e(isset($meta[$modality]) ? $meta[$modality]['icon'] : 'bi-clipboard2-pulse'); ?> me-2"></i>
                            <span class="fw-semibold"><?php echo hms_e(isset($meta[$modality]) ? $meta[$modality]['label'] : $modality); ?></span>
                            <span class="badge text-bg-light border ms-2"><?php echo count($rows); ?> tests</span>
                        </button>
                    </h3>
                    <div id="modBody<?php echo $slug; ?>" class="accordion-collapse collapse" data-bs-parent="#otherAccordion">
                        <div class="accordion-body">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle catalog-table">
                                    <thead>
                                    <tr><th>Test</th><th>Category</th><th>Turnaround</th><th>Price</th></tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($rows as $test) { ?>
                                        <tr class="catalog-row">
                                            <td><strong><?php echo hms_e($test['name']); ?></strong></td>
                                            <td><?php echo hms_e($test['category_name'] ?: 'Uncategorised'); ?></td>
                                            <td><?php echo hms_e($test['turnaround_time'] ?: 'Same day'); ?></td>
                                            <td>$<?php echo hms_e(hms_money($test['price'])); ?></td>
                                        </tr>
                                    <?php } ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
<?php } ?>

<script>
(function () {
    const search = document.getElementById('catalogSearch');
    if (!search) return;

    /*
     * Searching has to reach inside a shut section, otherwise a test the
     * technician can see in the count is unfindable. A search opens every
     * section that has a match and shuts the ones that do not; clearing the
     * box puts the page back the way it was.
     */
    search.addEventListener('input', function () {
        const query = search.value.trim().toLowerCase();

        document.querySelectorAll('.catalog-row').forEach(function (row) {
            row.hidden = query !== '' && row.textContent.toLowerCase().indexOf(query) === -1;
        });

        document.querySelectorAll('.catalog-category').forEach(function (section) {
            const rows = Array.from(section.querySelectorAll('.catalog-row'));
            const hasMatch = rows.some(function (row) { return !row.hidden; });
            section.hidden = query !== '' && !hasMatch;

            const body = section.querySelector('.accordion-collapse');
            const button = section.querySelector('.accordion-button');
            if (!body || !button) return;

            if (query === '') return;
            if (hasMatch) {
                body.classList.add('show');
                button.classList.remove('collapsed');
                button.setAttribute('aria-expanded', 'true');
            } else {
                body.classList.remove('show');
                button.classList.add('collapsed');
                button.setAttribute('aria-expanded', 'false');
            }
        });
    });
})();
</script>
<?php hms_layout_footer(); ?>
