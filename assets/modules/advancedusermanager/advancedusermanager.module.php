<?php
/**
 * AdvancedUserManager 1.1.0 for Evolution CMS 1.4, 3.1 and 3.5 (PHP 7.4 or later)
 *
 * Manages users in bulk: filters, groups, exports, deletion with backup.
 *
 * Included by the module code (install/assets/modules/AdvancedUserManager.tpl)
 * inside evalModule(): the module properties are local variables.
 *
 * @author  Nicola Lambathakis http://www.tattoocms.it/
 * @license GPL
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}
if (!isset($modx) || !is_object($modx)) {
    $modx = function_exists('evo') ? evo() : evolutionCMS();
}
$aumPath = MODX_BASE_PATH . 'assets/modules/advancedusermanager/';
require_once $aumPath . 'includes/functions.php';
require_once $aumPath . 'classes/AdvancedUserManager.php';
require_once $aumPath . 'classes/AdvancedUserExport.php';
require_once $aumPath . 'classes/AdvancedUserPdf.php';

$aumVersion = '1.1.0';
$aumEvo3 = defined('EVO_CORE_PATH');
$aumModuleId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
aum_charset((string)aum_cfg($modx, 'modx_charset', 'UTF-8'));
$aumLang = aum_load_lang($aumPath . 'lang/', aum_cfg($modx, 'manager_language', 'english'));

// the same permissions the manager asks for on a single user
$aumCan = array(
    'edit'   => (bool)$modx->hasPermission($aumEvo3 ? 'edit_user' : 'edit_web_user'),
    'delete' => (bool)$modx->hasPermission($aumEvo3 ? 'delete_user' : 'delete_web_user'),
    // Evo 3.5 has its own permission for the groups
    'groups' => (bool)$modx->hasPermission($aumEvo3 ? 'save_user' : 'save_web_user')
        && (!class_exists('EvolutionCMS\\Support\\UserGroupGuard') || (bool)$modx->hasPermission('manage_groups')),
);
$aumCan['save'] = (bool)$modx->hasPermission($aumEvo3 ? 'save_user' : 'save_web_user'); // export templates
// without the permission to edit users: search and export only, for who was given this module
if (!$aumCan['edit']) {
    if (!aum_is_viewer($modx, $aumModuleId)) {
        return aum_page($modx, $aumLang, '', array(array('alert', $aumLang['no_access'])), $aumVersion);
    }
    $aumCan = array('edit' => false, 'delete' => false, 'groups' => false, 'save' => false);
}
if ($aumEvo3 && !in_array(\DB::connection()->getDriverName(), array('mysql', 'mariadb'), true)) {
    return aum_page($modx, $aumLang, '', array(array('alert', $aumLang['error_database'])), $aumVersion);
}

$aumUrl = 'index.php?a=112&id=' . $aumModuleId;
// Evo 3.5.8+: every request to a=112 (GET too) must carry the manager CSRF token
if ($aumEvo3 && function_exists('csrf_token')) {
    $aumUrl .= '&_token=' . rawurlencode((string)csrf_token());
}

// the installers do not read @icon: the module sets its own icon while it has none
if ($aumModuleId > 0) {
    $aumTable = $modx->getFullTableName('site_modules');
    $aumIcon = $modx->db->getValue($modx->db->select('icon', $aumTable, 'id=' . $aumModuleId));
    if ($aumIcon !== false && trim((string)$aumIcon) === '') {
        $modx->db->update(array('icon' => 'fa fa-users'), $aumTable, 'id=' . $aumModuleId);
    }
}

$aumManager = new AdvancedUserManager($modx, $aumEvo3, isset($extended_tables) ? $extended_tables : 'web_user_attributes_extended');
if (!$aumManager->isReady()) {
    return aum_page($modx, $aumLang, '', array(array('alert', $aumLang['error_tables'])), $aumVersion);
}
// Evo 1.4: the managers are shown to who can see them in the manager
if (!$aumEvo3 && $modx->hasPermission('edit_user')) {
    $aumManager->showManagers();
}
if ($aumEvo3 && !$aumCan['edit']) {
    $aumManager->hideManagers();
}
$aumManager->setLabels(array('a_gender' => array(1 => $aumLang['gender_1'], 2 => $aumLang['gender_2'], 3 => $aumLang['gender_3'])));
$aumDir = array('path' => '', 'error' => '');
if ($aumCan['delete']) {
    $aumDir = aum_backup_dir(isset($backup_dir) ? $backup_dir : '', MODX_BASE_PATH);
    if ($aumDir['error'] === '') {
        aum_adopt_backups($aumDir['path']);
    }
}

if (!isset($_SESSION['advancedusermanager']) || !is_array($_SESSION['advancedusermanager'])) {
    $_SESSION['advancedusermanager'] = array('token' => bin2hex(random_bytes(16)), 'filters' => array(), 'messages' => array());
}
$aumSession = &$_SESSION['advancedusermanager'];
$aumToken = $aumSession['token'];

// ------------------------------------------------------------------ actions (POST)
$aumOp = isset($_POST['aum_op']) && is_string($_POST['aum_op']) ? $_POST['aum_op'] : '';
if ($aumOp !== '') {
    $aumAjax = in_array($aumOp, array('prepare', 'delete', 'group', 'finish', 'preview'), true);
    if (!isset($_POST['aum_token']) || !is_string($_POST['aum_token']) || !hash_equals($aumToken, $_POST['aum_token'])) {
        if ($aumAjax) {
            aum_json(array('error' => $aumLang['invalid_request']));
        }
        $aumSession['messages'][] = array('alert', $aumLang['invalid_request']);
        aum_redirect($aumUrl);
    }
    $aumNeeds = array('delete' => 'delete', 'group' => 'groups', 'backup' => 'delete', 'restore' => 'delete', 'backup_delete' => 'delete', 'tpl_save' => 'save', 'tpl_delete' => 'save', 'view_save' => 'save', 'view_delete' => 'save', 'recover' => 'save', 'tpl_download' => 'save');
    $aumDenied = in_array($aumOp, array('prepare', 'finish'), true) ? !$aumCan['delete'] && !$aumCan['groups'] : isset($aumNeeds[$aumOp]) && !$aumCan[$aumNeeds[$aumOp]];
    if ($aumDenied) {
        if ($aumAjax) {
            aum_json(array('error' => $aumLang['no_permission']));
        }
        $aumSession['messages'][] = array('alert', $aumLang['no_permission']);
        aum_redirect($aumUrl);
    }
    @set_time_limit(0);
    $aumIds = isset($_POST['ids']) && is_string($_POST['ids']) && $_POST['ids'] !== '' ? explode(',', $_POST['ids']) : array();

    // back to the list with the same order and the same number of users
    $aumBack = '';
    foreach (array('sort', 'desc', 'limit') as $k) {
        $aumBack .= isset($_POST[$k]) && is_string($_POST[$k]) && $_POST[$k] !== '' ? '&' . $k . '=' . rawurlencode($_POST[$k]) : '';
    }

    // folder for the copies of the templates, also for who cannot use the backups
    $aumCopies = function () use ($aumDir, &$backup_dir) {
        $dir = $aumDir['path'] !== '' ? $aumDir : aum_backup_dir(isset($backup_dir) ? $backup_dir : '', MODX_BASE_PATH);
        return $dir['error'] === '' ? $dir['path'] : '';
    };

    switch ($aumOp) {
        case 'filter':
            // from the email domains tab: the chosen domains replace every other filter
            $input = isset($_POST['f']) && is_array($_POST['f']) ? $_POST['f'] : array();
            if (isset($_POST['domain']) && is_array($_POST['domain'])) {
                $input = array('domains' => implode(' ', array_filter($_POST['domain'], 'is_string')));
            }
            try {
                $conds = AdvancedUserExport::chosenConditions($_POST);
                $input['conds'] = count($conds) ? json_encode(aum_to_utf8($conds)) : '';
                $input['match'] = isset($_POST['match']) ? $_POST['match'] : '';
                $aumSession['filters'] = AdvancedUserManager::cleanFilters($input);
            } catch (InvalidArgumentException $e) {
                $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
            }
            aum_redirect($aumUrl . $aumBack);
            break;

        // columns of the list: a preference of the manager, so no permission is needed
        case 'columns':
            $aumManager->saveListColumns(isset($_POST['show']) && is_array($_POST['show']) && empty($_POST['standard']) ? array_filter($_POST['show'], 'is_string') : array());
            aum_redirect($aumUrl . $aumBack);
            break;

        // templates of the list: columns, their order, sort order and, if wanted, the search
        case 'view_open':
            $list = aum_from_utf8($aumManager->templates('views'));
            $id = isset($_POST['view']) && is_string($_POST['view']) ? $_POST['view'] : '';
            if ($id === 'standard') {
                $list = array($id => array('columns' => array(), 'filters' => array(), 'sort' => 'id', 'desc' => false));
            }
            if (!isset($list[$id])) {
                aum_redirect($aumUrl . $aumBack);
            }
            $view = $list[$id];
            $aumManager->saveListColumns($view['columns']);
            if (is_array($view['filters'])) {
                $aumSession['filters'] = AdvancedUserManager::cleanFilters($view['filters']);
            }
            $aumSession['view'] = $id;
            if (count(array_diff($view['columns'], $aumManager->listColumns()))) {
                $aumSession['messages'][] = array('alert', $aumLang['tpl_missing']);
            }
            aum_redirect($aumUrl . '&sort=' . rawurlencode($view['sort']) . '&desc=' . (int)$view['desc'] . (isset($_POST['limit']) ? '&limit=' . (int)$_POST['limit'] : ''));
            break;

        case 'view_save':
            try {
                $name = isset($_POST['view_name']) && is_string($_POST['view_name']) ? trim($_POST['view_name']) : '';
                if ($name === '') {
                    throw new InvalidArgumentException('error_name');
                }
                $filters = null;
                if (!empty($_POST['view_search'])) {
                    $filters = AdvancedUserManager::cleanFilters($aumSession['filters']);
                    $aumManager->count($filters); // a wrong search is not saved
                }
                $list = $aumManager->templates('views');
                $id = '';
                foreach ($list as $k => $t) {
                    if ($t['name'] === aum_to_utf8($name)) {
                        $id = (string)$k; // same name: updated
                    }
                }
                if ($id === '') {
                    $id = 'v' . bin2hex(random_bytes(5));
                }
                $list[$id] = aum_to_utf8(array('name' => $name, 'columns' => $aumManager->listColumns(), 'filters' => $filters,
                    'sort' => isset($_POST['sort']) && is_string($_POST['sort']) && $aumManager->isSort($_POST['sort']) ? $_POST['sort'] : 'id', 'desc' => !empty($_POST['desc'])));
                $aumManager->saveTemplates($list, 'views', $aumCopies());
                $aumSession['view'] = $id;
                $aumSession['messages'][] = array('success', $aumLang['tpl_saved'] . ' ' . $aumLang[$filters === null ? 'view_without' : 'view_with']);
            } catch (InvalidArgumentException $e) {
                $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
            }
            aum_redirect($aumUrl . $aumBack);
            break;

        case 'view_delete':
            $list = $aumManager->templates('views');
            if (isset($_POST['view']) && is_string($_POST['view']) && isset($list[$_POST['view']])) {
                unset($list[$_POST['view']]);
                try {
                    $aumManager->saveTemplates($list, 'views', $aumCopies());
                    $aumSession['messages'][] = array('success', $aumLang['tpl_deleted']);
                } catch (InvalidArgumentException $e) {
                    $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
                }
            }
            aum_redirect($aumUrl . $aumBack);
            break;

        // the users to change: fixed before the first change, and saved in the backup
        case 'prepare':
            try {
                if (!empty($_POST['all'])) {
                    $filters = aum_post_filters();
                    if ($filters === null) {
                        aum_json(array('error' => $aumLang['invalid_request']));
                    }
                    $aumIds = $aumManager->filterIds($aumManager->ids($filters)); // the list can show managers too
                } else {
                    $aumIds = $aumManager->filterIds($aumIds);
                }
                // more users than the number confirmed by the person
                if (count($aumIds) > (isset($_POST['expected']) ? (int)$_POST['expected'] : 0)) {
                    aum_json(array('error' => $aumLang['error_changed']));
                }
                $file = '';
                if (count($aumIds) && !empty($_POST['backup']) && $aumCan['delete']) {
                    if ($aumDir['error'] !== '') {
                        throw new RuntimeException($aumDir['error']);
                    }
                    $file = aum_backup_name('deleted');
                    if ($aumManager->backup($aumDir['path'] . $file, $aumIds) !== count($aumIds)) {
                        throw new RuntimeException('error_backup');
                    }
                }
                aum_json(array('ids' => $aumIds, 'backup' => $file));
            } catch (InvalidArgumentException $e) {
                aum_json(array('error' => $aumLang[$e->getMessage()]));
            } catch (RuntimeException $e) {
                aum_json(array('error' => isset($aumLang[$e->getMessage()]) ? $aumLang[$e->getMessage()] : $e->getMessage()));
            }
            break;

        case 'delete':
            $result = $aumManager->delete(array_slice($aumIds, 0, 200));
            $errors = array();
            foreach ($result['errors'] as $id => $message) {
                $errors[] = 'ID ' . $id . ': ' . $message;
            }
            aum_json(array('changed' => $result['deleted'], 'errors' => $errors));
            break;

        case 'group':
            try {
                $n = $aumManager->changeGroup(array_slice($aumIds, 0, 200), isset($_POST['action']) ? (string)$_POST['action'] : '', isset($_POST['group']) ? (int)$_POST['group'] : 0);
                aum_json(array('changed' => $n, 'errors' => array()));
            } catch (InvalidArgumentException $e) {
                aum_json(array('error' => $aumLang[$e->getMessage()]));
            }
            break;

        case 'export':
            $filters = aum_post_filters();
            $sort = isset($_POST['sort']) && is_string($_POST['sort']) ? $_POST['sort'] : 'id';
            try {
                if ($filters === null) {
                    throw new InvalidArgumentException('invalid_request');
                }
                $aumExport = new AdvancedUserExport($aumManager, $aumLang, $_POST);
                $aumExport->send(
                    empty($_POST['all']) ? array(array($aumManager, $aumManager->sortIds($aumIds, $sort, !empty($_POST['desc'])))) : aum_parts($aumManager, $filters, $sort, !empty($_POST['desc'])),
                    empty($_POST['all']) ? null : $filters,
                    (string)aum_cfg($modx, 'site_name', '')
                ); // exit
            } catch (InvalidArgumentException $e) {
                $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
            }
            break;

        // export tab
        case 'preview':
        case 'custom':
            $input = $aumOp === 'preview' ? aum_from_utf8($_POST) : $_POST;
            try {
                $filters = aum_export_filters($input, $aumManager);
                if ($filters === null) {
                    throw new InvalidArgumentException('invalid_request');
                }
                $aumExport = new AdvancedUserExport($aumManager, $aumLang, $input + array('fields' => array()));
                list($sort, $desc) = AdvancedUserExport::chosenSort($aumManager, $input);
                $parts = aum_parts($aumManager, $filters, $sort, $desc, AdvancedUserExport::chosenConditions($input), isset($input['match']) && $input['match'] === 'any');
                if ($aumOp === 'preview') {
                    aum_json($aumExport->preview($parts, 8));
                }
                $aumExport->send($parts, $filters, (string)aum_cfg($modx, 'site_name', '')); // exit
            } catch (InvalidArgumentException $e) {
                if ($aumOp === 'preview') {
                    aum_json(array('error' => $aumLang[$e->getMessage()]));
                }
                $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
            }
            aum_redirect($aumUrl . '&tab=export');
            break;

        case 'tpl_save':
            $id = '';
            try {
                $name = isset($_POST['tpl_name']) && is_string($_POST['tpl_name']) ? trim($_POST['tpl_name']) : '';
                $fields = AdvancedUserExport::chosenFields($aumManager, $aumLang, $_POST);
                if ($name === '' || !count($fields)) {
                    throw new InvalidArgumentException($name === '' ? 'error_name' : 'error_columns');
                }
                $list = $aumManager->templates();
                foreach ($list as $k => $t) {
                    if ($t['name'] === aum_to_utf8($name)) {
                        $id = (string)$k; // same name: updated
                    }
                }
                if ($id === '') {
                    $id = 't' . bin2hex(random_bytes(5));
                }
                list($sort, $desc) = AdvancedUserExport::chosenSort($aumManager, $_POST);
                $list[$id] = aum_to_utf8(array(
                    'name' => $name, 'fields' => $fields, 'conditions' => AdvancedUserExport::chosenConditions($_POST), 'match' => isset($_POST['match']) && $_POST['match'] === 'any' ? 'any' : '',
                    'who' => isset($_POST['who']) && in_array($_POST['who'], array('list', 'all', 'group'), true) ? $_POST['who'] : 'all',
                    'group' => isset($_POST['group']) ? (int)$_POST['group'] : 0,
                    'format' => isset($_POST['format']) && in_array($_POST['format'], array('comma', 'semicolon', 'pdf'), true) ? $_POST['format'] : 'comma',
                    'newsletter' => !empty($_POST['newsletter']), 'sort' => $sort, 'desc' => $desc, 'file' => AdvancedUserExport::chosenFile($_POST),
                ));
                $aumManager->saveTemplates($list, 'exports', $aumCopies());
                $aumSession['messages'][] = array('success', $aumLang['tpl_saved']);
            } catch (InvalidArgumentException $e) {
                $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
            }
            aum_redirect($aumUrl . '&tab=export' . ($id !== '' ? '&tpl=' . $id : ''));
            break;

        case 'tpl_delete':
            $list = $aumManager->templates();
            if (isset($_POST['tpl']) && is_string($_POST['tpl']) && isset($list[$_POST['tpl']])) {
                unset($list[$_POST['tpl']]);
                try {
                    $aumManager->saveTemplates($list, 'exports', $aumCopies());
                    $aumSession['messages'][] = array('success', $aumLang['tpl_deleted']);
                } catch (InvalidArgumentException $e) {
                    $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
                }
            }
            aum_redirect($aumUrl . '&tab=export');
            break;

        case 'finish':
            $deleted = isset($_POST['changed']) ? (int)$_POST['changed'] : 0;
            $kind = isset($_POST['kind']) && $_POST['kind'] === 'group' ? 'group' : 'delete';
            $file = isset($_POST['backup']) && is_string($_POST['backup']) && aum_is_backup($_POST['backup']) ? $_POST['backup'] : '';
            if ($deleted > 0) {
                if ($aumEvo3) {
                    $modx->clearCache('full');
                }
                if ($kind === 'group') {
                    $modx->logEvent(0, 1, 'Web users with changed groups: ' . $deleted, 'AdvancedUserManager');
                    $aumSession['messages'][] = array('success', aum_ph($aumLang['group_ok'], array('n' => $deleted)));
                    aum_json(array('ok' => true));
                }
                $modx->logEvent(0, 1, 'Web users deleted: ' . $deleted . ($file !== '' ? '. Backup: ' . $file : ''), 'AdvancedUserManager');
                $aumSession['messages'][] = array('success', aum_ph($aumLang['deleted_ok'], array('n' => $deleted)) . ($file !== '' ? ' ' . $aumLang['deleted_backup'] : ''));
            }
            aum_json(array('ok' => true));
            break;

        case 'backup':
            try {
                if ($aumDir['error'] !== '') {
                    throw new RuntimeException($aumDir['error']);
                }
                $n = $aumManager->backup($aumDir['path'] . aum_backup_name('all'));
                $aumSession['messages'][] = array('success', aum_ph($aumLang['backup_ok'], array('n' => $n)));
            } catch (RuntimeException $e) {
                $aumSession['messages'][] = array('alert', isset($aumLang[$e->getMessage()]) ? $aumLang[$e->getMessage()] : $e->getMessage());
            }
            aum_redirect($aumUrl . '&tab=backups');
            break;

        case 'tpl_download':
            $host = trim(preg_replace('/[^a-z0-9.-]+/i', '-', preg_replace('#^\w+://#', '', MODX_SITE_URL)), '-');
            $text = $aumManager->exportTemplates();
            while (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Type: text/plain; charset=UTF-8');
            header('Content-Disposition: attachment; filename="user-lists_' . $host . '_' . date('Y-m-d') . '.txt"');
            header('Content-Length: ' . strlen($text));
            header('Cache-Control: no-store');
            echo $text;
            exit;

        // templates from a copy of the module, from a downloaded file or from a file with the settings of the site
        case 'recover':
            $copy = isset($_POST['copy']) && is_string($_POST['copy']) ? $_POST['copy'] : '';
            $text = null;
            if (isset($_FILES['file']['tmp_name']) && is_string($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
                $text = file_get_contents($_FILES['file']['tmp_name']);
            } elseif (aum_is_copy($copy) && $aumCopies() !== '' && is_file($aumCopies() . $copy)) {
                $text = file_get_contents($aumCopies() . $copy);
            }
            try {
                if (!is_string($text)) {
                    throw new InvalidArgumentException('error_file');
                }
                $notes = array();
                $n = $aumManager->recoverTemplates($text, $aumCopies(), $notes);
                $aumSession['messages'][] = $n ? array('success', aum_ph($aumLang['recover_ok'], array('n' => $n))) : array('info', $aumLang['recover_none']);
                foreach (array_slice($notes, 0, 20) as $note) {
                    $aumSession['messages'][] = array('alert', aum_ph($aumLang[$note[0]], $note[1]));
                }
            } catch (InvalidArgumentException $e) {
                $aumSession['messages'][] = array('alert', $aumLang[$e->getMessage()]);
            }
            aum_redirect($aumUrl . '&tab=backups');
            break;

        case 'restore':
            $file = isset($_POST['file']) && is_string($_POST['file']) ? $_POST['file'] : '';
            try {
                if (!aum_is_backup($file)) {
                    throw new RuntimeException('error_file');
                }
                $n = $aumManager->restore($aumDir['path'] . $file);
                $modx->logEvent(0, 1, 'Web users restored: ' . $n['restored'] . ' of ' . $n['total'] . '. Backup: ' . $file, 'AdvancedUserManager');
                $aumSession['messages'][] = array('success', aum_ph($aumLang['restored_ok'], array('n' => $n['restored'], 'total' => $n['total'])));
            } catch (RuntimeException $e) {
                $aumSession['messages'][] = array('alert', isset($aumLang[$e->getMessage()]) ? $aumLang[$e->getMessage()] : $e->getMessage());
            }
            aum_redirect($aumUrl . '&tab=backups');
            break;

        case 'backup_delete':
            $file = isset($_POST['file']) && is_string($_POST['file']) ? $_POST['file'] : '';
            $ok = aum_is_backup($file) && is_file($aumDir['path'] . $file) && @unlink($aumDir['path'] . $file);
            $aumSession['messages'][] = $ok ? array('success', $aumLang['backup_deleted']) : array('alert', $aumLang['error_file']);
            aum_redirect($aumUrl . '&tab=backups');
            break;
    }
    aum_redirect($aumUrl);
}

// ------------------------------------------------------------------ download (GET)
if ($aumCan['delete'] && isset($_GET['aum_dl']) && is_string($_GET['aum_dl'])) {
    if (aum_is_backup($_GET['aum_dl']) && is_file($aumDir['path'] . $_GET['aum_dl'])) {
        aum_send_file($aumDir['path'] . $_GET['aum_dl'], $_GET['aum_dl']); // exit
    }
    $aumSession['messages'][] = array('alert', $aumLang['error_file']);
}

// ------------------------------------------------------------------ page
$aumTab = isset($_GET['tab']) && in_array($_GET['tab'], $aumCan['delete'] ? array('domains', 'export', 'backups') : array('domains', 'export'), true) ? $_GET['tab'] : 'users';
$aumMessages = $aumSession['messages'];
$aumSession['messages'] = array();
if ($aumDir['error'] !== '') {
    $aumMessages[] = array('alert', $aumLang[$aumDir['error']] . ' ' . $aumDir['path']);
}

if ($aumTab === 'users') {
    $aumFilters = AdvancedUserManager::cleanFilters($aumSession['filters']);
    $aumSort = isset($_GET['sort']) && $aumManager->isSort($_GET['sort']) ? $_GET['sort'] : 'id';
    $aumDesc = !empty($_GET['desc']);
    $aumLimit = isset($_GET['limit']) && in_array((int)$_GET['limit'], array(50, 100, 200, 500), true) ? (int)$_GET['limit'] : 50;
    $aumTotal = 0;
    $aumChangeable = 0;
    $aumUsers = array();
    $aumColumns = $aumManager->listColumns();
    // the last template opened; it is no longer the chosen one when the columns or the search change
    $aumViews = aum_from_utf8($aumManager->templates('views'));
    uasort($aumViews, function ($a, $b) {
        return strnatcasecmp($a['name'], $b['name']);
    });
    $aumLastView = isset($aumSession['view']) && isset($aumViews[$aumSession['view']]) ? $aumSession['view'] : '';
    $aumView = '';
    if ($aumColumns === $aumManager->defaultColumns() && $aumFilters === AdvancedUserManager::emptyFilters()) {
        $aumView = 'standard';
    }
    if ($aumLastView !== '') {
        $view = $aumViews[$aumLastView];
        if (array_values(array_filter($view['columns'], array($aumManager, 'isSort'))) === $aumColumns
            && ($view['filters'] === null || AdvancedUserManager::cleanFilters($view['filters']) === $aumFilters)) {
            $aumView = $aumLastView;
        }
    }
    $aumPageNo = 1;
    $aumPages = 1;
    try {
        $aumOwn = $aumManager->count($aumFilters);
        $aumTotal = aum_count($aumManager, $aumFilters);
        $aumChangeable = $aumFilters['role'] === '' ? $aumOwn : $aumManager->count($aumFilters, true);
        $aumPages = max(1, (int)ceil($aumOwn / $aumLimit));
        $aumPageNo = min($aumPages, max(1, isset($_GET['p']) ? (int)$_GET['p'] : 1));
        $aumUsers = aum_list_users($aumManager, $aumColumns, $aumManager->ids($aumFilters, $aumSort, $aumDesc, ($aumPageNo - 1) * $aumLimit, $aumLimit));
        // Evo 1.4: the managers are few, all at the top of the first page
        foreach ($aumPageNo === 1 ? $aumManager->sources($aumFilters) : array() as $source) {
            if ($source->isReadOnly()) {
                $aumUsers = array_merge(aum_list_users($source, $aumColumns, $source->ids($aumFilters, $aumSort, $aumDesc)), $aumUsers);
            }
        }
    } catch (InvalidArgumentException $e) {
        $aumMessages[] = array('alert', $aumLang[$e->getMessage()]);
    }
    $aumGroups = $aumManager->groups();
    $aumUndated = $aumManager->countUndated();
    $aumRoles = $aumManager->listedRoles();
} elseif ($aumTab === 'domains') {
    $aumSearch = isset($_GET['dq']) && is_string($_GET['dq']) ? trim($_GET['dq']) : '';
    $aumSort = isset($_GET['sort']) && in_array($_GET['sort'], array('total', 'domain', 'never', 'last'), true) ? $_GET['sort'] : 'total';
    $aumMax = 1000;
    $aumDomains = $aumManager->domains($aumSearch, $aumSort, $aumMax);
} elseif ($aumTab === 'export') {
    $aumFilters = AdvancedUserManager::cleanFilters($aumSession['filters']);
    $aumActive = count(array_filter(array_diff_key($aumFilters, array('reg0' => 1)), 'strlen')) > 0;
    try {
        $aumTotal = aum_count($aumManager, $aumFilters);
    } catch (InvalidArgumentException $e) {
        // a filter that is not valid any more
        $aumFilters = AdvancedUserManager::emptyFilters();
        $aumActive = false;
        $aumTotal = aum_count($aumManager, $aumFilters);
    }
    $aumGroups = $aumManager->groups();
    $aumTemplates = aum_from_utf8($aumManager->templates());
    uasort($aumTemplates, function ($a, $b) {
        return strcasecmp($a['name'], $b['name']);
    });
    $aumTpl = isset($_GET['tpl']) && is_string($_GET['tpl']) && isset($aumTemplates[$_GET['tpl']]) ? $_GET['tpl'] : '';
    $aumState = $aumTpl !== '' ? $aumTemplates[$aumTpl] : array('name' => '', 'fields' => array(), 'conditions' => array(),
        'who' => $aumActive ? 'list' : 'all', 'group' => 0, 'format' => 'comma', 'newsletter' => false);
    $aumState += array('sort' => 'id', 'desc' => false, 'file' => $aumState['name'], 'match' => ''); // templates saved before 1.1.0
    foreach (array_merge($aumState['fields'], $aumState['conditions'], array(array($aumState['sort']))) as $f) {
        if (!$aumManager->isField($f[0])) {
            $aumMessages[] = array('alert', $aumLang['tpl_missing']);
            break;
        }
    }
} else {
    $aumBackups = aum_backups($aumDir['path']);
    $aumHasTemplates = count($aumManager->templates('views')) + count($aumManager->templates()) > 0;
    $aumCopyList = array();
    foreach (aum_copies($aumDir['path']) as $f) {
        $text = (string)@file_get_contents($aumDir['path'] . $f);
        $names = array_unique(array_column(array_merge(AdvancedUserManager::readTemplates($text, 'views'), AdvancedUserManager::readTemplates($text, 'exports')), 'name'));
        $aumCopyList[$f] = date('Y-m-d H:i', filemtime($aumDir['path'] . $f)) . ': ' . implode(', ', aum_from_utf8($names));
    }
}

if (!$aumCan['edit']) {
    $aumMessages[] = array('info', $aumLang['viewer_note']);
}
ob_start();
include $aumPath . 'includes/view.php';
return aum_page($modx, $aumLang, ob_get_clean(), $aumMessages, $aumVersion);
