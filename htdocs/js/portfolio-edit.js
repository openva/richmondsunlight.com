/*
 * Editing a portfolio, on /portfolios/
 *
 * A portfolio's "edit" link opens a dialog over the page, with the portfolio's form in it
 * (PortfolioView::edit_dialog()). The dialog does the rest itself: Esc, its close button, and its
 * Cancel button close it, and saving posts the form to the portfolio's edit page, which comes back
 * to /portfolios/. Without this script (or without dialogs), the link goes to that edit page.
 *
 * It also copies a public portfolio's embed code (PortfolioView::embed()), whose Copy button is
 * hidden until this script shows it.
 */
(function () {
    'use strict';

    document.querySelectorAll('a[data-dialog]').forEach(function (link) {
        var dialog = document.getElementById(link.getAttribute('data-dialog'));
        if (!dialog || typeof dialog.showModal !== 'function') {
            return;
        }

        link.addEventListener('click', function (event) {
            event.preventDefault();
            dialog.showModal();
        });

        // Closing without saving forgets the changes, so the form shows what's saved next time.
        dialog.addEventListener('close', function () {
            dialog.querySelectorAll('form[method="post"]').forEach(function (form) {
                form.reset();
            });
        });
    });

    // The embed code is selected when it's clicked, for copying by hand, and copied by its button.
    document.querySelectorAll('details.embed textarea').forEach(function (code) {
        code.addEventListener('focus', function () {
            code.select();
        });
    });
    // The clipboard API needs HTTPS (or localhost); without it, the selected code is copied the old way.
    function copy(code) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(code.value);
        }
        code.focus();
        code.select();
        return document.execCommand('copy') ? Promise.resolve() : Promise.reject();
    }
    document.querySelectorAll('details.embed button.copy').forEach(function (button) {
        var code = document.getElementById(button.getAttribute('data-for'));
        button.hidden = false;
        button.addEventListener('click', function () {
            copy(code).then(function () {
                button.textContent = 'Copied';
                setTimeout(function () {
                    button.textContent = 'Copy';
                }, 2000);
            }, function () {
                code.select();
            });
        });
    });
}());
