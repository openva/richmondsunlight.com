/*
 * Editing a portfolio, on /portfolios/
 *
 * A portfolio's "edit" link opens a dialog over the page, with the portfolio's form in it
 * (PortfolioView::edit_dialog()). The dialog does the rest itself: Esc, its close button, and its
 * Cancel button close it, and saving posts the form to the portfolio's edit page, which comes back
 * to /portfolios/. Without this script (or without dialogs), the link goes to that edit page.
 */
(function () {
    'use strict';

    document.querySelectorAll('a.edit-portfolio[data-dialog]').forEach(function (link) {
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
}());
