<?php
/**
 * AdvancedUserManager - helper functions
 *
 * @author  Nicola Lambathakis http://www.tattoocms.it/
 * @license GPL
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}

/** charset of the manager pages: UTF-8, or the one of an old site */
function aum_charset($set = null)
{
    static $charset = 'UTF-8';
    if ($set !== null && trim($set) !== '') {
        $charset = trim($set);
    }
    return $charset;
}

function aum_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, aum_charset());
}

function aum_cfg($modx, $key, $default = '')
{
    if (method_exists($modx, 'getConfig')) {
        $v = $modx->getConfig($key);
        if ($v !== null && $v !== false) {
            return $v;
        }
    }
    return isset($modx->config[$key]) ? $modx->config[$key] : $default;
}

/**
 * Language strings: english as base, the manager language over it.
 * Evo 1.4 has names (italian, francais-utf8), Evo 3.x codes (it, fr).
 */
function aum_load_lang($dir, $language)
{
    $codes = array('italian' => 'it', 'german' => 'de', 'spanish' => 'es', 'francais' => 'fr', 'nederlands' => 'nl', 'russian' => 'ru', 'ukrainian' => 'uk');
    $language = strtolower((string)$language);
    $name = preg_replace('/-utf8$/', '', $language);
    $code = isset($codes[$name]) ? $codes[$name] : substr($language, 0, 2);
    $lang = include $dir . 'en.php';
    if ($code !== 'en' && preg_match('/^[a-z]{2}$/', $code) && ($code === $language || isset($codes[$name])) && is_file($dir . $code . '.php')) {
        $lang = array_merge($lang, include $dir . $code . '.php');
    }
    if (strtoupper(aum_charset()) !== 'UTF-8' && function_exists('mb_convert_encoding')) {
        foreach ($lang as $k => $v) {
            $lang[$k] = mb_convert_encoding($v, aum_charset(), 'UTF-8');
        }
    }
    return $lang;
}

/** Replaces {key} placeholders. */
function aum_ph($str, array $ph)
{
    foreach ($ph as $k => $v) {
        $str = str_replace('{' . $k . '}', (string)$v, $str);
    }
    return $str;
}

/**
 * The backup folder, created and closed to the web. The files hold emails and
 * password hashes: a folder that is not only ours is refused.
 *
 * @return array path, error (key of the language file)
 */
function aum_backup_dir($dir, $base)
{
    $base = rtrim(str_replace('\\', '/', $base), '/') . '/';
    $dir = trim(str_replace('\\', '/', (string)$dir));
    if ($dir === '') {
        $dir = 'assets/backup/advancedusermanager/';
    }
    if (!preg_match('#^(/|[A-Za-z]:/)#', $dir)) {
        $dir = $base . $dir;
    }
    $dir = rtrim($dir, '/') . '/';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return array('path' => $dir, 'error' => 'error_dir');
    }
    foreach (scandir($dir) as $f) {
        if (!in_array($f, array('.', '..', '.htaccess', 'index.html'), true) && !aum_is_backup($f) && !aum_is_copy($f)) {
            return array('path' => $dir, 'error' => 'error_dir_shared');
        }
    }
    if (!is_file($dir . '.htaccess')) {
        @file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
    }
    if (!is_file($dir . 'index.html')) {
        @file_put_contents($dir . 'index.html', '');
    }
    return array('path' => $dir, 'error' => is_writable($dir) && is_file($dir . '.htaccess') ? '' : 'error_dir');
}

/**
 * The backups of WebUserCleaner, the first name of this module, move to the
 * new folder: they stay in the list and can be restored.
 */
function aum_adopt_backups($dir)
{
    $old = MODX_BASE_PATH . 'assets/backup/webusercleaner/';
    if (!is_dir($old) || realpath($old) === realpath($dir)) {
        return;
    }
    foreach (scandir($old) as $f) {
        if (aum_is_backup($f) && !file_exists($dir . $f)) {
            @rename($old . $f, $dir . $f);
        }
    }
}

/** the random part keeps the name secret where .htaccess is not read (nginx) */
function aum_backup_name($type)
{
    return 'webusers_' . date('Y-m-d_His') . '_' . $type . '_' . bin2hex(random_bytes(8)) . '.sql';
}

function aum_is_backup($name)
{
    return (bool)preg_match('/^webusers_[0-9_-]+_(all|deleted)_[0-9a-f]{16}\.sql$/D', (string)$name);
}

