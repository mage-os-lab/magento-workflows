/**
 * The "Run now" dialog of the form. RunNowButton opens it with the event "mageos:open-run-now".
 * Its texts and settings come from the data attributes of the template.
 *
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'Magento_Ui/js/modal/modal',
    'mage/dataPost'
], function ($, modal, dataPost) {
    'use strict';

    /** Digits only — the same shape the Run controller accepts (ctype_digit). */
    var NUMERIC = /^\d+$/;

    /**
     * @param {HTMLElement} root the container carrying data-* config
     */
    function init(root) {
        var $root = $(root),
            runUrl = $root.data('runUrl'),
            $input = $root.find('[data-role="run-now-entity-id"]'),
            $recent = $root.find('[data-role="run-now-recent"]'),
            $error = $root.find('[data-role="run-now-error"]');

        if (!runUrl) {
            // Nothing to run: leave the container hidden.
            return;
        }

        /**
         * @param {String} message
         */
        function fail(message) {
            $error.text(message);
        }

        function run() {
            var entityId = $.trim($input.val() || '');

            // A workflow without a record has no input
            if ($input.length && !NUMERIC.test(entityId)) {
                fail($root.data('labelInvalid') || '');

                return;
            }
            dataPost().postData({
                action: runUrl,
                data: {
                    'entity_id': entityId
                }
            });
        }

        modal({
            type: 'popup',
            modalClass: 'mageos-run-now-modal-wrap',
            title: $root.data('title') || '',
            buttons: [
                {
                    text: $root.data('labelCancel') || '',
                    click: function () {
                        this.closeModal();
                    }
                },
                {
                    text: $root.data('labelRun') || '',
                    'class': 'action-primary',
                    click: run
                }
            ]
        }, $root);

        $recent.on('change', function () {
            if ($recent.val()) {
                $input.val($recent.val());
                fail('');
            }
        });

        $input.on('keydown', function (event) {
            if (event.keyCode === 13) {
                event.preventDefault();
                run();
            }
        });

        // The toolbar button raises this; it knows nothing else about the modal.
        $root.on('mageos:open-run-now', function () {
            fail('');
            $root.modal('openModal');
            $input.focus();
        });
    }

    return function (config, element) {
        init(element);
    };
});
