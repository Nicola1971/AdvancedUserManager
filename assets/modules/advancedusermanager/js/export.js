/* AdvancedUserManager 1.1.0 - export tab */
(function () {
    var form = document.getElementById('aumCustom');
    if (!form) {
        return;
    }
    var $ = function (id) { return document.getElementById(id); };
    var fields = JSON.parse(form.getAttribute('data-fields')); // key, title, number of the group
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

    // ---------------------------------------------------------------- fields
    var chosen = $('aumChosen');
    var place = window.aumOrder(chosen, words, function () { changed(); });
    function rows() { return Array.prototype.slice.call(chosen.children); }

    function add(key, title) {
        var f = byKey[key];
        if (!f || rows().some(function (r) { return r.getAttribute('data-key') === key; })) {
            return;
        }
        var input = el('input', {type: 'text', name: 'titles[]', maxlength: 100, 'class': 'form-control', 'aria-label': words.field_title + ': ' + f[1]});
        input.value = title || f[1];
        var row = el('li', {'data-key': key}, [el('input', {type: 'hidden', name: 'fields[]', value: key}), input, el('small', {text: f[1]})]);
        place(row, function () { chosen.removeChild(row); changed(); });
    }

    words.groups.forEach(function (name, n) {
        var list = fields.filter(function (f) { return f[2] === n; });
        $('aumAvailable').appendChild(el('div', {'class': 'aum-origin'}, [el('b', {text: name})].concat(list.map(function (f) {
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
        var incomplete = Array.prototype.some.call(form.querySelectorAll('[name="ctext[]"]'), function (t) { return t.required && !(t.value.trim() && t.checkValidity()); });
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
        if (e.target.id !== 'aumFind' && e.target.id !== 'aumTplName' && e.target.id !== 'aumFile2') {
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
        // the file takes the name of the template, until another one is written
        var last = $('aumTplName').value;
        $('aumTplName').addEventListener('input', function () {
            if (!$('aumFile2').value || $('aumFile2').value === last) {
                $('aumFile2').value = this.value;
            }
            last = this.value;
        });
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
    window.aumConditions(changed);
    changed();
})();