/** copy of the templates, made before every change */
function aum_is_copy($name)
{
    return (bool)preg_match('/^templates_[0-9_-]+_[0-9a-f]{16}\.txt$/D', (string)$name);
}

/** names of the copies of the templates, newest first */
function aum_copies($dir)
{
    return is_dir($dir) ? array_values(array_filter(scandir($dir, SCANDIR_SORT_DESCENDING), 'aum_is_copy')) : array();
}

/** Backups of the folder, newest first. */
function aum_backups($dir)
{
    $list = array();
    foreach (is_dir($dir) ? scandir($dir, SCANDIR_SORT_DESCENDING) : array() as $f) {
        if (aum_is_backup($f)) {
            $list[] = array('name' => $f, 'size' => filesize($dir . $f), 'time' => filemtime($dir . $f), 'all' => strpos($f, '_all_') !== false);
        }
    }
    return $list;
}

function aum_size($bytes)
{
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 2) . ' MB';
    }
    return $bytes >= 1024 ? round($bytes / 1024, 1) . ' KB' : (int)$bytes . ' B';
}

function aum_date($time, $empty = '')
{
    return $time > 0 ? date('Y-m-d', $time) : $empty;
}

/** first, last and the pages around the current one */
function aum_page_numbers($page, $pages)
{
    $list = array(1, $pages);
    for ($n = max(1, $page - 2); $n <= min($pages, $page + 2); $n++) {
        $list[] = $n;
    }
    $list = array_unique($list);
    sort($list);
    return $list;
}

function aum_end_buffers()
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
}

function aum_redirect($url)
{
    aum_end_buffers();
    header('Location: ' . $url);
    exit;
}

