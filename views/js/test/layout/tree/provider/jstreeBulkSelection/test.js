/**
 * Copyright (c) 2026 Open Assessment Technologies SA;
 */
define(['jquery', 'lodash', 'jquery.tree', 'layout/tree/provider/jstreeBulkSelection', 'layout/tree/provider/jstree'], function ($, _, _treeLib, createBulkSelection, jstreeProvider) {
    'use strict';

    // Restores a stubbed $.ajax when a test finishes, even when the test failed
    // before reaching its own cleanup path (e.g. an expected request is missing
    // and a later assertion throws first).
    var restoreAjax = null;
    QUnit.testDone(function () {
        if (restoreAjax) {
            restoreAjax();
            restoreAjax = null;
        }
    });

    function stubDeferredAjax() {
        var originalAjax = $.ajax;
        var requests = [];
        $.ajax = function () {
            var deferred = $.Deferred();
            requests.push(deferred);
            return deferred.promise();
        };
        restoreAjax = function () {
            $.ajax = originalAjax;
        };
        return requests;
    }

    QUnit.test('empty classes remain selected through reload and support mixed selection and removal', function (assert) {
        var done = assert.async();
        var requests = stubDeferredAjax();
        var callbacks = {onparse: function (html) { return $(html); }, onload: function () {}};
        var actions = {
            on: function () {}, getBy: function () {}, updateState: function () {}, updateContext: function () {}
        };
        var $fixture = $('#qunit-fixture');
        $fixture.html(
            '<div id="panel-manage_items"><div class="content-container"><div class="content-block"></div></div>' +
            '<div class="tree"><ul><li class="node-class leaf" data-uri="empty" data-signature="sig-empty">' +
            '<a>Empty class</a></li><li class="node-class" data-uri="other"><a>Other</a><ul>' +
            '<li class="node-instance" data-uri="item"><a>Item</a></li></ul></li></ul></div></div>'
        );
        var $tree = $fixture.find('.tree');
        var helper = createBulkSelection($tree, {sectionId: 'manage_items', rootClassUri: 'root'});
        helper.attach(callbacks, actions);
        callbacks.onload();
        var bulk = $tree.data('jstreeBulkSelection');
        var $checkbox = $tree.find('[data-uri="empty"] > input');

        function toggle(selected) {
            $checkbox.prop('checked', selected).trigger('change');
            requests[requests.length - 1].resolve([]);
            return new Promise(function (resolve) { setTimeout(resolve, 30); });
        }

        toggle(true).then(function () {
            assert.ok($checkbox.prop('checked'), 'empty class remains checked after loading');
            assert.strictEqual(bulk.getBulkSelection()[0].type, 'class', 'actions receive a class');
            assert.strictEqual(bulk.getBulkSelection()[0].signature, 'sig-empty', 'class signature is retained');
            assert.strictEqual(helper.getActionContext().id, 'empty', 'single class action has its resource id');
            assert.strictEqual(bulk.getSelectionSummary().classes.length, 1, 'class appears in the summary');
            assert.strictEqual(bulk.getSelectionSummary().instances.length, 0, 'class is not an individual instance');
            assert.strictEqual(bulk.getSelectionSummary().total, 0, 'class is not counted as an item');
            assert.notOk($fixture.find('.bulk-selection-summary-host').hasClass('hidden'), 'summary is visible');
            callbacks.onload();
            assert.ok($checkbox.prop('checked'), 'reload retains the empty class');

            $tree.find('[data-uri="item"] > input').prop('checked', true).trigger('change');
            assert.strictEqual(bulk.getBulkSelection().length, 2, 'empty class and item can be selected together');
            assert.strictEqual(bulk.getSelectionSummary().instances.length, 1, 'mixed summary counts the item');
            return toggle(false);
        }).then(function () {
            assert.notOk($checkbox.prop('checked'), 'empty class can be unchecked');
            assert.deepEqual(_.map(bulk.getBulkSelection(), 'id'), ['item'], 'unchecking keeps the other selection');
            return toggle(true);
        }).then(function () {
            $tree.trigger('removenode.taotree', [{id: 'empty'}]);
            assert.deepEqual(_.map(bulk.getBulkSelection(), 'id'), ['item'], 'deletion removes the selected empty class');
            return toggle(true);
        }).then(function () {
            bulk.clearSelection();
            assert.notOk($checkbox.prop('checked'), 'clear unchecks the empty class');
            assert.strictEqual(bulk.getBulkSelection().length, 0, 'clear removes all selection entries');
        }).catch(function (error) {
            assert.ok(false, error.stack || error.message);
        }).then(done);
    });

    QUnit.test('class checkbox reflects partial and cleared membership after deselection', function (assert) {
        var done = assert.async();
        var requests = stubDeferredAjax();
        var callbacks = {onparse: function (html) { return $(html); }, onload: function () {}};
        var actions = {on: function () {}, getBy: function () {}, updateState: function () {}, updateContext: function () {}};
        var $fixture = $('#qunit-fixture');
        $fixture.html('<div id="panel-manage_items"><div class="content-container"><div class="content-block"></div></div>' +
            '<div class="tree"><ul><li class="node-class" data-uri="parent"><a>Parent</a><ul>' +
            '<li class="node-instance" data-uri="one"><a>One</a></li>' +
            '<li class="node-instance" data-uri="two"><a>Two</a></li></ul></li></ul></div></div>');
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items', rootClassUri: 'root'}).attach(callbacks, actions);
        callbacks.onload();
        var $parent = $tree.find('[data-uri="parent"] > input');
        var $one = $tree.find('[data-uri="one"] > input');
        var $two = $tree.find('[data-uri="two"] > input');
        var bulk = $tree.data('jstreeBulkSelection');
        $parent.prop('checked', true).trigger('change');
        requests[0].resolve(['one', 'two'].map(function (id) {
            return {type: 'instance', data: id, attributes: {'data-uri': id}};
        }));
        setTimeout(function () {
            assert.ok($parent.prop('checked'), 'full selection checks the class');
            $one.prop('checked', false).trigger('change');
            assert.notOk($parent.prop('checked'), 'partial selection unchecks the class');
            assert.ok($parent.prop('indeterminate'), 'partial selection marks the class indeterminate');
            assert.strictEqual(bulk.getSelectionSummary().classes.length, 0, 'partial class is absent from the summary');
            assert.deepEqual(_.map(bulk.getSelectionSummary().instances, 'id'), ['two'],
                'remaining resources appear individually in Your Selection');
            assert.deepEqual(_.map(bulk.getBulkSelection(), 'id'), ['two'],
                'bulk actions receive only the remaining resources');
            $two.prop('checked', false).trigger('change');
            assert.notOk($parent.prop('checked'), 'cleared membership leaves the class unchecked');
            assert.notOk($parent.prop('indeterminate'), 'cleared membership removes the partial state');
            assert.strictEqual(bulk.getBulkSelection().length, 0, 'deselecting every member clears the selection');
            assert.ok($fixture.find('.bulk-selection-summary-host').hasClass('hidden'), 'empty summary is hidden');
            $one.prop('checked', true).trigger('change');
            $two.prop('checked', true).trigger('change');
            assert.ok($parent.prop('checked'), 'selecting every member checks the class again');
            assert.notOk($parent.prop('indeterminate'), 'full selection removes the partial state');
            done();
        }, 50);
    });

    QUnit.test('checkboxes share a right edge at every tree depth and stay vertically centered', function (assert) {
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {}
        };

        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<div class="tree"><ul class="ltr">' +
                    '<li class="node-class open" data-uri="root"><a><ins></ins>Root</a><ul>' +
                        '<li class="node-instance" data-uri="one"><a><ins></ins>Resource</a></li>' +
                        '<li class="node-instance" data-uri="long"><a><ins></ins>Extremely long resource label ' +
                            'that certainly overflows the available tree column width</a></li>' +
                        '<li class="node-class open" data-uri="folder"><a><ins></ins>Folder</a><ul>' +
                            '<li class="node-instance" data-uri="two">' +
                                '<a class="clicked"><ins></ins>Nested resource</a></li>' +
                        '</ul></li>' +
                    '</ul></li>' +
                '</ul></div>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items'}).attach(callbacks, actions);
        callbacks.onload();

        var $checkboxes = $tree.find('.bulk-select-checkbox');
        assert.strictEqual($checkboxes.length, 5, 'both classes and resources have checkboxes');

        var rightEdge = $checkboxes[0].getBoundingClientRect().right;
        $checkboxes.each(function () {
            var $li = $(this).closest('li');
            // The visible row is the anchor line: the li also contains the
            // nested subtree, whose height must not affect row alignment.
            var $row = $li.children('a').first();
            var rowRect = $row[0].getBoundingClientRect();
            var checkboxRect = this.getBoundingClientRect();
            var uri = $li.attr('data-uri');
            assert.ok(
                Math.abs((rowRect.top + rowRect.height / 2) - (checkboxRect.top + checkboxRect.height / 2)) <= 1,
                uri + ': checkbox and row have the same vertical center'
            );
            // The row bounds are the list item: the anchor is only the label
            // part, and the checkbox must not overflow the row on either side.
            var liRect = $li[0].getBoundingClientRect();
            assert.ok(
                checkboxRect.left > rowRect.left + rowRect.width / 2 &&
                checkboxRect.right <= liRect.right + 0.5 &&
                rowRect.right - checkboxRect.right <= 8,
                uri + ': checkbox is at the right edge of the row without overflowing it'
            );
            assert.ok(Math.abs(checkboxRect.right - rightEdge) <= 0.5, uri + ': checkbox shares the tree column');
        });

        var $longRow = $tree.find('li[data-uri="long"]');
        var longRowRect = $longRow[0].getBoundingClientRect();
        var longLabelRect = $longRow.find('.bulk-select-label')[0].getBoundingClientRect();
        assert.ok(longLabelRect.right <= longRowRect.right + 0.5, 'long label is truncated inside its row');
        assert.strictEqual($longRow.find('input.bulk-select-checkbox')[0].getBoundingClientRect().right, rightEdge,
            'long label does not push the checkbox outside its column');
    });

    QUnit.test('selection keeps navigation at least viewport height', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };

        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items" class="content-panel" ' +
                'style="--header-bar-height: 64px; --footer-bar-height: 34px">' +
                '<section class="navi-container" style="display:block"><div class="section-trees"><ul class="tree">' +
                    '<li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                        '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                        '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                    '</ul></li></ul></div><div class="tree-action-bar-box"></div></section>' +
                '<div class="content-container"><div class="content-block"></div></div>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        // Stub the class-load response: an unstubbed request would hit the
        // current page and make the layout assertion depend on external state.
        var originalAjax = $.ajax;
        $.ajax = function () {
            var deferred = $.Deferred();
            setTimeout(function () {
                deferred.resolve([
                    {type: 'instance', data: 'One', attributes: {'data-uri': 'one', 'data-signature': 'sig-one'}},
                    {type: 'instance', data: 'Two', attributes: {'data-uri': 'two', 'data-signature': 'sig-two'}}
                ]);
            }, 0);
            return deferred.promise();
        };
        restoreAjax = function () {
            $.ajax = originalAjax;
        };
        createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree'}).attach(callbacks, actions);
        callbacks.onload();

        var panel = $fixture.find('.content-panel')[0];
        var navigation = $fixture.find('.navi-container')[0];
        var $item = $tree.find('.node-instance > input.bulk-select-checkbox').first();
        var $class = $tree.find('.node-class > input.bulk-select-checkbox');

        $item.prop('checked', true).trigger('change');
        assert.ok(navigation.getBoundingClientRect().height >= window.innerHeight - 98, 'resource selection fills viewport');
        $class.prop('checked', true).trigger('change');
        setTimeout(function () {
            assert.ok(navigation.getBoundingClientRect().height >= window.innerHeight - 98, 'completed class selection fills viewport');
            $fixture.find('.bulk-selection-clear-control a').trigger('click');
            assert.strictEqual(getComputedStyle(panel).minHeight, '0px', 'clearing selection restores normal layout');
            done();
        }, 50);
    });

    QUnit.test('clear selection control appears and clears selected resources', function (assert) {
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<div class="section-trees"><ul class="tree">' +
                    '<li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                        '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                        '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                    '</ul></li></ul></div>' +
                '<div class="tree-action-bar-box"></div>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items'}).attach(callbacks, actions);
        callbacks.onload();
        var $control = $tree.next('.bulk-selection-clear-control');
        var $link = $control.find('a');
        var $class = $tree.find('li.node-class > input.bulk-select-checkbox');
        var $item = $tree.find('li.node-instance > input.bulk-select-checkbox').first();

        assert.ok($control.prop('hidden'), 'control is hidden before selecting');
        assert.equal($link.text(), 'Clear selection');
        assert.equal($link.attr('role'), 'button');
        assert.strictEqual($control.parent()[0], $fixture.find('.section-trees')[0], 'control is below the tree');
        $item.prop('checked', true).trigger('change');
        assert.notOk($control.prop('hidden'), 'control appears after selecting');
        assert.ok($class.prop('indeterminate'), 'class is partially selected');
        $link.trigger('click');
        assert.ok($control.prop('hidden'), 'control hides after clearing');
        assert.notOk($item.prop('checked'), 'resource is unchecked');
        assert.notOk($class.prop('indeterminate'), 'class partial state is cleared');
        assert.equal($tree.data('jstreeBulkSelection').getBulkSelection().length, 0);
        assert.notOk($fixture.find('.content-block').hasClass('bulk-selection-content-hidden'), 'resource form is restored');
        $item.prop('checked', true).trigger('change');
        $link.trigger($.Event('keydown', {which: 32}));
        assert.ok($control.prop('hidden'), 'Space also clears the selection');
        assert.notOk($item.prop('checked'));
    });

    QUnit.test('navigation actions retain layout and follow selection and ACL', function (assert) {
        var done = assert.async();
        require(['layout/actions', 'layout/permissions'], function (manager, permissions) {
            var $fixture = $('#qunit-fixture');
            var callbacks = {
                onparse: function (html) { return $(html); },
                onload: function () {}
            };
            var one = 'http://example.test/one';
            var two = 'http://example.test/two';
            var three = 'http://example.test/three';

            function addAction(id, binding, multiple, right) {
                var $action = $('<li class="action"><a href="#">Action</a></li>');
                $action.attr({
                    id: id,
                    title: id,
                    'data-action': binding,
                    'data-context': 'resource',
                    'data-multiple': String(multiple),
                    'data-rights': JSON.stringify(right ? {id: right} : {})
                });
                $fixture.find('.tree-action-bar').append($action);
            }

            try {
                $fixture.html(
                    '<div class="section-container"><div id="panel-manage_items">' +
                        '<section class="navi-container"><div class="section-trees"><ul class="tree">' +
                            '<li class="node-class" data-uri="folder" data-count="1"><a>Folder</a><ul>' +
                                '<li class="node-instance" data-uri="' + one + '"><a>One</a></li>' +
                            '</ul></li>' +
                            '<li class="node-class" data-uri="other" data-count="2"><a>Other</a><ul>' +
                                '<li class="node-instance" data-uri="' + two + '"><a>Two</a></li>' +
                                '<li class="node-instance" data-uri="' + three + '"><a>Not selected</a></li>' +
                            '</ul></li></ul></div><div class="tree-action-bar-box">' +
                            '<ul class="plain action-bar tree-action-bar"></ul></div></section>' +
                        '<div class="content-container"><div class="content-block"></div></div>' +
                    '</div></div>'
                );
                addAction('nav-delete', 'removeNode', false, 'WRITE');
                addAction('nav-delete-all', 'removeNodes', true, 'WRITE');
                addAction('item-export', 'load', false, 'READ');
                addAction('item-export-all', 'export', true, 'READ');
                addAction('nav-duplicate', 'duplicateNode', false, 'WRITE');
                addAction('nav-copy', 'copyTo', false, 'READ');
                addAction('nav-move', 'moveTo', false, 'WRITE');
                addAction('nav-move-all', 'moveTo', true, 'WRITE');
                addAction('nav-import', 'loadClass', false);
                addAction('nav-new', 'subClass', false);
                addAction('nav-other', 'load', false);
                permissions.setSupportedRights(['READ', 'WRITE']);
                permissions.addPermissions(one, ['READ', 'WRITE']);
                permissions.addPermissions(two, ['READ', 'WRITE']);
                permissions.addPermissions(three, ['READ', 'WRITE']);
                manager.init($fixture);

                var $tree = $fixture.find('.tree');
                var $navi = $fixture.find('.navi-container');
                var $trees = $navi.children('.section-trees');
                var $bar = $navi.children('.tree-action-bar-box');
                var bulk = createBulkSelection($tree, {sectionId: 'manage_items'});
                bulk.attach(callbacks, manager);
                bulk.getActionContext({id: one, uri: one, type: 'instance'});
                callbacks.onload();
                var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');
                $items.eq(0).prop('checked', true).trigger('change');

                ['nav-delete', 'item-export', 'nav-duplicate', 'nav-copy', 'nav-move'].forEach(function (id) {
                    assert.notOk(manager.getBy(id).state.hidden, id + ' is available for an allowed resource');
                });
                assert.ok(manager.getBy('item-export-all').state.hidden, 'bulk export is hidden for a single selected resource');
                assert.ok(manager.getBy('nav-import').state.hidden, 'import is hidden during selection');
                assert.ok(manager.getBy('nav-new').state.hidden, 'new class is hidden during selection');
                assert.ok(manager.getBy('nav-other').state.hidden, 'unrelated load actions are hidden during selection');
                assert.strictEqual($navi.children('.section-trees')[0], $trees[0], 'tree container is unchanged');
                assert.strictEqual($navi.children('.tree-action-bar-box')[0], $bar[0], 'action bar container is unchanged');

                permissions.addPermissions(one, ['READ']);
                manager.updateContext(bulk.getActionContext());
                assert.ok(manager.getBy('nav-delete').state.hidden, 'ACL denial hides single-resource delete');
                assert.ok(manager.getBy('nav-duplicate').state.hidden, 'ACL denial hides duplicate');
                assert.ok(manager.getBy('nav-move').state.hidden, 'ACL denial hides single-resource move');
                assert.notOk(manager.getBy('item-export').state.hidden, 'allowed export remains visible');
                assert.notOk(manager.getBy('nav-copy').state.hidden, 'allowed copy remains visible');
                permissions.addPermissions(one, ['WRITE']);
                manager.updateContext(bulk.getActionContext());
                assert.ok(manager.getBy('item-export').state.hidden, 'single-resource export requires READ');
                permissions.addPermissions(one, ['READ', 'WRITE']);
                $items.eq(1).prop('checked', true).trigger('change');
                assert.notOk(manager.getBy('nav-delete-all').state.hidden, 'bulk delete follows the existing action');
                assert.notOk(manager.getBy('nav-move-all').state.hidden, 'bulk move follows the existing action');
                assert.ok(manager.getBy('item-export').state.hidden, 'single-resource export is hidden for multiple items');
                assert.notOk(manager.getBy('item-export-all').state.hidden,
                    'multi-resource export remains visible when both resources allow READ');
                permissions.addPermissions(two, ['READ']);
                manager.updateContext(bulk.getActionContext());
                assert.ok(manager.getBy('nav-delete-all').state.hidden, 'ACL denial hides bulk delete');
                assert.ok(manager.getBy('nav-move-all').state.hidden, 'ACL denial hides bulk move');
                assert.notOk(manager.getBy('item-export-all').state.hidden,
                    'multi-resource export stays visible while READ is still allowed');
                permissions.addPermissions(two, ['WRITE']);
                manager.updateContext(bulk.getActionContext());
                assert.ok(manager.getBy('item-export').state.hidden, 'ACL denial hides QTI export');
                assert.ok(manager.getBy('item-export-all').state.hidden, 'bulk export requires READ on every resource');
                permissions.addPermissions(two, ['READ', 'WRITE']);
                manager.updateContext(bulk.getActionContext());
                assert.notOk(manager.getBy('item-export-all').state.hidden,
                    'restoring READ makes multi-resource export visible again');

                $tree.data('jstreeBulkSelection').clearSelection();
                assert.notOk(manager.getBy('nav-import').state.hidden, 'normal actions return after clearing');
                assert.notOk(manager.getBy('nav-new').state.hidden, 'normal class actions return after clearing');
            } finally {
                manager.removeAllListeners();
                permissions.clear();
                permissions.setSupportedRights([]);
                done();
            }
        });
    });

    QUnit.test('class selection includes paginated resources and nested classes', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var originalAjax = $.ajax;
        var requests = [];
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function (actionContext) {
                publishedContexts.push(actionContext);
                eventsOrder.push('publish');
            }
        };
        var instances = [];
        var parsedResponses = [];
        var appliedPermissions = [];
        var publishedContexts = [];
        var eventsOrder = [];
        var index;

        function resource(id) {
            return {
                type: 'instance',
                data: id,
                attributes: {'data-uri': id, 'data-signature': 'sig-' + id}
            };
        }

        for (index = 0; index < 30; index++) {
            instances.push(resource(index === 0 ? 'one' : 'item-' + index));
        }
        $.ajax = function (options) {
            var deferred = $.Deferred();
            requests.push({options: options, deferred: deferred});
            return deferred.promise();
        };
        restoreAjax = function () {
            $.ajax = originalAjax;
        };

        try {
            $fixture.html(
                '<div class="section-container"><div id="panel-manage_items">' +
                    '<div class="content-container"><div class="content-block"></div></div>' +
                    '<ul class="tree"><li class="node-class" data-uri="parent"><a>Parent</a><ul>' +
                        '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                        '<li class="node-class" data-uri="child"><a>Child</a><ul>' +
                            '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                        '</ul></li>' +
                    '</ul></li></ul>' +
                '</div></div>'
            );
            var $tree = $fixture.find('.tree');
            createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree', rootClassUri: 'root'}, {}, function (response, deferPermissions) {
                parsedResponses.push(response);
                // Mirror the provider's getTreeData contract: when the caller
                // defers permissions, the payload is staged on the returned
                // tree instead of being applied right away.
                var tree = response.tree || response;
                if (deferPermissions && response.permissions) {
                    tree.permissions = response.permissions;
                }
                return tree;
            }, function (permissionData) {
                appliedPermissions.push(permissionData);
                eventsOrder.push('apply');
            })
                .attach(callbacks, actions);
            callbacks.onload();
            var $parent = $tree.find('li.node-class').first().children('input.bulk-select-checkbox');
            var $child = $tree.find('li.node-class').last().children('input.bulk-select-checkbox');
            var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');

            $parent.prop('checked', true).trigger('change');
            assert.equal(requests[0].options.data.classUri, 'parent', 'loads the selected class');
            assert.ok($items.first().prop('disabled'), 'selection is locked while loading');
            // The first page holds 30 direct instances plus the subclass: the
            // endpoint pages only direct instances, so paging must continue
            // even though the total node count is 31.
            requests[0].deferred.resolve({
                tree: [{type: 'class', data: 'Child', attributes: {'data-uri': 'child'}}]
                    .concat(instances),
                permissions: {data: {one: ['READ']}}
            });
            assert.equal(requests[1].options.data.offset, 30, 'loads the next page');
            requests[1].deferred.resolve([]);
            assert.equal(appliedPermissions.length, 0, 'permissions are staged while pages are loading');
            assert.equal(requests[2].options.data.classUri, 'child', 'loads the subclass');
            requests[2].deferred.resolve([resource('two')]);

            setTimeout(function () {
                try {
                    var selection = $tree.data('jstreeBulkSelection').getBulkSelection();
                    assert.equal(parsedResponses.length, 3, 'every page uses the existing tree response parser');
                    assert.deepEqual(parsedResponses[0].permissions.data.one, ['READ'], 'ACL data reaches the parser');
                    assert.deepEqual(appliedPermissions, [{data: {one: ['READ']}}],
                        'the staged payload commits once the traversal succeeds');
                    assert.ok(eventsOrder.indexOf('apply') !== -1 &&
                        eventsOrder.indexOf('apply') < eventsOrder.indexOf('publish'),
                        'permissions are applied before the action context is published');
                    assert.equal(selection.filter(function (item) { return item.type === 'instance'; }).length, 31, 'selects all loaded and unloaded resources');
                    assert.equal(selection.filter(function (item) { return item.uri === 'two'; })[0].classLabel, 'Child');
                    assert.equal(selection.filter(function (item) { return item.uri === 'two'; })[0].signature, 'sig-two');
                    assert.ok($parent.prop('checked'), 'parent is checked');
                    assert.ok($child.prop('checked'), 'subclass is checked');
                    assert.ok($items.last().prop('checked'), 'loaded subclass resource is checked');

                    $items.last().prop('checked', false).trigger('change');
                    assert.notOk($parent.prop('checked'), 'parent is not fully checked');
                    assert.ok($parent.prop('indeterminate'), 'parent is partially selected');
                    assert.notOk($child.prop('checked'), 'empty subclass is unchecked');

                    $tree.data('jstreeBulkSelection').clearSelection();
                    assert.notOk($parent.prop('checked'), 'clear unchecks the parent');
                    assert.notOk($parent.prop('indeterminate'), 'clear removes the partial state');
                } finally {
                    $.ajax = originalAjax;
                    done();
                }
            }, 50);
        } catch (error) {
            $.ajax = originalAjax;
            throw error;
        }
    });

    QUnit.test('paging continues when a page holds 30 instances and a subclass', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var originalAjax = $.ajax;
        var requests = [];
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        var page = [];
        var index;

        // The endpoint pages only direct instances: a subclass node is returned
        // in full on every page, so a page can hold pageSize instances plus a
        // subclass node and must not stop the pagination.
        for (index = 0; index < 30; index++) {
            page.push({type: 'instance', data: 'Item', attributes: {'data-uri': 'item-' + index}});
        }
        $.ajax = function (options) {
            var deferred = $.Deferred();
            requests.push({options: options, deferred: deferred});
            return deferred.promise();
        };
        restoreAjax = function () {
            $.ajax = originalAjax;
        };

        try {
            $fixture.html(
                '<div class="section-container"><div id="panel-manage_items">' +
                    '<div class="content-container"><div class="content-block"></div></div>' +
                    '<ul class="tree"><li class="node-class" data-uri="parent" data-count="31"><a>Parent</a></li></ul>' +
                '</div></div>'
            );
            var $tree = $fixture.find('.tree');
            createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree'}, {}, function (response) {
                return response.tree || response;
            })
                .attach(callbacks, actions);
            callbacks.onload();

            $tree.find('li.node-class > input.bulk-select-checkbox').prop('checked', true).trigger('change');
            assert.equal(requests[0].options.data.classUri, 'parent', 'loads the selected class');

            requests[0].deferred.resolve(page.concat([
                {type: 'class', data: 'Child', attributes: {'data-uri': 'child'}}
            ]));
            assert.equal(requests[1].options.data.offset, 30, 'paging continues past a mixed page');
            requests[1].deferred.resolve([
                {type: 'class', data: 'Child', attributes: {'data-uri': 'child'}},
                {type: 'instance', data: 'Item', attributes: {'data-uri': 'item-30', 'data-signature': 'sig-30'}}
            ]);
            assert.equal(requests[2].options.data.classUri, 'child', 'loads the subclass');
            requests[2].deferred.resolve([]);

            setTimeout(function () {
                try {
                    var selection = $tree.data('jstreeBulkSelection').getBulkSelection();
                    assert.equal(selection.filter(function (item) { return item.type === 'instance'; }).length, 31, 'every direct instance is selected');
                    assert.ok(selection.some(function (item) { return item.uri === 'item-30'; }),
                        'the instance beyond the first page is included');
                    assert.equal(selection.filter(function (item) { return item.uri === 'child'; }).length, 0,
                        'the subclass is not selected as a resource');
                    assert.notOk($tree.find('li.node-class > input.bulk-select-checkbox').prop('disabled'),
                        'checkboxes are re-enabled after the load');
                } finally {
                    restoreAjax();
                    done();
                }
            }, 50);
        } catch (error) {
            restoreAjax();
            throw error;
        }
    });

    QUnit.test('a cached membership contradicting the declared count is invalidated', function (assert) {
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };

        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                    '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                    '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items'}).attach(callbacks, actions);
        callbacks.onload();

        $tree.find('li.node-instance > input.bulk-select-checkbox').each(function () {
            $(this).prop('checked', true).trigger('change');
        });
        assert.ok($tree.find('li.node-class > input.bulk-select-checkbox').prop('checked'),
            'a complete DOM marks the class as fully selected');

        // A resource was added beyond the loaded page: the reload shows a
        // partial DOM whose declared count contradicts the cached membership.
        // The cached membership must be dropped, while the selected resources
        // stay selected.
        $tree.find('li.node-class[data-uri="parent"]').attr('data-count', '3');
        callbacks.onload();

        var $classCheckbox = $tree.find('li.node-class > input.bulk-select-checkbox');
        assert.notOk($classCheckbox.prop('checked'), 'the class is no longer reported as fully selected');
        assert.ok($classCheckbox.prop('indeterminate'), 'the class keeps its partial selection state');
        assert.equal($tree.data('jstreeBulkSelection').getBulkSelection().length, 2, 'the selected resources are kept');
    });

    QUnit.test('background changes do not republish context over another tree', function (assert) {
        var $fixture = $('#qunit-fixture');
        var contexts = [];
        var manager = {
            on: function () {},
            getBy: function () { return null; },
            updateState: function () {},
            updateContext: function (actionContext) {
                contexts.push(actionContext);
            }
        };
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };

        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree tree-a"><li class="node-class" data-uri="class-a"><a>Class A</a><ul>' +
                    '<li class="node-instance" data-uri="a-one"><a>One</a></li>' +
                '</ul></li></ul>' +
                '<ul class="tree tree-b"><li class="node-class" data-uri="class-b"><a>Class B</a><ul>' +
                    '<li class="node-instance" data-uri="b-one"><a>One</a></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $treeA = $fixture.find('.tree-a');
        var $treeB = $fixture.find('.tree-b');
        createBulkSelection($treeA, {sectionId: 'manage_items'}).attach(callbacks, manager);
        createBulkSelection($treeB, {sectionId: 'manage_items'}).attach(callbacks, manager);
        callbacks.onload();

        // User-driven selections publish the context and hand over ownership.
        $treeB.find('li.node-instance > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        assert.equal(contexts.length, 1, 'user selection in tree B publishes the context');
        $treeA.find('li.node-instance > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        assert.equal(contexts.length, 2, 'user selection in tree A takes the context over');

        // A delete completion in tree B reconciles its catalog in the
        // background: it must not republish B's context over A's, nor hide
        // the shared selection summary that A relies on.
        $treeB.data('jstreeBulkSelection').removeSelected('b-one');
        assert.equal(contexts.length, 2, 'a background change in tree B does not republish the context');
        assert.equal(contexts[1].tree, $treeA[0], 'the action bar context still belongs to tree A');
        assert.ok($fixture.find('.bulk-selection-summary-host').not('.hidden').length,
            'the background change keeps the shared summary of the owning tree visible');

        // A user-driven selection in tree B takes ownership back.
        $treeB.find('li.node-instance > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        assert.equal(contexts.length, 3, 'user selection in tree B republishes the context');
    });

    QUnit.test('manually selecting every loaded resource checks its class', function (assert) {
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                    '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                    '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items'}).attach(callbacks, actions);
        callbacks.onload();
        var $class = $tree.find('li.node-class > input.bulk-select-checkbox');
        var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');

        $items.eq(0).prop('checked', true).trigger('change');
        assert.ok($class.prop('indeterminate'), 'one selected resource makes the class partial');
        $items.eq(1).prop('checked', true).trigger('change');
        assert.ok($class.prop('checked'), 'all selected resources check the class');
        assert.notOk($class.prop('indeterminate'), 'fully selected class is not partial');
        $items.eq(0).prop('checked', false).trigger('change');
        assert.ok($class.prop('indeterminate'), 'deselecting one resource makes the class partial');
    });

    QUnit.test('summary shows fully selected classes and only uncovered resources', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent" data-count="0"><a>Parent</a><ul>' +
                    '<li class="node-class" data-uri="a" data-count="2"><a>Class A</a><ul>' +
                        '<li class="node-instance" data-uri="a1"><a>A1</a></li>' +
                        '<li class="node-instance" data-uri="a2"><a>A2</a></li>' +
                    '</ul></li>' +
                    '<li class="node-class" data-uri="b" data-count="2"><a>Class B</a><ul>' +
                        '<li class="node-instance" data-uri="b1"><a>B1</a></li>' +
                        '<li class="node-instance" data-uri="b2"><a>B2</a></li>' +
                    '</ul></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items'}).attach(callbacks, actions);
        callbacks.onload();

        setTimeout(function () {
            var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');
            var $host = $fixture.find('.bulk-selection-summary-host');
            function select(index, value) {
                $items.eq(index).prop('checked', value).trigger('change');
            }
            select(0, true);
            select(1, true);
            select(2, true);
            assert.equal($host.find('.selection-summary-classes-title').text(), 'Classes (1)');
            assert.equal($host.find('.selection-summary-classes li').length, 1);
            assert.ok($host.find('.selection-summary-classes li').text().includes('Class A'));
            var icon = $host.find('.selection-summary-classes li .icon-folder')[0];
            var label = $host.find('.selection-summary-classes li .selection-summary-item-label')[0];
            assert.ok(icon, 'class uses the existing folder icon');
            assert.ok(label, 'class label uses the existing summary layout');
            assert.ok(
                Math.abs(icon.getBoundingClientRect().top - label.getBoundingClientRect().top) <= 3,
                'folder icon is aligned with its label'
            );
            assert.equal($host.find('.selection-summary-title').text(), 'Individual items (1)');
            assert.ok($host.find('.selection-summary-individual li').text().includes('B1'));
            assert.equal($host.find('.selection-summary-count').text(), '3 items and 1 class');
            assert.equal($tree.data('jstreeBulkSelection').getBulkSelection().length, 3, 'actions still receive resources');

            select(0, false);
            assert.equal($host.find('.selection-summary-classes li').length, 0, 'partial classes are not listed');
            assert.equal($host.find('.selection-summary-individual li').length, 2);
            select(3, true);
            assert.ok($host.find('.selection-summary-classes li').text().includes('Class B'));
            assert.equal($host.find('.selection-summary-individual li').length, 1);
            select(0, true);
            assert.equal($host.find('.selection-summary-classes li').length, 3, 'fully selected parent and subclasses are listed');
            assert.equal($host.find('.selection-summary-individual li').length, 0, 'covered resources are not duplicated');
            assert.equal($host.find('.selection-summary-individual').css('display'), 'none');
            $tree.data('jstreeBulkSelection').clearSelection();
            assert.equal($host.find('.selection-summary-classes li').length, 0, 'clear removes listed classes');
            done();
        }, 50);
    });

    QUnit.test('no gap between Classes and Individual items sections', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree">' +
                    '<li class="node-class" data-uri="a" data-count="2"><a>Class A</a><ul>' +
                        '<li class="node-instance" data-uri="a1"><a>A1</a></li>' +
                        '<li class="node-instance" data-uri="a2"><a>A2</a></li>' +
                    '</ul></li>' +
                    '<li class="node-class" data-uri="b" data-count="2"><a>Class B</a><ul>' +
                        '<li class="node-instance" data-uri="b1"><a>B1</a></li>' +
                        '<li class="node-instance" data-uri="b2"><a>B2</a></li>' +
                    '</ul></li>' +
                '</ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items'}).attach(callbacks, actions);
        callbacks.onload();
        var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');
        $items.eq(0).prop('checked', true).trigger('change');
        $items.eq(1).prop('checked', true).trigger('change');
        $items.eq(2).prop('checked', true).trigger('change');

        setTimeout(function () {
            var $host = $fixture.find('.bulk-selection-summary-host');
            var classesBottom = $host.find('.selection-summary-classes')[0].getBoundingClientRect().bottom;
            var individualTop = $host.find('.selection-summary-individual')[0].getBoundingClientRect().top;
            assert.ok(individualTop - classesBottom <= 1, 'individual section follows classes without a gap');
            assert.equal($host.find('.selection-summary-title').text(), 'Individual items (1)');
            done();
        }, 50);
    });

    QUnit.test('class with unloaded members is not listed as fully selected', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree">' +
                    '<li class="node-class" data-uri="a" data-count="3"><a>Class A</a><ul>' +
                        '<li class="node-instance" data-uri="a1"><a>A1</a></li>' +
                        '<li class="node-instance" data-uri="a2"><a>A2</a></li>' +
                    '</ul></li>' +
                '</ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items'}).attach(callbacks, actions);
        callbacks.onload();
        var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');
        $items.eq(0).prop('checked', true).trigger('change');
        $items.eq(1).prop('checked', true).trigger('change');

        setTimeout(function () {
            var $host = $fixture.find('.bulk-selection-summary-host');
            assert.equal($host.find('.selection-summary-classes li').length, 0, 'partially loaded class is not listed');
            assert.equal($host.find('.selection-summary-individual li').length, 2, 'items stay in Individual items');
            assert.equal($host.find('.selection-summary-title').text(), 'Individual items (2)');
            done();
        }, 50);
    });

    QUnit.test('summary includes fully selected subclasses not loaded in the tree', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var requests = stubDeferredAjax();
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent"><a>Parent</a></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree'}).attach(callbacks, actions);
        callbacks.onload();
        $tree.find('li.node-class > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        requests[0].resolve([{type: 'class', data: 'Unloaded child', attributes: {'data-uri': 'child'}}]);
        requests[1].resolve([{
            type: 'instance', data: 'Resource', attributes: {'data-uri': 'one', 'data-signature': 'sig'}
        }]);

        setTimeout(function () {
            try {
                var $host = $fixture.find('.bulk-selection-summary-host');
                assert.equal($host.find('.selection-summary-classes li').length, 2,
                    'fully selected parent and unloaded subclass are listed');
                assert.deepEqual($host.find('.selection-summary-classes .selection-summary-item-label').map(function () {
                    return $(this).text();
                }).get().sort(), ['Parent', 'Unloaded child'], 'both selected class labels are retained');
                assert.equal($host.find('.selection-summary-individual li').length, 0);
                assert.equal($tree.data('jstreeBulkSelection').getBulkSelection().filter(function (item) {
                    return item.type === 'instance';
                }).length, 1);
            } finally {
                done();
            }
        }, 50);
    });

    QUnit.test('class loading failure and clearing never apply partial results', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var requests = stubDeferredAjax();
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        var page = [];

        for (var index = 0; index < 30; index++) {
            page.push({type: 'instance', data: 'Item', attributes: {'data-uri': 'item-' + index}});
        }
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent" data-count="31"><a>Parent</a><ul>' +
                    '<li class="node-instance" data-uri="existing"><a>Existing</a></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree'}).attach(callbacks, actions);
        callbacks.onload();
        var $class = $tree.find('li.node-class > input.bulk-select-checkbox');
        var $item = $tree.find('li.node-instance > input.bulk-select-checkbox');

        $item.prop('checked', true).trigger('change');
        $class.prop('checked', true).trigger('change');
        requests[0].resolve(page);
        requests[1].reject();

        setTimeout(function () {
            assert.equal($tree.data('jstreeBulkSelection').getBulkSelection().length, 1, 'failed request keeps prior selection');
            assert.ok($class.prop('indeterminate'), 'class returns to its prior partial state');
            assert.notOk($item.prop('disabled'), 'checkboxes are re-enabled');

            $class.prop('checked', true).trigger('change');
            $tree.data('jstreeBulkSelection').clearSelection();
            // Resolve the stale request with a selectable instance: the canceled
            // traversal must not commit it into the selection.
            requests[2].resolve([{type: 'instance', data: 'Late', attributes: {'data-uri': 'late'}}]);
            setTimeout(function () {
                try {
                    var selection = $tree.data('jstreeBulkSelection').getBulkSelection();
                    assert.equal(selection.length, 0, 'clear cancels the pending result');
                    assert.equal(selection.filter(function (item) { return item.uri === 'late'; }).length, 0,
                        'the canceled traversal never commits the resolved instance');
                    assert.notOk($class.prop('checked'), 'class remains unchecked');
                } finally {
                    done();
                }
            }, 50);
        }, 50);
    });

    QUnit.test('reload and delete keep action context aligned with visible selection', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var handlers = {};
        var currentContext;
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function (events, callback) { handlers[events] = callback; },
            getBy: function () {},
            updateState: function () {},
            updateContext: function (context) { currentContext = context; }
        };

        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"></div></div>' +
                '<div class="section-trees"><ul class="tree"><li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                    '<li class="node-instance" data-uri="one" data-signature="sig-one"><a>One</a></li>' +
                    '<li class="node-instance" data-uri="two" data-signature="sig-two"><a>Two</a></li>' +
                '</ul></li></ul></div>' +
            '</div></div>'
        );

        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, {sectionId: 'manage_items', rootClassUri: 'root'}).attach(callbacks, actions);
        callbacks.onload();

        setTimeout(function () {
            var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');
            var bulk = $tree.data('jstreeBulkSelection');

            $items.eq(0).prop('checked', true).trigger('change');
            $items.eq(1).prop('checked', true).trigger('change');
            assert.equal(bulk.getBulkSelection().length, 2, 'both visible resources are selected');
            assert.ok($.isArray(currentContext), 'bulk context contains multiple resources');

            $tree.find('li.node-instance[data-uri="one"]').remove();
            $tree.find('li.node-class[data-uri="parent"]').attr('data-count', '1');
            bulk.afterNodesLoaded();

            assert.equal(bulk.getBulkSelection().length, 1, 'reload drops removed resource from selection model');
            assert.equal(currentContext.id, 'two', 'single remaining visible resource is the action context');

            handlers.removeNodes(currentContext, [{uri: 'two'}]);
            assert.strictEqual(currentContext.id, undefined, 'deleting the last selected resource removes stale action target');
            assert.strictEqual(currentContext.tree, $tree[0], 'tree context stays available for follow-up actions');
            done();
        }, 50);
    });

    function testSection(sectionId) {
    QUnit.test(sectionId + ': selection summary replaces the form and restores it on clear', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var contentAction = {id: 'properties', state: {disabled: false, active: true}};
        var alreadyDisabled = {id: 'disabled', state: {disabled: true, active: false}};
        var currentContext;
        var onRemove;
        var actions = {
            on: function (events, callback) {
                if (events === 'removeNodes') { onRemove = callback; }
            },
            updateContext: function (context) { currentContext = context; },
            getBy: function (id) {
                return id === 'properties' ? contentAction : id === 'disabled' ? alreadyDisabled : null;
            },
            updateState: function () {}
        };

        $fixture.html(
            '<div class="section-container"><div id="panel-' + sectionId + '">' +
                '<div class="content-container"><ul class="content-action-bar">' +
                    '<li id="properties" class="action" data-context="instance"></li>' +
                    '<li id="disabled" class="action" data-context="instance"></li></ul>' +
                    '<div class="content-block">Edit Resource Preview</div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="outer"><a>Outer</a><ul>' +
                    '<li class="node-class" data-uri="folder"><a>Shared reference</a><ul>' +
                        '<li class="node-instance" data-uri="one" data-signature="sig-one"><a>Shared example</a></li>' +
                        '<li class="node-instance" data-uri="two" data-signature="sig-two"><a>Reading comprehension</a></li>' +
                    '</ul></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );

        var $tree = $fixture.find('.tree');
        var $form = $fixture.find('.content-block');
        var bulk = createBulkSelection($tree, {sectionId: sectionId, rootClassUri: 'root'});
        bulk.attach(callbacks, actions);
        bulk.getActionContext({id: 'previous', type: 'instance'});
        callbacks.onload();

        setTimeout(function () {
            var $checkboxes = $tree.find('li.node-instance > input.bulk-select-checkbox');
            var $summary = $fixture.find('.bulk-selection-summary-host');

            assert.equal($fixture.find('.content-block').length, 1, 'only the resource form is a content block');
            $fixture.find('.content-block').html('Edit Resource Preview');
            assert.ok($summary.find('.selection-summary-individual .resource-list').length, 'loading a resource does not replace the summary');

            $checkboxes.eq(0).prop('checked', true).trigger('change');
            $checkboxes.eq(1).prop('checked', true).trigger('change');

            assert.equal($summary.find('h2').text(), 'Your selection');
            assert.equal($summary.find('.selection-summary-count').text(), {
                manage_items: '2 items',
                manage_tests: '2 tests',
                media_manager: '2 media'
            }[sectionId]);
            assert.equal($summary.find('.selection-summary-title').text(), {
                manage_items: 'Individual items (2)',
                manage_tests: 'Individual tests (2)',
                media_manager: 'Individual media (2)'
            }[sectionId]);
            assert.equal($summary.find('.selection-summary-individual .resource-list li').length, 2);
            assert.equal($summary.find('.selection-summary-folder').first().text(), 'Shared reference');
            assert.equal($form.css('display'), 'none', 'resource form is hidden');
            assert.notEqual($summary.css('display'), 'none', 'summary is visible');
            assert.ok(contentAction.state.disabled, 'single-resource action is disabled');
            assert.equal(currentContext.length, 2, 'action manager receives both resources');
            assert.equal(currentContext[0].id, 'one', 'action receives resource ID');
            assert.equal(currentContext[0].signature, 'sig-one', 'action receives signature');
            assert.equal(currentContext[0].rootClassUri, 'root', 'action receives root class');
            assert.strictEqual(currentContext.tree, $tree[0], 'action receives the tree');

            onRemove({tree: document.createElement('div')}, ['one']);
            assert.equal(currentContext.id, 'two', 'removeNodes always reconciles the submitting-tree catalog');
            assert.strictEqual(currentContext.tree, $tree[0], 'remaining resource becomes the action context');

            $tree.data('jstreeBulkSelection').clearSelection();
            assert.notEqual($form.css('display'), 'none', 'resource form is restored');
            assert.equal($summary.css('display'), 'none', 'summary is hidden');
            assert.equal($checkboxes.filter(':checked').length, 0);
            assert.notOk(contentAction.state.disabled, 'single-resource action is restored');
            assert.ok(alreadyDisabled.state.disabled, 'previously disabled action remains disabled');
            assert.equal(currentContext.id, 'previous', 'previous single-resource context is restored');
            done();
        }, 50);
    });
    }
    ['manage_items', 'manage_tests', 'media_manager'].forEach(testSection);

    QUnit.test('export form override survives tree reloads', function (assert) {
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block">Export form</div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                    '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                    '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        var bulk = createBulkSelection($tree, {sectionId: 'manage_items'});
        bulk.attach(callbacks, actions);
        // The factory result only exposes lifecycle helpers; the selection
        // API (showActionContent, ...) lives on the attached provider.
        var provider = $tree.data('jstreeBulkSelection');
        callbacks.onload();
        var $contentBlock = $fixture.find('.content-block');

        $tree.find('li.node-instance > input.bulk-select-checkbox').first().prop('checked', true).trigger('change');
        var $host = $fixture.find('.bulk-selection-summary-host');
        assert.notOk($host.hasClass('hidden'), 'summary is visible before the export form opens');

        var staleOwner = provider.showActionContent();
        var currentOwner = provider.showActionContent();
        assert.notOk(provider.restoreSelectionSummary(staleOwner), 'a stale request cannot restore the summary');
        assert.ok($host.hasClass('hidden'), 'the newer action keeps the content block visible');
        assert.notOk($contentBlock.hasClass('bulk-selection-content-hidden'), 'the newer form remains mounted');
        assert.ok($host.hasClass('hidden'), 'export form hides the summary');
        assert.notOk($contentBlock.hasClass('bulk-selection-content-hidden'), 'export form reveals the content block');

        callbacks.onload();
        assert.ok($host.hasClass('hidden'), 'the export form override survives the tree reload');
        assert.notOk($contentBlock.hasClass('bulk-selection-content-hidden'),
            'the export form stays revealed after the tree reload');

        provider.restoreSelectionSummary(currentOwner);
        assert.notOk($host.hasClass('hidden'), 'restoring the summary reveals it');
        assert.ok($contentBlock.hasClass('bulk-selection-content-hidden'), 'restoring the summary hides the form');
        assert.equal(
            $tree.find('input.bulk-select-checkbox:checked').length,
            1,
            'restoring the summary preserves selection'
        );
    });

    QUnit.test('a real tree reload preserves the mounted export form through the reload-driven reselection', function (assert) {
        var $fixture = $('#qunit-fixture');
        var provider = null;
        var onloads = 0;
        var republishes = [];
        var wipes = 0;
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () { onloads++; },
            // Mimics the jstree provider onselect tail: a row selection
            // republishes the context through change.taotree.
            onselect: function (node) {
                var $node = $(node);
                var nodeContext = {
                    id: $node.data('uri'),
                    classUri: $node.closest('li.node-class').attr('id')
                };
                $fixture.find('.tree')
                    .trigger('select.taotree', [nodeContext])
                    .trigger('change.taotree', [provider.getActionContext(nodeContext)]);
            }
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            // Mimics layout/actions.js + controller/main.js: a context change
            // republishes, and a multi-selection context replaces the content
            // block with an empty container unless the selection summary is
            // visible (controller/main.js contextchange guard).
            updateContext: function (context) {
                republishes.push(context);
                if (_.isArray(context) && context.length !== 1 &&
                    !$fixture.find('.bulk-selection-summary-host:not(.hidden)').length) {
                    wipes++;
                    $fixture.find('.content-block').first()
                        .html('<div class="main-container flex-container-form-main"></div>');
                }
            }
        };

        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block"><div class="export-form">Export form</div></div></div>' +
                '<div class="tree"><ul>' +
                    // The li ids must match the data-uris: TAO trees carry the
                    // encoded URI in the id, and the catalog reconciliation
                    // compares the decoded id with the data-uri (a mismatch
                    // would look like a resource moved to another class).
                    '<li class="node-class open" id="parent" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                        '<li class="node-instance" id="one" data-uri="one"><a>One</a></li>' +
                        '<li class="node-instance" id="two" data-uri="two"><a>Two</a></li>' +
                    '</ul></li>' +
                '</ul></div>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        // The change.taotree route used by the real provider onselect and
        // layout/actions.js to push a new context.
        $tree.on('change.taotree.reloadTest', function (e, context) {
            actions.updateContext(context || {});
        });

        var bulk = createBulkSelection($tree, {sectionId: 'manage_items'});
        bulk.attach(callbacks, actions);
        // The factory result carries getActionContext (used by the jstree
        // provider onselect), while the mounted API on the tree element
        // carries showActionContent (used by the export action binder).
        provider = {
            getActionContext: bulk.getActionContext,
            showActionContent: function () {
                $tree.data('jstreeBulkSelection').showActionContent();
            }
        };

        // Build the tree with the REAL jquery.tree engine: the callbacks the
        // bulk selection wrapped become the jsTree callbacks, so the refresh
        // below runs the production reselect-before-onload behavior instead of
        // a stubbed onload call.
        $tree.tree({
            ui: {theme_name: false},
            callback: callbacks
        });
        var tree = $.tree.reference($tree);
        assert.equal(onloads, 1, 'the initial load completed');

        // A genuine row selection: settings.selected is false, the full
        // onselect behavior runs.
        tree.select_branch($tree.find('#one'));
        assert.equal(republishes.length, 1, 'a genuine row selection republishes the context');

        // Two resources checked, then the export form is mounted.
        $tree.find('li[data-uri="one"] > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        $tree.find('li[data-uri="two"] > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        assert.equal(republishes.length, 3, 'the checkbox changes republish the bulk context');
        assert.equal(wipes, 0, 'the visible summary keeps the mounted form on checkbox changes');
        provider.showActionContent();

        // A real tree reload: jquery.tree.js reselects the previous row BEFORE
        // the onload callback fires. With the export override active, that
        // reselection must not republish the bulk context nor wipe the form.
        tree.refresh();
        assert.ok($tree.find('#one > a').first().hasClass('clicked'),
            'the real reload reselected the previous row (reselect-before-onload path)');
        assert.equal(onloads, 2, 'the reload completed and fired onload');
        assert.equal(republishes.length, 3, 'the reload-driven reselection does not republish the bulk context');
        assert.equal(wipes, 0, 'the mounted export form is not replaced with an empty container');
        assert.ok($fixture.find('.content-block .export-form').length, 'the export form stays mounted');
        assert.ok($fixture.find('.bulk-selection-summary-host').hasClass('hidden'),
            'the export form override survives the reload');
        assert.notOk($fixture.find('.content-block').hasClass('bulk-selection-content-hidden'),
            'the content block stays revealed after the reload');

        // A genuine click while the override is active still navigates: the
        // full onselect runs and the mounted form is replaced by the row load.
        tree.select_branch($tree.find('#two'));
        assert.equal(republishes.length, 4, 'a genuine row click still republishes the context');
        assert.equal(wipes, 1, 'a genuine row click still replaces the mounted form');

        // A refresh saves the current selection before its JSON response
        // arrives. Model that pending state: a real click must still publish
        // its provider context while only callbacks inside reselect() are
        // suppressed.
        tree.settings.selected = ['#two'];
        tree.select_branch($tree.find('#one'));
        assert.equal(republishes.length, 5, 'a genuine row click during a pending refresh still republishes context');
    });

    QUnit.test('move/copy destination reveal is cleared when the tree reload settles', function (assert) {
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            updateState: function () {},
            updateContext: function () {},
            getBy: function (id) {
                return id === 'nav-copy' ? {id: 'nav-copy', binding: 'copyTo', state: {}} : null;
            }
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block">Destination selector</div></div>' +
                '<div class="tree-action-bar-box"><ul class="tree-action-bar">' +
                    '<li class="action" id="nav-copy" data-action="copyTo" title="Copy To"><a>Copy To</a></li>' +
                '</ul></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                    '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                    '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        var bulk = createBulkSelection($tree, {sectionId: 'manage_items'});
        bulk.attach(callbacks, actions);
        var provider = $tree.data('jstreeBulkSelection');
        callbacks.onload();
        $tree.find('li.node-instance > input.bulk-select-checkbox').first().prop('checked', true).trigger('change');
        var $host = $fixture.find('.bulk-selection-summary-host');
        var $contentBlock = $fixture.find('.content-block');

        assert.notOk($host.hasClass('hidden'), 'summary is visible before the destination selector opens');

        provider.showActionContent();
        assert.ok($host.hasClass('hidden'), 'the export form override hides the summary before Copy To');
        $('#nav-copy', $fixture).trigger('click');
        assert.ok($host.hasClass('hidden'), 'the destination selector hides the summary');
        assert.notOk($contentBlock.hasClass('bulk-selection-content-hidden'),
            'the destination selector reveals the content block');

        callbacks.onload();
        assert.notOk($host.hasClass('hidden'), 'the tree reload restores the selection summary');
        assert.ok($contentBlock.hasClass('bulk-selection-content-hidden'),
            'the tree reload hides the destination selector again');
    });

    QUnit.test('selection changes clear the content override', function (assert) {
        var $fixture = $('#qunit-fixture');
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block">Export form</div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent" data-count="2"><a>Parent</a><ul>' +
                    '<li class="node-instance" data-uri="one"><a>One</a></li>' +
                    '<li class="node-instance" data-uri="two"><a>Two</a></li>' +
                '</ul></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        var bulk = createBulkSelection($tree, {sectionId: 'manage_items'});
        bulk.attach(callbacks, actions);
        // The factory result only exposes lifecycle helpers; the selection
        // API (showActionContent, unselect, ...) lives on the attached provider.
        var provider = $tree.data('jstreeBulkSelection');
        callbacks.onload();
        var $contentBlock = $fixture.find('.content-block');
        var $items = $tree.find('li.node-instance > input.bulk-select-checkbox');

        $items.eq(0).prop('checked', true).trigger('change');
        $items.eq(1).prop('checked', true).trigger('change');
        var $host = $fixture.find('.bulk-selection-summary-host');
        provider.showActionContent();
        assert.ok($host.hasClass('hidden'), 'export form hides the summary');

        // Unselect one of the two resources: the remaining selection keeps
        // the summary visible, so the assertions really check that unselect
        // dropped the content override.
        provider.unselect('one');
        assert.notOk($host.hasClass('hidden'), 'unselecting a resource restores the summary');
        assert.ok($contentBlock.hasClass('bulk-selection-content-hidden'), 'unselecting a resource hides the content block');

        $items.eq(0).prop('checked', true).trigger('change');
        provider.showActionContent();
        assert.ok($host.hasClass('hidden'), 'export form hides the summary again');

        provider.clearSelection();
        // With an empty catalog the summary is hidden either way, so re-select
        // one resource: the summary only comes back if clearSelection dropped
        // the override.
        $items.eq(0).prop('checked', true).trigger('change');
        assert.notOk($host.hasClass('hidden'), 'clearing the selection invalidated the override');
        assert.ok($contentBlock.hasClass('bulk-selection-content-hidden'),
            'clearing the selection hides the content block');
    });

    QUnit.test('a completed class selection keeps a form opened while the request was pending', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var requests = stubDeferredAjax();
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block">Export form</div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent"><a>Parent</a></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        var bulk = createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree'});
        bulk.attach(callbacks, actions);
        // The factory result only exposes lifecycle helpers; the selection
        // API (showActionContent, ...) lives on the attached provider.
        var provider = $tree.data('jstreeBulkSelection');
        callbacks.onload();
        var $contentBlock = $fixture.find('.content-block');

        // Phase 1: the export form opens while the class selection is still
        // loading; the successful request restores the summary instead of
        // wiping the mounted form with an empty container.
        $tree.find('li.node-class > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        provider.showActionContent();
        var $host = $fixture.find('.bulk-selection-summary-host');
        assert.ok($host.hasClass('hidden'), 'the export form hides the summary while the request is pending');

        requests[0].resolve([{type: 'class', data: 'Child', attributes: {'data-uri': 'child'}}]);
        requests[1].resolve([{
            type: 'instance', data: 'Two', attributes: {'data-uri': 'two', 'data-signature': 'sig-two'}
        }]);
        setTimeout(function () {
            try {
                assert.equal(provider.getBulkSelection().filter(function (item) { return item.type === 'instance'; }).length, 1, 'the class selection committed the loaded resource');
                assert.notOk($host.hasClass('hidden'), 'the completed request restores the summary');
                assert.ok($contentBlock.hasClass('bulk-selection-content-hidden'),
                    'the completed request hands the panel back to the summary, keeping the mounted form');
            } finally {
                restoreAjax();
                done();
            }
        }, 50);
    });

    QUnit.test('a failed class selection keeps the override opened during the request', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var requests = stubDeferredAjax();
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        $fixture.html(
            '<div class="section-container"><div id="panel-manage_items">' +
                '<div class="content-container"><div class="content-block">Export form</div></div>' +
                '<ul class="tree"><li class="node-class" data-uri="parent"><a>Parent</a></li></ul>' +
            '</div></div>'
        );
        var $tree = $fixture.find('.tree');
        var bulk = createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree'});
        bulk.attach(callbacks, actions);
        // The factory result only exposes lifecycle helpers; the selection
        // API (showActionContent, ...) lives on the attached provider.
        var provider = $tree.data('jstreeBulkSelection');
        callbacks.onload();
        var $contentBlock = $fixture.find('.content-block');
        $tree.find('li.node-class > input.bulk-select-checkbox').prop('checked', true).trigger('change');
        provider.showActionContent();
        var $host = $fixture.find('.bulk-selection-summary-host');
        requests[0].reject();
        setTimeout(function () {
            try {
                assert.equal(provider.getBulkSelection().length, 0, 'the failed request did not commit anything');
                assert.ok($host.hasClass('hidden'), 'the failed request keeps the export form override');
                assert.notOk($contentBlock.hasClass('bulk-selection-content-hidden'),
                    'the failed request keeps the content block revealed');
            } finally {
                restoreAjax();
                done();
            }
        }, 50);
    });

    QUnit.module('jstree provider event binding');

    QUnit.test('re-binding keeps the bulk removal listener and stacks no provider handlers', function (assert) {
        var $tree = $('<ul class="tree"></ul>').appendTo('#qunit-fixture');
        var calls = {provider: 0, bulk: 0};

        function providerEvents() {
            return {
                removenode: function () {
                    calls.provider++;
                }
            };
        }

        jstreeProvider.bindProviderEvents($tree, providerEvents());
        // A bulk-selection attach registers its own listener on the container.
        $tree.on('removenode.taotree.jstreeBulk', function () {
            calls.bulk++;
        });

        // A tree re-initialization rebinds the provider handlers on the same node.
        jstreeProvider.bindProviderEvents($tree, providerEvents());

        $tree.trigger('removenode.taotree', [{id: 'x'}]);

        assert.equal(calls.provider, 1, 'the provider handler runs exactly once after re-binding');
        assert.equal(calls.bulk, 1, 'the bulk removal listener survives the provider cleanup');
    });

    QUnit.test('load invalidation is scoped to deletions affecting the traversal', function (assert) {
        var done = assert.async();
        var $fixture = $('#qunit-fixture');
        var originalAjax = $.ajax;
        var requests = [];
        var callbacks = {
            onparse: function (html) { return $(html); },
            onload: function () {}
        };
        var actions = {
            on: function () {},
            getBy: function () {},
            updateState: function () {},
            updateContext: function () {}
        };
        var page = [];
        var index;

        for (index = 0; index < 30; index++) {
            page.push({type: 'instance', data: 'Item', attributes: {'data-uri': 'p-item-' + index}});
        }
        $.ajax = function (options) {
            var deferred = $.Deferred();
            requests.push({options: options, deferred: deferred});
            return deferred.promise();
        };
        restoreAjax = function () {
            $.ajax = originalAjax;
        };

        try {
            $fixture.html(
                '<div class="section-container"><div id="panel-manage_items">' +
                    '<div class="content-container"><div class="content-block"></div></div>' +
                    '<ul class="tree"><li class="node-class" data-uri="other"><a>Other</a><ul>' +
                        '<li class="node-instance" data-uri="unrelated"><a>Unrelated</a></li>' +
                    '</ul></li>' +
                    '<li class="node-class" data-uri="parent" data-count="31"><a>Parent</a></li></ul>' +
                '</div></div>'
            );
            var $tree = $fixture.find('.tree');
            createBulkSelection($tree, {sectionId: 'manage_items', url: '/tree'}, {}, function (response) {
                return response.tree || response;
            })
                .attach(callbacks, actions);
            callbacks.onload();
            var bulk = $tree.data('jstreeBulkSelection');

            // Phase 1: an unrelated deletion while a class load is in flight must
            // not discard the load.
            $tree.find('li[data-uri="parent"] > input.bulk-select-checkbox').prop('checked', true).trigger('change');
            assert.equal(requests[0].options.data.classUri, 'parent', 'loads the selected class');

            bulk.removeSelected('unrelated');
            requests[0].deferred.resolve([{type: 'instance', data: 'One', attributes: {'data-uri': 'p-one'}}]);

            setTimeout(function () {
                var selection = bulk.getBulkSelection();
                var instances = selection.filter(function (item) { return item.type === 'instance'; });
                assert.equal(instances.length, 1, 'the unrelated deletion did not discard the load');
                assert.equal(instances[0].uri, 'p-one', 'the load committed its result');

                // Phase 2: a deletion of a resource staged by an in-flight load
                // must still invalidate that load.
                $tree.find('li[data-uri="parent"] > input.bulk-select-checkbox').prop('checked', true).trigger('change');
                assert.equal(requests[1].options.data.classUri, 'parent', 'restarts the class load');
                // Exactly pageSize instances (one of them the soon-to-be-deleted
                // resource) so the traversal keeps paging and the deletion can
                // invalidate the load while it is still in flight.
                requests[1].deferred.resolve(page.slice(0, 29).concat([
                    {type: 'instance', data: 'Del', attributes: {'data-uri': 'p-del'}}
                ]));
                assert.equal(requests[2].options.data.offset, 30, 'pages the in-flight load');
                bulk.removeSelected('p-del');
                requests[2].deferred.resolve([{type: 'instance', data: 'Late', attributes: {'data-uri': 'p-late'}}]);

                setTimeout(function () {
                    try {
                        selection = bulk.getBulkSelection();
                        instances = selection.filter(function (item) { return item.type === 'instance'; });
                        assert.equal(instances.length, 1, 'the affected load was invalidated');
                        assert.equal(instances[0].uri, 'p-one', 'the prior selection is preserved');
                        assert.equal(selection.filter(function (item) { return item.uri === 'p-del'; }).length, 0,
                            'the staged deleted resource is not committed');
                        assert.equal(selection.filter(function (item) { return item.uri === 'p-late'; }).length, 0,
                            'the discarded load does not commit further results');
                    } finally {
                        restoreAjax();
                        done();
                    }
                }, 50);
            }, 50);
        } catch (error) {
            restoreAjax();
            throw error;
        }
    });
});
