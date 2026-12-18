/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 *
 * Copyright (c) 2026 Open Assessment Technologies SA;
 */

/**
 * Builds the request payload for bulk export actions.
 *
 * The selected instances are sent the same way the export form submits them:
 * a JSON array of encoded URIs under the `instances` parameter, so the server
 * decodes them with `tao_helpers_Uri::decode` like any `instances_*` input.
 * The `uri`, `id` and `classUri` params stay raw, like the single-resource
 * tree actions already send them.
 *
 * @exports layout/actions/buildBulkExportRequest
 */
define(['lodash', 'uri'], function (_, uri) {
    'use strict';

    /**
     * @typedef {Object} BulkExportRequest
     * @property {String} uri - first selected instance URI (raw)
     * @property {String} id - first selected instance URI (raw)
     * @property {String} classUri - parent class URI of the first instance (raw)
     * @property {String} instances - JSON array of encoded instance URIs
     * @property {String} type - always 'instance'
     */

    /**
     * @param {Object|Object[]} actionContexts - single or multiple action contexts
     * @param {String} [actionContexts[].uri] - the instance URI (raw)
     * @param {String} [actionContexts[].id] - the instance URI (raw)
     * @param {String} [actionContexts[].rootClassUri] - root class URI
     * @param {String} [actionContexts[].classUri] - parent class URI
     * @param {String} [actionContexts[].type] - resource type, 'instance' expected
     * @returns {BulkExportRequest|null} the request payload, or null when nothing is selected
     */
    return function buildBulkExportRequest(actionContexts) {
        var contexts = _.castArray(actionContexts || []).filter(function (context) {
            return context && (context.type === 'instance' || !context.type) && (context.uri || context.id);
        });

        if (!contexts.length) {
            return null;
        }

        var uris = _.uniq(
            contexts.map(function (context) {
                return context.uri || context.id;
            })
        );

        var first = contexts[0];
        var classUri = first.classUri || first.rootClassUri || '';
        var firstUri = uris[0];

        return {
            uri: firstUri,
            id: firstUri,
            classUri: classUri,
            instances: encodeURIComponent(
                JSON.stringify(
                    uris.map(function (itemUri) {
                        return uri.encode(itemUri);
                    })
                )
            ),
            type: 'instance'
        };
    };
});
