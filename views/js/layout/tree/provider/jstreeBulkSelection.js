/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * Copyright (c) 2026 Open Assessment Technologies SA;
 */
/**
 * Bulk instance selection on the classic jsTree provider.
 */
define([
    'jquery',
    'lodash',
    'i18n',
    'uri',
    'context',
    'ui/resource/list',
    'ui/feedback',
    'css!ui/resource/css/selector.css',
    'css!layout/tree/provider/jstreeBulkSelection.css'
], function ($, _, __, uri, context, resourceListFactory, feedback) {
    'use strict';

    /**
     * @param {jQuery} $container
     * @param {Object} options - jstree provider options
     */
    return function createJstreeBulkSelection($container, options, serverParams, parseTreeResponse, applyPermissions) {
        var catalog = {};
        var classMembers = {};
        // Only classes whose full membership is known (fetched from the
        // server, or verified against the loaded tree count) may be
        // reported as fully selected and cover their items.
        var completeClassMembers = {};
        var classParents = {};
        var classLabels = {};
        var classMembersComplete = {};
        var selectionVersion = 0;
        var loading = false;
        var activeLoad = null;
        var summary = null;
        var classSummary = null;
        var $clearControl = null;
        var actionManagerRef = null;
        var lastNodeContext = {};
        var lastNodeContextStale = false;
        var disabledContentActions = {};
        var multiSelectDisableThreshold = 2;
        //persistent override: an export form is loaded in the content block
        var actionContentVisible = false;
        var actionContentOwner = 0;
        //temporary override: a move/copy destination selector is loaded in the
        //content block, cleared as soon as the tree reload settles
        var tempContentVisible = false;

        function getClassMeta($instanceLi) {
            var $classLi = $instanceLi.parent().closest('li.node-class').first();
            var classUri = '';
            var classLabel = '';

            if ($classLi.length) {
                classUri = $classLi.data('uri') || $classLi.attr('id') || '';
                if ($classLi.attr('id')) {
                    try {
                        classUri = uri.decode($classLi.attr('id'));
                    } catch (e) {
                        // keep data-uri fallback
                    }
                }
                var $classAnchor = $classLi.children('a').first();
                classLabel = $.trim($classAnchor.attr('title') || $classAnchor.text());
            }

            return {
                classUri: classUri,
                classLabel: classLabel,
                classSignature: $classLi.data('signature')
            };
        }

        function getBulkSelection() {
            return _.values(catalog);
        }

        function getNodeContextUri(nodeContext) {
            return nodeContext && (nodeContext.uri || nodeContext.id || nodeContext.classUri);
        }

        function getEncodedUri(value) {
            if (!_.isString(value)) {
                return value;
            }
            try {
                return uri.encode(value);
            } catch (e) {
                return value;
            }
        }

        // Completion events and action payloads mix raw resource URIs with the
        // encoded DOM ids used by the tree markup: normalize both back to the
        // raw key form used by the catalog.
        function getCatalogKey(value) {
            if (!_.isString(value)) {
                return value;
            }
            if (catalog[value]) {
                return value;
            }
            try {
                var decoded = uri.decode(value);
                if (decoded && (catalog[decoded] || classMembers[decoded])) {
                    return decoded;
                }
            } catch (e) {
                // keep the original value
            }
            return value;
        }

        // A deletion reported while a class load is in flight can arrive as the
        // encoded DOM id of a resource that is only staged by that load (it is
        // not in the catalog yet): resolve it against the pending load's own
        // identities before comparing.
        function getPendingLoadKey(load, value) {
            if (!load || !_.isString(value)) {
                return null;
            }
            var candidates = [value];
            try {
                var decoded = uri.decode(value);
                if (decoded && decoded !== value) {
                    candidates.push(decoded);
                }
            } catch (e) {
                // keep the original value
            }
            var encoded = getEncodedUri(value);
            if (encoded !== value) {
                candidates.push(encoded);
            }
            return _.find(candidates, function (candidate) {
                if (candidate === load.classUri) {
                    return true;
                }
                return (load.stagedUris && load.stagedUris[candidate]) ||
                       (load.queued && load.queued[candidate]);
            }) || null;
        }

        function getValidLastNodeContext() {
            if (lastNodeContextStale) {
                return {};
            }
            return lastNodeContext;
        }

        function getActionContext(nodeContext) {
            if (nodeContext) {
                lastNodeContext = nodeContext;
                lastNodeContextStale = false;
                // A row selection publishes this tree's context through
                // change.taotree: it takes over the action bar the same way a
                // checkbox change does.
                if (actionManagerRef) {
                    actionManagerRef._bulkSelectionOwner = $container[0];
                }
            }
            var selection = getBulkSelection();
            var actionContext;

            if (selection.length === 1) {
                // Preserve the tree-provider convention (see jstree onselect):
                // `uri`/`classUri` carry the encoded DOM ids — the delete
                // completion re-uses actionContext.uri as the `removenode`
                // DOM id — while `id` stays the raw resource URI used by the
                // request payloads.
                actionContext = _.assign({}, selection[0], {
                    uri: getEncodedUri(selection[0].uri),
                    classUri: getEncodedUri(selection[0].classUri)
                });
            } else {
                actionContext = selection.length ? selection : getValidLastNodeContext();
            }
            actionContext.tree = $container[0];
            return actionContext;
        }

        function getSectionId() {
            return options.sectionId || context.section;
        }

        function getSectionPanel() {
            return $('#panel-' + getSectionId());
        }

        function getContentBlock() {
            return getSectionPanel().find('.content-block').first();
        }

        function getSummaryHost() {
            var $panel = getSectionPanel().find('.content-container').first();

            if (!$panel.length) {
                return $();
            }

            var $host = $panel.children('.bulk-selection-summary-host');
            if (!$host.length) {
                $host = $('<div class="bulk-selection-summary-host resource-selection-summary hidden" role="region" aria-live="polite"></div>');
                getContentBlock().before($host);
            }

            return $host;
        }

        function syncRightPanel() {
            var count = _.size(catalog);
            var $host = getSummaryHost();
            var $contentBlock = getContentBlock();

            if (!$host.length) {
                return;
            }

            if (count > 0 && !actionContentVisible && !tempContentVisible) {
                $host.removeClass('hidden');
                $contentBlock.addClass('bulk-selection-content-hidden');
            } else {
                $host.addClass('hidden');
                $contentBlock.removeClass('bulk-selection-content-hidden');
            }
        }

        function syncContentActions() {
            var count = _.size(catalog);
            var disableInstanceTabs = count >= multiSelectDisableThreshold;

            if (!actionManagerRef || !_.isFunction(actionManagerRef.getBy)) {
                return;
            }

            getSectionPanel().find('.content-action-bar .action[data-context="instance"]').each(function () {
                var action = actionManagerRef.getBy(this.id);

                if (!action || action.multiple) {
                    return;
                }

                if (disableInstanceTabs) {
                    if (!action.state.disabled) {
                        disabledContentActions[action.id] = true;
                        action.state.disabled = true;
                    }
                    if (action.state.active) {
                        action.state.active = false;
                    }
                } else if (disabledContentActions[action.id]) {
                    action.state.disabled = false;
                    delete disabledContentActions[action.id];
                }
            });

            actionManagerRef.updateState();
        }

        function restrictTreeActions(actionContext) {
            var allowedBindings = [
                'removeNode', 'removeNodes', 'deleteItem', 'deleteItemClass',
                'duplicateNode', 'bulkDuplicate', 'copyTo', 'copyClassTo', 'moveTo', 'export'
            ];

            if (!_.size(catalog) || !actionContext || actionContext.tree !== $container[0]) {
                return;
            }
            getSectionPanel().find('.tree-action-bar .action').each(function () {
                var action = actionManagerRef.getBy(this.id);
                //export actions keep their legacy load binding on purpose:
                //preserve every *export* action instead of only item-export
                if (action && !/(^|-)export(-|$)/i.test(action.id) && !_.includes(allowedBindings, action.binding)) {
                    return action.state.hidden = true;
                }
            });
        }

        function emitChange(userDriven) {
            if (actionManagerRef && _.isEmpty(catalog)) {
                actionManagerRef.updateContext({});
            }
            if ($clearControl) {
                $clearControl.prop('hidden', _.isEmpty(catalog));
            }
            $container.trigger('bulkselectionchange', [getBulkSelection()]);
            if (actionManagerRef) {
                var owner = actionManagerRef._bulkSelectionOwner;
                var ownsActionBar = !owner || owner === $container[0];

                if (userDriven) {
                    actionManagerRef._bulkSelectionOwner = $container[0];
                }

                // A background change in a tree that does not own the action bar
                // reconciles its catalog but must not republish its context over
                // the active one, touch the shared summary or content actions,
                // or hide the summary the owning tree relies on.
                if (!userDriven && !ownsActionBar) {
                    return;
                }

                // The summary must be in place before the context is published:
                // the contextchange listener runs synchronously and relies on
                // the visible summary to keep the mounted form.
                if (!summary) {
                    initSummary();
                }
                if (summary) {
                    updateSummary();
                }
                syncRightPanel();

                var actionContext = getActionContext();
                actionManagerRef.updateContext(actionContext);
                restrictTreeActions(actionContext);
                syncContentActions();
                return;
            }

            if (!summary) {
                initSummary();
            }
            if (summary) {
                updateSummary();
            }
            syncRightPanel();
        }

        function getNodeLabel($li) {
            var $anchor = $li.children('a').first();
            return $.trim($anchor.attr('title') || $anchor.text());
        }

        function ensureCheckbox($li) {
            var $anchor = $li.children('a').first();
            var $checkbox = $li.children('input.bulk-select-checkbox');

            $anchor.addClass('bulk-selectable');

            // The raw label is an anonymous flex item that cannot shrink, which
            // would push the checkbox out of the row for long labels. Wrap it in
            // a shrinkable, truncating flex item instead.
            if (!$anchor.children('.bulk-select-label').length) {
                $anchor
                    .contents()
                    .filter(function () {
                        return this.nodeType === 3 && $.trim(this.nodeValue);
                    })
                    .wrap('<span class="bulk-select-label"></span>');
            }

            // The checkbox must be a sibling of the anchor: interactive elements
            // are not allowed inside an <a>, and both controls must stay
            // independently focusable.
            if (!$checkbox.length) {
                // Include the node label: a bare "Select resource" name is not
                // distinguishable when tabbing through the tree (WCAG 2.1).
                $checkbox = $('<input type="checkbox" class="bulk-select-checkbox"/>')
                    .attr('aria-label', __('Select resource %s', getNodeLabel($li) || __('resource')))
                    .attr('tabindex', '-1');
                $anchor.after($checkbox);
            }

            $checkbox.attr('tabindex', '-1');

            return $checkbox;
        }

        function isInClass(childUri, classUri) {
            var visited = {};
            while (childUri && !visited[childUri]) {
                if (childUri === classUri) {
                    return true;
                }
                visited[childUri] = true;
                childUri = classParents[childUri];
            }
            return false;
        }

        function getLoadedClassMembers($class) {
            var $list = $class.children('ul').first();
            var $instances = $list.children('li.node-instance');
            var count = $class.attr('data-count');
            var members = [];
            var complete = true;

            if (!$list.length) {
                return $class.hasClass('leaf') ? members : null;
            }
            if ($list.children('li.more').length ||
                (count !== undefined && Number(count) !== $instances.length) ||
                (count === undefined && $instances.length)) {
                return null;
            }
            $instances.not('.private').each(function () {
                var itemUri = $(this).data('uri');
                if (!itemUri) {
                    complete = false;
                } else {
                    members.push(itemUri);
                }
            });
            $list.children('li.node-class:not(.private)').each(function () {
                var childMembers = getLoadedClassMembers($(this));
                if (childMembers === null) {
                    complete = false;
                } else {
                    members = members.concat(childMembers);
                }
            });
            return complete ? _.uniq(members) : null;
        }

        function syncDom() {
            classMembersComplete = {};

            $container.find('li.node-class:not(.private)').each(function () {
                var $class = $(this);
                var classUri = $class.data('uri');
                var parentUri = $class.parent().closest('li.node-class').data('uri');
                var members;
                var $anchor = $class.children('a').first();
                if (classUri) {
                    classLabels[classUri] = $.trim($anchor.attr('title') || $anchor.text());
                }
                if (classUri && parentUri) {
                    classParents[classUri] = parentUri;
                }
                if (classUri) {
                    members = getLoadedClassMembers($class);
                    classMembersComplete[classUri] = members !== null;
                    if (members !== null) {
                        classMembers[classUri] = members;
                        completeClassMembers[classUri] = true;
                    } else {
                        // The DOM view is partial, so it cannot replace the cached
                        // membership. But an authoritative count that contradicts
                        // the cache (e.g. a resource was added beyond the loaded
                        // page) invalidates the cached membership: the class
                        // checkbox is then recomputed from the visible selection
                        // instead of claiming a stale complete state. Selected
                        // resource ids are kept.
                        var cachedCount = _.isArray(classMembers[classUri]) ? classMembers[classUri].length : null;
                        var declaredCount = $class.attr('data-count');
                        // The server count covers only direct instances: when the
                        // traversal cached a recursive membership (known subclasses),
                        // the two counts legitimately differ and must not be compared.
                        var hasKnownSubclasses = _.some(classParents, function (parentUri) {
                            return parentUri === classUri;
                        });
                        if (cachedCount !== null && !hasKnownSubclasses && declaredCount !== undefined &&
                            !_.isNaN(Number(declaredCount)) && Number(declaredCount) !== cachedCount) {
                            delete classMembers[classUri];
                        }
                    }
                }
            });

            $container.find('li.node-instance:not(.private)').each(function () {
                var $li = $(this);
                var itemUri = $li.data('uri');
                var parentUri = $li.parent().closest('li.node-class').data('uri');

                if (!itemUri) {
                    return;
                }

                _.forEach(classMembers, function (members, classUri) {
                    if (isInClass(parentUri, classUri) && !_.includes(members, itemUri)) {
                        members.push(itemUri);
                    }
                });
                ensureCheckbox($li).prop('checked', !!catalog[itemUri]).prop('disabled', loading);
            });

            $container.find('li.node-class:not(.private)').each(function () {
                var $class = $(this);
                var classUri = $class.data('uri');
                var members = classMembers[classUri];
                var selectedCount = members ? _.filter(members, function (itemUri) {
                    return !!catalog[itemUri];
                }).length : _.filter(catalog, function (item) {
                    return isInClass(item.classUri, classUri);
                }).length;
                var checked = members && members.length > 0
                    ? selectedCount === members.length
                    : !!catalog[classUri];

                ensureCheckbox($class)
                    .attr('aria-label', __('Select class %s', classLabels[classUri] || getNodeLabel($class) || __('class')))
                    .prop('checked', checked)
                    .prop('indeterminate', selectedCount > 0 && !checked)
                    .prop('disabled', loading);
            });
        }

        function invalidateClassCache(classUri) {
            if (classUri) {
                delete classMembers[classUri];
                delete classMembersComplete[classUri];
            }
        }

        function syncCatalogWithLoadedTree() {
            var loadedUris = {};
            var parentClassByUri = {};
            var changed = false;
            var moved = false;
            var removedContext = false;

            $container.find('li.node-instance:not(.private)').each(function () {
                var nodeUri = $(this).data('uri');
                if (nodeUri) {
                    loadedUris[nodeUri] = true;
                    parentClassByUri[nodeUri] = $(this).parent().closest('li.node-class').data('uri') || '';
                }
            });

            _.forEach(_.keys(catalog), function (itemUri) {
                var item = catalog[itemUri];
                var classUri = item && item.classUri;
                var knownMembers = classMembers[classUri];

                // Explicitly selected empty classes are resources in their own
                // right; instance membership cannot determine their existence.
                if (item.type === 'class') {
                    return;
                }

                if (loadedUris[itemUri]) {
                    var currentClassUri = parentClassByUri[itemUri];
                    if (classUri && currentClassUri && currentClassUri !== classUri) {
                        // The resource moved to another class. The cached membership
                        // of both classes is no longer trustworthy: invalidate the
                        // caches instead of replacing full membership from partial
                        // views, and keep the selection entry pointing at the new
                        // class.
                        invalidateClassCache(classUri);
                        invalidateClassCache(currentClassUri);
                        item.classUri = currentClassUri;
                        item.classLabel = classLabels[currentClassUri] || item.classLabel;
                        moved = true;
                    }
                    return;
                }
                if (classUri && classMembersComplete[classUri] && _.isArray(knownMembers) &&
                    !_.includes(knownMembers, itemUri)) {
                    delete catalog[itemUri];
                    changed = true;
                    if (matchesContextUri(itemUri)) {
                        removedContext = true;
                    }
                }
            });

            if (changed || moved) {
                // Pending class-load results captured before this reconciliation
                // must not restore resources the reconciliation removed.
                selectionVersion++;
                if (removedContext) {
                    lastNodeContextStale = true;
                }
                syncDom();
                changed = true;
            }

            return changed;
        }

        function syncDomAndSummary() {
            syncDom();
            if (syncCatalogWithLoadedTree()) {
                emitChange();
                return;
            }
            if (summary) {
                updateSummary();
            }
        }

        function removeSelectedResource(itemUri) {
            var item = catalog[itemUri];
            var classUri = item && item.type === 'instance' ? item.classUri : itemUri;
            delete catalog[itemUri];
            _.forEach(catalog, function (selectedItem, selectedUri) {
                if (selectedItem.type === 'class' &&
                    (isInClass(classUri, selectedUri) || _.includes(classMembers[selectedUri] || [], itemUri))) {
                    delete catalog[selectedUri];
                }
            });
        }

        function setSelected($li, selected) {
            var itemUri = $li.data('uri');
            var label;
            var classMeta;

            if (!itemUri || $li.hasClass('private')) {
                return;
            }

            clearContentReveal();
            label = $.trim($li.children('a').first().attr('title') || $li.children('a').first().text());
            classMeta = getClassMeta($li);

            if (selected) {
                catalog[itemUri] = {
                    id: itemUri,
                    uri: itemUri,
                    signature: $li.data('signature'),
                    rootClassUri: options.rootClassUri,
                    label: label,
                    type: 'instance',
                    classUri: classMeta.classUri,
                    classLabel: classMeta.classLabel,
                    classSignature: classMeta.classSignature
                };
            } else {
                removeSelectedResource(itemUri);
            }

            syncDom();
            emitChange(true);
        }

        function loadClassSelection(classUri, classLabel, load, classSignature) {
            var resources = {};
            var memberships = {};
            var parents = {};
            var labels = {};
            var signatures = {};
            var completed = {};
            var stagedPermissions = [];
            var pageSize = 30;
            signatures[classUri] = classSignature;

            function decodeLabel(label) {
                var textarea = document.createElement('textarea');
                textarea.innerHTML = label || '';
                return textarea.value;
            }

            function loadClass(currentUri, currentLabel, ancestors) {
                var result = $.Deferred();
                var members = [];
                var childClasses = [];
                var seen = {};
                var seenClasses = {};
                var path = _.assign({}, ancestors);

                if (path[currentUri]) {
                    return result.reject().promise();
                }
                if (completed[currentUri]) {
                    return result.resolve(memberships[currentUri]).promise();
                }
                labels[currentUri] = currentLabel;
                path[currentUri] = true;

                function loadChildren(index) {
                    if (load && load.aborted) {
                        result.reject();
                        return;
                    }
                    if (index >= childClasses.length) {
                        memberships[currentUri] = _.uniq(members);
                        completed[currentUri] = true;
                        result.resolve(memberships[currentUri]);
                        return;
                    }
                    var child = childClasses[index];
                    parents[child.uri] = currentUri;
                    if (load) {
                        load.queued[child.uri] = true;
                    }
                    loadClass(child.uri, child.label, path)
                        .done(function (childMembers) {
                            members = members.concat(childMembers);
                            loadChildren(index + 1);
                        })
                        .fail(function () { result.reject(); });
                }

                function loadPage(offset) {
                    if (load && load.aborted) {
                        result.reject();
                        return;
                    }
                    var params = _.assign({}, serverParams || options.serverParameters || {}, {
                        classUri: currentUri,
                        hideInstances: 0,
                        filter: '*',
                        offset: offset,
                        limit: pageSize
                    });
                    delete params.selected;
                    delete params.loadNode;

                    var request = $.ajax({
                        url: options.url,
                        type: 'GET',
                        dataType: 'json',
                        data: params,
                        timeout: 30000
                    });
                    if (load) {
                        load.jqXHR = request;
                    }
                    request.done(function (response) {
                        var tree;
                        if (load && load.aborted) {
                            result.reject();
                            return;
                        }
                        if (!response || response.error) {
                            result.reject();
                            return;
                        }
                        try {
                            // Permission data is staged on the parsed tree instead of
                            // being written to the shared store right away: a load
                            // that ends up superseded must not overwrite newer rights.
                            tree = _.isFunction(parseTreeResponse) ?
                                parseTreeResponse(response, true) : (response.tree || response);
                        } catch (error) {
                            result.reject();
                            return;
                        }
                        if (tree && tree.permissions) {
                            stagedPermissions.push(tree.permissions);
                            delete tree.permissions;
                        }
                        var nodes = _.isArray(tree) ? tree : tree && tree.children;
                        if (tree && tree.type === 'class' && !nodes) {
                            nodes = [];
                        }
                        if (!_.isArray(nodes)) {
                            result.reject();
                            return;
                        }

                        var instances = _.filter(nodes, {type: 'instance'});
                        var invalid = _.some(instances, function (node) {
                            var attributes = node.attributes || {};
                            var itemUri = attributes['data-uri'];
                            if (!itemUri || seen[itemUri]) {
                                return true;
                            }
                            seen[itemUri] = true;
                            if (/(^|\s)private(\s|$)/.test(attributes.class || '')) {
                                return false;
                            }
                            resources[itemUri] = {
                                id: itemUri,
                                uri: itemUri,
                                signature: attributes['data-signature'],
                                rootClassUri: options.rootClassUri,
                                label: decodeLabel(node.data),
                                type: 'instance',
                                classUri: currentUri,
                                classLabel: currentLabel,
                                classSignature: signatures[currentUri]
                            };
                            members.push(itemUri);
                            return false;
                        });
                        if (invalid) {
                            result.reject();
                            return;
                        }

                        _.forEach(_.filter(nodes, {type: 'class'}), function (node) {
                            var attributes = node.attributes || {};
                            if (!attributes['data-uri']) {
                                invalid = true;
                            } else if (seenClasses[attributes['data-uri']]) {
                                // The same subclass can appear across pages of
                                // the total-node slice; queue it only once.
                                return;
                            } else if (!/(^|\s)private(\s|$)/.test(attributes.class || '')) {
                                seenClasses[attributes['data-uri']] = true;
                                childClasses.push({
                                    uri: attributes['data-uri'],
                                    label: decodeLabel(node.data),
                                    signature: attributes['data-signature']
                                });
                                signatures[attributes['data-uri']] = attributes['data-signature'];
                            }
                        });
                        if (invalid) {
                            result.reject();
                        } else if (instances.length === pageSize) {
                            // The endpoint pages only direct instances: subclasses
                            // are returned in full on every page, so the total node
                            // count must not drive the continuation check.
                            loadPage(offset + pageSize);
                        } else {
                            loadChildren(0);
                        }
                        if (load) {
                            // Track the resources staged so far: a concurrent removal
                            // of one of them must invalidate this traversal. Keep the
                            // map shape (uri -> truthy) the invalidation check indexes.
                            load.stagedUris = _.assign({}, resources);
                        }
                    }).fail(function () { result.reject(); });
                }

                loadPage(0);
                return result.promise();
            }

            return loadClass(classUri, classLabel, {}).then(function () {
                return {
                    resources: resources,
                    memberships: memberships,
                    parents: parents,
                    labels: labels,
                    signatures: signatures,
                    permissions: stagedPermissions
                };
            });
        }

        function setClassSelected($class, selected) {
            var classUri = $class.data('uri');
            var classLabel = $.trim($class.children('a').first().attr('title') || $class.children('a').first().text());
            var version = selectionVersion;

            var load = {aborted: false, jqXHR: null, classUri: classUri, stagedUris: {}, queued: {}};

            if (!classUri || loading) {
                syncDom();
                return;
            }

            activeLoad = load;
            loading = true;
            syncDom();
            loadClassSelection(classUri, classLabel, load, $class.data('signature')).done(function (result) {
                if (version !== selectionVersion || load.aborted) {
                    return;
                }
                // Apply the staged permissions only now: the load succeeded and
                // passed the version check, just before the action context is
                // published by emitChange().
                if (applyPermissions && _.isArray(result.permissions)) {
                    _.forEach(result.permissions, function (permissionData) {
                        applyPermissions(permissionData);
                    });
                }
                _.assign(classMembers, result.memberships);
                _.forEach(result.memberships, function (members, classUri) {
                    completeClassMembers[classUri] = true;
                });
                _.assign(classParents, result.parents);
                _.assign(classLabels, result.labels);
                if (!selected) {
                    removeSelectedResource(classUri);
                }
                _.forEach(catalog, function (item, itemUri) {
                    if (item.type === 'class' && isInClass(itemUri, classUri)) {
                        delete catalog[itemUri];
                    }
                });
                if (selected && !result.memberships[classUri].length) {
                    catalog[classUri] = {
                        id: classUri,
                        uri: classUri,
                        signature: $class.data('signature'),
                        rootClassUri: options.rootClassUri,
                        label: classLabel,
                        type: 'class',
                        classUri: classUri,
                        classLabel: classLabels[classParents[classUri]] || ''
                    };
                }
                if (selected && result.memberships[classUri].length) {
                    catalog[classUri] = {
                        id: classUri,
                        uri: classUri,
                        signature: $class.data('signature'),
                        rootClassUri: options.rootClassUri,
                        label: classLabel,
                        type: 'class',
                        classUri: classParents[classUri],
                        classLabel: classLabels[classParents[classUri]] || ''
                    };
                }
                _.forEach(result.memberships[classUri], function (itemUri) {
                    if (selected) {
                        catalog[itemUri] = result.resources[itemUri];
                    } else {
                        delete catalog[itemUri];
                    }
                });
                // Drop the content overrides only once the load actually
                // succeeded: a form opened while the request was pending (e.g.
                // an export form) must not be wiped by a failed selection, and
                // the summary must be restored before emitChange() publishes
                // the context (the contextchange listener keeps the mounted
                // form only while the summary is visible).
                clearContentReveal();
                emitChange(true);
            }).fail(function () {
                if (version === selectionVersion) {
                    feedback($('#feedback-box').length ? $('#feedback-box') : $container)
                        .error(__('Unable to select all resources in this class.'));
                }
            }).always(function () {
                // Release only the lock this load acquired, so a stale completion
                // cannot unlock a newer load.
                if (activeLoad === load) {
                    activeLoad = null;
                    loading = false;
                    syncDom();
                }
            });
        }

        function clearSelection() {
            selectionVersion++;
            clearContentReveal();
            catalog = {};
            if (activeLoad) {
                // Release the selection lock immediately and stop scheduling
                // requests for the invalidated traversal.
                activeLoad.aborted = true;
                if (activeLoad.jqXHR && _.isFunction(activeLoad.jqXHR.abort)) {
                    activeLoad.jqXHR.abort();
                }
                activeLoad = null;
            }
            loading = false;
            syncDom();
            emitChange(true);
        }

        function unselect(itemUri) {
            clearContentReveal();
            removeSelectedResource(itemUri);
            syncDom();
            emitChange(true);
        }

        function updateSummaryList(list, items, isClass) {
            if (!list || !list.is('rendered')) {
                return;
            }
            list.setNodes({});
            list.update({nodes: items, total: items.length});
            list.getElement().find('li').each(function (index) {
                var $anchor = $(this).children('a');
                var $icon = $anchor.children('span').first();
                var $text = $('<span class="selection-summary-item-text"></span>');
                $text.append($('<span class="selection-summary-item-label"></span>').text(items[index].label));
                if (!isClass && items[index].classLabel) {
                    $text.append(
                        $('<span class="selection-summary-item-class selection-summary-folder"></span>')
                            .text(items[index].classLabel)
                    );
                }
                $anchor.empty().append($icon, $text);
                if (isClass) {
                    var count = (classMembers[items[index].uri] || []).length;
                    $anchor.append($('<span class="selection-summary-class-count"></span>')
                        .text(count === 1 ? __('%d item', count) : __('%d items', count)));
                }
            });
        }

        function getIndividualTitle(count) {
            switch (getSectionId()) {
                case 'manage_items':
                    return __('Individual items (%d)', count);
                case 'manage_tests':
                    return __('Individual tests (%d)', count);
                case 'media_manager':
                    return __('Individual media (%d)', count);
            }
            switch (options.icon) {
                case 'item':
                    return __('Individual items (%d)', count);
                case 'test':
                    return __('Individual tests (%d)', count);
                case 'media':
                    return __('Individual media (%d)', count);
            }
            return __('Individual resources (%d)', count);
        }

        function getSelectionSummary() {
            var items = _.filter(getBulkSelection(), {type: 'instance'});
            var covered = {};
            var classes = _.filter(getBulkSelection(), {type: 'class'});

            _.forEach(classes, function (selectedClass) {
                _.forEach(classMembers[selectedClass.id] || [], function (itemUri) {
                    covered[itemUri] = true;
                });
                _.forEach(classParents, function (parentUri, childUri) {
                    if (isInClass(childUri, selectedClass.id)) {
                        _.forEach(classMembers[childUri] || [], function (itemUri) {
                            covered[itemUri] = true;
                        });
                    }
                });
            });

            _.forEach(classMembers, function (members, classUri) {
                if (completeClassMembers[classUri] && members.length &&
                    _.every(members, function (itemUri) { return !!catalog[itemUri]; })) {
                    if (_.some(classes, function (selectedClass) {
                        return selectedClass.id === classUri || isInClass(classUri, selectedClass.id);
                    })) {
                        return;
                    }
                    classes.push({
                        uri: classUri,
                        label: classLabels[classUri],
                        classLabel: classLabels[classParents[classUri]]
                    });
                    _.forEach(members, function (itemUri) { covered[itemUri] = true; });
                }
            });
            var individualItems = _.filter(items, function (item) { return !covered[item.uri]; });

            return {
                classes: classes,
                instances: individualItems,
                total: items.length
            };
        }

        function updateSummary() {
            var $host = getSummaryHost();
            var selection = getSelectionSummary();
            var classes = selection.classes;
            var individualItems = selection.instances;
            var resourceCount;

            switch (getSectionId()) {
                case 'manage_items':
                    resourceCount = selection.total === 1 ? __('%d item', selection.total) : __('%d items', selection.total);
                    break;
                case 'manage_tests':
                    resourceCount = selection.total === 1 ? __('%d test', selection.total) : __('%d tests', selection.total);
                    break;
                case 'media_manager':
                    resourceCount = __('%d media', selection.total);
                    break;
                default:
                    resourceCount = selection.total === 1 ? __('%d resource', selection.total) : __('%d resources', selection.total);
            }
            $host.find('.selection-summary-count').text(classes.length
                ? __('%s and %s', resourceCount, classes.length === 1
                    ? __('%d class', classes.length) : __('%d classes', classes.length))
                : resourceCount);
            $host.find('.selection-summary-classes-title').text(__('Classes (%d)', classes.length));
            $host.find('.selection-summary-title').text(getIndividualTitle(individualItems.length));
            $host.find('.selection-summary-classes').toggle(classes.length > 0);
            $host.find('.selection-summary-individual').toggle(individualItems.length > 0);
            $host.find('.selection-summary-classes').toggleClass('has-individual-items', individualItems.length > 0);

            updateSummaryList(summary, individualItems, false);
            updateSummaryList(classSummary, classes, true);
        }

        function initSummary() {
            var $host;

            if (summary) {
                return;
            }

            $host = getSummaryHost();
            if (!$host.length) {
                return;
            }

            $host.append(
                '<header class="section-header flex-container-full"><h2></h2></header>' +
                '<div class="main-container flex-container-main-form">' +
                    '<div class="data-container-wrapper flex-container-remaining">' +
                        '<section class="data-container selection-summary-panel">' +
                            '<header class="selection-summary-overview"><p class="selection-summary-count"></p></header>' +
                            '<div class="list-container selection-summary-classes">' +
                                '<div class="container-title"><h6 class="selection-summary-classes-title"></h6></div>' +
                                '<div class="container-content"></div>' +
                            '</div>' +
                            '<div class="list-container selection-summary-individual">' +
                                '<div class="container-title"><h6 class="selection-summary-title"></h6></div>' +
                                '<div class="container-content"></div>' +
                            '</div>' +
                        '</section>' +
                    '</div>' +
                '</div>'
            );
            $host.find('h2').text(__('Your selection'));
            summary = resourceListFactory($host.find('.selection-summary-individual .container-content'), {
                nodes: {nodes: [], total: 0},
                icon: options.icon || 'item',
                multiple: false,
                pageSize: 100000,
                preventSelection: function () { return true; }
            }).on('render', updateSummary);
            classSummary = resourceListFactory($host.find('.selection-summary-classes .container-content'), {
                nodes: {nodes: [], total: 0},
                icon: 'folder',
                multiple: false,
                preventSelection: function () { return true; }
            }).on('render', updateSummary);
            updateSummary();
            syncRightPanel();
        }

        function matchesContextUri(value) {
            var contextUri = getNodeContextUri(lastNodeContext);
            if (!value || !_.isString(contextUri)) {
                return false;
            }
            if (value === contextUri) {
                return true;
            }
            try {
                return uri.decode(contextUri) === value;
            } catch (e) {
                return false;
            }
        }

        function removeFromCatalogByNodes(nodes) {
            var changed = false;
            var removed = false;
            var removedContext = false;
            var affectsActiveLoad = false;
            _.forEach(_.castArray(nodes), function (node) {
                var itemUri = _.isString(node) ? node : node && (node.uri || node.id);
                if (!itemUri) {
                    return;
                }
                // A resolvable node proves a deletion happened, even when the
                // resource was not selected: an in-flight class load that staged
                // this resource must be invalidated as well.
                removed = true;
                itemUri = getCatalogKey(itemUri);
                var load = activeLoad;
                if (load && (itemUri === load.classUri ||
                    getPendingLoadKey(load, itemUri) ||
                    isInClass(itemUri, load.classUri) ||
                    isInClass(load.classUri, itemUri))) {
                    // The deletion touches the resource, the loading class or its
                    // subtree: the staged results can no longer be trusted.
                    affectsActiveLoad = true;
                }
                var removedUris = (classMembers[itemUri] || []).concat(itemUri);
                _.forEach(catalog, function (item, selectedUri) {
                    if (item.type === 'class' && isInClass(selectedUri, itemUri)) {
                        removedUris.push(selectedUri);
                    }
                });
                _.forEach(removedUris, function (removedUri) {
                    if (removedUri && catalog[removedUri]) {
                        delete catalog[removedUri];
                        changed = true;
                    }
                    if (removedUri && matchesContextUri(removedUri)) {
                        removedContext = true;
                    }
                    _.forEach(classMembers, function (members) {
                        _.remove(members, function (member) { return member === removedUri; });
                    });
                });
                if (itemUri && classMembers[itemUri]) {
                    delete classMembers[itemUri];
                    delete completeClassMembers[itemUri];
                }
                if (matchesContextUri(itemUri)) {
                    removedContext = true;
                }
            });
            if (removedContext) {
                lastNodeContextStale = true;
            }
            if (removed) {
                // Invalidate any pending load only when the deletion can affect
                // it (a staged/selected resource, the loading class or its
                // subtree): an unrelated deletion reported by the shared action
                // manager must not discard this tree's successful response.
                if (changed || affectsActiveLoad) {
                    selectionVersion++;
                }
            }
            if (changed) {
                // The deletion removed resources from the current selection:
                // drop the content overrides so the panel shows the updated
                // selection summary. A deletion that does not touch the
                // selection (e.g. an unrelated resource deleted while an
                // export form is open) keeps the overrides intact.
                clearContentReveal();
                syncDom();
                emitChange();
            }
        }

        /**
         * Detects selection callbacks raised by jquery.tree.js while its
         * reselect() operation restores the previous selection after a reload.
         *
         * @param {Object} [tree] - the jsTree instance given to onselect
         * @returns {Boolean}
         */
        function isReloadDrivenReselect(tree) {
            return !!(tree && tree.isReselecting);
        }

        function attach(treeCallbacks, actionManager) {
            var userOnparse = treeCallbacks.onparse;
            var userOnload = treeCallbacks.onload;
            var userOnselect = treeCallbacks.onselect;

            // The tree can be re-initialized on the same container while the
            // underlying jsTree instance is kept. Bind the action manager
            // listeners only once per manager so handlers do not stack.
            if (actionManagerRef !== actionManager) {
                actionManagerRef = actionManager;
                actionManager.on('contextchange', restrictTreeActions);
                actionManager.on('deleteItem deleteItemClass', onDeleted);
                actionManager.on('removeNodes', function (actionContext, nodes) {
                    // A removeNodes response must leave the submitting tree's
                    // catalog even if another tree owns the current context.
                    // The guard only decides which tree gets refreshed.
                    removeFromCatalogByNodes(nodes);
                    if (actionContext && actionContext.tree === $container[0] && nodes && nodes.length) {
                        $container.trigger('refresh.taotree');
                    }
                });
                actionManager.on('removeNode', function (actionContext, node) {
                    // Successful removeNode: the deleted URI must leave the
                    // selection. Failures and cancellations reject before any
                    // completion event, so the selection is preserved then.
                    removeFromCatalogByNodes(node || (actionContext && actionContext.uri));
                });
            }
            $clearControl = $container.next('.bulk-selection-clear-control');
            if (!$clearControl.length) {
                $clearControl = $('<div class="bulk-selection-clear-control txt-rgt" hidden></div>');
                $clearControl.append(
                    $('<a href="#" role="button"></a>').text(__('Clear selection'))
                );
                $container.after($clearControl);
            }
            $clearControl.prop('hidden', _.isEmpty(catalog))
                .off('.jstreeBulk')
                .on('click.jstreeBulk', 'a', function (e) {
                    e.preventDefault();
                    clearSelection();
                })
                .on('keydown.jstreeBulk', 'a', function (e) {
                    if (e.which === 32) {
                        e.preventDefault();
                        $(this).trigger('click');
                    }
                });

            treeCallbacks.onparse = function (html) {
                var $node = userOnparse.call(this, html);

                $node.filter('.node-instance:not(.private), .node-class:not(.private)')
                    .add($node.find('.node-instance:not(.private), .node-class:not(.private)')).each(function () {
                    ensureCheckbox($(this));
                });

                return $node;
            };

            // A real tree reload reselects the previously selected row BEFORE
            // the onload callback fires (jquery.tree.js "RESELECT PREVIOUSLY
            // SELECTED"). While the persistent export-form override is
            // mounted, that reload-driven reselection must neither republish
            // the bulk context (change.taotree) nor re-run the row actions:
            // controller/main.js replaces the mounted form with an empty
            // container on a multi-selection context change when the
            // selection summary is hidden by the override. Skipping the
            // reselect callback keeps the mounted form; a genuine user click
            // always runs with settings.selected === false and keeps the
            // full provider behavior.
            treeCallbacks.onselect = function (node, tree) {
                if (actionContentVisible && isReloadDrivenReselect(tree)) {
                    return false;
                }
                if (_.isFunction(userOnselect)) {
                    return userOnselect.apply(this, arguments);
                }
            };

            treeCallbacks.onload = function (tree) {
                userOnload.call(this, tree);
                syncDomAndSummary();
                initSummary();
                syncContentActions();
                // Restore the selection summary once the tree reload settles,
                // e.g. after a Move To / Copy To action yields the panel: the
                // temporary destination-selector reveal no longer applies. The
                // persistent export-form override is left untouched.
                tempContentVisible = false;
                syncRightPanel();
            };

            treeCallbacks.onopen = function () {
                _.defer(syncDomAndSummary);
            };

            $container
                .off('.jstreeBulk')
                .on('click.jstreeBulk', 'input.bulk-select-checkbox', function (e) {
                    e.stopPropagation();
                })
                .on('change.jstreeBulk', 'input.bulk-select-checkbox', function (e) {
                    e.stopPropagation();
                    var $li = $(this).closest('li');
                    if ($li.hasClass('node-class')) {
                        setClassSelected($li, this.checked);
                    } else {
                        setSelected($li, this.checked);
                    }
                })
                // Successful removeNode also fires this tree-level event with
                // the deleted URI: reconcile the catalog with it as well.
                .off('removenode.taotree.jstreeBulk')
                .on('removenode.taotree.jstreeBulk', function (e, data) {
                    removeFromCatalogByNodes(data && data.id);
                });

            // Move To / Copy To render their destination selector inside the
            // content block. Reveal the block when such an action opens its
            // selector, without clearing the selection; the summary is restored
            // by syncRightPanel() once the action yields the panel.
            getSectionPanel()
                .off('click.jstreeBulkReveal')
                .on('click.jstreeBulkReveal', '.tree-action-bar .action', function () {
                    var action = actionManagerRef && actionManagerRef.getBy &&
                        actionManagerRef.getBy(this.id);

                    if (action && _.includes(['moveTo', 'copyTo', 'copyClassTo'], action.binding)) {
                        revealActionContent();
                    }
                });

            function onDeleted(actionContext, nodes) {
                if (actionContext && actionContext.tree && actionContext.tree !== $container[0]) {
                    return;
                }
                removeFromCatalogByNodes(nodes || actionContext);
            }

            $container.data('jstreeBulkSelection', {
                getBulkSelection: getBulkSelection,
                getSelectionSummary: getSelectionSummary,
                clearSelection: clearSelection,
                unselect: unselect,
                removeSelected: removeFromCatalogByNodes,
                showActionContent: showActionContent,
                restoreSelectionSummary: restoreSelectionSummary,
                afterNodesLoaded: syncDomAndSummary
            });
        }

        function showActionContent() {
            actionContentOwner++;
            actionContentVisible = true;
            getSummaryHost().addClass('hidden');
            getContentBlock().removeClass('bulk-selection-content-hidden');

            return actionContentOwner;
        }

        function restoreSelectionSummary(owner) {
            if (owner !== undefined && owner !== actionContentOwner) {
                return false;
            }

            actionContentOwner++;
            actionContentVisible = false;
            tempContentVisible = false;
            syncRightPanel();

            return true;
        }

        /**
         * Temporarily reveals the content block for a move/copy destination
         * selector. Unlike the persistent export-form override, this is
         * cleared by treeCallbacks.onload()/syncRightPanel() once the tree
         * reload settles, restoring the selection summary.
         */
        function revealActionContent() {
            actionContentOwner++;
            actionContentVisible = false;
            tempContentVisible = true;
            getSummaryHost().addClass('hidden');
            getContentBlock().removeClass('bulk-selection-content-hidden');
        }

        /**
         * Drops both overrides: the next syncRightPanel() call decides what
         * the right panel shows.
         */
        function clearContentReveal() {
            actionContentOwner++;
            actionContentVisible = false;
            tempContentVisible = false;
        }

        return {
            enabled: true,
            getActionContext: getActionContext,
            attach: attach,
            reset: function (newOptions, newServerParams, newParseTreeResponse, newApplyPermissions) {
                // A repeated init reuses this helper: drop any stale selection
                // state and in-flight load before the new selection takes over.
                clearSelection();
                if (newOptions) {
                    options = newOptions;
                }
                if (newServerParams) {
                    serverParams = newServerParams;
                }
                if (newParseTreeResponse) {
                    parseTreeResponse = newParseTreeResponse;
                }
                if (typeof newApplyPermissions !== 'undefined') {
                    applyPermissions = newApplyPermissions;
                }
            }
        };
    };
});
