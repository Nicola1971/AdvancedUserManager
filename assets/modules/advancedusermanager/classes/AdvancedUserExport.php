<?php
/**
 * AdvancedUserManager - exports: CSV and PDF
 *
 * @author  Nicola Lambathakis http://www.tattoocms.it/
 * @license GPL
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}

class AdvancedUserExport
{
    const CHUNK = 500;

    private $manager;
    private $lang;
    private $format;
    private $newsletter;
    /** fields to read besides the ones of the list */
    private $extra = array();
    /** key => title */
    private $cols = array();
    /** addresses already written, for the newsletter option */
    private $emails = array();

    /** columns: key => key of the language file */
    public static function columns()
    {
        return array('id' => 'col_id', 'email' => 'col_email', 'fullname' => 'col_fullname', 'username' => 'col_username', 'groups' => 'group',
            'status' => 'status', 'created' => 'col_created', 'last' => 'col_last', 'logins' => 'col_logins');
    }

    /** columns checked at first */
    public static function defaults($format)
    {
        return $format === 'pdf'
            ? array('fullname', 'username', 'email', 'groups', 'status', 'last')
            : array('email', 'fullname', 'username', 'groups', 'status', 'created', 'last');
    }

    /** existing fields of the form of the export tab: list of array(key, title) */
    public static function chosenFields(AdvancedUserManager $manager, array $lang, array $input)
    {
        $names = array();
        foreach ($manager->fields() as $origin => $list) {
            foreach ($list as $key => $title) {
                $names[$key] = $origin === 'standard' ? $lang[$title] : $title;
            }
        }
        $out = array();
        foreach (isset($input['fields']) && is_array($input['fields']) ? array_values($input['fields']) : array() as $i => $key) {
            if (is_string($key) && isset($names[$key]) && !isset($out[$key])) {
                $title = isset($input['titles'][$i]) && is_string($input['titles'][$i]) ? trim(preg_replace('/\s+/', ' ', $input['titles'][$i])) : '';
                $out[$key] = array($key, $title !== '' ? $title : $names[$key]);
            }
        }
        return array_values($out);
    }

    /** conditions of the form: list of array(key, operator, text) */
    public static function chosenConditions(array $input)
    {
        $out = array();
        foreach (isset($input['ckey']) && is_array($input['ckey']) ? array_values($input['ckey']) : array() as $i => $key) {
            $op = isset($input['cop'][$i]) ? $input['cop'][$i] : '';
            $text = isset($input['ctext'][$i]) ? $input['ctext'][$i] : '';
            if (!is_string($key) || !is_string($op) || !is_string($text) || count($out) >= 20) {
                throw new InvalidArgumentException('error_condition');
            }
            $out[] = array($key, $op, $op === 'contains' || $op === 'equals' ? trim($text) : '');
        }
        return $out;
    }

    /** the first rows, and the number of all of them */
    public function preview(array $parts, $max)
    {
        $count = 0;
        foreach ($parts as $i => $part) {
            $count += count($part[1]);
            if (!$this->newsletter) {
                $parts[$i][1] = array_slice($part[1], 0, $max); // enough for the first rows
            }
        }
        $rows = array();
        $total = $this->each($parts, function (array $row) use (&$rows, $max) {
            if (count($rows) < $max) {
                $rows[] = array_map('strval', $row);
            }
        });
        return array('head' => array_values($this->cols), 'rows' => $rows, 'total' => $this->newsletter ? $total : $count);
    }

    /** @throws InvalidArgumentException the message is a key of the language file */
    public function __construct(AdvancedUserManager $manager, array $lang, array $input)
    {
        $this->manager = $manager;
        $this->lang = $lang;
        $this->format = isset($input['format']) && in_array($input['format'], array('comma', 'semicolon', 'pdf'), true) ? $input['format'] : 'comma';
        $this->newsletter = !empty($input['newsletter']);
        if (isset($input['fields'])) {
            // export tab: the fields in the chosen order, with their own titles
            foreach (self::chosenFields($manager, $lang, $input) as $f) {
                $this->cols[$f[0]] = $f[1];
            }
            $this->extra = preg_grep('/^(a|e|tv)_/', array_keys($this->cols));
        }
        $chosen = isset($input['cols']) && is_array($input['cols']) ? $input['cols'] : array();
        foreach (self::columns() as $key => $title) {
            if (in_array($key, $chosen, true)) {
                $this->cols[$key] = $lang[$title];
            }
        }
        foreach ($manager->extraColumns() as $key => $title) {
            if (in_array('x_' . $key, $chosen, true)) {
                $this->cols['x_' . $key] = $title;
            }
        }
        if (!count($this->cols)) {
            throw new InvalidArgumentException('error_columns');
        }
        if ($this->format === 'pdf' && isset($this->cols['fullname']) && !isset($input['fields'])) {
            // a list to read starts with the name
            $this->cols = array('fullname' => $this->cols['fullname']) + $this->cols;
        }
    }

    /**
     * Sends the file, and ends the request.
     *
     * @param array $parts list of array(object of the users, ids)
     * @param array|null $filters null: the users were chosen one by one
     */
    public function send(array $parts, $filters, $siteName)
    {
        aum_end_buffers();
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        if ($this->format === 'pdf') {
            $this->sendPdf($parts, $filters, $siteName);
        } else {
            $this->sendCsv($parts);
        }
        exit;
    }

    private function sendCsv(array $parts)
    {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="users_' . date('Y-m-d_His') . '.csv"');
        $out = fopen('php://output', 'wb');
        $separator = $this->format === 'semicolon' ? ';' : ',';
        if ($this->format === 'semicolon') {
            fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8 only with it
        }
        $this->line($out, array_map(array($this, 'plain'), array_values($this->cols)), $separator);
        $this->each($parts, function (array $row) use ($out, $separator) {
            $this->line($out, array_map(array($this, 'plain'), $row), $separator);
        });
        fclose($out);
    }

    private function line($out, array $row, $separator)
    {
        $row = array_map(function ($v) {
            return '"' . str_replace('"', '""', $v) . '"';
        }, $row);
        fwrite($out, $this->utf8(implode($separator, $row)) . "\r\n");
    }

    /** The users write these values: a formula must stay text in a spreadsheet. */
    private function plain($value)
    {
        $value = trim((string)$value);
        if ($value !== '' && strpos("=+-@\t\r", $value[0]) !== false && !preg_match('/^[+-]?[\d\s().\/-]+$/D', $value)) {
            $value = "'" . $value;
        }
        return $value;
    }

    private function utf8($text)
    {
        return strtoupper(aum_charset()) !== 'UTF-8' && function_exists('mb_convert_encoding') ? mb_convert_encoding($text, 'UTF-8', aum_charset()) : $text;
    }

    private function sendPdf(array $parts, $filters, $siteName)
    {
        $count = 0;
        if ($this->newsletter) {
            $count = $this->each($parts, function () {
            });
            $this->emails = array();
        } else {
            foreach ($parts as $part) {
                $count += count($part[1]);
            }
        }
        $lines = array($this->lang['tab_users'] . ': ' . $count);
        foreach ($filters === null ? array() : $this->describe($filters) as $line) {
            $lines[] = $line;
        }
        $utf8 = array($this, 'utf8');
        $pdf = new AdvancedUserPdf($this->utf8($siteName), array_map($utf8, $lines), array_map($utf8, array_values($this->cols)));
        $this->each($parts, function (array $row) use ($pdf, $utf8) {
            $pdf->row(array_map($utf8, $row));
        });
        $file = $pdf->finish();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="users_' . date('Y-m-d_His') . '.pdf"');
        header('Content-Length: ' . strlen($file));
        echo $file;
    }

    /** the active filters, in words */
    public function describe(array $f)
    {
        $L = $this->lang;
        $out = array();
        if ($f['reg'] !== '') {
            $dates = array('before' => $f['reg1'], 'after' => $f['reg1'], 'between' => $f['reg1'] . ' / ' . $f['reg2']);
            $out[] = $L['reg'] . ': ' . $L['reg_' . $f['reg']] . (isset($dates[$f['reg']]) ? ' ' . $dates[$f['reg']] : '');
        }
        if ($f['login'] !== '') {
            $out[] = $L['login'] . ': ' . $L['login_' . $f['login']] . ($f['login'] === 'notsince' ? ' ' . $f['login1'] : '');
        }
        if ($f['domains'] !== '') {
            $out[] = $L['domains'] . ': ' . $f['domains'];
        }
        if ($f['group'] !== '') {
            $name = $L['group_none'];
            foreach ($this->manager->groups() as $g) {
                $name = (string)$g['id'] === $f['group'] ? $g['name'] : $name;
            }
            $out[] = $L['group'] . ': ' . $name;
        }
        if ($f['status'] !== '') {
            $out[] = $L['status'] . ': ' . $L['status_' . $f['status']];
        }
        if ($f['role'] !== '') {
            $roles = $this->manager->roles();
            $out[] = $L['role'] . ': ' . ($f['role'] === 'all' ? $L['role_all'] : ($f['role'] === '0' ? $L['role_none'] : (isset($roles[$f['role']]) ? $roles[$f['role']]['name'] : $f['role'])));
        }
        if ($f['id1'] !== '' || $f['id2'] !== '') {
            $out[] = $L['id_range'] . ': ' . $f['id1'] . ' / ' . $f['id2'];
        }
        if ($f['q'] !== '') {
            $out[] = $L['search'] . ': ' . $f['q'];
        }
        return $out;
    }

    /** calls $write with the row of every user; returns the number of rows */
    private function each(array $parts, $write)
    {
        $n = 0;
        foreach ($parts as $part) {
            list($manager, $ids) = $part;
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $extra = count($this->extra) ? $manager->fieldValues($chunk, $this->extra) : array();
                foreach ($manager->users($chunk) as $u) {
                    $u['extra'] = isset($extra[$u['id']]) ? $extra[$u['id']] : array();
                    if ($this->newsletter) {
                        $email = strtolower(trim($u['email']));
                        if ($u['blocked'] || !filter_var($email, FILTER_VALIDATE_EMAIL) || isset($this->emails[$email])) {
                            continue;
                        }
                        $this->emails[$email] = true;
                    }
                    $row = array();
                    foreach ($this->cols as $key => $title) {
                        // WebLoginPE saves accents and quotes as entities
                        $row[] = html_entity_decode($this->cell($u, $key), ENT_QUOTES, aum_charset());
                    }
                    $write($row);
                    $n++;
                }
            }
        }
        return $n;
    }

    private function cell(array $u, $key)
    {
        switch ($key) {
            case 'groups':
                return implode(', ', $u['groups']);
            case 'status':
                return $this->lang[$u['blocked'] ? 'status_blocked' : 'active'];
            case 'created':
            case 'last':
                return aum_date($u[$key]);
        }
        if (preg_match('/^(a|e|tv)_/', $key)) {
            $value = isset($u['extra'][$key]) ? $u['extra'][$key] : '';
            if ($key === 'a_dob') {
                return $value !== '' && is_numeric($value) && (int)$value !== 0 ? date('Y-m-d', (int)$value) : '';
            }
            if ($key === 'a_gender') {
                return isset($this->lang['gender_' . $value]) ? $this->lang['gender_' . $value] : '';
            }
            return $value;
        }
        if (strpos($key, 'x_') === 0) {
            $key = substr($key, 2);
            return isset($u['details'][$key]) ? $u['details'][$key] : '';
        }
        return (string)$u[$key];
    }
}
