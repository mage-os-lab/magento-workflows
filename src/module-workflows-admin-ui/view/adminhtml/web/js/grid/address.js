/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'uiElement',
    'underscore'
], function (Element, _) {
    'use strict';

    /**
     * Keeps the filters of a list in its address. "Back" and "Reload" show the same rows again,
     * and a fresh visit shows all of them.
     */
    return Element.extend({
        defaults: {
            imports: {
                onFilters: 'ns = ${ $.ns }, componentType = filters:applied',
                onSearch: 'ns = ${ $.ns }, index = fulltext:value'
            },
            filters: {},
            search: '',
            hasStandardFilters: false
        },

        /**
         * @param {Object} applied
         */
        onFilters: function (applied) {
            this.filters = _.omit(applied || {}, 'placeholder');
            this.write();
        },

        /**
         * @param {String} value
         */
        onSearch: function (value) {
            this.search = value || '';
            this.write();
        },

        write: function () {
            var url = new URL(window.location.href),
                params = url.searchParams;

            Array.from(params.keys()).forEach(function (name) {
                if (name === 'search' || name.indexOf('filters') === 0) {
                    params.delete(name);
                }
            });
            _.each(this.filters, function (value, name) {
                _.each(_.isObject(value) ? value : [value], function (part, key) {
                    var isList = _.isArray(value);

                    if (part !== '' && part !== undefined) {
                        params.append(
                            'filters[' + name + ']' + (isList ? '[]' : _.isObject(value) ? '[' + key + ']' : ''),
                            part
                        );
                    }
                });
            });
            if (this.search) {
                params.set('search', this.search);
            }
            // Otherwise the standard filters would come back
            if (this.hasStandardFilters && _.isEmpty(this.filters)) {
                params.set('filters', '');
            }
            window.history.replaceState(window.history.state, '', url);
        }
    });
});
