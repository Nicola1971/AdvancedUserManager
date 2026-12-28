/* AdvancedUserManager 1.1.0 - lists to put in order: by dragging, or with the arrows from the keyboard */
window.aumOrder = function (list, words, changed) {
    var dragged = null;

    function button(icon, title, action) {
        var b = document.createElement('button');
        var i = document.createElement('i');
        b.type = 'button';
        b.className = 'btn btn-sm btn-secondary';
        b.title = title;
        b.setAttribute('aria-label', title);
        i.className = 'fa ' + icon;
        b.appendChild(i);
        b.addEventListener('click', action);
        return b;
    }

    list.addEventListener('dragover', function (e) {
        var over = e.target.closest('li');
        if (!dragged) {
            return;
        }
        e.preventDefault();
        if (over && over !== dragged) {
            var box = over.getBoundingClientRect();
            list.insertBefore(dragged, e.clientY < box.top + box.height / 2 ? over : over.nextElementSibling);
        }
    });
    list.addEventListener('drop', function (e) { e.preventDefault(); });

    // adds the handle and the buttons to a row; without remove, the row can only be moved
    return function (row, remove) {
        var handle = document.createElement('span');
        handle.className = 'aum-handle';
        handle.draggable = true;
        handle.appendChild(document.createElement('i')).className = 'fa fa-bars';
        handle.addEventListener('dragstart', function (e) {
            dragged = row;
            row.classList.add('aum-drag');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', row.getAttribute('data-key')); // Firefox needs it
        });
        handle.addEventListener('dragend', function () {
            row.classList.remove('aum-drag');
            dragged = null;
            changed();
        });
        row.insertBefore(handle, row.firstChild);
        row.appendChild(button('fa-arrow-up', words.up, function () {
            if (row.previousElementSibling) {
                list.insertBefore(row, row.previousElementSibling);
                changed();
            }
            this.focus();
        }));
        row.appendChild(button('fa-arrow-down', words.down, function () {
            if (row.nextElementSibling) {
                list.insertBefore(row.nextElementSibling, row);
                changed();
            }
            this.focus();
        }));
        if (remove) {
            row.appendChild(button('fa-times', words.remove, remove));
        }
        list.appendChild(row);
    };
};
