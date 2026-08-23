/* Corndog — control panel behaviour.
 *
 * Deliberately plain: no build step, no framework. Secondary actions post through
 * Craft.sendActionRequest rather than through their own <form>, because a nested form inside a
 * control panel page does not just fail — the parser drops the inner tag and keeps its children,
 * so its hidden action input ends up in the page's own form.
 */
(function () {
    'use strict';

    function bindTabs() {
        var buttons = document.querySelectorAll('[data-corndog-tab]');

        if (!buttons.length) {
            return;
        }

        Array.prototype.forEach.call(buttons, function (button) {
            button.addEventListener('click', function () {
                var name = button.getAttribute('data-corndog-tab');

                Array.prototype.forEach.call(buttons, function (other) {
                    other.classList.toggle('active', other === button);
                });

                Array.prototype.forEach.call(document.querySelectorAll('[data-corndog-panel]'), function (panel) {
                    panel.classList.toggle('hidden', panel.getAttribute('data-corndog-panel') !== name);
                });
            });
        });
    }

    function bindDelete() {
        Array.prototype.forEach.call(document.querySelectorAll('.corndog-delete'), function (button) {
            button.addEventListener('click', function () {
                var id = button.getAttribute('data-id');
                var row = button.closest('tr');

                button.classList.add('disabled');
                button.setAttribute('disabled', 'disabled');

                Craft.sendActionRequest('POST', 'corndog/messages/delete', { data: { id: id } })
                    .then(function () {
                        if (row) {
                            row.parentNode.removeChild(row);
                        }
                    })
                    .catch(function (error) {
                        button.classList.remove('disabled');
                        button.removeAttribute('disabled');
                        Craft.cp.displayError(
                            (error && error.response && error.response.data && error.response.data.message) || 'Could not delete that entry.'
                        );
                    });
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindTabs();
        bindDelete();
    });
})();
