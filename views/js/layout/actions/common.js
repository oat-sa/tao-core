/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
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
 * Copyright (c) 2014-2024 Open Assessment Technologies SA;
 */

/**
 * @author Bertrand Chevrier <bertrand@taotesting.com>
 */
define([
    'module',
    'jquery',
    'i18n',
    'lodash',
    'core/promise',
    'core/request',
    'core/dataProvider/request',
    'layout/section',
    'layout/actions/binder',
    'layout/actions/removeNodeRequestData',
    'layout/actions/buildBulkDeleteRequest',
    'layout/actions/buildBulkExportRequest',
    'layout/permissions',
    'provider/resources',
    'ui/destination/selector',
    'ui/taskQueueButton/standardButton',
    'ui/taskQueueButton/taskable',
    'uri',
    'ui/feedback',
    'ui/dialog/confirm',
    'ui/taskQueue/taskQueue'
], function (
    module,
    $,
    __,
    _,
    Promise,
    request,
    dataProviderRequest,
    section,
    binder,
    removeNodeRequestData,
    buildBulkDeleteRequest,
    buildBulkExportRequest,
    permissionsManager,
    resourceProviderFactory,
    destinationSelectorFactory,
    taskCreationButtonFactory,
    makeTaskable,
    uri,
    feedback,
    confirmDialog,
    taskQueue
) {
    'use strict';

    const messages = {
        // prettier-ignore
        confirmMove: __('The properties of the source class will be replaced by those of the destination class. This might result in a loss of metadata. Continue anyway?'),
        // prettier-ignore
        confirmCopy: __('The properties of the source class will be replaced by those of the destination class. This might result in a loss of metadata. Continue anyway?')
    };

    function clearBulkSelection(tree) {
        const bulkSelection = tree && $(tree).data('jstreeBulkSelection');
        if (bulkSelection) {
            bulkSelection.clearSelection();
        }
    }

    function focusBulkRoot(tree, rootClassUri) {
        if (!tree) {
            return;
        }
        clearBulkSelection(tree);
        emptyPanel();
        const $tree = $(tree);
        const root = $tree.find('[data-uri]').filter(function () {
            return $(this).attr('data-uri') === rootClassUri;
        }).first();
        const instance = $.tree.reference($tree);
        if (instance && root.length) {
            instance.select_branch(root);
        }
    }

    function createCsrfTaskQueue(queue) {
        return {
            pollAllStop: queue.pollAllStop.bind(queue),
            pollAll: queue.pollAll.bind(queue),
            trigger: queue.trigger.bind(queue),
            archive: queue.archive.bind(queue),
            download: queue.download.bind(queue),
            create: (url, data) => dataProviderRequest(url, data, 'POST', {}, true, false).then(creationResult => {
                if (!creationResult || !creationResult.task || !creationResult.task.id) {
                    throw new Error('failed to get task data');
                }

                queue.trigger('created', creationResult);
                return queue.pollSingle(creationResult.task.id).then(result => {
                    if (creationResult.extra) {
                        result.extra = creationResult.extra;
                    }
                    queue.trigger(result.finished ? 'fastFinished' : 'enqueued', result);
                    return result;
                });
            })
        };
    }

    /**
     * Cleans up the main panel and creates a container
     * @returns {jQuery}
     */
    function emptyPanel() {
        section.current().updateContentBlock('<div class="main-container flex-container-form-main"></div>');
        return $(section.selected.panel).find('.main-container');
    }

    /**
     * Register common actions.
     *
     * TODO this common actions may be re-structured, split in different files or moved in a more obvious location.
     *
     * @exports layout/actions/common
     */
    function commonActions() {
        /**
         * Register the load action: load the url and into the content container
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} [actionContext.uri]
         * @param {String} [actionContext.classUri]
         */
        binder.register('load', function load(actionContext) {
            section.current().loadContentBlock(this.url, _.pick(actionContext, ['uri', 'classUri', 'id']));
        });

        /**
         * Register the load class action: load the url into the content container
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} actionContext.classUri - the URI of the parent class
         */
        binder.register('loadClass', function load(actionContext) {
            section.current().loadContentBlock(this.url, {
                classUri: actionContext.classUri,
                id: uri.decode(actionContext.classUri)
            });
        });

        /**
         * Register the export action: opens the export form for a single
         * or a bulk selection of resources.
         *
         * @this the action (once registered it is bound to an action object)
         *
         * @param {Object|Object[]} actionContext - single or multiple action contexts
         * @param {HTMLElement} [actionContext.tree] - the tree the selection comes from
         * @returns {Promise|null} rejects when nothing can be exported
         */
        binder.register('export', function exportResources(actionContext) {
            var contexts = _.castArray(actionContext || []);
            //the tree reference lives on the context itself (array or object),
            //only the single-entry case may carry it on an element
            var tree = (actionContext && actionContext.tree) ||
                (contexts.length ? contexts[0] && contexts[0].tree : null);
            var bulkApi = tree ? $(tree).data('jstreeBulkSelection') : null;

            if (contexts.length <= 1 && !bulkApi) {
                // single resource export: keep the legacy behaviour
                section.current().loadContentBlock(this.url, _.pick(contexts[0] || {}, ['uri', 'classUri', 'id']));
                return null;
            }

            var data = buildBulkExportRequest(actionContext);
            if (!data) {
                feedback().error(__('Unable to export: no resource selected'));
                return Promise.reject(new Error(__('Unable to export: no resource selected')));
            }

            if (bulkApi) {
                if (_.isFunction(bulkApi.getSelectionSummary)) {
                    data.selection = encodeURIComponent(JSON.stringify(bulkApi.getSelectionSummary()));
                }
                var actionContentOwner = _.isFunction(bulkApi.showActionContent) ?
                    bulkApi.showActionContent() : undefined;
            }

            section.current().loadContentBlock(this.url, data, function (response, status) {
                if (status === 'success' || status === 'notmodified') {
                    return;
                }

                if (bulkApi && _.isFunction(bulkApi.restoreSelectionSummary)) {
                    bulkApi.restoreSelectionSummary(actionContentOwner);
                }
                feedback().error(__('Unable to load the export form'));
            });
        });

        /**
         * Register the subClass action: creates a sub class
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} actionContext.classUri - the URI of the parent class
         * @returns {Promise<Object>} resolves with the new class data
         *
         * @fires layout/tree#addnode.taotree
         */
        binder.register('subClass', function subClass(actionContext) {
            const classUri = uri.decode(actionContext.classUri);
            let signature = actionContext.signature;
            if (actionContext.type !== 'class') {
                signature = actionContext.classSignature;
            }

            const currentSection = section.current();
            if (currentSection.clearContentBlock) {
                currentSection.clearContentBlock();
            }

            return request({
                url: this.url,
                method: 'POST',
                data: { id: classUri, type: 'class', signature: signature },
                dataType: 'json'
            }).then(response => {
                if (response.success && response.uri) {
                    if (actionContext.tree) {
                        $(actionContext.tree).trigger('addnode.taotree', [
                            {
                                uri: uri.decode(response.uri),
                                label: response.label,
                                parent: uri.decode(actionContext.classUri),
                                cssClass: 'node-class'
                            }
                        ]);
                    }

                    //return format (resourceSelector)
                    return {
                        uri: uri.decode(response.uri),
                        label: response.label,
                        classUri: uri.decode(actionContext.classUri),
                        type: 'class'
                    };
                } else {
                    throw new Error(__('Adding the new class has failed'));
                }
            });
        });

        /**
         * Register the instanciate action: creates a new instance from a class
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} actionContext.classUri - the URI of the class' instance
         * @returns {Promise<Object>} resolves with the new instance data
         *
         * @fires layout/tree#addnode.taotree
         */
        binder.register('instanciate', function instanciate(actionContext) {
            const classUri = uri.decode(actionContext.classUri);
            let signature = actionContext.signature;
            if (actionContext.type !== 'class') {
                signature = actionContext.classSignature;
            }
            return request({
                url: this.url,
                method: 'POST',
                data: { id: classUri, type: 'instance', signature: signature },
                dataType: 'json'
            }).then(function (response) {
                if (response.success && response.uri) {
                    //backward compat format for jstree
                    if (actionContext.tree) {
                        $(actionContext.tree).trigger('addnode.taotree', [
                            {
                                uri: uri.decode(response.uri),
                                label: response.label,
                                parent: uri.decode(actionContext.classUri),
                                cssClass: 'node-instance'
                            }
                        ]);
                    }

                    //return format (resourceSelector)
                    return {
                        uri: uri.decode(response.uri),
                        label: response.label,
                        classUri: uri.decode(actionContext.classUri),
                        type: 'instance'
                    };
                } else {
                    throw new Error(__('Adding the new resource has failed'));
                }
            });
        });

        /**
         * Register the duplicateNode action: creates a clone of a node.
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} actionContext.uri - the URI of the base instance
         * @param {String} actionContext.classUri - the URI of the class' instance
         * @returns {Promise<Object>} resolves with the new instance data
         *
         * @fires layout/tree#addnode.taotree
         */
        binder.register('duplicateNode', function duplicateNode(actionContext) {
            return request({
                url: this.url,
                method: 'POST',
                data: {
                    uri: actionContext.id,
                    classUri: uri.decode(actionContext.classUri),
                    signature: actionContext.signature
                },
                dataType: 'json'
            }).then(function (response) {
                if (response.success && response.uri) {
                    //backward compat format for jstree
                    if (actionContext.tree) {
                        $(actionContext.tree).trigger('addnode.taotree', [
                            {
                                uri: uri.decode(response.uri),
                                label: response.label,
                                parent: uri.decode(actionContext.classUri),
                                cssClass: 'node-instance'
                            }
                        ]);
                    }

                    //return format (resourceSelector)
                    return {
                        uri: uri.decode(response.uri),
                        label: response.label,
                        classUri: uri.decode(actionContext.classUri),
                        type: 'instance'
                    };
                } else {
                    throw new Error(__('Node duplication has failed'));
                }
            });
        });

        /**
         * Register the removeNode action: removes a resource.
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} [actionContext.uri]
         * @param {String} [actionContext.classUri]
         *
         * @fires layout/tree#removenode.taotree
         */
        binder.register('removeNode', function remove(actionContext) {
            const data = removeNodeRequestData(actionContext);

            return new Promise((resolve, reject) => {
                confirmDialog(
                    __('Please confirm deletion'),
                    // accept
                    () => {
                        clearBulkSelection(actionContext.tree);
                        request({
                            url: this.url,
                            method: 'POST',
                            data: data,
                            dataType: 'json'
                        }).then(response => {
                            if (response.success && response.deleted) {
                                feedback().success(response.message || __('Resource deleted'));

                                if (actionContext.tree) {
                                    $(actionContext.tree).trigger('removenode.taotree', [
                                        {
                                            id: actionContext.uri || actionContext.classUri
                                        }
                                    ]);
                                }
                                return resolve({
                                    uri: actionContext.uri || actionContext.classUri
                                });
                            } else {
                                if (response.success && !response.deleted) {
                                    $(actionContext.tree).trigger('refresh.taotree');
                                    reject(
                                        response.msg ||
                                            response.message ||
                                            // prettier-ignore
                                            __('Unable to delete the selected resource because you do not have the required rights to delete part of its content.')
                                    );
                                }

                                reject(
                                    response.msg || response.message || __('Unable to delete the selected resource')
                                );
                            }
                        });
                    },
                    // cancel
                    () => reject({ cancel: true })
                );
            });
        });

        /**
         * Register the removeNodes action: removes multiple resources
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object[]|Object} actionContexts - single or multiple action contexts
         * @returns {Promise<String[]>} with the list of deleted ids/uris
         */
        binder.register('removeNodes', function removeNodes(actionContexts) {
            let confirmMessage = '';
            const actionTree = actionContexts && actionContexts.tree;

            if (!_.isArray(actionContexts)) {
                actionContexts = [actionContexts];
            }

            const classes = _.filter(actionContexts, { type: 'class' });
            const instances = _.filter(actionContexts, { type: 'instance' });

            const data = buildBulkDeleteRequest(actionContexts);

            if (actionContexts.length === 1) {
                confirmMessage = __('Please confirm deletion');
            } else if (actionContexts.length > 1) {
                if (instances.length) {
                    if (instances.length === 1) {
                        confirmMessage = __('an instance');
                    } else {
                        confirmMessage = __('%s instances', instances.length);
                    }
                }
                if (classes.length) {
                    if (confirmMessage) {
                        confirmMessage += __(' and ');
                    }
                    if (classes.length === 1) {
                        confirmMessage = __('a class');
                    } else {
                        confirmMessage += __('%s classes', classes.length);
                    }
                }
                confirmMessage = __('Please confirm deletion of %s.', confirmMessage);
            }

            return new Promise((resolve, reject) => {
                confirmDialog(
                    confirmMessage,
                    //accept
                    () => {
                        const taskUrl = this.url.replace(/\/deleteAll(?=\/|[?#]|$)/, '/deleteAllAsync');
                        const tree = actionTree || (actionContexts[0] && actionContexts[0].tree);
                        clearBulkSelection(tree);
                        let actionResolved = false;
                        let taskId;
                        const completedTaskIds = {};
                        let treeRefreshed = false;
                        const refreshTree = () => {
                            if (!treeRefreshed && tree) {
                                treeRefreshed = true;
                                $(tree).trigger('refresh.taotree');
                            }
                        };
                        const resolveWithoutRefreshing = () => {
                            if (!actionResolved) {
                                actionResolved = true;
                                // The tree is refreshed after the queued task completes.
                                resolve([]);
                            }
                        };
                        const refreshTreeOnCompletion = task => {
                            if (task.status === 'completed') {
                                completedTaskIds[task.id] = true;
                            }
                            if (task.id === taskId && completedTaskIds[task.id]) {
                                taskQueue.off('multitaskstatuschange', refreshTreeOnCompletion);
                                refreshTree();
                            }
                        };
                        taskQueue.on('multitaskstatuschange', refreshTreeOnCompletion);
                        const taskButton = taskCreationButtonFactory({
                            type: 'info',
                            icon: 'delete',
                            title: __('Delete selected resources'),
                            label: __('Delete'),
                            taskQueue: createCsrfTaskQueue(taskQueue),
                            taskCreationUrl: taskUrl,
                            taskCreationData: data
                        })
                            .on('enqueued', result => {
                                taskId = result.task.id;
                                if (completedTaskIds[taskId]) {
                                    refreshTreeOnCompletion({ id: taskId, status: 'completed' });
                                }
                                resolveWithoutRefreshing();
                            })
                            .on('finished', result => {
                                taskId = result.task.id;
                                const report = result.task && result.task.report;
                                if (result.task.status === 'failed' || (report && report.type === 'error')) {
                                    feedback().error((report && report.message) || __('Unable to delete the selected resources'));
                                } else {
                                    feedback().success(__('Resources deleted'));
                                    completedTaskIds[taskId] = true;
                                    refreshTree();
                                }
                                taskQueue.off('multitaskstatuschange', refreshTreeOnCompletion);
                                resolveWithoutRefreshing();
                            })
                            .on('error', error => {
                                taskQueue.off('multitaskstatuschange', refreshTreeOnCompletion);
                                if (actionResolved) {
                                    feedback().error(error.message || __('Unable to delete the selected resources'));
                                } else {
                                    reject(error);
                                }
                            });

                        taskButton.createTask();
                    },
                    //cancel
                    () => reject({ cancel: true })
                );
            });
        });

        /**
         * Register the moveNode action: moves a resource.
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} [actionContext.uri]
         * @param {String} [actionContext.classUri]
         */
        binder.register('moveNode', function remove(actionContext) {
            const data = _.assign(
                _.pick(actionContext, ['id', 'uri', 'destinationClassUri', 'confirmed', 'signature']), 
                { aclMode: module.config().aclTransferMode }
            );

            //wrap into a private function for recusion calls
            function _moveNode(url) {
                request({
                    url: url,
                    method: 'POST',
                    data: data,
                    dataType: 'json'
                }).then(response => {
                    if (response && response.status === true) {
                        return;
                    } else if (response && response.status === 'diff') {
                        // prettier-ignore
                        let message = __('Moving this element will replace the properties of the previous class by those of the destination class :');
                        message += '\n';
                        for (let i = 0; i < response.data.length; i++) {
                            if (response.data[i].label) {
                                message += `- ${response.data[i].label}\n`;
                            }
                        }
                        message += `${__('Please confirm this operation.')}\n`;

                        // eslint-disable-next-line no-alert
                        if (window.confirm(message)) {
                            data.confirmed = true;
                            return _moveNode(url, data);
                        }
                    }

                    //ask to rollback the tree
                    $(actionContext.tree).trigger('rollback.taotree');
                });
            }
            _moveNode(this.url, data);
        });

        /**
         * Register the launchEditor action.
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object} actionContext - the current actionContext
         * @param {String} [actionContext.uri]
         * @param {String} [actionContext.classUri]
         *
         * @fires layout/tree#removenode.taotree
         */
        binder.register('launchEditor', function launchEditor(actionContext) {
            const { actionParams } = actionContext;
            const data = _.pick(actionContext, ['id', ...(actionParams || [])]);
            const wideDifferenciator = '[data-content-target="wide"]';

            $.ajax({
                url: this.url,
                type: 'GET',
                data: data,
                dataType: 'html',
                success(response) {
                    const $response = $($.parseHTML(response, document, true));
                    //check if the editor should be displayed widely or in the content area
                    if ($response.is(wideDifferenciator) || $response.find(wideDifferenciator).length) {
                        section
                            .create({
                                id: 'authoring',
                                name: __('Authoring'),
                                url: this.url,
                                content: $response,
                                visible: false
                            })
                            .show();
                    } else {
                        section.updateContentBlock($response);
                    }
                }
            });
        });

        /**
         * Register the copyTo action: select a destination class to copy resources
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object|Object[]} actionContext - single or multiple action contexts
         * @returns {Promise<String>} with the destination class URI
         */
        binder.register('copyTo', function copyTo(actionContext) {
            //create the container manually...
            const $container = emptyPanel();

            //get the resource provider configured with the action URL
            const resourceProvider = resourceProviderFactory({
                copyTo: {
                    url: this.url
                }
            });

            const isBulk = _.isArray(actionContext);

            return new Promise((resolve, reject) => {
                //the bulk selection publishes an array of contexts sharing the same root class
                const contexts = isBulk ? actionContext : [actionContext];
                const rootClassUri = contexts[0].rootClassUri;
                const selectedUri = _.map(contexts, 'id');
                const selectedData = _.map(contexts, a => ({ id: a.id, signature: a.signature }));

                const selectorOptions = {
                    showACL: !!module.config().aclTransferMode,
                    aclTransferMode: module.config().aclTransferMode,
                    classUri: rootClassUri,
                    preventSelection(nodeUri, node, $node) {
                        //prevent selection on nodes without WRITE permissions
                        if (($node.length && $node.data('access') === 'partial') || $node.data('access') === 'denied') {
                            if (!permissionsManager.hasPermission(nodeUri, 'WRITE')) {
                                feedback().warning(__('You are not allowed to write in the class %s', node.label), {
                                    encodeHtml: false
                                });
                                return true;
                            }
                        }

                        //prevent selection on nodes that are already the containers of the resources
                        if (isBulk) {
                            const uriList = [nodeUri];
                            $node.parents('.class').each(function () {
                                if (this.dataset.uri !== rootClassUri) {
                                    uriList.push(this.dataset.uri);
                                }
                            });

                            if (_.intersection(selectedUri, uriList).length) {
                                feedback().warning(
                                    __('You cannot copy the selected resources in the class %s', node.label),
                                    { encodeHtml: false }
                                );
                                return true;
                            }
                        }

                        return false;
                    }
                };

                let destinationClass;
                const actionTree = actionContext.tree || contexts[0].tree;
                const refreshTree = () => {
                    if (actionTree) {
                        $(actionTree).trigger('refresh.taotree');
                    }
                };
                if (isBulk) {
                    // The shared queue create() request omits CSRF headers. Keep the
                    // tokenized CopyTo provider while using the standard task button.
                    selectorOptions.taskQueue = Object.assign(Object.create(taskQueue), {
                        create(url, data) {
                            const copy = confirmed => resourceProvider
                                .copyTo(data.ids, data.destinationClassUri, null, data.aclMode, confirmed)
                                .then(created => {
                                    if (created && created.status === 'diff') {
                                        return new Promise((resolveConfirmation, rejectConfirmation) => {
                                            confirmDialog(messages.confirmCopy, () => resolveConfirmation(copy(true)), () => {
                                                destinationSelector.taskCreationButton.terminate().reset();
                                                rejectConfirmation({ copyCancelled: true });
                                            });
                                        });
                                    }
                                    if (!created || !created.task || !created.task.id) {
                                        throw new Error(__('Unable to copy the resources'));
                                    }
                                    taskQueue.trigger('created', created);
                                    return taskQueue.pollSingle(created.task.id).then(result => {
                                        if (created.extra) {
                                            result.extra = created.extra;
                                        }
                                        taskQueue.trigger(result.finished ? 'fastFinished' : 'enqueued', result);
                                        return result;
                                    });
                                });
                            return copy(false);
                        }
                    });
                    selectorOptions.taskCreationUrl = this.url;
                    selectorOptions.taskCreationData = function () {
                        const selection = destinationSelector.resourceSelector.getSelection();
                        destinationClass = _.map(selection, 'uri')[0];
                        return {
                            ids: selectedData,
                            destinationClassUri: destinationClass,
                            aclMode: destinationSelector.getElement().find('input[name="acl-mode"]:checked').val()
                        };
                    };
                }
                const destinationSelector = destinationSelectorFactory($container, selectorOptions)
                    .on('render', function () {
                        if (isBulk) {
                            this.taskCreationButton.on('enqueued', result => {
                                const refreshOnCompletion = task => {
                                    if (task.id === result.task.id && (task.status === 'completed' || task.status === 'failed')) {
                                        taskQueue.off('multitaskstatuschange', refreshOnCompletion);
                                        taskQueue.off('multitaskadded', refreshOnCompletion);
                                        if (task.status === 'completed') {
                                            refreshTree();
                                        }
                                    }
                                };
                                taskQueue.on('multitaskstatuschange', refreshOnCompletion);
                                taskQueue.on('multitaskadded', refreshOnCompletion);
                                taskQueue.pollAll();
                                focusBulkRoot(actionTree, rootClassUri);
                                resolve(destinationClass);
                            });
                        }
                    })
                    .on('finished', result => {
                        const report = result.task && result.task.report;
                        if (result.task.status === 'failed' || (report && report.type === 'error')) {
                            feedback().error((report && report.message) || __('Unable to copy the resources'));
                        } else {
                            feedback().success(__('Resources copied'));
                            if (isBulk) {
                                focusBulkRoot(actionTree, rootClassUri);
                            }
                            refreshTree();
                        }
                        resolve(destinationClass);
                    })
                    .on('continue', () => {
                        refreshTree();
                        resolve(destinationClass);
                    })
                    .on('query', function onQuery(params) {
                        //asks only classes
                        params.classOnly = true;
                        resourceProvider
                            .getResources(params, true)
                            .then(resources => {
                                //ask the server the resources from the component query
                                this.update(resources, params);
                            })
                            .catch(err => this.trigger('error', err));
                    })
                    .on('select', function onSelect(destinationClassUri, aclTransferMode) {
                        if (!_.isEmpty(destinationClassUri)) {
                            if (isBulk) {
                                return;
                            }
                            this.disable();

                            if (!isBulk) {
                                resourceProvider
                                    .copyTo(actionContext.id, destinationClassUri, actionContext.signature, aclTransferMode)
                                    .then(result => {
                                        if (result && result.uri) {
                                            feedback().success(__('Resource copied'));

                                            //backward compatible for jstree
                                            if (actionContext.tree) {
                                                $(actionContext.tree).trigger('refresh.taotree', [result]);
                                            }
                                            return resolve(result);
                                        }
                                        return reject(new Error(__('Unable to copy the resource')));
                                    })
                                    .catch(err => this.trigger('error', err));

                                return;
                            }

                        }
                    })
                    .on('error', err => {
                        if (!err || !err.copyCancelled) {
                            reject(err);
                        }
                    });
            });
        });

        /**
         * Register the copyClassTo action: select a destination class to copy a class
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object[]|Object} actionContext - single or multiple action contexts
         * @returns {Promise<String>} with the destination class URI
         */
        binder.register('copyClassTo', function copyClassTo(actionContext) {
            //create the container manually...
            const $container = emptyPanel();

            //get the resource provider configured with the action URL
            const resourceProvider = resourceProviderFactory();

            /**
             * wrapped the old jstree API used to refresh the tree and optionally select a resource
             * @param {String} [uriResource] - the uri resource node to be selected
             */
            const refreshTree = uriResource => {
                if (actionContext.tree) {
                    $(actionContext.tree).trigger('refresh.taotree', [uriResource]);
                }
            };

            return new Promise((resolve, reject) => {
                //set up a destination selector
                const destinationSelector = destinationSelectorFactory($container, {
                    showACL: !!module.config().aclTransferMode,
                    aclTransferMode: module.config().aclTransferMode,
                    taskQueue: taskQueue,
                    taskCreationData: {
                        uri: actionContext.id,
                        signature: actionContext.signature
                    },
                    taskCreationUrl: this.url,
                    classUri: actionContext.rootClassUri,
                    preventSelection(nodeUri, node, $node) {
                        //prevent selection on nodes without WRITE permissions
                        if (($node.length && $node.data('access') === 'partial') || $node.data('access') === 'denied') {
                            if (!permissionsManager.hasPermission(nodeUri, 'WRITE')) {
                                feedback().warning(__('You are not allowed to write in the class %s', node.label), {
                                    encodeHtml: false
                                });
                                return true;
                            }
                        }
                        return false;
                    }
                })
                    .on('query', params => {
                        params.classOnly = true;
                        resourceProvider
                            .getResources(params, true)
                            .then(resources => destinationSelector.update(resources, params))
                            .catch(err => destinationSelector.trigger('error', err));
                    })
                    .on('finished', (result, button) => {
                        if (
                            result.task &&
                            result.task.report &&
                            _.isArray(result.task.report.children) &&
                            result.task.report.children.length &&
                            result.task.report.children[0]
                        ) {
                            if (
                                result.task.report.children[0].data &&
                                result.task.report.children[0].data.uriResource
                            ) {
                                feedback().info(__('%s completed', result.task.taskLabel), {
                                    encodeHtml: false
                                });

                                refreshTree(result.task.report.children[0].data.uriResource);
                            } else {
                                button.displayReport(result.task.report.children[0], __('Error'));
                            }
                        }
                    })
                    .on('continue', () => refreshTree(actionContext.id))
                    .on('select', (uri, aclMode) => {
                        destinationSelector.config.taskCreationData.aclMode = aclMode;

                        return resolve(uri);
                    })
                    .on('error', reject);
            });
        });

        /**
         * Register the moveTo action: select a destination class to move resources
         *
         * @this the action (once register it is bound to an action object)
         *
         * @param {Object|Object[]} actionContext - multiple action contexts
         * @returns {Promise<String>} with the destination class URI
         */
        binder.register('moveTo', function moveTo(actionContext) {
            //create the container manually...
            const $container = emptyPanel();

            //get the resource provider configured with the action URL
            const resourceProvider = resourceProviderFactory({
                moveTo: {
                    url: this.url
                }
            });

            const isBulk = _.isArray(actionContext);

            const contexts = isBulk ? actionContext : [actionContext];
            //backward compatible for jstree
            const tree = actionContext.tree || contexts[0].tree;

            return new Promise((resolve, reject) => {
                const rootClassUri = contexts[0].rootClassUri;
                const selectedUri = _.map(contexts, 'id');
                const selectedData = _.map(contexts, a => ({ id: a.id, signature: a.signature }));
                const classSelections = _.filter(contexts, { type: 'class' });
                const moveData = _.filter(contexts, item => {
                    return item.type === 'class' || !_.some(classSelections, selectedClass => {
                        return item.classUri === selectedClass.id ||
                            (item.classUri && item.classUri.startsWith(selectedClass.id + '#'));
                    });
                }).map(item => ({ id: item.id, signature: item.signature }));

                const refreshTree = () => {
                    const selectedTree = tree || contexts[0].tree;
                    if (selectedTree) {
                        $(selectedTree).trigger('refresh.taotree');
                    }
                };

                let destinationClassUri;
                let moveTaskButton;
                let moveTaskConfig;

                const selectorOptions = {
                    aclTransferMode: module.config().aclTransferMode,
                    showACL: !!module.config().aclTransferMode,
                    title: __('Move to'),
                    actionName: __('Move'),
                    icon: 'move-item',
                    classUri: rootClassUri,
                    confirm: messages.confirmMove,
                    preventSelection(nodeUri, node, $node) {
                        if (($node.length && $node.data('access') === 'partial') || $node.data('access') === 'denied') {
                            if (!permissionsManager.hasPermission(nodeUri, 'WRITE')) {
                                feedback().warning(__('You are not allowed to write in the class %s', node.label), {
                                    encodeHtml: false
                                });
                                return true;
                            }
                        }

                        const uriList = [nodeUri];
                        $node.parents('.class').each(function () {
                            if (this.dataset.uri !== rootClassUri) {
                                uriList.push(this.dataset.uri);
                            }
                        });

                        if (_.intersection(selectedUri, uriList).length) {
                            feedback().warning(
                                __('You cannot move the selected resources in the class %s', node.label),
                                { encodeHtml: false }
                            );
                            return true;
                        }
                        return false;
                    }
                };

                if (isBulk) {
                    moveTaskConfig = {
                        taskQueue: createCsrfTaskQueue(taskQueue),
                        taskCreationUrl: this.url,
                        taskReportContainer: $container,
                        taskCreationData: function () {
                            const selection = destinationSelector.resourceSelector.getSelection();
                            destinationClassUri = _.map(selection, 'uri')[0];
                            return {
                                ids: moveData,
                                destinationClassUri,
                                aclMode: destinationSelector.getElement().find('input[name="acl-mode"]:checked').val()
                            };
                        }
                    };
                }

                //set up a destination selector
                const destinationSelector = destinationSelectorFactory($container, selectorOptions)
                    .on('render', function () {
                        if (isBulk) {
                            // Keep the selector's confirmation before task creation. A standard
                            // task queue button also creates a task on the initial click.
                            moveTaskButton = makeTaskable(this.taskCreationButton).setTaskConfig(moveTaskConfig);
                            moveTaskButton
                                .on('enqueued', result => {
                                    const refreshOnCompletion = task => {
                                        if (
                                            task.id === result.task.id &&
                                            (task.status === 'completed' || task.status === 'failed')
                                        ) {
                                            taskQueue.off('multitaskstatuschange', refreshOnCompletion);
                                            taskQueue.off('multitaskadded', refreshOnCompletion);
                                            if (task.status === 'completed') {
                                                refreshTree();
                                            }
                                        }
                                    };
                                    taskQueue.on('multitaskstatuschange', refreshOnCompletion);
                                    taskQueue.on('multitaskadded', refreshOnCompletion);
                                    taskQueue.pollAll();
                                    focusBulkRoot(tree, rootClassUri);
                                    resolve(destinationClassUri);
                                })
                                .on('finished', result => {
                                    const report = result.task && result.task.report;
                                    if (result.task.status === 'failed' || (report && report.type === 'error')) {
                                        feedback().error((report && report.message) || __('Unable to move the resources'));
                                    } else {
                                        feedback().success(__('Resources moved'));
                                        focusBulkRoot(tree, rootClassUri);
                                        refreshTree();
                                    }
                                    resolve(destinationClassUri);
                                })
                                .on('error', reject);
                        }
                    })
                    .on('query', function onQuery(params) {
                        //asks only classes
                        params.classOnly = true;
                        resourceProvider
                            .getResources(params, true)
                            .then(resources => {
                                //ask the server the resources from the component query
                                this.update(resources, params);
                            })
                            .catch(err => this.trigger('error', err));
                    })
                    .on('select', function onSelect(destinationClassUri, aclTransferMode) {
                        if (!_.isEmpty(destinationClassUri)) {
                            if (isBulk) {
                                this.disable();
                                moveTaskButton.createTask();
                                return;
                            }

                            this.disable();

                            resourceProvider
                                .moveTo(selectedData, destinationClassUri, aclTransferMode)
                                .then(results => {
                                    const failed = [];
                                    const success = [];

                                    _.forEach(results, (result, resUri) => {
                                        const resource = _.find(actionContext, { uri: resUri });
                                        if (result.success) {
                                            success.push(resource);
                                        } else {
                                            failed.push(result.message);
                                        }
                                    });

                                    if (!success.length) {
                                        feedback().warning(__(failed.join(', ')));
                                    } else if (failed.length) {
                                        feedback().warning(
                                            __('Some resources have not been moved: %s', failed.join(', '))
                                        );
                                    } else {
                                        feedback().success(__('Resources moved'));
                                    }

                                    //backward compatible for jstree
                                    if (tree) {
                                        $(tree).trigger('refresh.taotree', [destinationClassUri]);
                                    }
                                    return resolve(destinationClassUri);
                                })
                                .catch(err => this.trigger('error', err));
                        }
                    })
                    .on('error', reject);
            });
        });
    }

    return commonActions;
});
