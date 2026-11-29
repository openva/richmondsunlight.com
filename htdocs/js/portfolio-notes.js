/*
 * Notes on the bills in a user's portfolios (/portfolios/)
 *
 * Each bill's "Add a note" (or "Edit note") button opens a form in the row under the bill, which
 * saves the note with ajax-bill-notes.php. A bill's notes row is hidden while it has no note.
 * Without JavaScript, the button goes to the bill's notes page (bill-notes.php) instead.
 */
(function () {
    'use strict';

    function open(row) {
        var form = row.querySelector('.note-form');
        row.hidden = false;
        row.querySelector('.note-text').hidden = true;
        form.hidden = false;
        form.querySelector('.note-status').textContent = '';
        form.querySelector('textarea').focus();
    }

    function close(row) {
        var form = row.querySelector('.note-form');
        var text = row.querySelector('.note-text');
        form.hidden = true;
        text.hidden = false;
        row.hidden = text.innerHTML.trim() === '';
    }

    document.querySelectorAll('.note-button').forEach(function (button) {
        var row = document.getElementById(button.getAttribute('data-for'));
        if (!row) {
            return;
        }
        var form = row.querySelector('.note-form');
        var textarea = form.querySelector('textarea');
        var status = form.querySelector('.note-status');

        button.addEventListener('click', function (event) {
            event.preventDefault();
            open(row);
        });

        form.querySelector('.cancel').addEventListener('click', function () {
            textarea.value = textarea.defaultValue;
            close(row);
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var data = new FormData();
            data.append('id', form.getAttribute('data-id'));
            data.append('value', textarea.value);
            data.append('csrf_token', form.querySelector('input[name="csrf_token"]').value);
            status.textContent = 'Saving…';
            fetch('/photosynthesis/ajax-bill-notes.php', { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error(response.status);
                    }
                    return response.text();
                })
                .then(function (html) {
                    row.querySelector('.note-text').innerHTML = html;
                    textarea.value = textarea.value.trim();
                    textarea.defaultValue = textarea.value;
                    button.textContent = textarea.value === '' ? 'Add a note' : 'Edit note';
                    close(row);
                })
                .catch(function () {
                    status.textContent = 'Sorry: that note couldn’t be saved.';
                });
        });
    });
}());
