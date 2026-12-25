document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        if (!window.confirm(form.getAttribute('data-confirm'))) {
            event.preventDefault();
            return;
        }
        var button = form.querySelector('button[type="submit"]');
        if (button) {
            button.disabled = true;
            button.textContent = 'در حال انجام… صفحه را نبندید';
        }
    });
});
var logo = document.getElementById('fx-logo');
if (logo) {
    logo.addEventListener('error', function () {
        if (logo.parentNode) {
            logo.parentNode.style.display = 'none';
        }
    });
}
