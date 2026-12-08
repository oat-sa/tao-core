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
    return function createJstreeBulkSelection($container, options, serverParams, parseTreeResponse) {
        var catalog = {};
        var classMembers = {};
        // Only classes whose full membership is known (fetched from the
        // server, or verified against the loaded tree count) may be
        // reported as fully selected and cover their items.
        var completeClassMembers = {};
        var classParents = {};
        var classLabels = {};
        var classSignatures = {};
        var selectionVersion = 0;
        var loading = false;
        var summary = null;
        var classSummary = null;
        var $clearControl = null;
        var actionManagerRef = null;
        var lastNodeContext = {};
        var disabledContentActions = {};
        var multiSelectDisableThreshold = 2;
        var actionContentVisible = false;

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

            return {classUri: classUri, classLabel: classLabel};
        }

        function getBulkSelection() {
            return _.values(catalog);
        }

        function getActionContext(nodeContext) {
            if (nodeContext) {
                lastNodeContext = nodeContext;
            }
            var selection = getBulkSelection();
            var actionContext = selection.length === 1 ? selection[0] :
                selection.length ? selection : lastNodeContext;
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

            if (count > 0 && !actionContentVisible) {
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
                'duplicateNode', 'copyTo', 'copyClassTo', 'moveTo', 'export'
            ];

            if (!_.size(catalog) || !actionContext || actionContext.tree !== $container[0]) {
                return;
            }
            getSectionPanel().find('.tree-action-bar .action').each(function () {
                var action = actionManagerRef.getBy(this.id);
                if (action && !_.includes(allowedBindings, action.binding)) {
                    return action.state.hidden = true;
                }
            });
        }

        function emitChange() {
            if ($clearControl) {
                $clearControl.prop('hidden', _.isEmpty(catalog));
            }
            $container.trigger('bulkselectionchange', [getBulkSelection()]);
            if (actionManagerRef) {
                var actionContext = getActionContext();
                actionManagerRef.updateContext(actionContext);
                restrictTreeActions(actionContext);
            }
            if (!summary) {
                initSummary();
            }
            if (summary) {
                updateSummary();
            }
            syncRightPanel();
            syncContentActions();
        }

        function ensureCheckbox($li) {
            var $anchor = $li.children('a').first();
            var $checkbox = $anchor.children('input.bulk-select-checkbox');

            $anchor.addClass('bulk-selectable');
            if (!$checkbox.length) {
                $checkbox = $('<input type="checkbox" class="bulk-select-checkbox"/>')
                    .attr('aria-label', __('Select resource'));
                $anchor.append($checkbox);
            }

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
            $container.find('li.node-class:not(.private)').each(function () {
                var $class = $(this);
                var classUri = $class.data('uri');
                var parentUri = $class.parent().closest('li.node-class').data('uri');
                var members;
                var $anchor = $class.children('a').first();
                if (classUri) {
                    classLabels[classUri] = $.trim($anchor.attr('title') || $anchor.text());
                    if ($class.data('signature')) {
                        classSignatures[classUri] = $class.data('signature');
                    }
                }
                if (classUri && parentUri) {
                    classParents[classUri] = parentUri;
                }
                if (classUri && !_.has(classMembers, classUri)) {
                    members = getLoadedClassMembers($class);
                    if (members !== null) {
                        classMembers[classUri] = members;
                        completeClassMembers[classUri] = true;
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
                var checked = !!members && members.length > 0 && selectedCount === members.length;

                ensureCheckbox($class)
                    .attr('aria-label', __('Select class'))
                    .prop('checked', checked)
                    .prop('indeterminate', selectedCount > 0 && !checked)
                    .prop('disabled', loading);
            });
        }

        function syncDomAndSummary() {
            syncDom();
            if (summary) {
                updateSummary();
            }
        }

        function setSelected($li, selected) {
            var itemUri = $li.data('uri');
            var label;
            var classMeta;

            if (!itemUri || $li.hasClass('private')) {
                return;
            }

            actionContentVisible = false;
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
                    classLabel: classMeta.classLabel
                };
            } else {
                delete catalog[itemUri];
            }

            syncDom();
            emitChange();
        }

        function loadClassSelection(classUri, classLabel) {
            var resources = {};
            var memberships = {};
            var parents = {};
            var labels = {};
            var completed = {};
            var pageSize = 30;

            function decodeLabel(label) {
                var textarea = document.createElement('textarea');
                textarea.innerHTML = label || '';
                return textarea.value;
            }

            function loadClass(currentUri, currentLabel, ancestors) {
                var result = $.Deferred();
                var members = [];
                var childClasses = [];
                var seenChildClasses = {};
                var seen = {};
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
                    if (index >= childClasses.length) {
                        memberships[currentUri] = _.uniq(members);
                        completed[currentUri] = true;
                        result.resolve(memberships[currentUri]);
                        return;
                    }
                    var child = childClasses[index];
                    parents[child.uri] = currentUri;
                    loadClass(child.uri, child.label, path)
                        .done(function (childMembers) {
                            members = members.concat(childMembers);
                            loadChildren(index + 1);
                        })
                        .fail(function () { result.reject(); });
                }

                function loadPage(offset) {
                    var params = _.assign({}, serverParams || options.serverParameters || {}, {
                        classUri: currentUri,
                        hideInstances: 0,
                        filter: '*',
                        offset: offset,
                        limit: pageSize
                    });
                    delete params.selected;
                    delete params.loadNode;

                    $.ajax({
                        url: options.url,
                        type: 'GET',
                        dataType: 'json',
                        data: params,
                        timeout: 30000
                    }).done(function (response) {
                        var tree;
                        if (!response || response.error) {
                            result.reject();
                            return;
                        }
                        try {
                            tree = _.isFunction(parseTreeResponse) ?
                                parseTreeResponse(response) : (response.tree || response);
                        } catch (error) {
                            result.reject();
                            return;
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
                                classLabel: currentLabel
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
                            } else if (!/(^|\s)private(\s|$)/.test(attributes.class || '') &&
                                !seenChildClasses[attributes['data-uri']]) {
                                seenChildClasses[attributes['data-uri']] = true;
                                childClasses.push({
                                    uri: attributes['data-uri'],
                                    label: decodeLabel(node.data)
                                });
                                if (attributes['data-signature']) {
                                    classSignatures[attributes['data-uri']] = attributes['data-signature'];
                                }
                            }
                        });
                        if (invalid) {
                            result.reject();
                        } else if (nodes.length === pageSize) {
                            // Pages mix class and instance nodes, so page
                            // on the total node count, not only instances.
                            loadPage(offset + pageSize);
                        } else {
                            loadChildren(0);
                        }
                    }).fail(function () { result.reject(); });
                }

                loadPage(0);
                return result.promise();
            }

            return loadClass(classUri, classLabel, {}).then(function () {
                return {resources: resources, memberships: memberships, parents: parents, labels: labels};
            });
        }

        function setClassSelected($class, selected) {
            var classUri = $class.data('uri');
            var classLabel = $.trim($class.children('a').first().attr('title') || $class.children('a').first().text());
            var version = selectionVersion;

            if (!classUri || loading) {
                syncDom();
                return;
            }

            actionContentVisible = false;
            loading = true;
            syncDom();
            loadClassSelection(classUri, classLabel).done(function (result) {
                if (version !== selectionVersion) {
                    return;
                }
                _.assign(classMembers, result.memberships);
                _.forEach(result.memberships, function (members, classUri) {
                    completeClassMembers[classUri] = true;
                });
                _.assign(classParents, result.parents);
                _.assign(classLabels, result.labels);
                _.forEach(result.memberships[classUri], function (itemUri) {
                    if (selected) {
                        catalog[itemUri] = result.resources[itemUri];
                    } else {
                        delete catalog[itemUri];
                    }
                });
                emitChange();
            }).fail(function () {
                if (version === selectionVersion) {
                    feedback($('#feedback-box').length ? $('#feedback-box') : $container)
                        .error(__('Unable to select all resources in this class.'));
                }
            }).always(function () {
                loading = false;
                syncDom();
            });
        }

        function clearSelection() {
            selectionVersion++;
            actionContentVisible = false;
            catalog = {};
            syncDom();
            emitChange();
        }

        function unselect(itemUri) {
            actionContentVisible = false;
            delete catalog[itemUri];
            syncDom();
            emitChange();
        }

        function updateSummaryList(list, items) {
            if (!list || !list.is('rendered')) {
                return;
            }
            list.setNodes([]);
            list.update({nodes: items, total: items.length});
            list.getElement().find('li').each(function (index) {
                var $anchor = $(this).children('a');
                var $icon = $anchor.children('span').first();
                var $text = $('<span class="selection-summary-item-text"></span>');
                $text.append($('<span class="selection-summary-item-label"></span>').text(items[index].label));
                if (items[index].classLabel) {
                    $text.append(
                        $('<span class="selection-summary-item-class selection-summary-folder"></span>')
                            .text(items[index].classLabel)
                    );
                }
                $anchor.empty().append($icon, $text);
            });
        }

        function getSelectionSummary() {
            var items = getBulkSelection();
            var covered = {};
            var classes = [];

            _.forEach(classMembers, function (members, classUri) {
                if (completeClassMembers[classUri] && members.length &&
                    _.every(members, function (itemUri) { return !!catalog[itemUri]; })) {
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

        function getMoveActionContext() {
            var items = getBulkSelection();
            var covered = {};
            var selectedClasses = [];

            _.forEach(classMembers, function (members, classUri) {
                if (completeClassMembers[classUri] && members.length &&
                    _.every(members, function (itemUri) { return !!catalog[itemUri]; })) {
                    selectedClasses.push(classUri);
                    _.forEach(members, function (itemUri) { covered[itemUri] = true; });
                }
            });

            // Keep only top-level selected classes: moving an ancestor already
            // moves its whole subtree, so descendant classes are redundant.
            selectedClasses = _.filter(selectedClasses, function (classUri) {
                return !_.some(selectedClasses, function (ancestorUri) {
                    return ancestorUri !== classUri && isInClass(classUri, ancestorUri);
                });
            });

            var classes = _.map(selectedClasses, function (classUri) {
                return {
                    id: classUri,
                    uri: classUri,
                    signature: classSignatures[classUri],
                    rootClassUri: options.rootClassUri,
                    label: classLabels[classUri],
                    classUri: classParents[classUri] || options.rootClassUri,
                    classLabel: classLabels[classParents[classUri]] || '',
                    type: 'class'
                };
            });

            var individualItems = _.filter(items, function (item) { return !covered[item.uri]; });

            return classes.concat(individualItems);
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

        function updateSummary() {
            var items = getBulkSelection();
            var $host = getSummaryHost();
            var selection = getSelectionSummary();
            var classes = selection.classes;
            var individualItems = selection.instances;

            $host.find('.selection-summary-count').text(__('%d resources', items.length));
            $host.find('.selection-summary-classes-title').text(__('Classes (%d)', classes.length));
            $host.find('.selection-summary-title').text(getIndividualTitle(individualItems.length));
            $host.find('.selection-summary-classes').toggle(classes.length > 0);
            $host.find('.selection-summary-individual').toggle(individualItems.length > 0);

            updateSummaryList(summary, individualItems);
            updateSummaryList(classSummary, classes);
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

        function removeFromCatalogByNodes(nodes) {
            var changed = false;
            actionContentVisible = false;
            _.forEach(_.castArray(nodes), function (node) {
                var itemUri = _.isString(node) ? node : node && (node.uri || node.id);
                var removedUris = (classMembers[itemUri] || [itemUri]).slice();
                _.forEach(removedUris, function (removedUri) {
                    if (removedUri && catalog[removedUri]) {
                        delete catalog[removedUri];
                        changed = true;
                    }
                    _.forEach(classMembers, function (members) {
                        _.remove(members, function (member) { return member === removedUri; });
                    });
                });
                if (itemUri && classMembers[itemUri]) {
                    delete classMembers[itemUri];
                    delete completeClassMembers[itemUri];
                }
            });
            if (changed) {
                selectionVersion++;
                syncDom();
                emitChange();
            }
        }

        function attach(treeCallbacks, actionManager) {
            var userOnparse = treeCallbacks.onparse;
            var userOnload = treeCallbacks.onload;

            actionManagerRef = actionManager;
            actionManager.on('contextchange', restrictTreeActions);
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

            treeCallbacks.onload = function (tree) {
                userOnload.call(this, tree);
                syncDom();
                initSummary();
                syncContentActions();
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
                });

            function onDeleted(actionContext, nodes) {
                if (actionContext && actionContext.tree && actionContext.tree !== $container[0]) {
                    return;
                }
                removeFromCatalogByNodes(nodes || actionContext);
            }

            actionManager.on('deleteItem deleteItemClass', onDeleted);
            actionManager.on('removeNodes', function (actionContext, nodes) {
                onDeleted(actionContext, nodes);
                if (actionContext && actionContext.tree === $container[0] && nodes && nodes.length) {
                    $container.trigger('refresh.taotree');
                }
            });

            $container.data('jstreeBulkSelection', {
                getBulkSelection: getBulkSelection,
                getSelectionSummary: getSelectionSummary,
                getMoveActionContext: getMoveActionContext,
                clearSelection: clearSelection,
                unselect: unselect,
                removeSelected: removeFromCatalogByNodes,
                showActionContent: function () {
                    actionContentVisible = true;
                    getSummaryHost().addClass('hidden');
                    getContentBlock().removeClass('bulk-selection-content-hidden');
                },
                hideActionContent: function () {
                    actionContentVisible = false;
                    syncRightPanel();
                    syncContentActions();
                },
                afterNodesLoaded: syncDomAndSummary
            });
        }

        return {
            enabled: true,
            getActionContext: getActionContext,
            attach: attach
        };
    };
});
