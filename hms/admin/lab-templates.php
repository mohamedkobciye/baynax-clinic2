<?php
session_start();
include 'include/config.php';
hms_require_role('admin', 'logout.php');
/* Manager reaches the admin area but only where it has been granted. */
hms_require_admin_access($con, 'lab.templates');

/*
 * Laboratory result templates - the editor.
 *
 * The templates are seeded from the hospital's own reporting forms, but a
 * reference range changes, an analyser is replaced, a new test is added to
 * the catalogue. All of that has to be possible without a code change, so
 * everything the entry form reads is editable here: the parameters, their
 * order, units, reference ranges, the answers a qualitative test allows, and
 * which tests the template is attached to.
 *
 * A saved result is never touched by an edit made here. Each reported value
 * keeps its own copy of the parameter name, unit and range as they stood on
 * the day it was reported (see lab_result_values), so changing a range today
 * cannot rewrite what a patient was told last month.
 */

$templateId = hms_int(hms_get('id'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    hms_verify_csrf();
    $action = hms_post('action');
    $templateId = hms_int(hms_post('template_id')) ?: $templateId;

    if ($action === 'create_template') {
        $name = trim(hms_post('name'));
        if ($name === '') {
            hms_flash('warning', 'Give the template a name.');
            hms_redirect('lab-templates.php');
        }
        $code = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $name));
        $code = trim($code, '_');
        if ((int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_result_templates WHERE code = ?', 's', array($code)) > 0) {
            $code .= '_' . time();
        }
        hms_execute(
            $con,
            'INSERT INTO lab_result_templates(code, name, specimen, result_note, status) VALUES(?, ?, ?, ?, "Active")',
            'ssss',
            array($code, $name, trim(hms_post('specimen')), trim(hms_post('result_note')))
        );
        $newId = (int) mysqli_insert_id($con);
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'lab_template_created', 'lab_result_templates', $newId, 'Result template "' . $name . '" created.');
        hms_flash('success', 'Template created. Add its parameters below.');
        hms_redirect('lab-templates.php?id=' . $newId);
    }

    if ($templateId <= 0) {
        hms_flash('danger', 'Choose a template first.');
        hms_redirect('lab-templates.php');
    }

    if ($action === 'save_template') {
        hms_execute(
            $con,
            'UPDATE lab_result_templates SET name = ?, specimen = ?, result_note = ?, reference_title = ?, status = ? WHERE id = ?',
            'sssssi',
            array(
                trim(hms_post('name')),
                trim(hms_post('specimen')),
                trim(hms_post('result_note')),
                trim(hms_post('reference_title')),
                hms_post('status') === 'Inactive' ? 'Inactive' : 'Active',
                $templateId
            )
        );
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'lab_template_updated', 'lab_result_templates', $templateId, 'Result template details updated.');
        hms_flash('success', 'Template saved.');
        hms_redirect('lab-templates.php?id=' . $templateId);
    }

    if ($action === 'save_params') {
        $ids = isset($_POST['param_id']) && is_array($_POST['param_id']) ? $_POST['param_id'] : array();
        $saved = 0;
        foreach ($ids as $index => $paramId) {
            $paramId = (int) $paramId;
            $name = trim(isset($_POST['param_name'][$index]) ? $_POST['param_name'][$index] : '');
            if ($paramId <= 0 || $name === '') {
                continue;
            }
            $low = trim(isset($_POST['ref_low'][$index]) ? $_POST['ref_low'][$index] : '');
            $high = trim(isset($_POST['ref_high'][$index]) ? $_POST['ref_high'][$index] : '');
            hms_execute(
                $con,
                'UPDATE lab_result_params
                 SET section = ?, name = ?, value_type = ?, unit = ?, ref_low = ?, ref_high = ?,
                     ref_text = ?, options = ?, normal_options = ?, sort_order = ?, status = ?
                 WHERE id = ? AND template_id = ?',
                'sssssssssisii',
                array(
                    trim(isset($_POST['section'][$index]) ? $_POST['section'][$index] : ''),
                    $name,
                    in_array(isset($_POST['value_type'][$index]) ? $_POST['value_type'][$index] : '', array('numeric', 'option', 'text'), true)
                        ? $_POST['value_type'][$index] : 'numeric',
                    trim(isset($_POST['unit'][$index]) ? $_POST['unit'][$index] : ''),
                    ($low === '' || !is_numeric($low)) ? null : $low,
                    ($high === '' || !is_numeric($high)) ? null : $high,
                    trim(isset($_POST['ref_text'][$index]) ? $_POST['ref_text'][$index] : ''),
                    trim(isset($_POST['options'][$index]) ? $_POST['options'][$index] : ''),
                    trim(isset($_POST['normal_options'][$index]) ? $_POST['normal_options'][$index] : ''),
                    (int) (isset($_POST['sort_order'][$index]) ? $_POST['sort_order'][$index] : 0),
                    (isset($_POST['param_status'][$index]) && $_POST['param_status'][$index] === 'Inactive') ? 'Inactive' : 'Active',
                    $paramId,
                    $templateId
                )
            );
            $saved++;
        }
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'lab_template_params_updated', 'lab_result_templates', $templateId, $saved . ' parameter(s) updated.');
        hms_flash('success', $saved . ' parameter(s) saved.');
        hms_redirect('lab-templates.php?id=' . $templateId);
    }

    if ($action === 'add_param') {
        $name = trim(hms_post('new_name'));
        if ($name === '') {
            hms_flash('warning', 'Give the parameter a name.');
            hms_redirect('lab-templates.php?id=' . $templateId);
        }
        $low = trim(hms_post('new_ref_low'));
        $high = trim(hms_post('new_ref_high'));
        $nextOrder = (int) hms_scalar($con, 'SELECT COALESCE(MAX(sort_order), 0) + 10 FROM lab_result_params WHERE template_id = ?', 'i', array($templateId));
        hms_execute(
            $con,
            'INSERT INTO lab_result_params(template_id, section, name, value_type, unit, ref_low, ref_high, ref_text, options, normal_options, sort_order, status)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "Active")',
            'isssssssssi',
            array(
                $templateId,
                trim(hms_post('new_section')),
                $name,
                in_array(hms_post('new_value_type'), array('numeric', 'option', 'text'), true) ? hms_post('new_value_type') : 'numeric',
                trim(hms_post('new_unit')),
                ($low === '' || !is_numeric($low)) ? null : $low,
                ($high === '' || !is_numeric($high)) ? null : $high,
                trim(hms_post('new_ref_text')),
                trim(hms_post('new_options')),
                trim(hms_post('new_normal_options')),
                $nextOrder
            )
        );
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'lab_template_param_added', 'lab_result_templates', $templateId, 'Parameter "' . $name . '" added.');
        hms_flash('success', 'Parameter added.');
        hms_redirect('lab-templates.php?id=' . $templateId);
    }

    if ($action === 'delete_param') {
        $paramId = hms_int(hms_post('param_id_single'));
        /* Results already reported keep their own copy of the parameter, so
           removing it here only affects results entered from now on. */
        hms_execute($con, 'DELETE FROM lab_result_params WHERE id = ? AND template_id = ?', 'ii', array($paramId, $templateId));
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'lab_template_param_removed', 'lab_result_templates', $templateId, 'Parameter removed.');
        hms_flash('success', 'Parameter removed. Results already reported are unchanged.');
        hms_redirect('lab-templates.php?id=' . $templateId);
    }

    if ($action === 'attach') {
        $testId = hms_int(hms_post('test_id'));
        if ($testId > 0) {
            hms_execute($con, 'UPDATE lab_tests SET template_id = ? WHERE id = ?', 'ii', array($templateId, $testId));
            hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'lab_template_attached', 'lab_tests', $testId, 'Result template attached to test.');
            hms_flash('success', 'Template attached to the test.');
        }
        hms_redirect('lab-templates.php?id=' . $templateId);
    }

    if ($action === 'detach') {
        $testId = hms_int(hms_post('test_id'));
        hms_execute($con, 'UPDATE lab_tests SET template_id = NULL WHERE id = ? AND template_id = ?', 'ii', array($testId, $templateId));
        hms_log_audit($con, 'admin', (int) $_SESSION['id'], 'lab_template_detached', 'lab_tests', $testId, 'Result template detached from test.');
        hms_flash('success', 'Template detached. That test goes back to a free-text result.');
        hms_redirect('lab-templates.php?id=' . $templateId);
    }

    hms_redirect('lab-templates.php');
}

