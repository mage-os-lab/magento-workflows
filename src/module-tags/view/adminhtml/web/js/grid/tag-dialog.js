/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'underscore', 'uiElement', 'mage/translate', 'mageUtils', 'Magento_Ui/js/modal/confirm',
    'Magento_Ui/js/modal/prompt'
], function (_, Element, $t, utils, confirm, prompt) {
    'use strict';

    /**
     * Asks before tags are renamed, merged or deleted for the whole shop.
     */
    return Element.extend({
        defaults: {
            modules: {
                source: '${ $.provider }'
            }
        },

        /**
         * @param {String} index
         * @param {String} tagId
         */
        rename: function (index, tagId) {
            const name = this.getTag(tagId).name;

            this.askForName($t('Rename tag'), $t('New name for "%1"').replace('%1', name), name, (answer) => {
                if (answer !== name) {
                    utils.submit({url: this.renameUrl, data: {id: tagId, name: answer}});
                }
            });
        },

        /**
         * @param {Object} action
         * @param {Object} selections
         */
        merge: function (action, selections) {
            const first = selections.selected.length ? this.getTag(selections.selected[0]).name || '' : '';

            if (selections.total < 2) {
                confirm({
                    title: $t('Merge tags'),
                    content: $t('Select at least two tags that should become one.'),
                    buttons: [{
                        text: $t('OK'),
                        'class': 'action-primary action-accept',
                        click: function () {
                            this.closeModal();
                        }
                    }]
                });
                return;
            }
            this.askForName(
                $t('Merge tags'),
                $t('The %1 selected tags become one. What should it be called?').replace('%1', selections.total),
                first,
                (name) => this.submit(this.mergeUrl, selections, {name: name})
            );
        },

        /**
         * @param {String} index
         * @param {String} tagId
         */
        deleteOne: function (index, tagId) {
            const tag = this.getTag(tagId);

            this.askToDelete(
                $t('Delete the tag "%1"?').replace('%1', tag.name),
                tag.orders + tag.customers + tag.products > 0
                    ? $t('Orders: %1, customers: %2, products: %3. They lose the tag for good.')
                        .replace('%1', tag.orders).replace('%2', tag.customers).replace('%3', tag.products)
                    : $t('Nothing has this tag.'),
                () => utils.submit({url: this.deleteUrl, data: {id: tagId}})
            );
        },

        /**
         * @param {Object} action
         * @param {Object} selections
         */
        deleteSelected: function (action, selections) {
            this.askToDelete(
                selections.total === 1 ? $t('Delete 1 tag?') : $t('Delete %1 tags?').replace('%1', selections.total),
                $t('Orders, customers and products that have them lose them for good.'),
                () => this.submit(this.deleteUrl, selections)
            );
        },

        /**
         * @param {String} tagId
         * @returns {{name: String, orders: Number, customers: Number, products: Number}}
         */
        getTag: function (tagId) {
            const row = _.find(this.source().get('data.items'), (item) => String(item['tag_id']) === String(tagId)) || {};

            return {
                name: row.name, orders: Number(row.orders), customers: Number(row.customers),
                products: Number(row.products)
            };
        },

        /**
         * @param {String} title
         * @param {String} label
         * @param {String} value
         * @param {Function} proceed
         */
        askForName: function (title, label, value, proceed) {
            prompt({
                title: title,
                label: _.escape(label),
                value: value,
                attributesField: {maxlength: 60},
                actions: {
                    confirm: (answer) => answer.trim() && proceed(answer.trim())
                }
            });
        },

        /**
         * @param {String} title
         * @param {String} text
         * @param {Function} proceed
         */
        askToDelete: function (title, text, proceed) {
            confirm({title: _.escape(title), content: _.escape(text), actions: {confirm: proceed}});
        },

        /**
         * @param {String} url
         * @param {Object} selections
         * @param {Object} [data]
         */
        submit: function (url, selections, data) {
            const type = selections.excludeMode ? 'excluded' : 'selected';

            utils.submit({
                url: url,
                data: Object.assign(
                    {[type]: selections[type].length ? selections[type] : false},
                    data,
                    selections.params
                )
            });
        }
    });
});
