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
    private $listColumns = null;
    /** settings that are not empty and cannot be read: name => true */
    private $unreadable = array();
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
    private $labels = array();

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
            'conds' => '', 'match' => '', // conditions on the fields: JSON, list of array(key, operator, text)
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
        if ($filters['conds'] === '' || $filters['match'] !== 'any') {
            $filters['match'] = '';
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
        $sql = implode(' AND ', $w);
        if ($f['conds'] !== '') {
            $sql .= $this->conditions(self::readConditions($f['conds']), $f['match'] === 'any');
        }
        return $sql;
    }

    /** @throws InvalidArgumentException */
    public static function readConditions($json)
    {
        $list = $json === '' ? array() : json_decode($json, true);
        if (!is_array($list) || $json !== '' && !count($list) || count($list) > 20) {
            throw new InvalidArgumentException('error_condition');
        }
        return aum_from_utf8($list);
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
    public function ids(array $filters, $sort = 'id', $desc = false, $offset = 0, $limit = 0, array $conditions = array(), $any = false)
    {
        return $this->sortedIds($this->where($filters) . $this->conditions($conditions, $any), $sort, $desc, $offset, $limit);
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
            'id' => 'u.id', 'username' => $this->visible('u.username'),
            // domain first: the addresses of the same domain stay together
            'email' => $this->domain(),
            'created' => $this->created(), 'last' => $this->lastLogin(), 'logins' => 'a.logincount', 'status' => $this->blocked(),
        );
        $dir = $desc ? ' DESC' : ' ASC';
        $join = '';
        $source = isset($order[$sort]) ? null : $this->sortSource($sort);
        if ($source !== null) {
            list($join, $value) = $source;
            $value = 'MIN(' . $value . ')';
            // who has no value is always at the end; numbers by their value, then the texts
            $number = $value . " REGEXP '^-?[0-9]+([.,][0-9]+)?$'";
            $by = "TRIM(COALESCE($value, '')) = '', CASE WHEN $number THEN 0 ELSE 1 END$dir, "
                . "CASE WHEN $number THEN REPLACE($value, ',', '.') + 0 ELSE 0 END$dir, $value$dir, u.id$dir";
        } else {
            $by = 'MIN(' . (isset($order[$sort]) ? $order[$sort] : 'u.id') . ')' . $dir
                . ($sort === 'email' ? ', MIN(a.email)' . $dir : '') . ', u.id' . $dir;
        }
        return $this->column('SELECT u.id FROM ' . $this->from() . $join . ' WHERE ' . $where . ' GROUP BY u.id ORDER BY ' . $by
            . ($limit ? ' LIMIT ' . (int)$offset . ', ' . (int)$limit : ''));
    }

    /**
     * JOIN and value to sort by a field that is not a plain column of the list.
     * One row for each user, read once: the extra tables can have no index.
     *
     * @return array|null null: no such field here
     */
    private function sortSource($key)
    {
        if (!$this->isField($key)) {
            return null;
        }
        $join = function ($sql) {
            return ' LEFT JOIN (' . $sql . ') s ON s.aum_user = u.id';
        };
        if ($key === 'groups') {
            return array($join('SELECT g.`' . $this->linkUser . '` AS aum_user, MIN(n.name) AS aum_value FROM ' . $this->groupLinks . ' g INNER JOIN '
                . $this->groupNames . ' n ON n.id = g.`' . $this->linkGroup . '` GROUP BY g.`' . $this->linkUser . '`'), 's.aum_value');
        }
        if ($key === 'role') {
            return $this->evo3 || $this->readOnly ? array(' LEFT JOIN ' . $this->table('user_roles') . ' s ON s.id = a.role', 's.name') : null;
        }
        if (!preg_match('/^(a|e|tv)_(.+)$/', $key === 'fullname' ? 'a_fullname' : $key, $m)) {
            return null;
        }
        if ($m[1] === 'a') {
            $col = '`' . $m[2] . '`';
            return $m[2] === 'dob' || $m[2] === 'gender' ? array('', "NULLIF(a.$col, 0)")
                : array($join('SELECT internalKey AS aum_user, MIN(' . $this->visible($col, true) . ') AS aum_value FROM ' . $this->attributes . ' GROUP BY internalKey'), 's.aum_value');
        }
        if ($m[1] === 'e') {
            foreach ($this->extended as $table => $cols) {
                if (in_array($m[2], $cols, true)) {
                    return array($join('SELECT internalKey AS aum_user, MIN(' . $this->visible('`' . $m[2] . '`', true) . ') AS aum_value FROM ' . $table . ' GROUP BY internalKey'), 's.aum_value');
                }
            }
            return null;
        }
        // user TV: by the text of the first chosen option, the one that is shown
        $tvs = $this->tvs();
        $value = 'value';
        if (count($tvs[(int)$m[2]]['labels'])) {
            $value = "CASE SUBSTRING_INDEX(value, '||', 1)";
            foreach ($tvs[(int)$m[2]]['labels'] as $v => $label) {
                $value .= " WHEN '" . $this->escape($v) . "' THEN '" . $this->escape($label) . "'";
            }
            $value .= ' ELSE value END';
        } elseif ($tvs[(int)$m[2]]['type'] === 'date') {
            $value = $this->tvDate();
        }
        return array($join('SELECT userid AS aum_user, MIN(' . $this->visible($value, true) . ') AS aum_value FROM ' . $this->table('user_values')
            . ' WHERE tmplvarid = ' . (int)$m[2] . ' GROUP BY userid'), 's.aum_value');
    }

    /** the date of a TV, saved as the manager shows it (28-12-2026), in an order that can be sorted */
    private function tvDate()
    {
        $parts = array('dd-mm-YYYY' => array(7, 4, 1), 'mm/dd/YYYY' => array(7, 1, 4));
        $format = (string)aum_cfg($this->modx, 'datetime_format', 'dd-mm-YYYY');
        if (!isset($parts[$format])) {
            return 'value'; // YYYY/mm/dd
        }
        list($y, $m, $d) = $parts[$format];
        return "CASE WHEN value REGEXP '^[0-9]{2}[-/][0-9]{2}[-/][0-9]{4}' THEN CONCAT(SUBSTRING(value, $y, 4), '-', SUBSTRING(value, $m, 2), '-', SUBSTRING(value, $d, 2), SUBSTRING(value, 11)) ELSE value END";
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

    /** any field: standard, WebLoginPE, user TV */
    public function isSort($key)
    {
        return is_string($key) && $this->isField($key);
    }

    /** the columns of the list, for who did not choose them */
    public function defaultColumns()
    {
        $cols = array('id', 'username', 'fullname', 'email', 'created', 'last', 'logins', 'groups');
        return $this->evo3 || $this->managers !== null ? array_merge($cols, array('role')) : $cols;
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

    /**
     * The fields as they are shown to choose from: standard, WebLoginPE, and the
     * user TVs in the categories of the site, like in the profile of the user.
     *
     * @return array list of array(title, fields: key => title)
     */
    public function fieldGroups(array $lang)
    {
        $groups = array();
        foreach ($this->fields() as $origin => $list) {
            foreach ($list as $key => $title) {
                $id = $origin;
                $name = $lang['origin_' . $origin];
                if ($origin === 'standard') {
                    $title = $lang[$title];
                } elseif ($origin === 'tv') {
                    $tvs = $this->tvs();
                    $tv = $tvs[(int)substr($key, 3)];
                    if ($tv['category'] && $tv['category_name'] !== '') {
                        $id = 'tv' . $tv['category'];
                        $name = $tv['category_name'];
                    }
                }
                if (!isset($groups[$id])) {
                    $groups[$id] = array($name, array());
                }
                $groups[$id][1][$key] = $title;
            }
        }
        return array_values($groups);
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
        // the order of the profile of the user in the manager: category, order in the role, order of the TV
        $rank = count($this->columns($this->table('user_role_vars')))
            ? 'COALESCE((SELECT MIN(r.`rank`) FROM ' . $this->table('user_role_vars') . ' r WHERE r.tmplvarid = t.id), 0)' : '0';
        foreach ($this->rows('SELECT t.id, t.type, t.name, t.caption, t.elements, c.id AS cat_id, c.category AS cat_name FROM ' . $this->table('site_tmplvars')
            . ' t LEFT JOIN ' . $this->table('categories') . ' c ON c.id = t.category WHERE t.id IN (' . $in . ') ORDER BY COALESCE(c.`rank`, 0), COALESCE(c.id, 0), '
            . $rank . ', t.`rank`, t.id') as $r) {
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
            $tvs[(int)$r['id']] = array('name' => $r['name'], 'category' => (int)$r['cat_id'], 'category_name' => trim((string)$r['cat_name']), 'type' => $r['type'], 'title' => trim($r['caption']) !== '' ? trim($r['caption']) : $r['name'], 'labels' => $labels);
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

    /** operators of the conditions: true if they need a text */
    public static function operators()
    {
        return array('filled' => false, 'empty' => false, 'equals' => true, 'not_equals' => true, 'contains' => true, 'not_contains' => true,
            'starts' => true, 'ends' => true, 'in' => true, 'gt' => true, 'gte' => true, 'lt' => true, 'lte' => true);
    }

    /** texts of the values saved as codes, besides the ones of the TVs: key => value => text */
    public function setLabels(array $labels)
    {
        $this->labels = $labels;
        if ($this->managers !== null) {
            $this->managers->setLabels($labels);
        }
    }

    private function fieldLabels($key)
    {
        if (strpos($key, 'tv_') === 0) {
            $tvs = $this->tvs();
            return $tvs[(int)substr($key, 3)]['labels'];
        }
        return isset($this->labels[$key]) ? $this->labels[$key] : array();
    }

    /** date: it has its own operators; number and text have the same ones */
    public function fieldType($key)
    {
        if (strpos($key, 'tv_') === 0) {
            $tvs = $this->tvs();
            return $tvs[(int)substr($key, 3)]['type'] === 'date' ? 'date' : 'text';
        }
        return in_array($key, array('created', 'last', 'a_dob'), true) ? 'date' : 'text';
    }

    /**
     * The fields to choose from for a condition, in the same order as fieldGroups().
     *
     * @return array list of array(key, title, number of the group, type, texts to suggest)
     */
    public function conditionFields(array $lang)
    {
        $out = array();
        foreach ($this->fieldGroups($lang) as $i => $group) {
            foreach ($group[1] as $key => $title) {
                $texts = array_values($this->fieldLabels($key));
                if ($key === 'groups') {
                    $texts = array_column($this->groups(), 'name');
                } elseif ($key === 'role') {
                    $texts = array_values(array_filter(array_column($this->listedRoles(), 'name'), 'strlen'));
                } elseif ($key === 'status') {
                    continue; // it has its own filter
                }
                $out[] = array($key, $title, $i, $this->fieldType($key), $texts);
            }
        }
        return $out;
    }

    /**
     * SQL of the conditions on the fields, to add to a WHERE.
     *
     * @param array $conditions list of array(key, operator, text)
     * @param bool $any true: one of them is enough
     * @throws InvalidArgumentException a condition that cannot be understood is never ignored
     */
    private function conditions(array $conditions, $any = false)
    {
        $sql = array();
        foreach ($conditions as $c) {
            if (!is_array($c) || !isset($c[0], $c[1], $c[2]) || !is_string($c[0]) || !is_string($c[1]) || !is_string($c[2])) {
                throw new InvalidArgumentException('error_condition');
            }
            $sql[] = $this->condition($c[0], $c[1], trim($c[2]));
        }
        return count($sql) ? ' AND (' . implode($any ? ' OR ' : ' AND ', $sql) . ')' : '';
    }

    private function condition($key, $op, $text)
    {
        $operators = self::operators();
        $known = $this->isField($key) && $key !== 'status';
        // the managers of Evo 1.4 do not have the WebLoginPE fields: for them those are empty
        $absent = $this->readOnly && !$known && $key !== 'role' || $key === 'role' && !$this->evo3 && !$this->readOnly;
        if (!isset($operators[$op]) || $operators[$op] && $text === '' || !$known && !$this->readOnly) {
            throw new InvalidArgumentException('error_condition');
        }
        // "is not" is everybody but the ones that are, who has no value included
        $opposite = array('empty' => 'filled', 'not_equals' => 'equals', 'not_contains' => 'contains');
        $not = isset($opposite[$op]);
        $test = $this->fieldTest($key, $not ? $opposite[$op] : $op, $text, $absent ? 'text' : $this->fieldType($key));
        if ($absent) {
            return $not ? '1 = 1' : '1 = 0';
        }
        $kind = preg_match('/^(a|e|tv)_(.+)$/', $key, $m) ? $m[1] : '';
        $plain = array('id' => 'u.id', 'username' => 'u.username', 'email' => 'a.email', 'fullname' => 'a.fullname', 'logins' => 'COALESCE(a.logincount, 0)',
            'created' => $this->created(), 'last' => $this->lastLogin());
        if ($kind === 'e') {
            $or = array();
            foreach ($this->extended as $table => $cols) {
                if (in_array($m[2], $cols, true)) {
                    $or[] = 'u.id IN (SELECT x.internalKey FROM ' . $table . ' x WHERE ' . $test('x.`' . $m[2] . '`') . ')';
                }
            }
            $w = implode(' OR ', $or);
        } elseif ($kind === 'tv') {
            $w = 'u.id IN (SELECT v.userid FROM ' . $this->table('user_values') . ' v WHERE v.tmplvarid = ' . (int)$m[2] . ' AND '
                . $test($this->fieldType($key) === 'date' ? $this->tvDate() : 'v.value') . ')';
        } elseif ($key === 'groups') {
            $w = 'u.id IN (SELECT g.`' . $this->linkUser . '` FROM ' . $this->groupLinks . ' g INNER JOIN ' . $this->groupNames . ' n ON n.id = g.`'
                . $this->linkGroup . '` WHERE ' . $test('n.name') . ')';
        } elseif ($key === 'role') {
            $w = 'a.role IN (SELECT r.id FROM ' . $this->table('user_roles') . ' r WHERE ' . $test('r.name') . ')';
        } else {
            $w = $test($kind === 'a' ? 'a.`' . $m[2] . '`' : $plain[$key]);
        }
        return $not ? 'NOT COALESCE((' . $w . '), 0)' : '(' . $w . ')';
    }

    /**
     * The function that writes the test of one operator on a column.
     *
     * @throws InvalidArgumentException
     */
    private function fieldTest($key, $op, $text, $type)
    {
        $signs = array('gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=');
        if ($type === 'date' && $op !== 'filled') {
            if ($op !== 'equals' && !isset($signs[$op])) {
                throw new InvalidArgumentException('error_condition');
            }
            $from = $this->day($text);
            if (strpos($key, 'tv_') === 0) {
                return function ($col) use ($op, $signs, $text) {
                    $day = "LEFT(REPLACE($col, '/', '-'), 10)";
                    return "($day REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' AND $day " . ($op === 'equals' ? '=' : $signs[$op]) . " '" . $text . "')";
                };
            }
            $next = $this->day($text, 1);
            $tests = array('equals' => ">= $from AND {col} < $next", 'gt' => ">= $next", 'gte' => ">= $from", 'lt' => "< $from", 'lte' => "< $next");
            return function ($col) use ($op, $tests) {
                return "($col <> 0 AND $col " . str_replace('{col}', $col, $tests[$op]) . ')';
            };
        }
        if ($op === 'filled') {
            $zero = in_array($key, array('created', 'last', 'a_dob', 'a_gender'), true) ? ", '0'" : '';
            return function ($col) use ($zero) {
                return $this->visible("COALESCE($col, '')") . " NOT IN (''" . $zero . ')';
            };
        }
        if (isset($signs[$op])) {
            // numbers with numbers, dates with dates: the other values never match
            if (preg_match('/^-?\d{1,15}([.,]\d{1,10})?$/D', $text)) {
                $n = str_replace(',', '.', $text);
                return function ($col) use ($op, $signs, $n) {
                    $col = $this->visible($col);
                    return "($col REGEXP '^-?[0-9]+([.,][0-9]+)?$' AND REPLACE($col, ',', '.') + 0 " . $signs[$op] . ' ' . $n . ')';
                };
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $text)) {
                throw new InvalidArgumentException('error_number');
            }
            $this->day($text);
            return function ($col) use ($op, $signs, $text) {
                $col = $this->visible($col);
                return "($col REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' AND $col NOT LIKE '0000%' AND LEFT($col, 10) " . $signs[$op] . " '" . $text . "')";
            };
        }
        $texts = $op === 'in' ? preg_split('/\s*[,;\r\n]\s*/', $text, -1, PREG_SPLIT_NO_EMPTY) : array($text);
        if (!count($texts)) {
            throw new InvalidArgumentException('error_condition');
        }
        $op = $op === 'in' ? 'equals' : $op;
        $labels = $this->fieldLabels($key);
        $lower = function ($s) {
            return function_exists('mb_strtolower') ? mb_strtolower($s, aum_charset()) : strtolower($s);
        };
        $before = $op === 'contains' || $op === 'ends' ? '%' : '';
        $after = $op === 'contains' || $op === 'starts' ? '%' : '';
        $listed = $op === 'equals' && strpos($key, 'tv_') === 0; // one of the chosen options is enough
        return function ($col) use ($texts, $op, $labels, $lower, $before, $after, $listed) {
            $or = array();
            $seen = $this->visible($col);
            foreach ($texts as $text) {
                // the entities written by WebLoginPE are searched too
                foreach (array_unique(array($text, htmlentities($text, ENT_QUOTES, aum_charset()))) as $t) {
                    $or[] = $op === 'equals' ? "$seen = '" . $this->escape($t) . "'" : "$seen LIKE '" . $before . $this->like($t) . $after . "'";
                    if ($listed) {
                        $or[] = "CONCAT('||', $col, '||') LIKE '%||" . $this->like($t) . "||%'";
                    }
                }
                // and the text of the options, that is what the person sees
                $t = $lower($text);
                foreach ($labels as $value => $label) {
                    $l = $lower($label);
                    if ($op === 'equals' ? $l === $t : ($op === 'contains' ? strpos($l, $t) !== false
                        : ($op === 'starts' ? strpos($l, $t) === 0 : substr($l, -strlen($t)) === $t))) {
                        $or[] = "CONCAT('||', $col, '||') LIKE '%||" . $this->like($value) . "||%'";
                    }
                }
            }
            return '(' . implode(' OR ', $or) . ')';
        };
    }

    // ------------------------------------------------------------------ templates

    /**
     * Saved in the system settings: the same for every manager.
     *
     * @param string $kind exports (advanced export) or views (columns and search of the list)
     * @return array id => template, texts in UTF-8
     */
    public function templates($kind = 'exports')
    {
        return $this->setting('advancedusermanager_' . $kind);
    }

    /**
     * Nothing is ever written over templates that cannot be read, and a copy of
     * the ones of before stays in the folder of the backups.
     *
     * @param string $dir folder of the copies, '' if there is none
     * @param bool $force also over templates that cannot be read (recovery)
     * @throws InvalidArgumentException
     */
    public function saveTemplates(array $list, $kind = 'exports', $dir = '', $force = false)
    {
        $name = 'advancedusermanager_' . $kind;
        $now = $this->setting($name);
        if (isset($this->unreadable[$name]) && !$force) {
            throw new InvalidArgumentException('error_unreadable');
        }
        if ($now == $list && !isset($this->unreadable[$name])) {
            return;
        }
        if ($dir !== '') {
            $this->copyTemplates($dir);
        }
        if (!$this->saveSetting($name, $list)) {
            throw new InvalidArgumentException('error_templates');
        }
        if ($this->setting($name) != $list) {
            throw new InvalidArgumentException('error_saved'); // the message must say what the database really has
        }
    }

    /** the templates as they are in the database, one line for each row; the last 30 copies are kept */
    private function copyTemplates($dir)
    {
        $text = '';
        foreach (array('views', 'exports') as $kind) {
            foreach ($this->rawSettings('advancedusermanager_' . $kind) as $raw) {
                if ($raw !== '' && $raw !== base64_encode('[]')) {
                    $text .= 'advancedusermanager_' . $kind . '=' . $raw . "\n";
                }
            }
        }
        $copies = aum_copies($dir);
        if ($text === '' || count($copies) && @file_get_contents($dir . $copies[0]) === $text) {
            return;
        }
        if (@file_put_contents($dir . 'templates_' . date('Y-m-d_His') . '_' . bin2hex(random_bytes(8)) . '.txt', $text) === strlen($text)) {
            foreach (array_slice($copies, 29) as $old) {
                @unlink($dir . $old);
            }
        }
    }

    /**
     * Adds to the templates the ones of a copy that are missing. The ones of
     * now never change: a different version comes back with another name.
     *
     * @param string $text a copy of this module, or any file with the settings: siteCache.idx.php, a dump of the database
     * @param array $notes what does not match on this site: list of array(key of the language file, placeholders)
     * @return int templates added
     */
    public function recoverTemplates($text, $dir = '', array &$notes = array())
    {
        $added = 0;
        $from = self::readNames($text);
        if ($from !== null && $from['site'] === md5(MODX_SITE_URL)) {
            $from = null; // a file of this same site: the numbers are the same
        }
        foreach (array('views', 'exports') as $kind) {
            $list = $this->templates($kind);
            $before = count($list);
            foreach (self::readTemplates($text, $kind) as $t) {
                $about = array();
                if ($from !== null) {
                    $t = $this->adaptTemplate($t, $kind, $from, $about);
                }
                $same = false;
                $names = array();
                foreach ($list as $have) {
                    $names[] = $have['name'];
                    $same = $same || array('name' => '') + $have == array('name' => '') + $t
                        && preg_replace('/ \(\d+\)$/', '', $have['name']) === preg_replace('/ \(\d+\)$/', '', $t['name']);
                }
                if ($same) {
                    continue;
                }
                $name = $t['name'];
                for ($n = 2; in_array($t['name'], $names, true); $n++) {
                    $t['name'] = $name . ' (' . $n . ')';
                }
                $list[($kind === 'views' ? 'v' : 't') . bin2hex(random_bytes(5))] = $t;
                foreach ($about as $key => $what) {
                    $notes[] = array($key, aum_from_utf8(array('name' => $t['name'], 'list' => implode(', ', array_unique($what)))));
                }
            }
            if (count($list) > $before) {
                $this->saveTemplates($list, $kind, $dir, true);
                $added += count($list) - $before;
            }
        }
        return $added;
    }

    /** all the templates, to keep them or to take them to another site: with the names behind the numbers of this one */
    public function exportTemplates()
    {
        $names = array('site' => md5(MODX_SITE_URL), 'groups' => array(), 'roles' => array(), 'tvs' => array());
        foreach ($this->groups() as $g) {
            $names['groups'][(int)$g['id']] = $g['name'];
        }
        foreach ($this->roles() as $id => $role) {
            $names['roles'][$id] = $role['name'];
        }
        foreach ($this->tvs() as $id => $tv) {
            $names['tvs'][$id] = $tv['name'];
        }
        return 'advancedusermanager_views=' . base64_encode(json_encode($this->templates('views'))) . "\n"
            . 'advancedusermanager_exports=' . base64_encode(json_encode($this->templates('exports'))) . "\n"
            . 'advancedusermanager_names=' . base64_encode(json_encode(aum_to_utf8($names))) . "\n";
    }

    /** @return array|null null: the text does not say which site it comes from */
    private static function readNames($text)
    {
        if (!preg_match('#advancedusermanager_names=([A-Za-z0-9+/]{8,}={0,2})#', (string)$text, $m)) {
            return null;
        }
        $in = json_decode((string)base64_decode($m[1]), true);
        $out = array('site' => isset($in['site']) && is_string($in['site']) ? $in['site'] : '');
        foreach (array('groups', 'roles', 'tvs') as $key) {
            $out[$key] = isset($in[$key]) && is_array($in[$key]) ? array_filter($in[$key], 'is_string') : array();
        }
        return $out;
    }

    /**
     * A template of another site: groups, roles and user TVs have other numbers
     * here, so they are matched by name. What this site does not have is never
     * applied to something else: a column is left out, a filter gives an error
     * until it is chosen again.
     */
    private function adaptTemplate(array $t, $kind, array $from, array &$about)
    {
        $lower = function ($s) {
            return function_exists('mb_strtolower') ? mb_strtolower(trim($s), 'UTF-8') : strtolower(trim($s));
        };
        $here = array('groups' => array(), 'roles' => array(), 'tvs' => array(), 'extended' => array());
        foreach (aum_to_utf8($this->groups()) as $g) {
            $here['groups'][$lower($g['name'])] = (string)$g['id'];
        }
        foreach (aum_to_utf8($this->roles()) as $id => $role) {
            $here['roles'][$lower($role['name'])] = (string)$id;
        }
        foreach ($this->tvs() as $id => $tv) {
            $here['tvs'][$lower($tv['name'])] = 'tv_' . $id;
        }
        foreach ($this->extended as $cols) {
            foreach ($cols as $col) {
                $here['extended'][$lower($col)] = 'e_' . $col;
            }
        }
        $missing = array();
        // the same field has the same name in the user TVs of 3.x and in the WebLoginPE table of 1.4
        $field = function ($key) use ($from, $here, $lower, &$missing) {
            if (preg_match('/^(e|tv)_(.+)$/D', $key, $m)) {
                $name = $m[1] === 'e' ? $m[2] : (isset($from['tvs'][$m[2]]) ? $from['tvs'][$m[2]] : $key);
                // from 1.4 to 3.x the user TVs come first: an upgraded site can still have the old, no longer updated table
                foreach ($m[1] === 'e' && (!$this->evo3 || count($from['tvs'])) ? array('extended', 'tvs') : array('tvs', 'extended') as $where) {
                    if (isset($here[$where][$lower($name)])) {
                        return $here[$where][$lower($name)];
                    }
                }
                $missing[] = $name;
                return null;
            }
            if (!$this->isField($key)) {
                $missing[] = $key;
                return null;
            }
            return $key;
        };
        $number = function ($id, $what) use ($from, $here, $lower, &$missing) {
            $name = isset($from[$what][$id]) ? $from[$what][$id] : '#' . $id;
            if (isset($here[$what][$lower($name)])) {
                return $here[$what][$lower($name)];
            }
            $missing[] = $name;
            return null;
        };
        $conditions = function (array $list) use ($field, $here, $lower, &$missing, &$about) {
            foreach ($list as $i => $c) {
                $key = $field($c[0]);
                $list[$i][0] = $key === null ? 'missing_' . $c[0] : $key; // unknown on purpose: it must not be skipped
                if ($c[0] === 'id') {
                    $about['upload_ids'][] = $c[2];
                }
                if (($c[0] === 'groups' || $c[0] === 'role') && in_array($c[1], array('equals', 'not_equals', 'in'), true)) {
                    foreach ($c[1] === 'in' ? preg_split('/\s*[,;]\s*/', $c[2], -1, PREG_SPLIT_NO_EMPTY) : array($c[2]) as $name) {
                        if (!isset($here[$c[0] === 'role' ? 'roles' : 'groups'][$lower($name)])) {
                            $missing[] = $name;
                        }
                    }
                }
            }
            return $list;
        };
        if ($kind === 'views') {
            $t['columns'] = array_values(array_unique(array_filter(array_map($field, $t['columns']))));
            if (is_array($t['filters'])) {
                foreach (array('group' => 'groups', 'role' => 'roles') as $key => $what) {
                    if (preg_match('/^[1-9]\d*$/D', $t['filters'][$key])) {
                        $id = $number($t['filters'][$key], $what);
                        $t['filters'][$key] = $id === null ? 'missing' : $id;
                    }
                }
                if ($t['filters']['id1'] !== '' || $t['filters']['id2'] !== '') {
                    $about['upload_ids'][] = $t['filters']['id1'] . ' / ' . $t['filters']['id2'];
                }
                $list = $t['filters']['conds'] === '' ? null : json_decode($t['filters']['conds'], true);
                if (is_array($list) && count($list) === count(array_filter($list, function ($c) {
                    return is_array($c) && array_keys($c) === array(0, 1, 2) && count(array_filter($c, 'is_string')) === 3;
                }))) {
                    $t['filters']['conds'] = json_encode($conditions($list));
                }
            }
        } else {
            $fields = array();
            foreach ($t['fields'] as $f) {
                $key = $field($f[0]);
                if ($key !== null) {
                    $fields[] = array($key, $f[1]);
                }
            }
            $t['fields'] = $fields;
            $t['conditions'] = $conditions($t['conditions']);
            if ($t['who'] === 'group') {
                $t['group'] = (int)$number($t['group'], 'groups'); // 0: to be chosen again
            }
        }
        $sort = $field($t['sort']);
        $t['sort'] = $sort === null ? 'id' : $sort;
        if (count($missing)) {
            $about = array('upload_missing' => $missing) + $about;
        }
        return $t;
    }

    /** the templates written in a text, all the versions; what does not look like a template is left out */
    public static function readTemplates($text, $kind)
    {
        $out = array();
        $text = str_replace('\\/', '/', (string)$text);
        preg_match_all('#advancedusermanager_' . $kind . '(?:\W{1,12}|\W{1,8}setting_value\W{1,8})([A-Za-z0-9+/]{8,}={0,2})#', $text, $found);
        foreach (array_unique($found[1]) as $raw) {
            $list = json_decode((string)base64_decode($raw), true);
            foreach (is_array($list) ? $list : array() as $t) {
                $t = is_array($t) ? self::cleanTemplate($t, $kind) : null;
                if ($t !== null) {
                    $out[] = $t;
                }
            }
        }
        return $out;
    }

    private static function cleanTemplate(array $t, $kind)
    {
        $text = function ($key, $default = '') use ($t) {
            return isset($t[$key]) && is_string($t[$key]) ? $t[$key] : $default;
        };
        $lists = function ($key, $n) use ($t) {
            return array_values(array_filter(isset($t[$key]) && is_array($t[$key]) ? $t[$key] : array(), function ($v) use ($n) {
                return is_array($v) && array_keys($v) === range(0, $n - 1) && count(array_filter($v, 'is_string')) === $n;
            }));
        };
        $out = array('name' => trim($text('name')));
        if ($out['name'] === '') {
            return null;
        }
        if ($kind === 'views') {
            $out['columns'] = array_values(array_filter(isset($t['columns']) && is_array($t['columns']) ? $t['columns'] : array(), 'is_string'));
            $out['filters'] = isset($t['filters']) && is_array($t['filters']) ? self::cleanFilters($t['filters']) : null;
            $out += array('sort' => $text('sort', 'id'), 'desc' => !empty($t['desc']));
            return count($out['columns']) ? $out : null;
        }
        $out['fields'] = $lists('fields', 2);
        $out['conditions'] = $lists('conditions', 3);
        $out['match'] = $text('match') === 'any' ? 'any' : '';
        $out['who'] = in_array($text('who'), array('list', 'all', 'group'), true) ? $text('who') : 'all';
        $out['group'] = isset($t['group']) && is_scalar($t['group']) ? (int)$t['group'] : 0;
        $out['format'] = in_array($text('format'), array('comma', 'semicolon', 'pdf', 'print'), true) ? $text('format') : 'comma';
        $out += array('newsletter' => !empty($t['newsletter']), 'sort' => $text('sort', 'id'), 'desc' => !empty($t['desc']), 'file' => $text('file', $out['name']));
        return count($out['fields']) ? $out : null;
    }

    // ------------------------------------------------------------------ columns of the list

    /** keys of the columns chosen by the current manager, or the standard ones */
    public function listColumns()
    {
        if ($this->listColumns !== null) {
            return $this->listColumns;
        }
        $all = $this->setting('advancedusermanager_columns');
        $me = (int)$this->modx->getLoginUserID('mgr');
        $cols = isset($all[$me]) && is_array($all[$me]) ? array_values(array_filter($all[$me], array($this, 'isSort'))) : array();
        return $this->listColumns = count($cols) ? $cols : $this->defaultColumns();
    }

    /** the choice of the current manager; none, or the standard ones: nothing to remember */
    public function saveListColumns(array $keys)
    {
        $this->listColumns = null;
        $known = array();
        foreach ($this->fields() as $list) {
            $known = array_merge($known, array_map('strval', array_keys($list)));
        }
        $cols = array_values(array_unique(array_intersect($keys, $known))); // in the order chosen
        if (!in_array('username', $cols, true)) {
            array_unshift($cols, 'username'); // the link to the user is always there
        }
        $all = $this->setting('advancedusermanager_columns');
        $me = (int)$this->modx->getLoginUserID('mgr');
        unset($all[$me]);
        if (count($keys) && $cols !== $this->defaultColumns()) {
            $all[$me] = $cols;
        }
        while (!$this->saveSetting('advancedusermanager_columns', $all)) {
            unset($all[key($all)]); // hundreds of managers: the oldest choice goes
        }
    }

    // ------------------------------------------------------------------ settings of the module

    /** every row of a setting: databases upgraded from old versions can lack the unique key, and have more than one */
    private function rawSettings($name)
    {
        $out = array();
        foreach ($this->rows('SELECT setting_value FROM ' . $this->table('system_settings') . " WHERE setting_name = '" . $name . "'") as $r) {
            $out[] = (string)reset($r);
        }
        return $out;
    }

    private function setting($name)
    {
        // more rows: all together, the last one wins. Taking one of them would lose the others at the next save.
        $all = array();
        unset($this->unreadable[$name]);
        foreach ($this->rawSettings($name) as $raw) {
            $list = json_decode((string)base64_decode($raw), true);
            if (is_array($list)) {
                $all = array_replace($all, $list);
            } elseif ($raw !== '') {
                $this->unreadable[$name] = true;
            }
        }
        return $all;
    }

    /** @return bool false: too long */
    private function saveSetting($name, array $list)
    {
        // base64: the settings end up in the PHP cache of the site and in the placeholders of the parser
        $json = json_encode($list);
        $raw = base64_encode((string)$json);
        if ($json === false || strlen($raw) > 60000) {
            return false;
        }
        // not REPLACE: without the unique key it would add a row. All the rows get the same value, that has them all.
        $table = $this->table('system_settings');
        $where = " WHERE setting_name = '" . $name . "'";
        if ((int)$this->value('SELECT COUNT(*) FROM ' . $table . $where)) {
            $this->query('UPDATE ' . $table . " SET setting_value = '" . $raw . "'" . $where);
        } else {
            $this->query('INSERT INTO ' . $table . " (setting_name, setting_value) VALUES ('" . $name . "', '" . $raw . "')");
        }
        return true;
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

    /**
     * SQL of a value as the person sees it: without the spaces, tabs, line breaks and invisible characters
     * around it. Pasted data often has them, and they would sort before every letter.
     *
     * @param bool $entities also read the letters that WebLoginPE writes as entities (&Egrave;)
     */
    private function visible($col, $entities = false)
    {
        $sql = "CONVERT($col USING utf8mb4)";
        if ($entities) {
            static $letters = null;
            if ($letters === null) {
                $letters = array();
                foreach (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES, 'UTF-8') as $char => $entity) {
                    if ($char === '"' || $char === "'" || $char >= "\xC3\x80" && $char <= "\xC5\xBF") {
                        $letters[$entity] = bin2hex($char);
                    }
                }
            }
            foreach ($letters as $entity => $hex) {
                $sql = "REPLACE($sql, '$entity', _utf8mb4 X'$hex')";
            }
        }
        foreach (array("'&nbsp;'", "_utf8mb4 X'C2A0'", "_utf8mb4 X'09'", "_utf8mb4 X'0A'", "_utf8mb4 X'0D'") as $space) {
            $sql = "REPLACE($sql, $space, ' ')";
        }
        foreach (array('00', 'E2808B', 'E2808E', 'E2808F', 'EFBBBF') as $hex) {
            $sql = "REPLACE($sql, _utf8mb4 X'$hex', '')";
        }
        return "TRIM($sql)";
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
