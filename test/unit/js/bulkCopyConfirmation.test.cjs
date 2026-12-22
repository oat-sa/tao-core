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
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const lodash = require('../../../views/node_modules/lodash');

async function runCase(response, accept) {
    const bindings = {};
    const calls = [];
    let selectorConfig;
    let confirm;
    let reset = false;
    let created = 0;
    const taskQueue = {
        trigger(event) { if (event === 'created') created++; },
        pollSingle: async () => ({ finished: false, task: { id: 'task' } }),
        pollAll() {}
    };
    const selector = {
        taskCreationButton: { terminate() { return this; }, reset() { reset = true; return this; } },
        resourceSelector: { getSelection: () => [{ uri: 'destination' }] },
        getElement: () => ({ find: () => ({ val: () => 'acl' }) }),
        on() { return this; }
    };
    const jq = () => ({ find() { return this; } });
    const modules = {
        module: { config: () => ({}) }, jquery: jq, i18n: x => x, lodash,
        'core/promise': Promise, 'layout/section': { current: () => ({ updateContentBlock() {} }), selected: {} },
        'layout/actions/binder': { register(name, fn) { bindings[name] = fn; } },
        'util/url': { route: () => '/route' },
        'layout/permissions': {},
        'ui/destination/selector': (container, options) => { selectorConfig = options; return selector; },
        'ui/taskQueue/taskQueue': taskQueue,
        'ui/dialog/confirm': (message, yes, no) => { confirm = { yes, no }; }
    };
    function loadAmd(relativePath) {
        let exported;
        const source = fs.readFileSync(path.join(__dirname, relativePath), 'utf8');
        vm.runInNewContext(source, {
            Promise,
            define(deps, factory) { exported = factory(...deps.map(name => modules[name])); }
        });
        return exported;
    }
    modules['core/request'] = async options => {
        calls.push(options);
        return { success: true, data: calls.length === 1 ? response : { task: { id: 'task' } } };
    };
    modules['core/dataProvider/request'] = loadAmd('../../../views/node_modules/@oat-sa/tao-core-sdk/dist/core/dataProvider/request.js');
    modules['provider/resources'] = loadAmd('../../../views/js/provider/resources.js');
    const source = fs.readFileSync(path.join(__dirname, '../../../views/js/layout/actions/common.js'), 'utf8');
    vm.runInNewContext(source, { define(deps, factory) { factory(...deps.map(name => modules[name]))(); } });
    bindings.copyTo.call({ url: '/copyAll' }, [{ id: 'one', signature: 'sig', rootClassUri: 'root' }]);
    const data = selectorConfig.taskCreationData();
    const result = selectorConfig.taskQueue.create('/copyAll', data);
    await new Promise(resolve => setImmediate(resolve));
    if (response.status === 'diff') {
        assert.ok(confirm, 'metadata differences request confirmation');
        assert.equal(created, 0, 'task is not registered before confirmation');
        if (accept) {
            confirm.yes();
            await result;
            assert.equal(calls.length, 2);
            assert.equal(calls[1].data.confirmed, true);
            assert.equal(calls[0].data.confirmed, false);
            assert.equal(created, 1);
        } else {
            confirm.no();
            await assert.rejects(result, error => error.copyCancelled === true);
            assert.equal(calls.length, 1, 'cancel does not submit a confirmed copy');
            assert.equal(created, 0, 'cancel does not register a task');
            assert.ok(reset);
        }
    } else {
        await result;
        assert.equal(confirm, undefined, 'matching schema does not prompt');
        assert.equal(calls.length, 1);
        assert.equal(created, 1);
    }
}

(async () => {
    await runCase({ status: 'diff', data: [{ label: 'Metadata' }] }, false);
    await runCase({ status: 'diff', data: [{ label: 'Metadata' }] }, true);
    await runCase({ task: { id: 'task' } }, false);
    process.stdout.write('bulk copy confirmation: 3 cases passed\n');
})().catch(error => { console.error(error); process.exitCode = 1; });
