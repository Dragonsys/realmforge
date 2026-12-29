// A button with data-fill="<field name>" and data-value puts the value in that field of its form.
document.addEventListener('click', function (event) {
    var button = event.target.closest('button[data-fill]');
    if (button === null || button.form === null) {
        return;
    }
    var field = button.form.elements.namedItem(button.dataset.fill);
    if (field !== null && 'value' in field) {
        field.value = button.dataset.value;
        field.focus();
    }
});

// An order form shows only the fields its chosen type reads: each option of a type select lists them in data-fields
// (space separated names), and each field's wrapper carries its name in data-field. A hidden field is also disabled, so
// the browser neither checks nor sends it. With no script, every field shows.
(function () {
    function show(select) {
        var option = select.options[select.selectedIndex];
        if (!option || option.dataset.fields === undefined || select.form === null) {
            return;
        }
        var shown = option.dataset.fields.split(' ');
        select.form.querySelectorAll('[data-field]').forEach(function (box) {
            var on = shown.indexOf(box.dataset.field) !== -1;
            box.hidden = !on;
            box.querySelectorAll('select, input').forEach(function (control) {
                control.disabled = !on;
            });
        });
    }
    document.addEventListener('change', function (event) {
        if (event.target.matches('select[name=type]')) {
            show(event.target);
        }
    });
    document.querySelectorAll('select[name=type]').forEach(show);
})();
