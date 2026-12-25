/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'jquery', 'uiElement', 'mage/translate', 'mageUtils', 'MageOS_Tags/js/tag-editor', 'Magento_Ui/js/modal/modal'
], function ($, Element, $t, utils, createEditor) {
    'use strict';

    /**
     * Asks for the tags of a mass action, then sends them together with the selected entries.
     */
    return Element.extend({
        /**
         * @param {Object} action from MageOS\Tags\Ui\Component\MassAction
         * @param {Object} selections
         */
        open: function (action, selections) {
            const isRemoval = action.mode === 'remove',
                body = document.createElement('div'),
                message = document.createElement('p'),
                holder = document.createElement('div');

            message.textContent = (isRemoval
                ? $t('Which tags should be removed? Selected entries: %1')
                : $t('Which tags should be added? Selected entries: %1')).replace('%1', selections.total);
            holder.className = 'mageos-tags--dialog';
            body.append(message, holder);
            const editor = createEditor({
                canChange: true, suggestUrl: action.suggestUrl, onlyKnown: isRemoval
            }, holder);

            $(body).modal({
                type: 'popup',
                modalClass: 'mageos-tags-dialog',
                title: action.label,
                buttons: [{
                    text: $t('Cancel'),
                    'class': 'action-secondary action-dismiss',
                    click: function () {
                        this.closeModal();
                    }
                }, {
                    text: action.label,
                    'class': 'action-primary action-accept',
                    click: () => this.send(action, selections, editor)
                }],
                opened: () => editor.focus(),
                closed: () => $(body).modal('destroy')
            }).modal('openModal');
        },

        /**
         * @param {Object} action
         * @param {Object} selections
         * @param {Object} editor
         */
        send: function (action, selections, editor) {
            const tags = editor.getTags(),
                type = selections.excludeMode ? 'excluded' : 'selected';

            if (!tags.length) {
                editor.focus();
                return;
            }
            utils.submit({
                url: action.url,
                data: Object.assign({
                    tags: tags.join(','),
                    [type]: selections[type].length ? selections[type] : false
                }, selections.params)
            });
        }
    });
});
