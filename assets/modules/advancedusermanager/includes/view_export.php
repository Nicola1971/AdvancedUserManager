<?php
/**
 * AdvancedUserManager - export tab. Included by view.php; the lists of the fields
 * are built by js/export.js from the data attributes of the form.
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}
$fieldList = array();
$aumGroupsOfFields = $aumManager->fieldGroups($aumLang);
foreach ($aumGroupsOfFields as $i => $group) {
    foreach ($group[1] as $key => $title) {
        $fieldList[] = array($key, $title, $i);
    }
}
if ($aumState['format'] === 'print') {
    $aumState['format'] = 'pdf'; // templates saved before the direct PDF
}
$words = array();
foreach (array('up', 'down', 'remove', 'field_title', 'no_users', 'preview_count', 'error_network', 'tpl_replace') as $k) {
    $words[$k] = $aumLang[$k];
}
$words['groups'] = array_column($aumGroupsOfFields, 0);
?>
    <div class="aum-card">
        <div class="aum-toolbar aum-templates">
            <label for="aumTpl"><b><?= $L['template'] ?></b></label>
            <select id="aumTpl" class="form-control aum-search" data-url="<?= $url ?>&amp;tab=export">
                <?= $option('', $L['tpl_new'], $aumTpl) ?>
                <?php foreach ($aumTemplates as $id => $t) {
                    echo $option($id, aum_h($t['name']), $aumTpl);
                } ?>
            </select>
            <?php if ($aumTpl !== '' && $aumCan['save']) { ?>
            <form method="post" action="<?= $url ?>" class="aum-inline" data-ask="<?= $L['tpl_confirm'] ?>">
                <?= $hidden ?><input type="hidden" name="aum_op" value="tpl_delete" /><input type="hidden" name="tpl" value="<?= aum_h($aumTpl) ?>" />
                <button type="submit" class="btn btn-secondary"><i class="fa fa-trash"></i> <?= $L['tpl_delete'] ?></button>
            </form>
            <?php } ?>
            <span class="aum-off"><?= $L['tpl_help'] ?></span>
        </div>
    </div>

    <form method="post" action="<?= $url ?>" id="aumCustom" data-url="<?= $url ?>" data-fields="<?= aum_attr($fieldList) ?>" data-state="<?= aum_attr($aumState) ?>" data-words="<?= aum_attr($words) ?>">
        <?= $hidden ?><input type="hidden" name="aum_op" value="custom" />
        <input type="hidden" name="filters" value="<?= aum_attr($aumFilters) ?>" />

        <div class="aum-card">
            <h3><?= $L['exp_who'] ?></h3>
            <div class="aum-who">
                <label><input type="radio" name="who" value="all"<?= $aumState['who'] === 'all' ? ' checked' : '' ?> /> <?= $L['exp_all'] ?></label>
                <label><input type="radio" name="who" value="list"<?= $aumState['who'] === 'list' ? ' checked' : '' ?> /> <?= aum_h(aum_ph($aumLang[$aumActive ? 'exp_list' : 'exp_list_none'], array('n' => $aumTotal))) ?></label>
                <?php if (count($aumGroups)) { ?>
                <label><input type="radio" name="who" value="group"<?= $aumState['who'] === 'group' ? ' checked' : '' ?> /> <?= $L['group'] ?></label>
                <select name="group" class="form-control aum-search" aria-label="<?= $L['group'] ?>"><?php if ($aumState['who'] === 'group' && !$aumManager->groupExists((string)$aumState['group'])) { ?><option value="" selected disabled><?= $L['view_choose'] ?></option><?php } ?><?php foreach ($aumGroups as $g) {
                    echo $option($g['id'], aum_h($g['name'] . ' (' . $g['total'] . ')'), $aumState['group']);
                } ?></select>
                <?php } ?>
            </div>
            <?php $condState = $aumState['conditions'];
            $condMatch = $aumState['match'];
            include $aumPath . 'includes/view_conditions.php'; ?>
        </div>

        <div class="aum-card">
            <h3><?= $L['exp_fields'] ?></h3>
            <div class="aum-build">
                <div>
                    <input type="search" id="aumFind" class="form-control" placeholder="<?= $L['field_search'] ?>" aria-label="<?= $L['field_search'] ?>" />
                    <div id="aumAvailable"></div>
                </div>
                <div>
                    <p class="aum-buildhead"><b><?= $L['exp_chosen'] ?></b> <?= $L['exp_chosen_help'] ?></p>
                    <ol id="aumChosen" class="aum-order"></ol>
                    <p class="aum-empty" id="aumNone"><?= $L['exp_none'] ?></p>
                    <div class="aum-sort">
                        <label for="aumSortBy"><?= $L['sort_by'] ?></label>
                        <select name="sort" id="aumSortBy" class="form-control">
                            <?php foreach ($aumGroupsOfFields as $group) { ?>
                            <optgroup label="<?= aum_h($group[0]) ?>">
                                <?php foreach ($group[1] as $k => $title) {
                                    echo $option($k, aum_h($title), $aumState['sort']);
                                } ?>
                            </optgroup>
                            <?php } ?>
                        </select>
                        <select name="desc" class="form-control" aria-label="<?= $L['sort_by'] ?>">
                            <?= $option('', $L['sort_asc'], $aumState['desc'] ? '1' : '') . $option('1', $L['sort_desc'], $aumState['desc'] ? '1' : '') ?>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <div class="aum-card">
            <h3><?= $L['preview'] ?></h3>
            <p id="aumPreviewInfo" aria-live="polite"></p>
            <div class="table-responsive" id="aumPreviewBox" hidden><table class="table data aum-table"><thead><tr></tr></thead><tbody></tbody></table></div>
        </div>

        <div class="aum-card aum-finish">
            <div class="aum-field">
                <label for="aumFormat2"><?= $L['format'] ?></label>
                <select name="format" id="aumFormat2" class="form-control">
                    <?= $option('comma', $L['format_comma'], $aumState['format']) . $option('semicolon', $L['format_semicolon'], $aumState['format']) . $option('pdf', $L['format_pdf'], $aumState['format']) ?>
                </select>
                <label for="aumFile2" class="aum-label aum-next"><?= $L['file_name'] ?></label>
                <input type="text" name="file" id="aumFile2" maxlength="80" class="form-control" value="<?= aum_h($aumState['file']) ?>" placeholder="users" />
                <small><?= $L['file_help'] ?></small>
                <label class="aum-check"><input type="checkbox" name="newsletter" value="1"<?= $aumState['newsletter'] ? ' checked' : '' ?> /> <?= $L['newsletter'] ?></label>
                <small><?= $L['newsletter_help'] ?></small>
                <button type="submit" class="btn btn-primary" id="aumCustomGo" disabled><i class="fa fa-download"></i> <?= $L['export'] ?></button>
            </div>
            <?php if ($aumCan['save']) { ?>
            <div class="aum-field">
                <label for="aumTplName"><?= $L['tpl_save_as'] ?></label>
                <input type="text" name="tpl_name" id="aumTplName" maxlength="80" class="form-control" value="<?= aum_h($aumState['name']) ?>" placeholder="<?= $L['tpl_example'] ?>" />
                <small><?= $L['tpl_save_help'] ?></small>
                <button type="button" class="btn btn-success" id="aumTplSave" disabled><i class="fa fa-save"></i> <?= $L['tpl_save'] ?></button>
            </div>
            <?php } ?>
        </div>
    </form>
