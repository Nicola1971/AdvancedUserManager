<?php
/**
 * AdvancedUserManager - conditions on the fields, for the Users tab and the export tab.
 * The rows are built by js/conditions.js. Included with $condState: list of
 * array(key, operator, text), and $condMatch: any, or empty for all.
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}
$condWords = array('groups' => array_column($aumManager->fieldGroups($aumLang), 0), 'ops' => array(), 'date' => array('gt' => $aumLang['reg_after'], 'lt' => $aumLang['reg_before']));
foreach (array_keys(AdvancedUserManager::operators()) as $k) {
    $condWords['ops'][] = array($k, $aumLang['op_' . $k]);
}
foreach (array('field_title', 'value', 'remove', 'in_example') as $k) {
    $condWords[$k] = $aumLang[$k];
}
?>
            <div class="aum-condbox" id="aumCondBox" data-fields="<?= aum_attr($aumManager->conditionFields($aumLang)) ?>" data-state="<?= aum_attr($condState) ?>" data-words="<?= aum_attr($condWords) ?>">
                <div class="aum-match" id="aumMatchBox" hidden>
                    <label for="aumMatch"><?= $L['match'] ?></label>
                    <select name="match" id="aumMatch" class="form-control">
                        <?= $option('', $L['match_all'], $condMatch) . $option('any', $L['match_any'], $condMatch) ?>
                    </select>
                </div>
                <div id="aumConds"></div>
                <div class="aum-condbar">
                    <button type="button" class="btn btn-sm btn-secondary" id="aumCondAdd"><i class="fa fa-plus"></i> <?= $L['cond_add'] ?></button>
                    <small id="aumCondHelp" hidden><?= $L['cond_help'] ?></small>
                </div>
            </div>
