<?php
/**
 * AdvancedUserManager - page. The variables come from advancedusermanager.module.php
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}
$L = array_map('aum_h', $aumLang);
$url = aum_h($aumUrl);
$hidden = '<input type="hidden" name="aum_token" value="' . aum_h($aumToken) . '" />';
// GET forms: the query string of the action is lost, so its values go in the fields
$hiddenGet = '';
parse_str(substr($aumUrl, strpos($aumUrl, '?') + 1), $params);
foreach ($params as $k => $v) {
    $hiddenGet .= '<input type="hidden" name="' . aum_h($k) . '" value="' . aum_h($v) . '" />';
}
$option = function ($value, $label, $current) {
    return '<option value="' . aum_h($value) . '"' . ((string)$value === (string)$current ? ' selected' : '') . '>' . $label . '</option>';
};
?>
<div class="sectionBody aum">
    <?php // not the .tab-pane of the manager: its script would rebuild the tabs ?>
    <nav class="aum-tabs">
        <?php foreach (array('users' => 'fa-users', 'domains' => 'fa-at', 'export' => 'fa-download') + ($aumCan['delete'] ? array('backups' => 'fa-database') : array()) as $tab => $icon) { ?>
        <a href="<?= $url . '&amp;tab=' . $tab ?>"<?= $tab === $aumTab ? ' class="aum-on" aria-current="page"' : '' ?>><i class="fa <?= $icon ?>"></i> <?= $L['tab_' . $tab] ?></a>
        <?php } ?>
    </nav>

<?php if ($aumTab === 'users') {
    $f = array_map('aum_h', $aumFilters);
    $active = array_filter($aumFilters, 'strlen');
    unset($active['reg0']);
    $pageUrl = function (array $set) use ($aumUrl, $aumSort, $aumDesc, $aumLimit) {
        return aum_h($aumUrl . '&' . http_build_query($set + array('sort' => $aumSort, 'desc' => (int)$aumDesc, 'limit' => $aumLimit)));
    };
    $th = function ($key) use ($L, $aumSort, $aumDesc, $pageUrl) {
        $on = $aumSort === $key;
        return '<th><a href="' . $pageUrl(array('sort' => $key, 'desc' => (int)($on && !$aumDesc))) . '">' . $L['col_' . $key]
            . ' <i class="fa fa-sort' . ($on ? ($aumDesc ? '-desc' : '-asc') : ' aum-off') . '"></i></a></th>';
    };
    ?>
    <form method="post" action="<?= $url ?>" class="aum-card aum-filters" id="aumFilters" autocomplete="off">
        <?= $hidden ?><input type="hidden" name="aum_op" value="filter" />
        <div class="aum-field">
            <label for="aumReg"><?= $L['reg'] ?></label>
            <select name="f[reg]" id="aumReg" class="form-control">
                <?php foreach (array('' => 'any', 'before' => 'reg_before', 'after' => 'reg_after', 'between' => 'reg_between', 'unknown' => 'reg_unknown') as $v => $k) {
                    echo $option($v, $L[$k], $aumFilters['reg']);
                } ?>
            </select>
            <div class="aum-dates">
                <input type="date" name="f[reg1]" value="<?= $f['reg1'] ?>" class="form-control" data-show="aumReg:before,after,between" aria-label="<?= $L['reg'] ?>" />
                <input type="date" name="f[reg2]" value="<?= $f['reg2'] ?>" class="form-control" data-show="aumReg:between" aria-label="<?= $L['reg_between'] ?>" />
            </div>
            <?php if ($aumUndated) { ?>
            <label class="aum-check" data-show="aumReg:before,after,between"><input type="checkbox" name="f[reg0]" value="1"<?= $f['reg0'] !== '' ? ' checked' : '' ?> /> <?= aum_h(aum_ph($aumLang['reg_undated'], array('n' => $aumUndated))) ?></label>
            <?php } ?>
        </div>
        <div class="aum-field">
            <label for="aumLogin"><?= $L['login'] ?></label>
            <select name="f[login]" id="aumLogin" class="form-control">
                <?php foreach (array('' => 'any', 'notsince' => 'login_notsince', 'never' => 'login_never') as $v => $k) {
                    echo $option($v, $L[$k], $aumFilters['login']);
                } ?>
            </select>
            <div class="aum-dates"><input type="date" name="f[login1]" id="aumLogin1" value="<?= $f['login1'] ?>" class="form-control" data-show="aumLogin:notsince" aria-label="<?= $L['login_notsince'] ?>" /></div>
            <div class="aum-quick" data-show="aumLogin:notsince">
                <?php foreach (array(2, 3, 5, 10) as $y) { ?><a href="#" data-date="<?= date('Y-m-d', strtotime('-' . $y . ' years')) ?>"><?= aum_h(aum_ph($aumLang['years'], array('n' => $y))) ?></a> <?php } ?>
            </div>
        </div>
        <div class="aum-field">
            <label for="aumDomains"><?= $L['domains'] ?></label>
            <textarea name="f[domains]" id="aumDomains" class="form-control" rows="1" placeholder="example.com *.xyz *spam*"><?= $f['domains'] ?></textarea>
            <small><?= $L['domains_help'] ?></small>
        </div>
        <div class="aum-field">
            <label for="aumId1"><?= $L['id_range'] ?></label>
            <div class="aum-dates">
                <input type="number" min="1" name="f[id1]" id="aumId1" value="<?= $f['id1'] ?>" class="form-control" aria-label="ID min" />
                <input type="number" min="1" name="f[id2]" value="<?= $f['id2'] ?>" class="form-control" aria-label="ID max" />
            </div>
        </div>
        <div class="aum-field">
            <label for="aumQ"><?= $L['search'] ?></label>
            <input type="text" name="f[q]" id="aumQ" value="<?= $f['q'] ?>" class="form-control" />
            <small><?= $L['search_help'] ?><?php if ($x = $aumManager->extendedTables()) { echo ' + ' . aum_h(implode(', ', $x)); } ?><?= $aumManager->hasTvs() ? ' + ' . $L['origin_tv'] : '' ?></small>
        </div>
        <div class="aum-field">
            <?php // empty line: the buttons stay on the line of the fields ?>
            <span class="aum-label" aria-hidden="true">&nbsp;</span>
            <div class="aum-buttons">
                <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i> <?= $L['apply'] ?></button>
                <button type="submit" class="btn btn-secondary" form="aumReset"><?= $L['reset'] ?></button>
            </div>
        </div>
    </form>
    <form method="post" action="<?= $url ?>" id="aumReset"><?= $hidden ?><input type="hidden" name="aum_op" value="filter" /></form>

    <div id="aumList" class="aum-card" data-url="<?= $url ?>" data-token="<?= aum_h($aumToken) ?>" data-total="<?= (int)$aumTotal ?>" data-changeable="<?= (int)$aumChangeable ?>"
        data-filters="<?= aum_h(json_encode(strtoupper(aum_charset()) === 'UTF-8' ? $aumFilters : array_map(function ($v) {
            return mb_convert_encoding($v, 'UTF-8', aum_charset());
        }, $aumFilters))) ?>"
        data-error="<?= $L['error_network'] ?>" data-progress="<?= $L['progress'] ?>" data-confirm="<?= $L['confirm_title'] ?>" data-groups="<?= $L['groups_title'] ?>">
        <?php // these update the list at once; they belong to the form above, so nothing written there is lost ?>
        <div class="aum-now">
            <div class="aum-field">
                <label for="aumGroup"><?= $L['group'] ?></label>
                <select name="f[group]" id="aumGroup" class="form-control" form="aumFilters" autocomplete="off" data-auto>
                    <?= $option('', $L['any'], $aumFilters['group']) . $option('none', $L['group_none'], $aumFilters['group']) ?>
                    <?php foreach ($aumGroups as $g) {
                        echo $option($g['id'], aum_h($g['name'] . ' (' . $g['total'] . ')'), $aumFilters['group']);
                    } ?>
                </select>
            </div>
            <?php if (count($aumRoles)) { ?>
            <div class="aum-field">
                <label for="aumRole"><?= $L['role'] ?></label>
                <select name="f[role]" id="aumRole" class="form-control" form="aumFilters" autocomplete="off" data-auto>
                    <?= $option('', $L['role_web'], $aumFilters['role']) . ($aumCan['edit'] || !$aumEvo3 ? $option('all', $L['role_all'], $aumFilters['role']) : '') ?>
                    <?php foreach ($aumRoles as $id => $r) {
                        echo $option($id, aum_h(($id ? $r['name'] : $aumLang['role_none']) . ' (' . $r['total'] . ')'), $aumFilters['role']);
                    } ?>
                </select>
            </div>
            <?php } ?>
            <div class="aum-field">
                <label for="aumStatus"><?= $L['status'] ?></label>
                <select name="f[status]" id="aumStatus" class="form-control" form="aumFilters" autocomplete="off" data-auto>
                    <?php foreach (array('' => 'any', 'active' => 'status_active', 'blocked' => 'status_blocked') + ($aumManager->hasVerified() ? array('unverified' => 'status_unverified') : array()) as $v => $k) {
                        echo $option($v, $L[$k], $aumFilters['status']);
                    } ?>
                </select>
            </div>
        </div>
        <div class="aum-toolbar">
            <span><b><?= number_format($aumTotal, 0, '', ' ') ?></b> <?= $L[count($active) ? 'found' : 'found_all'] ?></span>
            <span class="aum-limits">
                <?php foreach (array(50, 100, 200, 500) as $n) { ?><a href="<?= $pageUrl(array('limit' => $n)) ?>"<?= $n === $aumLimit ? ' class="aum-on"' : '' ?>><?= $n ?></a><?php } ?>
                <span><?= $L['per_page'] ?></span>
            </span>
            <span class="aum-actions">
                <?php if ($aumTotal) { ?><button type="button" class="btn btn-secondary" id="aumExport"><i class="fa fa-download"></i> <?= $L['export'] ?></button><?php } ?>
                <?php if ($aumCan['groups']) { ?><button type="button" class="btn btn-secondary aum-need" id="aumGroups" disabled><i class="fa fa-folder-open"></i> <?= $L['groups_btn'] ?> <span>(<span class="aum-count">0</span>)</span></button><?php } ?>
                <?php if ($aumCan['delete']) { ?><button type="button" class="btn btn-danger aum-need" id="aumDelete" disabled><i class="fa fa-trash"></i> <?= $L['delete'] ?> <span>(<span class="aum-count">0</span>)</span></button><?php } ?>
            </span>
        </div>
        <?php
        // a list that looks empty must say who is left out, and why
        $locked = array();
        foreach ($aumFilters['role'] === '' ? $aumRoles : array() as $r) {
            if ($r['locked'] && $r['total']) {
                $locked[] = $r['name'] . ' (' . $r['total'] . ')';
            }
        }
        if (count($locked)) { ?>
        <div class="aum-info">
            <i class="fa fa-lock"></i> <span><?= $L['hidden_roles'] ?> <b><?= aum_h(implode(', ', $locked)) ?></b></span>
            <?php // sent with the other filters: it comes after the select, so its value wins ?>
            <button type="submit" form="aumFilters" name="f[role]" value="all" class="btn btn-sm btn-secondary"><?= $L['show_them'] ?></button>
        </div>
        <?php } ?>
        <?php if (!count($aumUsers)) { ?>
            <p class="aum-empty"><?= $L['no_users'] ?></p>
        <?php } else { ?>
        <div class="aum-all" id="aumAll" hidden>
            <span id="aumAllPage"><?= aum_h(aum_ph($aumLang['page_selected'], array('n' => count(array_filter($aumUsers, function ($u) { return !$u['locked']; }))))) ?> <a href="#" id="aumAllOn"><?= aum_h(aum_ph($aumLang['select_found'], array('n' => $aumChangeable))) ?></a></span>
            <span id="aumAllDone" hidden><b><?= aum_h(aum_ph($aumLang['found_selected'], array('n' => $aumChangeable))) ?></b> <a href="#" id="aumAllOff"><?= $L['cancel'] ?></a></span>
        </div>
        <div class="table-responsive">
        <table class="table data aum-table aum-pick">
            <thead><tr>
                <th><input type="checkbox" id="aumCheckAll" title="<?= $L['select_page'] ?>" aria-label="<?= $L['select_page'] ?>" /></th>
                <?php foreach (array('id', 'username', 'fullname', 'email', 'created', 'last', 'logins') as $k) {
                    echo $th($k);
                } ?>
                <th><?= $L['group'] ?></th>
                <?php if (count($aumRoles)) { ?><th><?= $L['role'] ?></th><?php } ?>
                <th></th>
            </tr></thead>
            <tbody>
            <?php $detailTitles = $aumManager->extraColumns();
            foreach ($aumUsers as $u) { ?>
            <tr>
                <td><?php if ($u['locked']) { ?><i class="fa fa-lock aum-off" title="<?= $L['managers_safe'] . (count($u['why']) ? ' (' . aum_h(implode(', ', array_slice($u['why'], 0, 6)) . (count($u['why']) > 6 ? '...' : '')) . ')' : '') ?>"></i><?php } else { ?><input type="checkbox" name="aumUser[]" class="aum-check-user" value="<?= $u['id'] ?>" aria-label="<?= aum_h($u['username']) ?>" /><?php } ?></td>
                <td><?= $u['id'] ?></td>
                <td><?php // the managers of 1.4 are listed only to who can open them ?><?php if ($aumCan['edit'] || $u['manager']) { ?><a href="index.php?a=<?= $u['manager'] ? 12 : 88 ?>&amp;id=<?= $u['id'] ?>" target="main"><?= aum_h($u['username']) ?></a><?php } else { echo aum_h($u['username']); } ?><?php if ($u['blocked']) { ?> <span class="aum-badge"><?= $L['status_blocked'] ?></span><?php } ?></td>
                <td><?= aum_h($u['fullname']) ?></td>
                <td><?= aum_h($u['email']) ?></td>
                <td class="text-nowrap"><?= aum_date($u['created'], '<span class="aum-off">?</span>') ?></td>
                <td class="text-nowrap"><?= aum_date($u['last'], '<span class="aum-off">' . $L['login_never'] . '</span>') ?></td>
                <td><?= $u['logins'] ?></td>
                <td><?php foreach ($u['groups'] as $g) { ?><span class="aum-chip"><?= aum_h($g) ?></span> <?php } ?></td>
                <?php if (count($aumRoles)) { ?><td><?= aum_h($u['role']) ?></td><?php } ?>
                <td><?php if (count($u['details'])) { ?><button type="button" class="btn btn-sm aum-more" title="<?= $L['details'] ?>" aria-label="<?= $L['details'] ?>" aria-expanded="false"><i class="fa fa-angle-down"></i></button><?php } ?></td>
            </tr>
            <?php if (count($u['details'])) { ?>
            <tr class="aum-details" hidden><td></td><td colspan="10"><?php foreach ($u['details'] as $k => $v) { ?><div><b><?= aum_h(isset($detailTitles[$k]) ? $detailTitles[$k] : $k) ?>:</b> <?= aum_h($v) ?></div><?php } ?></td></tr>
            <?php } ?>
            <?php } ?>
            </tbody>
        </table>
        </div>
        <?php } ?>
        <?php if ($aumPages > 1) { ?>
        <nav class="aum-pagination">
            <?php if ($aumPageNo > 1) { ?><a href="<?= $pageUrl(array('p' => $aumPageNo - 1)) ?>" rel="prev" title="<?= $L['prev'] ?>" aria-label="<?= $L['prev'] ?>"><i class="fa fa-angle-left"></i></a><?php } ?>
            <?php $last = 0;
            foreach (aum_page_numbers($aumPageNo, $aumPages) as $n) {
                echo $n > $last + 1 ? '<span>&hellip;</span>' : '';
                echo $n === $aumPageNo ? '<b aria-current="page">' . $n . '</b>' : '<a href="' . $pageUrl(array('p' => $n)) . '">' . $n . '</a>';
                $last = $n;
            } ?>
            <?php if ($aumPageNo < $aumPages) { ?><a href="<?= $pageUrl(array('p' => $aumPageNo + 1)) ?>" rel="next" title="<?= $L['next'] ?>" aria-label="<?= $L['next'] ?>"><i class="fa fa-angle-right"></i></a><?php } ?>
        </nav>
        <?php } ?>
        <?php if (count($aumRoles) && $aumCan['edit']) { ?><p class="aum-note"><i class="fa fa-lock"></i> <?= $L['managers_safe'] ?></p><?php } ?>
    </div>

    <div class="aum-modal" id="aumModal" hidden>
        <div class="aum-box" role="dialog" aria-modal="true" aria-labelledby="aumTitle">
            <h3 id="aumTitle"></h3>
            <div id="aumAskDelete" class="aum-ask">
                <p><?= $L['confirm_text'] ?></p>
                <label><input type="checkbox" id="aumBackup"<?= $aumDir['error'] === '' ? ' checked' : ' disabled' ?> /> <?= $L['confirm_backup'] ?></label>
            </div>
            <div id="aumAskGroup" class="aum-ask">
                <?php if (!count($aumGroups)) { ?><p><?= $L['groups_empty'] ?></p><?php } else { ?>
                <?php foreach (array('add', 'move', 'remove') as $i => $k) { ?>
                <label class="aum-radio"><input type="radio" name="aumAction" value="<?= $k ?>"<?= $i ? '' : ' checked' ?> /> <b><?= $L['group_' . $k] ?></b><small><?= $L['group_' . $k . '_help'] ?></small></label>
                <?php } ?>
                <label for="aumTarget"><?= $L['group'] ?></label>
                <select id="aumTarget" class="form-control"><?php foreach ($aumGroups as $g) {
                    echo $option($g['id'], aum_h($g['name']), '');
                } ?></select>
                <?php } ?>
            </div>
            <div id="aumRun" hidden><progress id="aumBar" value="0" max="1"></progress> <span id="aumStep"></span><p><?= $L['progress_wait'] ?></p></div>
            <div id="aumErrors" class="aum-errors" hidden></div>
            <div class="aum-modal-buttons">
                <button type="button" class="btn btn-secondary" id="aumCancel"><?= $L['cancel'] ?></button>
                <button type="button" class="btn btn-danger aum-go" id="aumGoDelete"><i class="fa fa-trash"></i> <?= $L['delete'] ?></button>
                <button type="button" class="btn btn-primary aum-go" id="aumGoGroup"<?= count($aumGroups) ? '' : ' disabled' ?>><i class="fa fa-check"></i> <?= $L['confirm'] ?></button>
                <button type="button" class="btn btn-secondary" id="aumClose" hidden><?= $L['close'] ?></button>
            </div>
        </div>
    </div>

    <div class="aum-modal" id="aumExportModal" hidden>
        <form method="post" action="<?= $url ?>" class="aum-box" id="aumExportForm" role="dialog" aria-modal="true" aria-labelledby="aumExportTitle">
            <h3 id="aumExportTitle"><?= $L['export'] ?></h3>
            <?= $hidden ?><input type="hidden" name="aum_op" value="export" /><input type="hidden" name="ids" value="" /><input type="hidden" name="filters" value="" />
            <input type="hidden" name="sort" value="<?= aum_h($aumSort) ?>" /><input type="hidden" name="desc" value="<?= $aumDesc ? '1' : '' ?>" />
            <div class="aum-field">
                <label><input type="radio" name="all" value="1" checked /> <?= aum_h(aum_ph($aumLang['export_all'], array('n' => $aumTotal))) ?></label>
                <label id="aumExportSelected"><input type="radio" name="all" value="" /> <?= $L['export_selected'] ?> <span>(<span class="aum-count">0</span>)</span></label>
            </div>
            <div class="aum-field">
                <label for="aumFormat"><?= $L['format'] ?></label>
                <select name="format" id="aumFormat" class="form-control">
                    <?= $option('comma', $L['format_comma'], 'comma') . $option('semicolon', $L['format_semicolon'], '') . $option('pdf', $L['format_pdf'], '') ?>
                </select>
            </div>
            <div class="aum-field">
                <span class="aum-label"><?= $L['columns'] ?></span>
                <div class="aum-columns">
                <?php foreach (array_keys(AdvancedUserExport::columns()) as $k) { ?>
                    <label><input type="checkbox" name="cols[]" value="<?= $k ?>" data-csv="<?= (int)in_array($k, AdvancedUserExport::defaults('comma'), true) ?>" data-pdf="<?= (int)in_array($k, AdvancedUserExport::defaults('pdf'), true) ?>" /> <?= $L[AdvancedUserExport::columns()[$k]] ?></label>
                <?php }
                foreach ($aumManager->extraColumns() as $k => $title) { ?>
                    <label><input type="checkbox" name="cols[]" value="x_<?= aum_h($k) ?>" data-csv="0" data-pdf="0" /> <?= aum_h($title) ?></label>
                <?php } ?>
                </div>
            </div>
            <div class="aum-field">
                <label><input type="checkbox" name="newsletter" value="1" /> <?= $L['newsletter'] ?></label>
                <small><?= $L['newsletter_help'] ?></small>
            </div>
            <div class="aum-modal-buttons">
                <button type="button" class="btn btn-secondary" id="aumExportCancel"><?= $L['cancel'] ?></button>
                <button type="submit" class="btn btn-primary" id="aumExportGo"><i class="fa fa-download"></i> <?= $L['export'] ?></button>
            </div>
        </form>
    </div>

<?php } elseif ($aumTab === 'domains') { ?>
    <div class="aum-card">
    <form method="get" action="index.php" class="aum-toolbar">
        <?= $hiddenGet ?><input type="hidden" name="tab" value="domains" /><input type="hidden" name="sort" value="<?= aum_h($aumSort) ?>" />
        <input type="text" name="dq" value="<?= aum_h($aumSearch) ?>" class="form-control aum-search" placeholder="<?= $L['domain_search'] ?>" aria-label="<?= $L['domain_search'] ?>" />
        <button type="submit" class="btn btn-secondary"><i class="fa fa-search"></i> <?= $L['apply'] ?></button>
    </form>
    <?php if (!count($aumDomains)) { ?><p class="aum-empty"><?= $L['no_domains'] ?></p><?php } else { ?>
    <form method="post" action="<?= $url ?>" id="aumDomainForm">
        <?= $hidden ?><input type="hidden" name="aum_op" value="filter" />
        <div class="aum-toolbar">
            <span><?= $L['domain_help'] ?><?php if (count($aumDomains) === $aumMax) { echo ' ' . aum_h(aum_ph($aumLang['domain_max'], array('n' => $aumMax))); } ?></span>
            <button type="submit" class="btn btn-primary" id="aumShow" disabled><i class="fa fa-users"></i> <?= $L['show_users'] ?> <span>(<span id="aumShowCount">0</span>)</span></button>
        </div>
        <div class="table-responsive">
        <table class="table data aum-table aum-pick">
            <thead><tr>
                <th><input type="checkbox" id="aumDomainAll" title="<?= $L['select_page'] ?>" aria-label="<?= $L['select_page'] ?>" /></th>
                <?php foreach (array('domain', 'total', 'never', 'last') as $k) { ?>
                <th><a href="<?= aum_h($aumUrl . '&' . http_build_query(array('tab' => 'domains', 'dq' => $aumSearch, 'sort' => $k))) ?>"><?= $L['dom_' . $k] ?><?= $k === $aumSort ? ' <i class="fa fa-sort-desc"></i>' : '' ?></a></th>
                <?php } ?>
            </tr></thead>
            <tbody>
            <?php foreach ($aumDomains as $d) { ?>
            <tr>
                <td><input type="checkbox" class="aum-check-domain" name="domain[]" data-n="<?= (int)$d['total'] ?>" value="<?= aum_h($d['domain'] === '' ? AdvancedUserManager::NO_EMAIL : $d['domain']) ?>" aria-label="<?= $d['domain'] === '' ? $L['dom_none'] : aum_h($d['domain']) ?>" /></td>
                <td><?= $d['domain'] === '' ? '<i>' . $L['dom_none'] . '</i>' : aum_h($d['domain']) ?></td>
                <td><?= (int)$d['total'] ?></td>
                <td><?= (int)$d['never'] ?></td>
                <td><?= aum_date((int)$d['last_login'], '<span class="aum-off">' . $L['login_never'] . '</span>') ?></td>
            </tr>
            <?php } ?>
            </tbody>
        </table>
        </div>
    </form>
    <?php } ?>
    </div>

<?php } elseif ($aumTab === 'export') {
    include $aumPath . 'includes/view_export.php';
} else { ?>
    <div class="aum-card">
    <form method="post" action="<?= $url ?>" class="aum-toolbar">
        <?= $hidden ?><input type="hidden" name="aum_op" value="backup" />
        <button type="submit" class="btn btn-success"<?= $aumDir['error'] !== '' ? ' disabled' : '' ?>><i class="fa fa-database"></i> <?= $L['backup_now'] ?></button>
        <span><?= $L['backup_help'] ?></span>
    </form>
    <?php if (!count($aumBackups)) { ?><p class="aum-empty"><?= $L['no_backups'] ?></p><?php } else { ?>
    <div class="table-responsive">
    <table class="table data aum-table">
        <thead><tr><th><?= $L['file'] ?></th><th><?= $L['content'] ?></th><th><?= $L['size'] ?></th><th><?= $L['date'] ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($aumBackups as $b) { ?>
        <tr>
            <td><?= aum_h($b['name']) ?></td>
            <td><?= $L[$b['all'] ? 'content_all' : 'content_deleted'] ?></td>
            <td><?= aum_h(aum_size($b['size'])) ?></td>
            <td class="text-nowrap"><?= date('Y-m-d H:i', $b['time']) ?></td>
            <td class="text-nowrap">
                <a class="btn btn-sm btn-secondary" href="<?= aum_h($aumUrl . '&aum_dl=' . $b['name']) ?>" title="<?= $L['download'] ?>"><i class="fa fa-download"></i></a>
                <form method="post" action="<?= $url ?>" class="aum-inline" data-ask="<?= $L['restore_confirm'] ?>">
                    <?= $hidden ?><input type="hidden" name="aum_op" value="restore" /><input type="hidden" name="file" value="<?= aum_h($b['name']) ?>" />
                    <button type="submit" class="btn btn-sm btn-secondary"><i class="fa fa-undo"></i> <?= $L['restore'] ?></button>
                </form>
                <form method="post" action="<?= $url ?>" class="aum-inline" data-ask="<?= $L['backup_confirm'] ?>">
                    <?= $hidden ?><input type="hidden" name="aum_op" value="backup_delete" /><input type="hidden" name="file" value="<?= aum_h($b['name']) ?>" />
                    <button type="submit" class="btn btn-sm btn-danger" title="<?= $L['delete'] ?>"><i class="fa fa-trash"></i></button>
                </form>
            </td>
        </tr>
        <?php } ?>
        </tbody>
    </table>
    </div>
    <?php } ?>
    </div>
<?php } ?>

</div>
