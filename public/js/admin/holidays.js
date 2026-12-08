/**
 * TL Store admin — public holidays.
 *
 * The page is plain form posts and redirects, so there is only one thing to
 * script: the add/edit form shows the weekday picker for "every week" and the
 * date picker for the other two kinds, matching the columns the server stores.
 *
 * Which fields are required is decided by the server (see the validation rules
 * in HolidayAdminController); this only keeps the form honest about what it is
 * asking for.
 */
(function () {
    'use strict';

    var form = document.getElementById('HolidayForm');

    if (!form) {
        return;
    }

    var kind = document.getElementById('phKind');
    var fields = form.querySelectorAll('[data-when]');

    function sync() {
        var selected = kind ? kind.value : '';
        var weekly = selected === 'weekly';

        Array.prototype.forEach.call(fields, function (field) {
            var shows = field.getAttribute('data-when') === 'weekly' ? weekly : !weekly;

            field.classList.toggle('is-shown', shows);

            Array.prototype.forEach.call(field.querySelectorAll('input, select'), function (input) {
                // A hidden control must not block the submit: the server wants
                // either a weekday or a date, never both.
                input.disabled = !shows;
            });
        });
    }

    if (kind) {
        kind.addEventListener('change', sync);
        sync();
    }
})();
