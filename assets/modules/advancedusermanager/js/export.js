/* AdvancedUserManager 1.0.0 - export tab */
(function () {
    var form = document.getElementById('aumCustom');
    if (!form) {
        return;
    }
    var $ = function (id) { return document.getElementById(id); };
    var fields = JSON.parse(form.getAttribute('data-fields')); // key, title, origin
    var state = JSON.parse(form.getAttribute('data-state'));
    var words = JSON.parse(form.getAttribute('data-words'));
    var byKey = {};
    fields.forEach(function (f) { byKey[f[0]] = f; });

    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'text') {
                node.textContent = attrs[k];
            } else {
                node.setAttribute(k, attrs[k]);
            }
        });
        (children || []).forEach(function (c) { node.appendChild(c); });
        return node;
    }
    function iconButton(icon, title, action) {
        var b = el('button', {type: 'button', 'class': 'btn btn-sm btn-secondary', title: title, 'aria-label': title}, [el('i', {'class': 'fa ' + icon})]);
        b.addEventListener('click', action);
        return b;
    }

    // ---------------------------------------------------------------- fields
    var chosen = $('aumChosen');
    var dragged = null;
    function rows() { return Array.prototype.slice.call(chosen.children); }

    function add(key, title) {
        var f = byKey[key];
        if (!f || rows().some(function (r) { return r.getAttribute('data-key') === key; })) {
            return;
        }
        var input = el('input', {type: 'text', name: 'titles[]', maxlength: 100, 'class': 'form-control', 'aria-label': words.field_title + ': ' + f[1]});
        input.value = title || f[1];
        var handle = el('span', {'class': 'aum-handle', draggable: 'true'}, [el('i', {'class': 'fa fa-bars'})]);
        var row = el('li', {'data-key': key}, [
            handle, el('input', {type: 'hidden', name: 'fields[]', value: key}), input, el('small', {text: f[1]}),
            iconButton('fa-arrow-up', words.up, function () {
                if (row.previousElementSibling) {
                    chosen.insertBefore(row, row.previousElementSibling);
                    changed();
                }
                this.focus();
            }),
            iconButton('fa-arrow-down', words.down, function () {
                if (row.nextElementSibling) {
                    chosen.insertBefore(row.nextElementSibling, row);
                    changed();
                }
                this.focus();
            }),
            iconButton('fa-times', words.remove, function () { chosen.removeChild(row); changed(); })
        ]);
        handle.addEventListener('dragstart', function (e) {
            dragged = row;
            row.classList.add('aum-drag');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', key); // Firefox needs it
        });
        handle.addEventListener('dragend', function () {
            row.classList.remove('aum-drag');
            dragged = null;
            changed();
        });
        chosen.appendChild(row);
    }
    chosen.addEventListener('dragover', function (e) {
        var over = e.target.closest('li');
        if (!dragged) {
            return;
        }
        e.preventDefault();
        if (over && over !== dragged) {
            var box = over.getBoundingClientRect();
            chosen.insertBefore(dragged, e.clientY < box.top + box.height / 2 ? over : over.nextElementSibling);
        }
    });
    chosen.addEventListener('drop', function (e) { e.preventDefault(); });

    ['standard', 'extended', 'tv'].forEach(function (origin) {
        var list = fields.filter(function (f) { return f[2] === origin; });
        if (!list.length) {
            return;
        }
        $('aumAvailable').appendChild(el('div', {'class': 'aum-origin'}, [el('b', {text: words['origin_' + origin]})].concat(list.map(function (f) {
            var b = el('button', {type: 'button', 'class': 'aum-add', 'data-key': f[0]}, [el('i', {'class': 'fa fa-plus'}), el('span', {text: f[1]})]);
            b.addEventListener('click', function () { add(f[0]); changed(); });
            return b;
        }))));
    });
    $('aumFind').addEventListener('input', function () {
        var text = this.value.trim().toLowerCase();
        document.querySelectorAll('.aum-origin').forEach(function (box) {
            var some = false;
            box.querySelectorAll('.aum-add').forEach(function (b) {
                b.hidden = b.textContent.toLowerCase().indexOf(text) < 0;
                some = some || !b.hidden;
            });
            box.hidden = !some;
        });
    });
    $('aumFind').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault(); // it would export
        }
    });

    // ---------------------------------------------------------------- conditions
    function condition(c) {
        var key = el('select', {name: 'ckey[]', 'class': 'form-control', 'aria-label': words.field_title});
        ['standard', 'extended', 'tv'].forEach(function (origin) {
            var group = el('optgroup', {label: words['origin_' + origin]});
            fields.forEach(function (f) {
                if (f[2] === origin && /^((a|e|tv)_|username$|email$|fullname$)/.test(f[0])) {
                    group.appendChild(el('option', {value: f[0], text: f[1]}));
                }
            });
            if (group.children.length) {
                key.appendChild(group);
            }
        });
        var op = el('select', {name: 'cop[]', 'class': 'form-control', 'aria-label': words.value}, ['filled', 'empty', 'contains', 'equals'].map(function (o) {
            return el('option', {value: o, text: words['op_' + o]});
        }));
        var text = el('input', {type: 'text', name: 'ctext[]', 'class': 'form-control', 'aria-label': words.value});
        if (c) {
            key.value = c[0];
            op.value = c[1];
            text.value = c[2];
        }
        function show() {
            // kept in the form also when empty: the three lists stay aligned
            var on = op.value === 'contains' || op.value === 'equals';
            text.style.visibility = on ? '' : 'hidden';
            text.required = on;
        }
        op.addEventListener('change', show);
        show();
        var row = el('div', {'class': 'aum-cond'}, [key, op, text, iconButton('fa-times', words.remove, function () { row.remove(); changed(); })]);
        $('aumConds').appendChild(row);
    }
    $('aumCondAdd').addEventListener('click', function () { condition(); changed(); });

    // ---------------------------------------------------------------- preview
    var timer = null;
    var request = 0;
    function changed() {
        var n = rows().length;
        $('aumNone').hidden = n > 0;
        $('aumCustomGo').disabled = !n;
        if ($('aumTplSave')) {
            $('aumTplSave').disabled = !n;
        }
        document.querySelectorAll('.aum-add').forEach(function (b) {
            b.disabled = rows().some(function (r) { return r.getAttribute('data-key') === b.getAttribute('data-key'); });
        });
        clearTimeout(timer);
        timer = setTimeout(preview, 400);
    }
    function preview() {
        var current = ++request;
        var incomplete = Array.prototype.some.call(form.querySelectorAll('[name="ctext[]"]'), function (t) { return t.required && !t.value.trim(); });
        if (!rows().length || incomplete) {
            $('aumPreviewBox').hidden = true;
            $('aumPreviewInfo').textContent = '';
            return;
        }
        var body = new URLSearchParams(new FormData(form));
        body.set('aum_op', 'preview');
        fetch(form.getAttribute('data-url'), {method: 'POST', body: body, credentials: 'same-origin'}).then(function (r) {
            return r.json();
        }).catch(function () {
            return {error: words.error_network};
        }).then(function (r) {
            if (current !== request) {
                return; // an older answer
            }
            $('aumPreviewInfo').textContent = r.error || (r.total ? words.preview_count.replace('{n}', r.total) : words.no_users);
            $('aumPreviewBox').hidden = !!r.error || !r.total;
            if (r.error) {
                return;
            }
            var head = $('aumPreviewBox').querySelector('thead tr');
            var body = $('aumPreviewBox').querySelector('tbody');
            head.textContent = body.textContent = '';
            r.head.forEach(function (t) { head.appendChild(el('th', {text: t})); });
            r.rows.forEach(function (row) {
                body.appendChild(el('tr', {}, row.map(function (v) { return el('td', {text: v}); })));
            });
        });
    }
    form.addEventListener('input', function (e) {
        if (e.target.id !== 'aumFind' && e.target.id !== 'aumTplName') {
            changed();
        }
    });
    if (form.elements.group) {
        form.elements.group.addEventListener('change', function () {
            form.querySelector('[name=who][value=group]').checked = true;
        });
    }

    // ---------------------------------------------------------------- export and templates
    var op = form.elements.aum_op;
    form.addEventListener('submit', function (e) {
        if (op.value !== 'custom') {
            return;
        }
        if (!rows().length) {
            e.preventDefault();
            return;
        }
    });
    var known = Array.prototype.map.call($('aumTpl').options, function (o) { return o.value ? o.textContent : ''; });
    function save() {
        var name = $('aumTplName');
        name.required = true;
        if (form.reportValidity()) {
            // the name of another template: ask before replacing it
            if (name.value.trim() === state.name || known.indexOf(name.value.trim()) < 0 || window.confirm(words.tpl_replace)) {
                op.value = 'tpl_save';
                form.submit();
                op.value = 'custom';
            }
        }
        name.required = false;
    }
    if ($('aumTplSave')) {
        $('aumTplSave').addEventListener('click', save);
        $('aumTplName').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (rows().length) {
                    save();
                }
            }
        });
    }
    $('aumTpl').addEventListener('change', function () {
        window.location.href = this.getAttribute('data-url') + (this.value ? '&tpl=' + encodeURIComponent(this.value) : '');
    });

    state.fields.forEach(function (f) { add(f[0], f[1]); });
    state.conditions.forEach(function (c) {
        if (byKey[c[0]]) {
            condition(c);
        }
    });
    changed();
})();