$templates = hms_fetch_all(
    $con,
    'SELECT tpl.*,
            (SELECT COUNT(*) FROM lab_result_params p WHERE p.template_id = tpl.id AND p.status = "Active") AS param_count,
            (SELECT COUNT(*) FROM lab_tests t WHERE t.template_id = tpl.id) AS test_count
     FROM lab_result_templates tpl
     ORDER BY tpl.name'
);

$template = $templateId > 0
    ? hms_fetch_one($con, 'SELECT * FROM lab_result_templates WHERE id = ?', 'i', array($templateId))
    : null;

$params = $template
    ? hms_fetch_all($con, 'SELECT * FROM lab_result_params WHERE template_id = ? ORDER BY sort_order, id', 'i', array($templateId))
    : array();

$attached = $template
    ? hms_fetch_all($con, 'SELECT id, name FROM lab_tests WHERE template_id = ? ORDER BY name', 'i', array($templateId))
    : array();

$unattached = $template
    ? hms_fetch_all($con, 'SELECT id, name FROM lab_tests WHERE modality = "Laboratory" AND status = "Active" AND (template_id IS NULL OR template_id = 0) ORDER BY name')
    : array();

/* Tests that still fall back to a free-text result - the list of what is
   left to do, which is more useful than a bare count. */
