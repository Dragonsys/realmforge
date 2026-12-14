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
