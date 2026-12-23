define([
    'jquery', 'layout/actions/binder', 'layout/actions/common',
    'layout/tree/provider/jstreeBulkSelection', 'test/layout/actions/bulkDeleteAction/taskButtonStub'
], function ($, binder, registerCommonActions, createBulkSelection, taskButton) {
    'use strict';

    QUnit.module('bulk delete action');

    QUnit.test('individual resources do not submit their parent class for deletion', function (assert) {
        var callbacks = { onparse: function (html) { return $(html); }, onload: function () {} };
        var actions = { on: function () {}, getBy: function () {}, updateState: function () {}, updateContext: function () {} };
        var $fixture = $('#qunit-fixture');
        $fixture.html('<div id="panel-manage_items"><div class="content-container"><div class="content-block"></div></div>' +
            '<ul class="tree"><li class="node-class" data-uri="parent" data-signature="class-sig" data-count="2"><a>Parent</a><ul>' +
            '<li class="node-instance" data-uri="one" data-signature="sig-one"><a>One</a></li>' +
            '<li class="node-instance" data-uri="two" data-signature="sig-two"><a>Two</a></li></ul></li></ul></div>');
        var $tree = $fixture.find('.tree');
        createBulkSelection($tree, { sectionId: 'manage_items' }).attach(callbacks, actions);
        callbacks.onload();
        $tree.find('.node-instance > input').each(function () {
            $(this).prop('checked', true).trigger('change');
        });
        registerCommonActions();
        binder.exec({ binding: 'removeNodes', url: '/deleteAll' }, $tree.data('jstreeBulkSelection').getBulkSelection());
        assert.strictEqual(taskButton.config.taskCreationUrl, '/deleteAllAsync');
        assert.deepEqual(taskButton.config.taskCreationData, {
            ids: [{ id: 'one', signature: 'sig-one' }, { id: 'two', signature: 'sig-two' }],
            classes: []
        }, 'the actual delete action submits only the resources');
    });

    QUnit.test('explicit class selection is submitted for deletion', function (assert) {
        binder.exec({ binding: 'removeNodes', url: '/deleteAll' }, [
            { type: 'class', id: 'parent', signature: 'class-sig' },
            { type: 'instance', id: 'one', signature: 'sig-one', classUri: 'parent' }
        ]);
        assert.deepEqual(taskButton.config.taskCreationData.classes,
            [{ id: 'parent', signature: 'class-sig' }], 'the explicitly selected class is submitted');
    });
});
