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

define(['layout/actions/buildBulkExportRequest'], function (buildBulkExportRequest) {
    'use strict';

    QUnit.module('buildBulkExportRequest');

    QUnit.test('module', function (assert) {
        assert.expect(1);
        assert.equal(typeof buildBulkExportRequest, 'function', 'The module exposes a function');
    });

    QUnit.test('returns null when nothing is selected', function (assert) {
        assert.expect(3);

        assert.strictEqual(buildBulkExportRequest(null), null, 'null context gives null');
        assert.strictEqual(buildBulkExportRequest([]), null, 'empty array gives null');
        assert.strictEqual(buildBulkExportRequest([{ type: 'class', uri: 'http://x.test#C' }]), null, 'class only selection gives null');
    });

    QUnit.test('builds payload from a single instance context', function (assert) {
        assert.expect(6);

        const data = buildBulkExportRequest({
            type: 'instance',
            uri: 'http://tao.test/Item.rdf#i1',
            classUri: 'http://tao.test/Item.rdf#C1',
            rootClassUri: 'http://tao.test/Item.rdf#Item'
        });

        assert.strictEqual(data.uri, 'http://tao.test/Item.rdf#i1', 'uri is the raw first instance uri');
        assert.strictEqual(data.id, 'http://tao.test/Item.rdf#i1', 'id mirrors the uri for ACL');
        assert.strictEqual(data.classUri, 'http://tao.test/Item.rdf#C1', 'classUri prefers the parent class');
        assert.strictEqual(data.type, 'instance', 'type is instance');

        const instances = JSON.parse(decodeURIComponent(data.instances));
        // tao_helpers_Uri::encode: '://' -> _2_, '/' -> _1_, '.' -> _0_, '#' -> _3_
        assert.deepEqual(
            instances,
            ['http_2_tao_0_test_1_Item_0_rdf_3_i1'],
            'instances carries the encoded uri'
        );
        assert.equal(instances.length, 1, 'one instance');
    });

    QUnit.test('builds payload from multiple instance contexts and deduplicates', function (assert) {
        assert.expect(5);

        const data = buildBulkExportRequest([
            { type: 'instance', uri: 'http://tao.test/Item.rdf#i1', classUri: 'http://tao.test/Item.rdf#C1' },
            { type: 'instance', uri: 'http://tao.test/Item.rdf#i2', classUri: 'http://tao.test/Item.rdf#C1' },
            { type: 'instance', uri: 'http://tao.test/Item.rdf#i1', classUri: 'http://tao.test/Item.rdf#C1' }
        ]);

        assert.strictEqual(data.uri, 'http://tao.test/Item.rdf#i1', 'first instance anchors uri/id');
        assert.strictEqual(data.classUri, 'http://tao.test/Item.rdf#C1', 'first instance class anchors classUri');

        const instances = JSON.parse(decodeURIComponent(data.instances));
        assert.equal(instances.length, 2, 'duplicated uris are removed');
        assert.ok(instances.indexOf('http_2_tao_0_test_1_Item_0_rdf_3_i1') > -1, 'first uri is encoded');
        assert.ok(instances.indexOf('http_2_tao_0_test_1_Item_0_rdf_3_i2') > -1, 'second uri is encoded');
    });

    QUnit.test('falls back to rootClassUri and id when classUri/uri are missing', function (assert) {
        assert.expect(4);

        const data = buildBulkExportRequest([
            { type: 'instance', id: 'http://tao.test/Item.rdf#i7', rootClassUri: 'http://tao.test/Item.rdf#Item' },
            { type: 'instance', id: 'http://tao.test/Item.rdf#i8', rootClassUri: 'http://tao.test/Item.rdf#Item' }
        ]);

        assert.strictEqual(data.uri, 'http://tao.test/Item.rdf#i7', 'uri falls back to id');
        assert.strictEqual(data.classUri, 'http://tao.test/Item.rdf#Item', 'classUri falls back to rootClassUri');

        const instances = JSON.parse(decodeURIComponent(data.instances));
        assert.equal(instances.length, 2, 'both ids are collected');
        assert.ok(instances.indexOf('http_2_tao_0_test_1_Item_0_rdf_3_i8') > -1, 'ids are encoded in instances');
    });
});
