/*
 * Checking a portfolio's form before it's sent, on /portfolios/ and /portfolios/edit/{hash}/
 *
 * The forms (PortfolioView::form() and smart_form()) are checked again when they're saved
 * (Portfolio::create() and update()), which shows what's wrong at the top of the next page. This
 * says so at once, on the field, the way the browser does for a field that's required: a name
 * that's only spaces, and a smart portfolio with no keyword, tag, patron, or committee.
 */
(function () {
    'use strict';

    var NO_NAME = 'Give this portfolio a name.';
    var NO_CRITERIA = 'Enter a keyword or a tag, or choose a patron or a committee, so that this portfolio has bills to gather.';

    document.querySelectorAll('form').forEach(function (form) {
        var fields = form.querySelector('fieldset.portfolio-fields');
        if (!fields) {
            return;
        }
        var name = form.querySelector('input[name="form_data[name]"]');
        var smart = fields.classList.contains('smart');
        var words = Array.prototype.slice.call(form.querySelectorAll(
            'input[name="form_data[keywords]"], input[name="form_data[tags][]"]'
        ));
        var choices = Array.prototype.slice.call(form.querySelectorAll(
            'select[name="form_data[patron_id]"], select[name="form_data[committee_id]"]'
        ));
        // The criteria's message is shown on the first of them, the keywords' box.
        var criteria = words[0] || choices[0];

        function hasCriteria() {
            return words.some(function (word) { return word.value.trim() !== ''; })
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
            words.concat(choices).forEach(function (field) {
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
