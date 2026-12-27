<?php
/**
 * AdvancedUserManager - users: filters, list, email domains, groups, backup, deletion
 *
 * Evo 1.4: web_users, web_user_attributes, web_groups, web_user_settings.
 *          The managers are in other tables, with ids of their own: a second,
 *          read-only object lists them, and no action ever receives their ids.
 * Evo 3.x: users, user_attributes, member_groups, user_settings, user_values.
 *          Managers are in the same tables: shown only on request, never changed.
 *
 * @author  Nicola Lambathakis http://www.tattoocms.it/
 * @license GPL
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}

class AdvancedUserManager
{
    const NO_EMAIL = '(none)';
    const CHUNK = 500;

    private $modx;
    private $evo3;
    /** true: the managers of Evo 1.4, only to be shown */
    private $readOnly;
    /** Evo 3.x: the managers cannot be listed, not even with a filter */
    private $hidden = false;
    /** the read-only object of the managers of Evo 1.4, or null */
    private $managers = null;
    private $columns = array();
    /** users table */
    private $users;
    private $attributes;
    private $groupLinks;
    private $groupNames;
    /** column of the group links with the id of the user / of the group */
    private $linkUser;
    private $linkGroup;
    /** table => column with the id of the user, without the users table */
    private $related = array();
    /** extra tables (WebLoginPE): table => columns */
    private $extended = array();
    /** Evo 3.x: id => name, total, locked */
    private $roles = null;
    private $fields = null;

    public function __construct($modx, $evo3, $extendedTables = '', $readOnly = false)
    {
        $this->readOnly = $readOnly && !$evo3;
        $member = $evo3 || $this->readOnly;
        $this->modx = $modx;
        $this->evo3 = (bool)$evo3;
        $this->users = $this->table($evo3 ? 'users' : ($this->readOnly ? 'manager_users' : 'web_users'));
        $this->attributes = $this->table($member ? 'user_attributes' : 'web_user_attributes');
        $this->groupLinks = $this->table($member ? 'member_groups' : 'web_groups');
        $this->groupNames = $this->table($member ? 'membergroup_names' : 'webgroup_names');
        $this->linkUser = $member ? 'member' : 'webuser';
        $this->linkGroup = $member ? 'user_group' : 'webgroup';

        $related = array($this->attributes => 'internalKey', $this->groupLinks => $this->linkUser);
        if ($evo3) {
            $related[$this->table('user_settings')] = 'user';
            $related[$this->table('user_values')] = 'userid';
        } elseif (!$this->readOnly) {
            $related[$this->table('web_user_settings')] = 'webuser';
        }
        foreach ($related as $table => $key) {
            if (in_array($key, $this->columns($table), true)) {
                $this->related[$table] = $key;
            }
        }
        foreach (explode(',', (string)$extendedTables) as $name) {
            $name = trim($name);
            if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                continue;
            }
            // WebLoginPE can create its table with or without the prefix
            foreach (array($this->table($name), '`' . $name . '`') as $table) {
                if ($table === $this->users || isset($this->related[$table])) {
                    continue;
                }
                $cols = $this->columns($table);
                if (in_array('internalKey', $cols, true)) {
                    $this->related[$table] = 'internalKey';
                    $this->extended[$table] = array_values(array_diff($cols, array('id', 'internalKey')));
                    break;
                }
            }
        }
    }

    /** Evo 1.4: the lists can show the managers too */
    public function showManagers()
    {
        if (!$this->evo3 && !$this->readOnly) {
            $managers = new self($this->modx, false, '', true);
            $this->managers = $managers->isReady() ? $managers : null;
        }
    }

    /** Evo 3.x: the lists show only the web users, whatever the filter */
    public function hideManagers()
    {
        $this->hidden = $this->evo3;
    }

    /** the roles to choose from in the filter */
    public function listedRoles()
    {
        return !$this->hidden ? $this->roles() : array_filter($this->roles(), function ($role) {
            return !$role['locked'];
        });
    }

    /** the objects that hold the users of a list: on Evo 1.4 the managers have their own */
    public function sources(array $filters)
    {
        if ($this->managers === null || $filters['role'] === '') {
            return array($this);
        }
        return $filters['role'] === 'all' ? array($this->managers, $this) : array($this->managers);
    }

    public function isReadOnly()
    {
        return $this->readOnly;
    }

    public function isReady()
    {
        return isset($this->related[$this->attributes]) && count($this->columns($this->users)) > 0;
    }

    /** names of the extra tables found */
    public function extendedTables()
    {
        return array_map(array($this, 'plainName'), array_keys($this->extended));
    }

    // ------------------------------------------------------------------ filters

    public static function emptyFilters()
    {
        return array(
            'q' => '', 'domains' => '', 'group' => '', 'status' => '',
            'reg' => '', 'reg1' => '', 'reg2' => '', 'reg0' => '',
            'login' => '', 'login1' => '', 'id1' => '', 'id2' => '', 'role' => '',
        );
    }

    /** known keys only, strings only */
    public static function cleanFilters($input)
    {
        $filters = self::emptyFilters();
        foreach ($filters as $key => $v) {
            if (is_array($input) && isset($input[$key]) && is_scalar($input[$key])) {
                $filters[$key] = trim((string)$input[$key]);
            }
        }
        return $filters;
    }

    /**
     * WHERE of the filters. A filter that cannot be understood is an error,
     * never ignored: ignoring it would select more users than expected.
     *
     * @throws InvalidArgumentException the message is a key of the language file
     */
    public function where(array $f)
    {
        // without a role: the web users. The managers are listed only when asked for.
        $w = array($this->allowed());
        if (!$this->evo3 && !$this->readOnly && $f['role'] !== '' && $f['role'] !== 'all') {
            $w = array('1 = 0'); // a role of the managers: no web user has it
        } elseif ($this->readOnly && $f['group'] !== '') {
            $w = array('1 = 0'); // the filter has the web groups, not the ones of the managers
        } elseif (($this->evo3 || $this->readOnly) && $f['role'] !== '') {
            $w = array($f['role'] === 'all' ? '1 = 1' : 'COALESCE(a.role, 0) = ' . $this->number($f['role']));
        }
        if ($this->hidden) {
            $w[] = $this->allowed();
        }
        $created = $this->created();
        $last = $this->lastLogin();

        // text: every word, in any column
        foreach (preg_split('/\s+/', $f['q'], -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = " LIKE '%" . $this->like($word) . "%'";
            $or = array('u.username' . $like);
            foreach (array('fullname', 'first_name', 'last_name', 'email', 'phone', 'mobilephone', 'city', 'country', 'comment') as $col) {
                if ($this->hasAttribute($col)) {
                    $or[] = 'a.`' . $col . '`' . $like;
                }
            }
            foreach ($this->extended as $table => $cols) {
                $x = array();
                foreach ($cols as $col) {
                    $x[] = 'x.`' . $col . '`' . $like;
                }
                if (count($x)) {
                    $or[] = 'EXISTS (SELECT 1 FROM ' . $table . ' x WHERE x.internalKey = u.id AND (' . implode(' OR ', $x) . '))';
                }
            }
            if (count($this->tvs())) {
                $or[] = 'EXISTS (SELECT 1 FROM ' . $this->table('user_values') . ' v WHERE v.userid = u.id AND (' . $this->tvLike($word) . '))';
            }
            $w[] = '(' . implode(' OR ', $or) . ')';
        }

        // email domains: exact, or with * as wildcard
        $tokens = preg_split('/[\s,;]+/', $f['domains'], -1, PREG_SPLIT_NO_EMPTY);
        if ($f['domains'] !== '') {
            $exact = array();
            $or = array();
            foreach ($tokens as $token) {
                $token = ltrim($token, '@');
                if ($token === self::NO_EMAIL) {
                    $token = '';
                } elseif (trim($token, '*.') === '') {
                    throw new InvalidArgumentException('error_domain');
                }
                if (strpos($token, '*') !== false) {
                    $or[] = $this->domain() . " LIKE '" . str_replace('*', '%', $this->like($token)) . "'";
                } else {
                    $exact[] = "'" . $this->escape($token) . "'";
                }
            }
            if (count($exact)) {
                $or[] = $this->domain() . ' IN (' . implode(',', $exact) . ')';
            }
            if (!count($or)) {
                throw new InvalidArgumentException('error_domain');
            }
            $w[] = '(' . implode(' OR ', $or) . ')';
        }

        // registration date
        $reg = '';
        switch ($f['reg']) {
            case '':
                break;
            case 'before':
                $reg = $created . ' < ' . $this->day($f['reg1']);
                break;
            case 'after':
                $reg = $created . ' >= ' . $this->day($f['reg1'], 1);
                break;
            case 'between':
                $from = $this->day($f['reg1']);
                $to = $this->day($f['reg2'], 1);
                if ($from >= $to) {
                    throw new InvalidArgumentException('error_date');
                }
                $reg = $created . ' >= ' . $from . ' AND ' . $created . ' < ' . $to;
                break;
            case 'unknown':
                $w[] = $created . ' = 0';
                break;
            default:
                throw new InvalidArgumentException('error_filter');
        }
        if ($reg !== '') {
            $reg = '(' . $created . ' > 0 AND ' . $reg . ')';
            $w[] = $f['reg0'] !== '' ? '(' . $reg . ' OR ' . $created . ' = 0)' : $reg;
        }

        // last login
        switch ($f['login']) {
            case '':
                break;
            case 'never':
                $w[] = $last . ' = 0';
                break;
            case 'notsince':
                // who never logged in counts only if not registered after that date
                $day = $this->day($f['login1']);
                $w[] = '(' . $last . ' < ' . $day . ' AND (' . $last . ' > 0 OR ' . $created . ' < ' . $day . '))';
                break;
            default:
                throw new InvalidArgumentException('error_filter');
        }

        // group
        $link = 'SELECT 1 FROM ' . $this->groupLinks . ' g WHERE g.`' . $this->linkUser . '` = u.id';
        if ($f['group'] === 'none') {
            $w[] = 'NOT EXISTS (' . $link . ')';
        } elseif ($f['group'] !== '') {
            $w[] = 'EXISTS (' . $link . ' AND g.`' . $this->linkGroup . '` = ' . $this->number($f['group']) . ')';
        }

        // status
        switch ($f['status']) {
            case '':
                break;
            case 'blocked':
                $w[] = $this->blocked();
                break;
            case 'active':
                $w[] = 'NOT ' . $this->blocked();
                break;
            case 'unverified':
                if (!$this->hasAttribute('verified')) {
                    throw new InvalidArgumentException('error_filter');
                }
                $w[] = 'COALESCE(a.verified, 0) = 0';
                break;
            default:
                throw new InvalidArgumentException('error_filter');
        }

        // ID
        if ($f['id1'] !== '') {
            $w[] = 'u.id >= ' . $this->number($f['id1']);
        }
        if ($f['id2'] !== '') {
            $w[] = 'u.id <= ' . $this->number($f['id2']);
        }
        return implode(' AND ', $w);
    }

    /** user TVs of Evo 3.x */
    public function hasTvs()
    {
        return count($this->tvs()) > 0;
    }

    public function hasVerified()
    {
        return $this->evo3 && $this->hasAttribute('verified');
    }

    // ------------------------------------------------------------------ lists

    /** @param bool $changeable only the users that this module can change */
    public function count(array $filters, $changeable = false)
    {
        return (int)$this->value('SELECT COUNT(DISTINCT u.id) FROM ' . $this->from() . ' WHERE ' . $this->where($filters)
            . ($changeable ? ' AND ' . $this->allowed() : ''));
    }

    /** ids of all the users that match the filters, or of one page of them */
    public function ids(array $filters, $sort = 'id', $desc = false, $offset = 0, $limit = 0, array $conditions = array())
    {
        return $this->sortedIds($this->where($filters) . $this->conditions($conditions), $sort, $desc, $offset, $limit);
    }

    /** the users of the list, in the same order as the page */
    public function sortIds(array $ids, $sort, $desc)
    {
        $ids = $this->intIds($ids);
        return count($ids) ? $this->sortedIds('u.id IN (' . implode(',', $ids) . ') AND ' . $this->allowed(), $sort, $desc) : array();
    }

    private function sortedIds($where, $sort, $desc, $offset = 0, $limit = 0)
    {
        $order = array(
            'id' => 'u.id', 'username' => 'u.username', 'fullname' => 'a.fullname',
            // domain first: the addresses of the same domain stay together
            'email' => $this->domain(),
            'created' => $this->created(), 'last' => $this->lastLogin(), 'logins' => 'a.logincount',
        );
        $dir = $desc ? ' DESC' : ' ASC';
        $by = 'MIN(' . (isset($order[$sort]) ? $order[$sort] : 'u.id') . ')' . $dir
            . ($sort === 'email' ? ', MIN(a.email)' . $dir : '') . ', u.id' . $dir;
        return $this->column('SELECT u.id FROM ' . $this->from() . ' WHERE ' . $where . ' GROUP BY u.id ORDER BY ' . $by
            . ($limit ? ' LIMIT ' . (int)$offset . ', ' . (int)$limit : ''));
    }

    /** the ids of the list that can be changed */
    public function filterIds(array $ids)
    {
        $out = array();
        foreach (array_chunk($this->intIds($ids), self::CHUNK) as $chunk) {
            $out = array_merge($out, $this->column('SELECT DISTINCT u.id FROM ' . $this->from()
                . ' WHERE u.id IN (' . implode(',', $chunk) . ') AND ' . $this->allowed() . ' ORDER BY u.id'));
        }
        return $out;
    }

    public static function sorts()
    {
        return array('id', 'username', 'fullname', 'email', 'created', 'last', 'logins');
    }

    /** the data of the users, in the order of the ids */
    public function users(array $ids)
    {
        $ids = $this->intIds($ids);
        if (!count($ids)) {
            return array();
        }
        $in = implode(',', $ids);
        $rows = array_fill_keys($ids, null);
        $roles = $this->roles();
        $me = (int)$this->modx->getLoginUserID('mgr');
        $list = $this->rows('SELECT a.*, u.id AS aum_id, u.username AS aum_username, ' . $this->created() . ' AS aum_created, '
            . $this->lastLogin() . ' AS aum_last, ' . $this->blocked() . ' AS aum_blocked FROM ' . $this->from() . ' WHERE u.id IN (' . $in . ')');
        foreach ($list as $r) {
            $details = array();
            foreach (array('phone', 'mobilephone', 'street', 'zip', 'city', 'state', 'country', 'fax', 'comment') as $col) {
                if (isset($r[$col]) && trim((string)$r[$col]) !== '') {
                    $details[$col] = (string)$r[$col];
                }
            }
            $role = $this->evo3 || $this->readOnly ? (int)$r['role'] : 0;
            $rows[(int)$r['aum_id']] = array(
                'role' => $role && isset($roles[$role]) ? $roles[$role]['name'] : '',
                'manager' => $this->readOnly,
                'why' => $role > 1 && isset($roles[$role]) ? $roles[$role]['why'] : array(),
                'locked' => $this->readOnly || $this->evo3 && ((int)$r['aum_id'] === $me || !empty($roles[$role]['locked'])),
                'id' => (int)$r['aum_id'], 'username' => (string)$r['aum_username'],
                'fullname' => trim((string)$r['fullname']), 'email' => (string)$r['email'],
                'created' => (int)$r['aum_created'], 'last' => (int)$r['aum_last'],
                'logins' => (int)$r['logincount'], 'blocked' => (int)$r['aum_blocked'],
                'groups' => array(), 'details' => $details,
            );
        }
        foreach ($this->rows('SELECT g.`' . $this->linkUser . '` AS aum_id, n.name FROM ' . $this->groupLinks . ' g INNER JOIN '
            . $this->groupNames . ' n ON n.id = g.`' . $this->linkGroup . '` WHERE g.`' . $this->linkUser . '` IN (' . $in . ') ORDER BY n.name') as $r) {
            $rows[(int)$r['aum_id']]['groups'][] = $r['name'];
        }
        foreach ($this->extended as $table => $cols) {
            foreach ($this->rows('SELECT * FROM ' . $table . ' WHERE internalKey IN (' . $in . ')') as $r) {
                foreach ($cols as $col) {
                    if (trim((string)$r[$col]) !== '') {
                        $rows[(int)$r['internalKey']]['details'][$col] = (string)$r[$col];
                    }
                }
            }
        }
        foreach ($this->tvValues($in, array_keys($this->tvs())) as $id => $values) {
            foreach ($values as $tv => $value) {
                if (trim($value) !== '') {
                    $rows[$id]['details']['tv_' . $tv] = $value;
                }
            }
        }
        return array_values(array_filter($rows));
    }

    /** the fields shown as details, also optional columns of the exports: key => title */
    public function extraColumns()
    {
        $cols = array();
        foreach (array('phone', 'mobilephone', 'street', 'zip', 'city', 'state', 'country', 'fax', 'comment') as $col) {
            if ($this->hasAttribute($col)) {
                $cols[] = $col;
            }
        }
        foreach ($this->extended as $list) {
            $cols = array_merge($cols, $list);
        }
        $titles = array_combine($cols, $cols);
        foreach ($this->tvs() as $id => $tv) {
            $titles['tv_' . $id] = $tv['title'];
        }
        return $titles;
    }

    // ------------------------------------------------------------------ fields of the export tab

    /**
     * Every field that can be exported, by origin: standard, extended (WebLoginPE), tv (Evo 3.x).
     * key => title (the standard ones: a key of the language file)
     */
    public function fields()
    {
        if ($this->fields !== null) {
            return $this->fields;
        }
        $std = array('id' => 'col_id', 'email' => 'col_email', 'fullname' => 'col_fullname', 'username' => 'col_username');
        foreach (array('first_name', 'middle_name', 'last_name', 'phone', 'mobilephone', 'fax', 'street', 'zip', 'city', 'state', 'country', 'dob', 'gender', 'photo', 'comment') as $col) {
            if ($this->hasAttribute($col)) {
                $std['a_' . $col] = 'f_' . $col;
            }
        }
        $std += array('groups' => 'group', 'status' => 'status', 'created' => 'col_created', 'last' => 'col_last', 'logins' => 'col_logins');
        if ($this->evo3 || $this->managers !== null) {
            $std['role'] = 'role';
        }
        $extended = array();
        foreach ($this->extended as $cols) {
            foreach ($cols as $col) {
                $extended['e_' . $col] = $col;
            }
        }
        $tvs = array();
        foreach ($this->tvs() as $id => $tv) {
            $tvs['tv_' . $id] = $tv['title'];
        }
        return $this->fields = array('standard' => $std, 'extended' => $extended, 'tv' => $tvs);
    }

    /** values of the user TVs, with the text of the options: user => TV => value */
    private function tvValues($in, array $ids)
    {
        $out = array();
        if (!count($ids)) {
            return $out;
        }
        $tvs = $this->tvs();
        foreach ($this->rows('SELECT userid, tmplvarid, value FROM ' . $this->table('user_values') . ' WHERE userid IN (' . $in
            . ') AND tmplvarid IN (' . implode(',', array_map('intval', $ids)) . ')') as $r) {
            $labels = $tvs[(int)$r['tmplvarid']]['labels'];
            $values = array();
            foreach (explode('||', (string)$r['value']) as $v) {
                $values[] = isset($labels[trim($v)]) ? $labels[trim($v)] : $v;
            }
            $out[(int)$r['userid']][(int)$r['tmplvarid']] = implode(', ', $values);
        }
        // the order of the TVs, not the one of the table
        foreach ($out as $user => $values) {
            $out[$user] = array_intersect_key(array_replace(array_intersect_key($tvs, $values), $values), $values);
        }
        return $out;
    }

    /** a word in the user TVs: in the value, or in the text of the chosen options */
    private function tvLike($word)
    {
        $plain = array();
        $or = array();
        foreach ($this->tvs() as $id => $tv) {
            $plain[] = $id;
            foreach ($tv['labels'] as $value => $label) {
                if (mb_stripos($label, $word, 0, aum_charset()) !== false) {
                    $or[] = '(v.tmplvarid = ' . $id . " AND CONCAT('||', v.value, '||') LIKE '%||" . $this->like($value) . "||%')";
                }
            }
        }
        array_unshift($or, '(v.tmplvarid IN (' . implode(',', $plain) . ") AND v.value LIKE '%" . $this->like($word) . "%')");
        return implode(' OR ', $or);
    }

    /** user TVs: linked to a role, or with values */
    private function tvs()
    {
        static $tvs = null;
        if ($tvs !== null) {
            return $tvs;
        }
        $tvs = array();
        if (!$this->evo3 || !isset($this->related[$this->table('user_values')])) {
            return $tvs;
        }
        $in = 'SELECT tmplvarid FROM ' . $this->table('user_values');
        if (count($this->columns($this->table('user_role_vars')))) {
            $in .= ' UNION SELECT tmplvarid FROM ' . $this->table('user_role_vars');
        }
        foreach ($this->rows('SELECT id, name, caption, elements FROM ' . $this->table('site_tmplvars') . ' WHERE id IN (' . $in . ') ORDER BY `rank`, name') as $r) {
            $labels = array();
            // Label==value||Label==value. A list made by a query (@SELECT, @EVAL...) keeps its values.
            if (strpos((string)$r['elements'], '==') !== false && $r['elements'][0] !== '@') {
                foreach (explode('||', $r['elements']) as $option) {
                    $option = explode('==', $option, 2);
                    if (isset($option[1]) && trim($option[1]) !== '') {
                        $labels[trim($option[1])] = trim($option[0]);
                    }
                }
            }
            $tvs[(int)$r['id']] = array('title' => trim($r['caption']) !== '' ? trim($r['caption']) : $r['name'], 'labels' => $labels);
        }
        return $tvs;
    }

    /** id => key => value of the fields a_, e_ and tv_ */
    public function fieldValues(array $ids, array $keys)
    {
        $out = array();
        $ids = $this->intIds($ids);
        $kinds = array('a' => array(), 'e' => array(), 'tv' => array());
        foreach ($keys as $key) {
            if (preg_match('/^(a|e|tv)_(.+)$/', $key, $m) && $this->isField($key)) {
                $kinds[$m[1]][] = $m[2];
            }
        }
        if (!count($ids)) {
            return $out;
        }
        $in = implode(',', $ids);
        $tables = array(array('a', $this->attributes, $kinds['a']));
        foreach ($this->extended as $table => $cols) {
            $tables[] = array('e', $table, array_intersect($cols, $kinds['e']));
        }
        foreach ($tables as $t) {
            if (count($t[2])) {
                foreach ($this->rows('SELECT internalKey AS aum_id, `' . implode('`, `', $t[2]) . '` FROM ' . $t[1] . ' WHERE internalKey IN (' . $in . ')') as $r) {
                    foreach ($t[2] as $col) {
                        if (trim((string)$r[$col]) !== '') {
                            $out[(int)$r['aum_id']][$t[0] . '_' . $col] = (string)$r[$col];
                        }
                    }
                }
            }
        }
        if (count($kinds['tv'])) {
            foreach ($this->tvValues($in, $kinds['tv']) as $id => $values) {
                foreach ($values as $tv => $value) {
                    $out[$id]['tv_' . $tv] = $value;
                }
            }
        }
        return $out;
    }

    public function isField($key)
    {
        foreach ($this->fields() as $list) {
            if (isset($list[$key])) {
                return true;
            }
        }
        return false;
    }

    /**
     * SQL of the conditions on the fields: array(key, filled|empty|contains|equals, text)
     *
     * @throws InvalidArgumentException
     */
    private function conditions(array $conditions)
    {
        $sql = '';
        foreach ($conditions as $c) {
            list($key, $op, $text) = $c;
            if ($this->readOnly && strpos($key, 'e_') === 0) {
                $sql .= $op === 'empty' ? '' : ' AND 1 = 0'; // the managers have no WebLoginPE fields
                continue;
            }
            if (!preg_match('/^(?:(a|e|tv)_(\w+)|username|email|fullname)$/D', $key, $m) || !$this->isField($key)
                || !in_array($op, array('filled', 'empty', 'contains', 'equals'), true) || (trim($text) === '' && ($op === 'contains' || $op === 'equals'))) {
                throw new InvalidArgumentException('error_condition');
            }
            $kind = isset($m[1]) ? $m[1] : '';
            $labels = array();
            if ($kind === 'tv') {
                $tvs = $this->tvs();
                $labels = $tvs[(int)$m[2]]['labels'];
            }
            $test = function ($col) use ($key, $op, $text, $labels, $kind) {
                if ($op === 'filled' || $op === 'empty') {
                    return "TRIM(COALESCE($col, '')) NOT IN (''" . ($key === 'a_dob' || $key === 'a_gender' ? ", '0'" : '') . ')';
                }
                // the text of the option is searched too, and the entities written by WebLoginPE
                $texts = array(trim($text), htmlentities(trim($text), ENT_QUOTES, aum_charset()));
                $or = array();
                foreach (array_unique($texts) as $t) {
                    if ($op === 'contains') {
                        $or[] = $col . " LIKE '%" . $this->like($t) . "%'";
                    } else {
                        $or[] = 'TRIM(' . $col . ") = '" . $this->escape($t) . "'";
                        if ($kind === 'tv') {
                            $or[] = "CONCAT('||', $col, '||') LIKE '%||" . $this->like($t) . "||%'";
                        }
                    }
                }
                $lower = function ($s) {
                    return function_exists('mb_strtolower') ? mb_strtolower($s, aum_charset()) : strtolower($s);
                };
                foreach ($labels as $value => $label) {
                    $found = $op === 'contains' ? strpos($lower($label), $lower(trim($text))) !== false : $lower($label) === $lower(trim($text));
                    if ($found) {
                        $or[] = "CONCAT('||', $col, '||') LIKE '%||" . $this->like($value) . "||%'";
                    }
                }
                return '(' . implode(' OR ', $or) . ')';
            };
            if ($kind === 'e') {
                $or = array();
                foreach ($this->extended as $table => $cols) {
                    if (in_array($m[2], $cols, true)) {
                        $or[] = 'EXISTS (SELECT 1 FROM ' . $table . ' x WHERE x.internalKey = u.id AND ' . $test('x.`' . $m[2] . '`') . ')';
                    }
                }
                $w = '(' . implode(' OR ', $or) . ')';
            } elseif ($kind === 'tv') {
                $w = 'EXISTS (SELECT 1 FROM ' . $this->table('user_values') . ' v WHERE v.userid = u.id AND v.tmplvarid = ' . (int)$m[2] . ' AND ' . $test('v.value') . ')';
            } else {
                $w = $test($kind === 'a' ? 'a.`' . $m[2] . '`' : ($key === 'username' ? 'u.username' : 'a.`' . $key . '`'));
            }
            $sql .= ' AND ' . ($op === 'empty' ? 'NOT ' : '') . '(' . $w . ')';
        }
        return $sql;
    }

    // ------------------------------------------------------------------ export templates

    /** saved in the system settings: the same for every manager. id => template */
    public function templates()
    {
        $raw = $this->value('SELECT setting_value FROM ' . $this->table('system_settings') . " WHERE setting_name = 'advancedusermanager_exports'");
        $list = json_decode((string)base64_decode((string)$raw), true);
        return is_array($list) ? $list : array();
    }

    /** @throws InvalidArgumentException */
    public function saveTemplates(array $list)
    {
        // base64: the settings end up in the PHP cache of the site and in the placeholders of the parser
        $raw = base64_encode(json_encode($list));
        if (strlen($raw) > 60000) {
            throw new InvalidArgumentException('error_templates');
        }
        $this->query('REPLACE INTO ' . $this->table('system_settings') . " (setting_name, setting_value) VALUES ('advancedusermanager_exports', '" . $raw . "')");
    }

    // ------------------------------------------------------------------ roles (Evo 3.x)

    /**
     * Roles in use or defined, with the number of users. Locked: the role gives
     * real manager permissions.
     *
     * The manager adds some permissions (frames, home, view_document...) to every
     * role it saves, and the update to 3.1.32 CE gives save_category and
     * delete_category to every role, also to the ones made for web users: they do
     * not count.
     */
    public function roles()
    {
        if ($this->roles !== null) {
            return $this->roles;
        }
        $this->roles = array();
        if ($this->readOnly) {
            foreach ($this->rows('SELECT a.role AS id, r.name, COUNT(DISTINCT u.id) AS total FROM ' . $this->from() . ' LEFT JOIN ' . $this->table('user_roles')
                . ' r ON r.id = a.role GROUP BY a.role, r.name ORDER BY a.role') as $r) {
                $this->roles[(int)$r['id']] = array('name' => (string)$r['name'] !== '' ? $r['name'] : '#' . (int)$r['id'], 'total' => (int)$r['total'], 'locked' => true, 'why' => array());
            }
            return $this->roles;
        }
        if (!$this->evo3) {
            return $this->roles = $this->managers !== null ? $this->managers->roles() : array();
        }
        $basic = array('frames', 'home', 'logout', 'help', 'action_ok', 'role_actionok', 'error_dialog', 'about', 'credits',
            'view_document', 'change_password', 'save_password', 'widget_recent_info', 'widget_online_info', 'save_category', 'delete_category');
        $why = array();
        foreach ($this->rows('SELECT DISTINCT p.role_id, p.permission FROM ' . $this->table('role_permissions') . " p WHERE p.role_id IS NOT NULL AND p.permission NOT IN ('"
            . implode("', '", $basic) . "') AND p.permission NOT IN (SELECT m.`key` FROM " . $this->table('permissions') . ' m WHERE m.disabled = 1 AND m.`key` IS NOT NULL) ORDER BY p.permission') as $r) {
            $why[(int)$r['role_id']][] = $r['permission'];
        }
        $locked = array_keys($why);
        foreach ($this->rows('SELECT id, name FROM ' . $this->table('user_roles') . ' ORDER BY id') as $r) {
            $this->roles[(int)$r['id']] = array('name' => $r['name'], 'total' => 0, 'why' => isset($why[(int)$r['id']]) ? $why[(int)$r['id']] : array(),
                'locked' => (int)$r['id'] === 1 || in_array((int)$r['id'], $locked, true) || stripos($r['name'], 'admin') !== false);
        }
        foreach ($this->rows('SELECT COALESCE(a.role, 0) AS aum_role, COUNT(DISTINCT u.id) AS total FROM ' . $this->from() . ' GROUP BY COALESCE(a.role, 0)') as $r) {
            $id = (int)$r['aum_role'];
            if (!isset($this->roles[$id])) {
                // 0: no role. Another number: a deleted role, without permissions unless they were left behind
                $this->roles[$id] = array('name' => $id ? '#' . $id : '', 'total' => 0, 'why' => isset($why[$id]) ? $why[$id] : array(), 'locked' => $id === 1 || in_array($id, $locked, true));
            }
            $this->roles[$id]['total'] = (int)$r['total'];
        }
        ksort($this->roles);
        return $this->roles;
    }

    /** groups with the number of users */
    public function groups()
    {
        return $this->rows('SELECT n.id, n.name, (SELECT COUNT(DISTINCT u.id) FROM ' . $this->from() . ' INNER JOIN ' . $this->groupLinks
            . ' g ON g.`' . $this->linkUser . '` = u.id WHERE g.`' . $this->linkGroup . '` = n.id AND ' . $this->allowed() . ') AS total FROM '
            . $this->groupNames . ' n ORDER BY n.name');
    }

    /** users without registration date */
    public function countUndated()
    {
        return (int)$this->value('SELECT COUNT(DISTINCT u.id) FROM ' . $this->from() . ' WHERE ' . $this->allowed() . ' AND ' . $this->created() . ' = 0');
    }

    /** email domains: domain, total, never (users who never logged in), last (last login of the domain) */
    public function domains($search, $sort, $limit)
    {
        $order = array('domain' => 'domain ASC', 'never' => 'never DESC, total DESC', 'last' => 'last_login ASC, total DESC');
        $by = isset($order[$sort]) ? $order[$sort] : 'total DESC, domain ASC';
        $where = $this->allowed();
        if ($search !== '') {
            $where .= ' AND ' . $this->domain() . " LIKE '%" . str_replace('*', '%', $this->like($search)) . "%'";
        }
        return $this->rows('SELECT LOWER(' . $this->domain() . ') AS domain, COUNT(DISTINCT u.id) AS total, COUNT(DISTINCT CASE WHEN '
            . $this->lastLogin() . ' = 0 THEN u.id END) AS never, MAX(' . $this->lastLogin() . ') AS last_login FROM ' . $this->from()
            . ' WHERE ' . $where . ' GROUP BY LOWER(' . $this->domain() . ') ORDER BY ' . $by . ' LIMIT ' . (int)$limit);
    }

    // ------------------------------------------------------------------ backup

    /**
     * Writes a .sql file with the rows of the users in every table.
     * One INSERT IGNORE per line: importing it brings back the missing users
     * and never changes the existing ones. The comment is the id of the user.
     *
     * @param array|null $ids null: all the users, managers of Evo 3.x included
     * @return int number of users
     * @throws RuntimeException
     */
    public function backup($file, $ids = null)
    {
        $fp = @fopen($file, 'xb');
        if (!$fp) {
            throw new RuntimeException('error_backup');
        }
        try {
            $total = 0;
            $this->write($fp, "# AdvancedUserManager backup, " . date('Y-m-d H:i:s') . "\n# Import it to restore the missing users.\n");
            if ($ids === null) {
                $ids = $this->column('SELECT id FROM ' . $this->users . ' ORDER BY id');
            }
            foreach (array_chunk($this->intIds($ids), self::CHUNK) as $chunk) {
                $total += $this->dump($fp, implode(',', $chunk));
            }
            if (!fflush($fp)) {
                throw new RuntimeException('error_backup');
            }
            fclose($fp);
            return $total;
        } catch (Exception $e) {
            fclose($fp);
            @unlink($file);
            throw $e;
        }
    }

    private function dump($fp, $ids)
    {
        $users = 0;
        foreach (array($this->users => 'id') + $this->related as $table => $key) {
            foreach ($this->rows('SELECT * FROM ' . $table . ' WHERE `' . $key . '` IN (' . $ids . ')') as $row) {
                $values = array();
                foreach ($row as $v) {
                    // one line per statement, whatever the escape function leaves
                    $values[] = $v === null ? 'NULL' : "'" . str_replace(array("\r", "\n"), array('\r', '\n'), $this->escape($v)) . "'";
                }
                $this->write($fp, 'INSERT IGNORE INTO `' . $this->plainName($table) . '` /* ' . (int)$row[$key] . ' */ (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', $values) . ");\n");
                $users += $table === $this->users ? 1 : 0;
            }
        }
        return $users;
    }

    private function write($fp, $string)
    {
        if (fwrite($fp, $string) !== strlen($string)) {
            throw new RuntimeException('error_backup');
        }
    }

    /**
     * Restores the missing users of a backup. The rows of the other tables come
     * back only for the users really restored: an id or a username can belong
     * to someone else now.
     *
     * @return array restored, total
     * @throws RuntimeException
     */
    public function restore($file)
    {
        $fp = @fopen($file, 'rb');
        if (!$fp) {
            throw new RuntimeException('error_file');
        }
        $users = $this->plainName($this->users);
        $tables = array_map(array($this, 'plainName'), array_keys($this->related));
        $restored = array();
        $out = array('restored' => 0, 'total' => 0);
        $lines = 0;
        $this->transaction('begin');
        while (($line = fgets($fp)) !== false) {
            if (!preg_match('#^INSERT IGNORE INTO `(\w+)` /\* (\d+) \*/ \(#', $line, $m)) {
                continue;
            }
            $sql = rtrim($line, ";\r\n");
            if ($m[1] === $users) {
                $out['total']++;
                $this->query($sql);
                if ((int)$this->modx->db->getAffectedRows() === 1) {
                    $restored[$m[2]] = true;
                    $out['restored']++;
                }
            } elseif (isset($restored[$m[2]]) && in_array($m[1], $tables, true)) {
                $this->query($sql);
            }
            if (++$lines % 2000 === 0) {
                $this->transaction('commit');
                $this->transaction('begin');
            }
        }
        $this->transaction('commit');
        fclose($fp);
        return $out;
    }

    /** many rows in one transaction are much faster on InnoDB */
    private function transaction($step)
    {
        if ($this->evo3) {
            $step === 'begin' ? \DB::beginTransaction() : \DB::commit();
        } else {
            $step === 'begin' ? $this->modx->db->begin() : $this->modx->db->commit();
        }
    }

    // ------------------------------------------------------------------ groups

    public function groupExists($group)
    {
        return (int)$this->value('SELECT COUNT(*) FROM ' . $this->groupNames . ' WHERE id = ' . (int)$group) > 0;
    }

    /**
     * add: into the group, the others do not change; move: only in the group;
     * remove: out of the group, the others do not change.
     *
     * @return int number of users
     */
    public function changeGroup(array $ids, $action, $group)
    {
        $ids = $this->filterIds($ids);
        $group = (int)$group;
        if (!in_array($action, array('add', 'move', 'remove'), true) || !$this->groupExists($group)) {
            throw new InvalidArgumentException('error_group');
        }
        if (!count($ids)) {
            return 0;
        }
        $in = implode(',', $ids);
        $user = '`' . $this->linkUser . '`';
        $link = '`' . $this->linkGroup . '`';
        if ($action === 'remove') {
            $this->query('DELETE FROM ' . $this->groupLinks . ' WHERE ' . $link . ' = ' . $group . ' AND ' . $user . ' IN (' . $in . ')');
            return count($ids);
        }
        // first in, then out: after an interruption nobody is left without groups
        $already = $this->column('SELECT ' . $user . ' FROM ' . $this->groupLinks . ' WHERE ' . $link . ' = ' . $group . ' AND ' . $user . ' IN (' . $in . ')');
        $values = array();
        foreach (array_diff($ids, $already) as $id) {
            $values[] = '(' . $group . ',' . $id . ')';
        }
        if (count($values)) {
            $this->query('INSERT IGNORE INTO ' . $this->groupLinks . ' (' . $link . ', ' . $user . ') VALUES ' . implode(',', $values));
        }
        if ($action === 'move') {
            $this->query('DELETE FROM ' . $this->groupLinks . ' WHERE ' . $link . ' <> ' . $group . ' AND ' . $user . ' IN (' . $in . ')');
        }
        return count($ids);
    }

    // ------------------------------------------------------------------ deletion

    /**
     * Deletes the users, like the manager does (same events), and their rows
     * in the extra tables.
     *
     * @return array deleted (int), errors (id => message)
     */
    public function delete(array $ids)
    {
        $out = array('deleted' => 0, 'errors' => array());
        $ids = $this->filterIds($ids);
        if (!count($ids)) {
            return $out;
        }
        if ($this->evo3) {
            foreach ($ids as $id) {
                try {
                    \UserManager::delete(array('id' => $id), true, false);
                    $this->deleteRelated(array($id));
                    $out['deleted']++;
                } catch (\Throwable $e) {
                    $out['errors'][$id] = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
                }
            }
            return $out;
        }
        $names = array();
        foreach ($this->rows('SELECT id, username FROM ' . $this->users . ' WHERE id IN (' . implode(',', $ids) . ')') as $r) {
            $names[(int)$r['id']] = $r['username'];
        }
        foreach ($names as $id => $name) {
            $this->modx->invokeEvent('OnBeforeWUsrFormDelete', array('id' => $id));
        }
        // the users table is the last: after an interruption the user is still in the list
        $this->deleteRelated($ids);
        $this->query('DELETE FROM ' . $this->users . ' WHERE id IN (' . implode(',', $ids) . ')');
        foreach ($names as $id => $name) {
            $this->modx->invokeEvent('OnWebDeleteUser', array('userid' => $id, 'username' => $name));
            $this->modx->invokeEvent('OnWUsrFormDelete', array('id' => $id));
        }
        $out['deleted'] = count($names);
        return $out;
    }

    private function deleteRelated(array $ids)
    {
        foreach ($this->related as $table => $key) {
            $this->query('DELETE FROM ' . $table . ' WHERE `' . $key . '` IN (' . implode(',', $ids) . ')');
        }
    }

    // ------------------------------------------------------------------ SQL pieces

    private function from()
    {
        return $this->users . ' u LEFT JOIN ' . $this->attributes . ' a ON a.internalKey = u.id';
    }

    /** the users that can be changed. Evo 3.x: never the current user and the users with a locked role */
    private function allowed()
    {
        if ($this->readOnly) {
            return '1 = 0';
        }
        if (!$this->evo3) {
            return '1 = 1';
        }
        $locked = array(1);
        foreach ($this->roles() as $id => $role) {
            if ($role['locked']) {
                $locked[] = $id;
            }
        }
        return 'u.id <> ' . (int)$this->modx->getLoginUserID('mgr') . ' AND u.id NOT IN (SELECT m.internalKey FROM ' . $this->attributes
            . ' m WHERE m.internalKey IS NOT NULL AND m.role IN (' . implode(',', array_unique($locked)) . '))';
    }

    private function created()
    {
        return $this->hasAttribute('createdon') ? 'COALESCE(a.createdon, 0)' : '0';
    }

    /** lastlogin is the login before the last one, thislogin the last */
    private function lastLogin()
    {
        return 'GREATEST(COALESCE(a.lastlogin, 0), COALESCE(a.thislogin, 0))';
    }

    private function blocked()
    {
        return '(COALESCE(a.blocked, 0) = 1 OR COALESCE(a.blockeduntil, 0) > ' . time()
            . ' OR (COALESCE(a.blockedafter, 0) > 0 AND a.blockedafter < ' . time() . '))';
    }

    private function domain()
    {
        return "(CASE WHEN a.email LIKE '%@%' THEN TRIM(SUBSTRING_INDEX(a.email, '@', -1)) ELSE '' END)";
    }

    /** timestamp of the first second of a Y-m-d day */
    private function day($date, $plus = 0)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new InvalidArgumentException('error_date');
        }
        return mktime(0, 0, 0, (int)$m[2], (int)$m[3] + $plus, (int)$m[1]);
    }

    private function number($value)
    {
        if (!preg_match('/^\d{1,10}$/', $value)) {
            throw new InvalidArgumentException('error_filter');
        }
        return (int)$value;
    }

    private function intIds(array $ids)
    {
        $out = array();
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    // ------------------------------------------------------------------ database

    private function table($name)
    {
        return $this->modx->getFullTableName($name);
    }

    private function plainName($table)
    {
        $parts = explode('.', str_replace('`', '', $table));
        return end($parts);
    }

    private function columns($table)
    {
        if (!isset($this->columns[$table])) {
            $this->columns[$table] = array();
            $name = $this->escape($this->plainName($table));
            foreach ($this->rows("SELECT COLUMN_NAME AS aum_col FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '"
                . $name . "' ORDER BY ORDINAL_POSITION") as $r) {
                $this->columns[$table][] = $r['aum_col'];
            }
        }
        return $this->columns[$table];
    }

    private function hasAttribute($column)
    {
        return in_array($column, $this->columns($this->attributes), true);
    }

    private function escape($value)
    {
        return $this->modx->db->escape((string)$value);
    }

    /** text for LIKE: % and _ are plain characters */
    private function like($value)
    {
        return $this->escape(addcslashes($value, '\\%_'));
    }

    private function query($sql)
    {
        return $this->modx->db->query($sql);
    }

    private function rows($sql)
    {
        $rows = array();
        $rs = $this->query($sql);
        while ($row = $this->modx->db->getRow($rs)) {
            $rows[] = $row;
        }
        return $rows;
    }

    private function value($sql)
    {
        $rows = $this->rows($sql);
        return count($rows) ? reset($rows[0]) : null;
    }

    private function column($sql)
    {
        $out = array();
        foreach ($this->rows($sql) as $row) {
            $out[] = (int)reset($row);
        }
        return $out;
    }
}