function aum_json(array $data)
{
    aum_end_buffers();
    if (strtoupper(aum_charset()) !== 'UTF-8' && function_exists('mb_convert_encoding')) {
        array_walk_recursive($data, function (&$v) {
            $v = is_string($v) ? mb_convert_encoding($v, 'UTF-8', aum_charset()) : $v;
        });
    }
    header('Content-Type: application/json; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function aum_send_file($path, $name)
{
    aum_end_buffers();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    readfile($path);
    exit;
}

/** filters sent by the page: the ones shown there, not the ones of the session (maybe changed in another tab) */
function aum_post_filters()
{
    $input = isset($_POST['filters']) && is_string($_POST['filters']) ? json_decode($_POST['filters'], true) : null;
    if (!is_array($input)) {
        return null;
    }
    if (strtoupper(aum_charset()) !== 'UTF-8' && function_exists('mb_convert_encoding')) {
        foreach ($input as $k => $v) {
            $input[$k] = is_string($v) ? mb_convert_encoding($v, aum_charset(), 'UTF-8') : $v;
        }
    }
    return AdvancedUserManager::cleanFilters($input);
}

/** strings and arrays of strings, for the sites with an old charset */
function aum_convert($data, $to, $from)
{
    if ($to !== $from && function_exists('mb_convert_encoding')) {
        $data = array($data);
        array_walk_recursive($data, function (&$v) use ($to, $from) {
            $v = is_string($v) ? mb_convert_encoding($v, $to, $from) : $v;
        });
        $data = $data[0];
    }
    return $data;
}

/** data for a data- attribute of the page */
function aum_attr($data)
{
    return aum_h(aum_from_utf8(json_encode(aum_to_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)));
}

function aum_to_utf8($data)
{
    return aum_convert($data, 'UTF-8', strtoupper(aum_charset()));
}

function aum_from_utf8($data)
{
    return aum_convert($data, strtoupper(aum_charset()), 'UTF-8');
}

/** the users of the export tab: the filtered list, all the web users, or a group. null: not valid */
function aum_export_filters(array $input, AdvancedUserManager $manager)
{
    $who = isset($input['who']) ? $input['who'] : '';
    if ($who === 'list') {
        return aum_post_filters();
    }
    $filters = AdvancedUserManager::emptyFilters();
    if ($who === 'group') {
        $filters['group'] = isset($input['group']) ? (string)(int)$input['group'] : '';
        return $manager->groupExists($filters['group']) ? $filters : null;
    }
    return $who === 'all' ? $filters : null;
}

/** the users of a list, for the exports: list of array(object, ids) */
function aum_parts(AdvancedUserManager $manager, array $filters, $sort, $desc, array $conditions = array(), $any = false)
{
    $parts = array();
    foreach ($manager->sources($filters) as $source) {
        $parts[] = array($source, $source->ids($filters, $sort, $desc, 0, 0, $conditions, $any));
    }
    return $parts;
}

/** the users of a page of the list, with the values of the chosen columns */
function aum_list_users(AdvancedUserManager $source, array $columns, array $ids)
{
    $users = $source->users($ids);
    $extra = $source->fieldValues($ids, $columns);
    foreach ($users as $i => $u) {
        $users[$i]['extra'] = isset($extra[$u['id']]) ? $extra[$u['id']] : array();
    }
    return $users;
}

function aum_count(AdvancedUserManager $manager, array $filters)
{
    $n = 0;
    foreach ($manager->sources($filters) as $source) {
        $n += $source->count($filters);
    }
    return $n;
}

/**
 * The module was given to this manager on purpose, through one of the user groups.
 * Running it is not enough: a module without restrictions is open to every role that
 * can run modules, such as the Editor, and the role list of Evo 3.5 also holds the
 * roles that were simply not excluded.
 */
function aum_is_viewer($modx, $moduleId)
{
    $rs = $modx->db->query('SELECT COUNT(*) FROM ' . $modx->getFullTableName('site_module_access') . ' s INNER JOIN ' . $modx->getFullTableName('member_groups')
        . ' g ON g.user_group = s.usergroup WHERE s.module = ' . (int)$moduleId . ' AND g.member = ' . (int)$modx->getLoginUserID('mgr'));
    return (int)$modx->db->getValue($rs) > 0;
}

/** Message box: array(type, text) with type alert|success|info. */
function aum_message(array $m)
{
    return '<div class="aum-msg aum-msg-' . (in_array($m[0], array('success', 'info'), true) ? $m[0] : 'alert') . '">' . aum_h($m[1]) . '</div>';
}

/** Full page of the module. */
function aum_page($modx, array $lang, $body, array $messages, $version)
{
    $theme = preg_replace('/[^A-Za-z0-9_-]/', '', (string)aum_cfg($modx, 'manager_theme', 'default'));
    $assets = MODX_SITE_URL . 'assets/modules/advancedusermanager/';
    $dir = dirname(__DIR__) . '/';
    // the date of the files in the URL: an updated module is never served from the browser cache
    $cssV = aum_h($version . '-' . @filemtime($dir . 'css/style.css'));
    $jsV = aum_h($version . '-' . @filemtime($dir . 'js/advancedusermanager.js'));
    // dark / light mode of the manager: cookie EVO_themeMode on Evo 3.x, MODX_themeMode on 1.4
    $modes = array('', 'lightness', 'light', 'dark', 'darkness');
    $mode = (int)aum_cfg($modx, 'manager_theme_mode', 3);
    foreach (array('EVO_themeMode', 'MODX_themeMode') as $cookie) {
        if (isset($_COOKIE[$cookie]) && is_string($_COOKIE[$cookie]) && !empty($modes[(int)$_COOKIE[$cookie]])) {
            $mode = (int)$_COOKIE[$cookie];
            break;
        }
    }
    $class = aum_h(!empty($modes[$mode]) ? $modes[$mode] : '');
    $out = '<!DOCTYPE html>
<html class="' . $class . '">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=' . aum_h(aum_charset()) . '" />
    <title>AdvancedUserManager</title>
    <link rel="stylesheet" type="text/css" href="media/style/' . $theme . '/style.css" />
    <link rel="stylesheet" type="text/css" href="' . aum_h($assets) . 'css/style.css?v=' . $cssV . '" />
    <script src="' . aum_h($assets) . 'js/order.js?v=' . aum_h($version . '-' . @filemtime($dir . 'js/order.js')) . '" defer></script>
    <script src="' . aum_h($assets) . 'js/conditions.js?v=' . aum_h($version . '-' . @filemtime($dir . 'js/conditions.js')) . '" defer></script>
    <script src="' . aum_h($assets) . 'js/advancedusermanager.js?v=' . $jsV . '" defer></script>
    <script src="' . aum_h($assets) . 'js/export.js?v=' . aum_h($version . '-' . @filemtime($dir . 'js/export.js')) . '" defer></script>
</head>
<body class="' . $class . '">
<h1><i class="fa fa-users"></i> AdvancedUserManager <small>' . aum_h($version) . '</small></h1>
<div id="actions">
    <div class="btn-group">
        <a class="btn btn-secondary" href="index.php?a=106"><i class="fa fa-times-circle"></i><span>' . aum_h($lang['close']) . '</span></a>
    </div>
</div>';
    foreach ($messages as $m) {
        $out .= aum_message($m);
    }
    return $out . $body . '
</body>
</html>';
}