$withoutTemplate = (int) hms_scalar($con, 'SELECT COUNT(*) FROM lab_tests WHERE modality = "Laboratory" AND status = "Active" AND (template_id IS NULL OR template_id = 0)');

hms_layout_header('Lab Result Templates', 'admin', 'lab-templates');
?>
<div class="hms-page-title">
    <div>
        <h1>Lab Result Templates</h1>
        <p class="text-muted mb-0">
            How each test is reported: its parameters, units and reference ranges. The Low/Normal/High and
            Normal/Abnormal flags are worked out from the ranges set here, so nobody has to type them.
        </p>
    </div>
    <a class="btn btn-light" href="crud.php?module=lab_tests"><i class="bi bi-journal-medical me-1"></i>Lab Tests</a>
</div>

<?php if ($withoutTemplate > 0) { ?>
    <div class="alert alert-light border d-flex gap-2 align-items-start">
        <i class="bi bi-info-circle mt-1"></i>
        <div>
            <?php echo (int) $withoutTemplate; ?> active laboratory test(s) have no template yet, so they still use the
            single free-text result box. Attach one below whenever the laboratory reports that test on a form.
        </div>
    </div>
<?php } ?>

<div class="row g-3">
    <div class="col-lg-4">
        <div class="hms-card p-3">
            <h2 class="h6 mb-3">Templates</h2>
            <div class="list-group list-group-flush" style="max-height: 460px; overflow:auto;">
                <?php foreach ($templates as $row) { ?>
                    <a class="list-group-item list-group-item-action <?php echo ($template && (int) $row['id'] === (int) $template['id']) ? 'active' : ''; ?>"
                       href="lab-templates.php?id=<?php echo (int) $row['id']; ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <span><?php echo hms_e($row['name']); ?></span>
                            <span class="small">
                                <?php echo (int) $row['param_count']; ?>p &middot; <?php echo (int) $row['test_count']; ?>t
                                <?php if ($row['status'] === 'Inactive') { ?><span class="badge bg-secondary ms-1">Off</span><?php } ?>
                            </span>
                        </div>
                    </a>
                <?php } ?>
                <?php if (!$templates) { ?>
                    <div class="text-muted small py-3">No templates yet.</div>
                <?php } ?>
            </div>
        </div>

        <div class="hms-card p-3 mt-3">
            <h2 class="h6 mb-3">New template</h2>
            <form method="post">
                <?php echo hms_csrf_field(); ?>
                <input type="hidden" name="action" value="create_template">
                <div class="mb-2">
                    <label class="form-label small">Name</label>
                    <input type="text" name="name" class="form-control form-control-sm" required>
                </div>
                <div class="mb-2">
                    <label class="form-label small">Specimen</label>
                    <input type="text" name="specimen" class="form-control form-control-sm" placeholder="Serum, Urine, Whole blood...">
                </div>
                <div class="mb-2">
                    <label class="form-label small">Note shown to the technician</label>
                    <textarea name="result_note" rows="2" class="form-control form-control-sm"></textarea>
                </div>
                <button class="btn btn-primary btn-sm w-100">Create</button>
            </form>
        </div>
    </div>

    <div class="col-lg-8">
        <?php if (!$template) { ?>
            <div class="hms-card p-4 text-center text-muted">Choose a template on the left, or create one.</div>
        <?php } else { ?>
            <div class="hms-card p-3 mb-3">
                <form method="post" class="row g-2 align-items-end">
                    <?php echo hms_csrf_field(); ?>
                    <input type="hidden" name="action" value="save_template">
                    <input type="hidden" name="template_id" value="<?php echo (int) $template['id']; ?>">
                    <div class="col-md-6">
                        <label class="form-label small">Name</label>
                        <input type="text" name="name" class="form-control form-control-sm" value="<?php echo hms_e($template['name']); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Specimen</label>
                        <input type="text" name="specimen" class="form-control form-control-sm" value="<?php echo hms_e($template['specimen']); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            <option value="Active" <?php echo $template['status'] === 'Active' ? 'selected' : ''; ?>>Active</option>
                            <option value="Inactive" <?php echo $template['status'] === 'Inactive' ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label small">Note shown to the technician</label>
                        <input type="text" name="result_note" class="form-control form-control-sm" value="<?php echo hms_e($template['result_note']); ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small">Reference table title</label>
                        <input type="text" name="reference_title" class="form-control form-control-sm" value="<?php echo hms_e($template['reference_title']); ?>">
                    </div>
                    <div class="col-12 text-end">
                        <button class="btn btn-primary btn-sm">Save details</button>
                    </div>
                </form>
            </div>

            <div class="hms-card p-3 mb-3">
                <h2 class="h6 mb-1">Parameters</h2>
                <p class="text-muted small">
                    A numeric parameter is flagged Low, Normal or High against its range - leave both ends blank and no
                    flag is calculated. An option parameter lists its answers separated by <code>|</code> (for example
                    <code>Negative|Positive</code>), and whichever of them you list as normal decides Normal or
                    Abnormal. A text parameter is a free-text box and is never flagged.
                </p>
                <form method="post">
                    <?php echo hms_csrf_field(); ?>
                    <input type="hidden" name="action" value="save_params">
                    <input type="hidden" name="template_id" value="<?php echo (int) $template['id']; ?>">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead>
                            <tr>
                                <th style="width:60px;">Order</th>
                                <th>Section</th>
                                <th>Parameter</th>
                                <th style="width:110px;">Type</th>
                                <th style="width:90px;">Unit</th>
                                <th style="width:90px;">Low</th>
                                <th style="width:90px;">High</th>
                                <th>Reference text</th>
                                <th>Options</th>
                                <th>Normal options</th>
                                <th style="width:90px;">Status</th>
                                <th></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($params as $i => $param) { ?>
                                <tr>
                                    <td>
                                        <input type="hidden" name="param_id[<?php echo $i; ?>]" value="<?php echo (int) $param['id']; ?>">
                                        <input type="number" name="sort_order[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo (int) $param['sort_order']; ?>">
                                    </td>
                                    <td><input type="text" name="section[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e($param['section']); ?>"></td>
                                    <td><input type="text" name="param_name[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e($param['name']); ?>"></td>
                                    <td>
                                        <select name="value_type[<?php echo $i; ?>]" class="form-select form-select-sm">
                                            <?php foreach (array('numeric', 'option', 'text') as $type) { ?>
                                                <option value="<?php echo $type; ?>" <?php echo $param['value_type'] === $type ? 'selected' : ''; ?>><?php echo ucfirst($type); ?></option>
                                            <?php } ?>
                                        </select>
                                    </td>
                                    <td><input type="text" name="unit[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e($param['unit']); ?>"></td>
                                    <td><input type="text" name="ref_low[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e(hms_lab_trim_number($param['ref_low'])); ?>"></td>
                                    <td><input type="text" name="ref_high[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e(hms_lab_trim_number($param['ref_high'])); ?>"></td>
                                    <td><input type="text" name="ref_text[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e($param['ref_text']); ?>"></td>
                                    <td><input type="text" name="options[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e($param['options']); ?>"></td>
                                    <td><input type="text" name="normal_options[<?php echo $i; ?>]" class="form-control form-control-sm" value="<?php echo hms_e($param['normal_options']); ?>"></td>
                                    <td>
                                        <select name="param_status[<?php echo $i; ?>]" class="form-select form-select-sm">
                                            <option value="Active" <?php echo $param['status'] === 'Active' ? 'selected' : ''; ?>>Active</option>
                                            <option value="Inactive" <?php echo $param['status'] === 'Inactive' ? 'selected' : ''; ?>>Off</option>
                                        </select>
                                    </td>
                                    <td class="text-end">
                                        <button class="btn btn-sm btn-outline-danger" formnovalidate
                                                name="action" value="delete_param"
                                                onclick="this.form.querySelector('[name=param_id_single]').value='<?php echo (int) $param['id']; ?>'; return confirm('Remove this parameter? Results already reported keep their values.');">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php } ?>
                            <?php if (!$params) { ?>
                                <tr><td colspan="12" class="text-center text-muted py-3">No parameters yet.</td></tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                    <input type="hidden" name="param_id_single" value="">
                    <div class="text-end">
                        <button class="btn btn-primary btn-sm" name="action" value="save_params">Save parameters</button>
                    </div>
                </form>
            </div>

            <div class="hms-card p-3 mb-3">
                <h2 class="h6 mb-3">Add a parameter</h2>
                <form method="post" class="row g-2 align-items-end">
                    <?php echo hms_csrf_field(); ?>
                    <input type="hidden" name="action" value="add_param">
                    <input type="hidden" name="template_id" value="<?php echo (int) $template['id']; ?>">
                    <div class="col-md-3">
                        <label class="form-label small">Parameter</label>
                        <input type="text" name="new_name" class="form-control form-control-sm" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">Section</label>
                        <input type="text" name="new_section" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">Type</label>
                        <select name="new_value_type" class="form-select form-select-sm">
                            <option value="numeric">Numeric</option>
                            <option value="option">Option</option>
                            <option value="text">Text</option>
                        </select>
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small">Unit</label>
                        <input type="text" name="new_unit" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small">Low</label>
                        <input type="text" name="new_ref_low" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small">High</label>
                        <input type="text" name="new_ref_high" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">Reference text</label>
                        <input type="text" name="new_ref_text" class="form-control form-control-sm">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Options (A|B|C)</label>
                        <input type="text" name="new_options" class="form-control form-control-sm" placeholder="Negative|Positive">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Which are normal</label>
                        <input type="text" name="new_normal_options" class="form-control form-control-sm" placeholder="Negative">
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-outline-primary btn-sm w-100">Add</button>
                    </div>
                </form>
            </div>

            <div class="hms-card p-3">
                <h2 class="h6 mb-3">Tests using this template</h2>
                <?php if ($attached) { ?>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <?php foreach ($attached as $test) { ?>
                            <form method="post" class="d-inline">
                                <?php echo hms_csrf_field(); ?>
                                <input type="hidden" name="action" value="detach">
                                <input type="hidden" name="template_id" value="<?php echo (int) $template['id']; ?>">
                                <input type="hidden" name="test_id" value="<?php echo (int) $test['id']; ?>">
                                <button class="btn btn-sm btn-outline-secondary">
                                    <?php echo hms_e($test['name']); ?> <i class="bi bi-x ms-1"></i>
                                </button>
                            </form>
                        <?php } ?>
                    </div>
                <?php } else { ?>
                    <p class="text-muted small">Not attached to any test yet.</p>
                <?php } ?>

                <form method="post" class="row g-2 align-items-end">
                    <?php echo hms_csrf_field(); ?>
                    <input type="hidden" name="action" value="attach">
                    <input type="hidden" name="template_id" value="<?php echo (int) $template['id']; ?>">
                    <div class="col-md-9">
                        <label class="form-label small">Attach a test that has no template yet</label>
                        <select name="test_id" class="form-select form-select-sm">
                            <option value="">Choose a test...</option>
                            <?php foreach ($unattached as $test) { ?>
                                <option value="<?php echo (int) $test['id']; ?>"><?php echo hms_e($test['name']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-outline-primary btn-sm w-100">Attach</button>
                    </div>
                </form>
            </div>
        <?php } ?>
    </div>
</div>
<?php hms_layout_footer(); ?>
