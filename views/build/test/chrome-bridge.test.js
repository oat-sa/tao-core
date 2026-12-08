/*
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
 *
 */

/**
 * Focused regression tests for `views/build/config/chrome-bridge.js`.
 *
 * grunt-contrib-qunit injects the bridge into every frame via
 * `page.evaluateOnNewDocument` (grunt-contrib-qunit/tasks/qunit.js:401). Its own
 * wrapper defers the bridge to `DOMContentLoaded` when `window.QUnit` is absent
 * at document-creation time. Test fixture frames (the iframeResizer
 * `framecontent*.html` pages and synthetic `about:blank` frames) never load
 * QUnit, so the deferred bridge used to run there with no QUnit and
 * `QUnit.config` threw `ReferenceError: QUnit is not defined` (CI run
 * 47843138728, job 146711781374). The bridge now bails out early in non-runner
 * child frames that lack QUnit, while preserving load-failure detection in the
 * top runner frame.
 *
 * These tests use the built-in `node:test` runner (no installs required) and a
 * minimal `vm` sandbox that simulates the relevant frame shapes.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const bridgePath = path.join(__dirname, '..', 'config', 'chrome-bridge.js');
const bridgeSrc = fs.readFileSync(bridgePath, 'utf8');

/**
 * Creates a minimal QUnit stub capturing the callbacks the bridge registers.
 * @returns {Object}
 */
function createQUnitStub() {
    const handlers = {};
    return {
        config: { reorder: undefined, autorun: undefined },
        begin: (fn) => { handlers.begin = fn; },
        moduleStart: (fn) => { handlers.moduleStart = fn; },
        moduleDone: (fn) => { handlers.moduleDone = fn; },
        done: (fn) => { handlers.done = fn; },
        on: (event, fn) => { handlers[event] = fn; },
        log: (fn) => { handlers.log = fn; },
        dump: { parse: (x) => x },
        _handlers: handlers
    };
}

/**
 * Evaluates the bridge in a sandboxed, window-like context.
 *
 * @param {Object} options
 * @param {boolean} options.isTop - whether the frame is the top runner frame
 * @param {boolean} options.hasQUnit - whether `QUnit` is present in the frame
 * @returns {{threw:Error|null, emitted:Array, loadTimerArmed:boolean, window:Object, qunit:Object|null}}
 */
function runBridge({ isTop, hasQUnit }) {
    const emitted = [];
    let loadTimerArmed = false;
    const qunit = hasQUnit ? createQUnitStub() : undefined;

    const window = {};
    if (hasQUnit) {
        // In a real QUnit-less frame `window.QUnit` is simply absent, so the
        // guard sees `typeof window.QUnit === 'undefined'`. Mirror that by not
        // defining the property when `hasQUnit` is false.
        window.QUnit = qunit;
    }
    window.top = isTop ? window : { __otherFrame: true };
    window.location = {
        href: isTop
            ? 'http://127.0.0.1:8091/tao/views/js/test/iframeResizer/test.html'
            : 'about:blank'
    };

    const sandbox = {
        window,
        // In a browser `self === window`; the bridge only uses `self` to emit
        // back to grunt-contrib-qunit's exposed function.
        self: {
            __grunt_contrib_qunit__: (...args) => emitted.push(args)
        },
        // Only expose the bare `QUnit` global when the frame has QUnit. When it
        // is absent, referencing the bare `QUnit` must throw a ReferenceError,
        // exactly as it does in a real browser.
        ...(hasQUnit ? { QUnit: qunit } : {}),
        setTimeout: () => { loadTimerArmed = true; return 1; },
        clearTimeout: () => {},
        location: window.location
    };

    vm.createContext(sandbox);

    let threw = null;
    try {
        vm.runInContext(bridgeSrc, sandbox, { filename: 'chrome-bridge.js' });
    } catch (e) {
        threw = e;
    }

    return { threw, emitted, loadTimerArmed, window, qunit };
}

test('bridge skips a non-top child frame without QUnit (no throw, no timer, no emit)', () => {
    const { threw, emitted, loadTimerArmed } = runBridge({ isTop: false, hasQUnit: false });

    assert.equal(threw, null, 'bridge must not throw in a QUnit-less child frame');
    assert.equal(loadTimerArmed, false, 'bridge must not arm the load timer in a QUnit-less child frame');
    assert.deepEqual(emitted, [], 'bridge must not emit grunt events in a QUnit-less child frame');
});

test('bridge still runs in the top runner frame when QUnit is present (arms timer, sets config)', () => {
    const { threw, loadTimerArmed, qunit } = runBridge({ isTop: true, hasQUnit: true });

    assert.equal(threw, null, 'bridge must not throw in the runner frame with QUnit present');
    assert.equal(loadTimerArmed, true, 'bridge must arm the load timer in the runner frame for load-failure detection');
    assert.equal(qunit.config.reorder, false, 'bridge must keep QUnit test order');
    assert.equal(qunit.config.autorun, false, 'bridge must keep QUnit autorun off');
    assert.equal(typeof qunit._handlers.begin, 'function', 'bridge must register QUnit.begin');
    assert.equal(typeof qunit._handlers.testStart, 'function', 'bridge must register QUnit testStart');
    assert.equal(typeof qunit._handlers.testEnd, 'function', 'bridge must register QUnit testEnd');
    assert.equal(typeof qunit._handlers.runEnd, 'function', 'bridge must register QUnit runEnd');
});

test('bridge does not bail in the top runner frame when QUnit is missing (preserves load-failure/real-error path)', () => {
    const { threw, loadTimerArmed } = runBridge({ isTop: true, hasQUnit: false });

    // A QUnit-less TOP frame is the runner failing to load QUnit, which is a
    // genuine load failure, not a fixture frame. The bridge must NOT
    // short-circuit: it arms the load timer (so fail.load can fire) and then
    // surfaces the real ReferenceError from the QUnit.config access.
    assert.equal(loadTimerArmed, true, 'bridge must arm the load timer in the top frame even without QUnit');
    assert.ok(threw, 'bridge must throw in a QUnit-less runner frame');
    assert.equal(threw.name, 'ReferenceError', 'bridge must surface the real ReferenceError in a QUnit-less runner frame');
    assert.match(threw.message, /QUnit/);
});

test('bridge does not bail in a child frame that legitimately loads QUnit', () => {
    const { threw, loadTimerArmed, qunit } = runBridge({ isTop: false, hasQUnit: true });

    // A child frame that does load QUnit should still run the bridge; the guard
    // only short-circuits frames that BOTH are non-top AND lack QUnit.
    assert.equal(threw, null, 'bridge must not throw in a QUnit-bearing child frame');
    assert.equal(loadTimerArmed, true, 'bridge must arm the load timer in a QUnit-bearing child frame');
    assert.equal(qunit.config.reorder, false);
});
