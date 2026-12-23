/**
 * Build the bulk deletion payload from explicitly selected resources.
 * Copyright (c) 2026 Open Assessment Technologies SA;
 */
define(['lodash'], function (_) {
    'use strict';

    return function buildBulkDeleteRequest(selection) {
        return {
            ids: _.map(selection, function (item) {
                return { id: item.id, signature: item.signature };
            }),
            classes: _.uniqBy(_.map(_.filter(selection, { type: 'class' }), function (item) {
                return { id: item.id, signature: item.signature };
            }), 'id')
        };
    };
});
