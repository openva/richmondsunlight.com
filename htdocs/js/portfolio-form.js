/*
 * Checking a portfolio's form before it's sent, on /portfolios/ and /portfolios/edit/{hash}/
 *
 * The forms (PortfolioView::form() and smart_form()) are checked again when they're saved
 * (Portfolio::create() and update()), which shows what's wrong at the top of the next page. This
 * says so at once, on the field, the way the browser does for a field that's required: a name
 * that's only spaces, and a smart portfolio with no tag, patron, or committee.
 */
(function () {
    'use strict';

    var NO_NAME = 'Give this portfolio a name.';
    var NO_CRITERIA = 'Choose a tag, a patron, or a committee, so that this portfolio has bills to gather.';

    document.querySelectorAll('form').forEach(function (form) {
        var fields = form.querySelector('fieldset.portfolio-fields');
        if (!fields) {
            return;
        }
        var name = form.querySelector('input[name="form_data[name]"]');
        var smart = fields.classList.contains('smart');
        var tags = Array.prototype.slice.call(form.querySelectorAll('input[name="form_data[tags][]"]'));
        var choices = Array.prototype.slice.call(form.querySelectorAll(
            'select[name="form_data[patron_id]"], select[name="form_data[committee_id]"]'
        ));
        // The criteria's message is shown on the first tag's box.
        var criteria = tags[0] || choices[0];

        function hasCriteria() {
            return tags.some(function (tag) { return tag.value.trim() !== ''; })
                || choices.some(function (choice) { return choice.value !== ''; });
        }

        // A message stays until what it's about is changed. (Until then, the browser shows it again
        // on each try, without sending the form.)
        if (name) {
            name.addEventListener('input', function () {
                name.setCustomValidity('');
            });
        }
        if (smart && criteria) {
            tags.concat(choices).forEach(function (field) {
                field.addEventListener(field.tagName === 'SELECT' ? 'change' : 'input', function () {
                    criteria.setCustomValidity('');
                });
            });
        }

        form.addEventListener('submit', function (event) {
            // A dialog's Cancel button closes it, and checks nothing.
            if (event.submitter && event.submitter.formNoValidate) {
                return;
            }
            var problem = null;
            if (name && name.value.trim() === '') {
                name.setCustomValidity(NO_NAME);
                problem = name;
            } else if (smart && criteria && !hasCriteria()) {
                criteria.setCustomValidity(NO_CRITERIA);
                problem = criteria;
            }
            if (problem) {
                event.preventDefault();
                problem.reportValidity();
            }
        });
    });
}());
