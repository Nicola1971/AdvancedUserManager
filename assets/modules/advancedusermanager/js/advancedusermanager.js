/* AdvancedUserManager 1.1.0 */

// theme mode changed in the manager while the module is open
(function () {
    var modes = ['', 'lightness', 'light', 'dark', 'darkness'];
    function apply() {
        var mode = '';
        ['EVO_themeMode', 'MODX_themeMode'].some(function (key) {
            var v = null;
            try { v = window.localStorage.getItem(key); } catch (e) { /* storage disabled */ }
            if (v === null) {
                v = (document.cookie.match(new RegExp('(?:^|; )' + key + '=(\\d+)')) || [])[1];
            }
            mode = modes[parseInt(v, 10)] || '';
            return mode;
        });
        if (mode) {
            [document.documentElement, document.body].forEach(function (el) {
                modes.slice(1).forEach(function (m) { el.classList.toggle(m, m === mode); });
            });
        }
    }
    window.addEventListener('storage', apply);
    window.addEventListener('focus', apply);
    document.addEventListener('mouseover', apply, {passive: true});
})();

(function () {
    var $ = function (id) { return document.getElementById(id); };
    var all = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

    // fields that depend on a select: data-show="selectId:value,value"
    function refresh() {
        all('[data-show]').forEach(function (el) {
            var p = el.getAttribute('data-show').split(':');
            var on = p[1].split(',').indexOf($(p[0]).value) > -1;
            el.hidden = !on;
            if (el.type === 'date') {
                el.required = on;
            }
        });
    }
    all('.aum-filters select').forEach(function (s) { s.addEventListener('change', refresh); });
    refresh();

    if ($('aumFilters')) {
        window.aumConditions(function () { /* the list waits for the button */ });
    }

    // group, role and status update the list at once, with what is written in the other fields
    function remember(value) {
        try {
            var v = window.sessionStorage.getItem('aumAuto');
            window.sessionStorage.removeItem('aumAuto');
            if (value) {
                window.sessionStorage.setItem('aumAuto', value);
            }
            return v;
        } catch (e) { /* storage disabled */ }
        return null;
    }
    all('[data-auto]').forEach(function (s) {
        s.addEventListener('change', function () {
            // a date still to fill in: the browser shows which one, and nothing is lost
            if (s.form.reportValidity()) {
                remember(s.id + ':' + Math.round(window.pageYOffset));
                s.form.submit();
            }
        });
    });
    // a dialog about the list: a search written but not started yet is applied first, or it would be lost
    var searched = '';
    function written() {
        return new URLSearchParams(new FormData($('aumFilters'))).toString();
    }
    function whenSearched(button, open) {
        button.addEventListener('click', function () {
            if (written() === searched) {
                open();
            } else if ($('aumFilters').reportValidity()) {
                remember(button.id + ':' + Math.round(window.pageYOffset));
                $('aumFilters').submit();
            }
        });
    }
    // after the update, back to the same select or dialog and the same point of the page
    function comeBack() {
        var back = (remember() || '').split(':');
        var from = back[0] && $(back[0]);
        if (from) {
            from.focus({preventScroll: true});
            window.scrollTo(0, +back[1]);
            if (from.tagName === 'BUTTON' && !document.querySelector('.aum-msg-alert')) {
                from.click();
            }
        }
    }

    all('.aum-quick a').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            $('aumLogin1').value = a.getAttribute('data-date');
        });
    });
    all('form[data-ask]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            if (!window.confirm(form.getAttribute('data-ask'))) {
                e.preventDefault();
            }
        });
    });

    // checkboxes of a table: "all" and shift + click for a range
    function checks(boxes, master, changed) {
        var last = null;
        function update() {
            var n = boxes.filter(function (b) { return b.checked; }).length;
            boxes.forEach(function (b) { b.closest('tr').classList.toggle('aum-sel', b.checked); });
            master.checked = n > 0 && n === boxes.length;
            master.indeterminate = n > 0 && n < boxes.length;
            changed(n);
        }
        boxes.forEach(function (box, i) {
            box.addEventListener('click', function (e) {
                if (e.shiftKey && last !== null) {
                    for (var j = Math.min(i, last); j <= Math.max(i, last); j++) {
                        boxes[j].checked = box.checked;
                    }
                }
                last = i;
                update();
            });
        });
        master.addEventListener('click', function () {
            boxes.forEach(function (b) { b.checked = master.checked; });
            update();
        });
        update(); // the browser may restore the checks after a reload
        return update;
    }

    if ($('aumDomainForm')) {
        var domains = all('.aum-check-domain');
        checks(domains, $('aumDomainAll'), function (n) {
            $('aumShow').disabled = !n;
            $('aumShowCount').textContent = domains.reduce(function (t, b) { return t + (b.checked ? +b.getAttribute('data-n') : 0); }, 0);
        });
    }

    // columns of the list; also with an empty list
    if ($('aumColumns')) {
        var showColumns = function (open) {
            $('aumColumnsModal').hidden = !open;
            (open ? $('aumColumnsCancel') : $('aumColumns')).focus();
        };
        // the chosen ones, in the order of the list
        var order = $('aumOrder');
        var place = window.aumOrder(order, JSON.parse(order.getAttribute('data-words')), function () {});
        var fieldChecks = all('#aumColumnsModal .aum-columns input');
        var addColumn = function (c) {
            var row = document.createElement('li');
            var input = document.createElement('input');
            row.setAttribute('data-key', c.value);
            input.type = 'hidden';
            input.name = 'show[]';
            input.value = c.value;
            row.appendChild(input);
            row.appendChild(document.createElement('span')).textContent = c.parentNode.textContent.trim();
            // the user name can only be moved
            place(row, c.disabled ? null : function () {
                c.checked = false;
                order.removeChild(row);
            });
        };
        JSON.parse(order.getAttribute('data-columns')).forEach(function (key) {
            fieldChecks.filter(function (c) { return c.value === key; }).forEach(addColumn);
        });
        fieldChecks.forEach(function (c) {
            c.addEventListener('change', function () {
                if (c.checked) {
                    addColumn(c);
                    order.lastElementChild.scrollIntoView({block: 'nearest'});
                } else {
                    order.removeChild(all('li', order).filter(function (r) { return r.getAttribute('data-key') === c.value; })[0]);
                }
            });
        });
        whenSearched($('aumColumns'), function () { showColumns(true); });
        $('aumColumnsCancel').addEventListener('click', function () { showColumns(false); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !$('aumColumnsModal').hidden) {
                showColumns(false);
            }
        });
    }

    // templates of the list
    if ($('aumSaveView')) {
        var saveForm = $('aumSaveForm');
        var viewName = $('aumViewName');
        var showView = function (open) {
            $('aumViewModal').hidden = !open;
            (open ? viewName : $('aumSaveView')).focus();
        };
        var showSearch = function () {
            saveForm.querySelector('[data-search]').classList.toggle('aum-left-out', !$('aumViewSearch').checked);
        };
        whenSearched($('aumSaveView'), function () { showView(true); });
        $('aumViewCancel').addEventListener('click', function () { showView(false); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !$('aumViewModal').hidden) {
                showView(false);
            }
        });
        $('aumViewSearch').addEventListener('change', showSearch);
        showSearch();
        saveForm.addEventListener('submit', function (e) {
            var name = viewName.value.trim();
            // the name of another template: ask before replacing it
            if (name !== viewName.getAttribute('data-name') && JSON.parse(viewName.getAttribute('data-names')).indexOf(name) > -1
                && !window.confirm(viewName.getAttribute('data-ask'))) {
                e.preventDefault();
            }
        });
        if ($('aumViewDelete')) {
            $('aumViewDelete').addEventListener('click', function () {
                if (window.confirm(this.getAttribute('data-ask'))) {
                    saveForm.elements.aum_op.value = 'view_delete';
                    saveForm.submit();
                }
            });
        }
    }
    if ($('aumFilters')) {
        searched = written();
        comeBack();
    }

    var list = $('aumList');
    if (!list || !$('aumCheckAll')) {
        return;
    }
    var total = +list.getAttribute('data-changeable'); // the managers of Evo 3.x can be in the list, not in the selection
    var users = all('.aum-check-user');
    var everyone = false; // all the users found, not only this page
    var selected = 0;

    checks(users, $('aumCheckAll'), function (n) {
        everyone = false;
        selected = n;
        show();
    });
    function show() {
        var n = everyone ? total : selected;
        all('.aum-count').forEach(function (el) { el.textContent = n; });
        all('.aum-need').forEach(function (b) { b.disabled = !n; });
        $('aumAll').hidden = !(everyone || (selected > 0 && selected === users.length && total > users.length));
        $('aumAllPage').hidden = everyone;
        $('aumAllDone').hidden = !everyone;
    }
    $('aumAllOn').addEventListener('click', function (e) { e.preventDefault(); everyone = true; show(); });
    $('aumAllOff').addEventListener('click', function (e) { e.preventDefault(); everyone = false; show(); });
    all('.aum-more').forEach(function (b) {
        b.addEventListener('click', function () {
            var row = b.closest('tr').nextElementSibling;
            row.hidden = !row.hidden;
            b.setAttribute('aria-expanded', String(!row.hidden));
        });
    });

    function chosen() {
        return everyone ? [] : users.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
    }

    // ---------------------------------------------------------------- export
    var form = $('aumExportForm');
    function closeExport() {
        $('aumExportModal').hidden = true;
        $('aumExport').focus();
    }
    function defaults() {
        var key = $('aumFormat').value === 'pdf' ? 'data-pdf' : 'data-csv';
        all('#aumExportForm .aum-columns input').forEach(function (c) { c.checked = c.getAttribute(key) === '1'; });
        check();
    }
    function check() {
        $('aumExportGo').disabled = !all('#aumExportForm .aum-columns input').some(function (c) { return c.checked; });
    }
    var kind = '';
    $('aumFormat').addEventListener('change', function () {
        // the columns change only between CSV and PDF, not between the two kinds of CSV
        var k = this.value === 'pdf' ? 'pdf' : 'csv';
        if (k !== kind) {
            kind = k;
            defaults();
        }
    });
    kind = $('aumFormat').value === 'pdf' ? 'pdf' : 'csv';
    defaults();
    all('#aumExportForm .aum-columns input').forEach(function (c) { c.addEventListener('change', check); });
    $('aumExport').addEventListener('click', function () {
        var some = selected > 0 && !everyone;
        $('aumExportSelected').hidden = !some;
        form.elements.all[some ? 1 : 0].checked = true;
        $('aumExportModal').hidden = false;
        $('aumFormat').focus();
    });
    $('aumExportCancel').addEventListener('click', closeExport);
    form.addEventListener('submit', function () {
        form.elements.ids.value = chosen().join(',');
        form.elements.filters.value = list.getAttribute('data-filters');
        closeExport();
    });

    // ---------------------------------------------------------------- deletion and groups
    var running = false;
    var opener = null;
    var mode = '';

    function post(op, data) {
        var body = new URLSearchParams(data);
        body.set('aum_op', op);
        body.set('aum_token', list.getAttribute('data-token'));
        return fetch(list.getAttribute('data-url'), {method: 'POST', body: body, credentials: 'same-origin'}).then(function (r) {
            return r.json();
        }).catch(function () {
            throw new Error(list.getAttribute('data-error'));
        }).then(function (json) {
            if (json.error) {
                throw new Error(json.error);
            }
            return json;
        });
    }
    function step(done, count) {
        $('aumBar').max = count || 1;
        $('aumBar').value = done;
        $('aumStep').textContent = list.getAttribute('data-progress').replace('{done}', done).replace('{total}', count);
    }
    function errors(messages) {
        $('aumErrors').hidden = false;
        messages.forEach(function (m) {
            var div = document.createElement('div');
            div.textContent = m;
            $('aumErrors').appendChild(div);
        });
    }
    function modal(open) {
        $('aumModal').hidden = !open;
        (open ? $('aumCancel') : opener).focus();
    }
    function ask(button, newMode, title) {
        if (!button) {
            return; // no permission
        }
        button.addEventListener('click', function () {
            opener = button;
            mode = newMode;
            $('aumTitle').textContent = list.getAttribute(title).replace('{n}', everyone ? total : selected);
            $('aumAskDelete').hidden = $('aumGoDelete').hidden = mode !== 'delete';
            $('aumAskGroup').hidden = $('aumGoGroup').hidden = mode !== 'group';
            modal(true);
        });
    }
    ask($('aumDelete'), 'delete', 'data-confirm');
    ask($('aumGroups'), 'group', 'data-groups');
    $('aumCancel').addEventListener('click', function () { modal(false); });
    $('aumClose').addEventListener('click', function () { window.location.reload(); });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        if (!$('aumExportModal').hidden) {
            closeExport();
        } else if (!$('aumModal').hidden && !$('aumCancel').hidden) {
            modal(false);
        }
    });
    window.addEventListener('beforeunload', function (e) {
        if (running) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
    function go() {
        var ids = chosen();
        var changed = 0, done = 0, failed = false, backup = '';
        var data = mode === 'group' ? {action: document.querySelector('[name=aumAction]:checked').value, group: $('aumTarget').value} : {};
        running = true;
        all('.aum-ask, .aum-go').concat($('aumCancel')).forEach(function (el) { el.hidden = true; });
        $('aumRun').hidden = false;
        step(0, everyone ? total : ids.length);

        post('prepare', {
            all: everyone ? '1' : '', ids: ids.join(','), filters: list.getAttribute('data-filters'),
            expected: everyone ? total : ids.length, backup: mode === 'delete' && $('aumBackup').checked ? '1' : ''
        }).then(function (r) {
            backup = r.backup;
            function next() {
                step(done, r.ids.length);
                if (done >= r.ids.length) {
                    return;
                }
                var batch = r.ids.slice(done, done + 100);
                data.ids = batch.join(',');
                return post(mode, data).then(function (b) {
                    changed += b.changed;
                    done += batch.length;
                    if (b.errors.length) {
                        failed = true;
                        errors(b.errors);
                    }
                    return next();
                });
            }
            return next();
        }).catch(function (e) {
            failed = true;
            errors([e.message]);
        }).then(function () {
            return post('finish', {kind: mode, changed: changed, backup: backup}).catch(function () { /* the work is already done */ });
        }).then(function () {
            running = false;
            if (failed) {
                $('aumRun').hidden = true;
                $('aumClose').hidden = false;
                $('aumClose').focus();
            } else {
                window.location.reload();
            }
        });
    }
    all('.aum-go').forEach(function (b) { b.addEventListener('click', go); });
})();
