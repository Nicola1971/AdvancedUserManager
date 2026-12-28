/* AdvancedUserManager 1.1.0 - conditions on the fields, in the Users tab and in the export tab */
window.aumConditions = function (changed) {
    var $ = function (id) { return document.getElementById(id); };
    var box = $('aumCondBox');
    var fields = JSON.parse(box.getAttribute('data-fields')); // key, title, number of the group, type, texts to suggest
    var words = JSON.parse(box.getAttribute('data-words'));
    var byKey = {};
    var lists = 0;
    fields.forEach(function (f) { byKey[f[0]] = f; });

    function el(tag, attrs) {
        var node = document.createElement(tag);
        Object.keys(attrs).forEach(function (k) {
            if (k === 'text') {
                node.textContent = attrs[k];
            } else {
                node.setAttribute(k, attrs[k]);
            }
        });
        return node;
    }
    function count() {
        var n = $('aumConds').children.length;
        $('aumMatchBox').hidden = n < 2;
        $('aumCondHelp').hidden = !n;
    }
    function add(c) {
        var key = el('select', {name: 'ckey[]', 'class': 'form-control', 'aria-label': words.field_title});
        words.groups.forEach(function (name, n) {
            var group = el('optgroup', {label: name});
            fields.forEach(function (f) {
                if (f[2] === n) {
                    group.appendChild(el('option', {value: f[0], text: f[1]}));
                }
            });
            if (group.children.length) {
                key.appendChild(group);
            }
        });
        var op = el('select', {name: 'cop[]', 'class': 'form-control', 'aria-label': words.value});
        var text = el('input', {type: 'text', name: 'ctext[]', 'class': 'form-control', maxlength: 250, autocomplete: 'off', 'aria-label': words.value});
        var list = el('datalist', {id: 'aumTexts' + (++lists)});
        var remove = el('button', {type: 'button', 'class': 'btn btn-sm btn-secondary', title: words.remove, 'aria-label': words.remove});
        remove.appendChild(el('i', {'class': 'fa fa-times'}));

        // the operators and the kind of value depend on the field
        function field() {
            var f = byKey[key.value];
            var date = f[3] === 'date';
            var old = op.value;
            op.textContent = list.textContent = '';
            words.ops.forEach(function (o) {
                if (!date || ['filled', 'empty', 'equals', 'not_equals', 'gt', 'lt'].indexOf(o[0]) > -1) {
                    op.appendChild(el('option', {value: o[0], text: date && words.date[o[0]] || o[1]}));
                }
            });
            op.value = old;
            if (op.selectedIndex < 0) {
                op.selectedIndex = 0;
            }
            if ((text.type === 'date') !== date) {
                text.type = date ? 'date' : 'text';
                text.value = '';
            }
            f[4].forEach(function (t) { list.appendChild(el('option', {value: t})); });
            operator();
        }
        function operator() {
            // the text stays in the form also when it is not needed: the three lists stay aligned
            var on = op.value !== 'filled' && op.value !== 'empty';
            text.style.visibility = on ? '' : 'hidden';
            text.required = on;
            text.placeholder = op.value === 'in' ? words.in_example : '';
            // greater and less: a number or a date
            if (['gt', 'gte', 'lt', 'lte'].indexOf(op.value) > -1 && text.type === 'text') {
                text.pattern = '\\s*(-?\\d+([.,]\\d+)?|\\d{4}-\\d{2}-\\d{2})\\s*';
                text.title = '10  /  2026-12-31';
            } else {
                text.removeAttribute('pattern');
                text.removeAttribute('title');
            }
            if (byKey[key.value][4].length && op.value !== 'in') {
                text.setAttribute('list', list.id);
            } else {
                text.removeAttribute('list');
            }
        }
        key.addEventListener('change', field);
        op.addEventListener('change', operator);
        if (c) {
            key.value = c[0];
        }
        field();
        if (c) {
            op.value = c[1];
            text.value = c[2];
            operator();
        }
        var row = el('div', {'class': 'aum-cond'});
        [key, op, text, remove, list].forEach(function (n) { row.appendChild(n); });
        remove.addEventListener('click', function () {
            row.remove();
            count();
            changed();
            $('aumCondAdd').focus();
        });
        $('aumConds').appendChild(row);
        count();
        return key;
    }
    $('aumCondAdd').addEventListener('click', function () {
        add().focus();
        changed();
    });
    JSON.parse(box.getAttribute('data-state')).forEach(function (c) {
        if (byKey[c[0]]) { // a field that does not exist any more: the page says it
            add(c);
        }
    });
    count();
};
