define(['jquery'], function ($) {
    'use strict';

    let logoutCalls = 0;
    let errors = [];
    define('core/router', [], function () {
        return { dispatchUrl: function () {} };
    });
    define('core/history', [], function () {
        return { fixBrokenBrowsers: function () {} };
    });
    define('uikitLoader', [], function () {
        return { startEventComponents: function () {} };
    });
    define('helpers', [], function () {
        return { _url: function () {
            return '';
        } };
    });
    define('layout/logout-event', [], function () {
        return function () {
            logoutCalls++;
        };
    });
    define('ui/feedback', [], function () {
        return function () {
            return { error: function (message) {
                errors.push(message);
            } };
        };
    });

    QUnit.module('forbidden responses', {
        beforeEach: function () {
            logoutCalls = 0;
            errors = [];
        },
        afterEach: function () {
            $(document).off('ajaxError ajaxComplete');
        }
    });

    [
        { name: 'authenticated denial', response: { data: { authenticated: true }, message: 'Forbidden' }, logout: 0 },
        { name: 'expired session', response: { data: { authenticated: false } }, logout: 1 },
        { name: 'legacy forbidden response', response: {}, logout: 1 },
        { name: 'JSON authenticated denial', response: { authenticated: true, errorMsg: 'Forbidden' }, logout: 0 }
    ].forEach(function (scenario) {
        QUnit.test(scenario.name, function (assert) {
            const done = assert.async();
            require(['controller/backoffice'], function (controller) {
                controller.start();
                $(document).trigger('ajaxError', [
                    { status: 403, responseText: JSON.stringify(scenario.response) },
                    { type: 'GET' },
                    'Forbidden'
                ]);
                assert.strictEqual(logoutCalls, scenario.logout, 'only session failures request login');
                assert.strictEqual(errors.length, scenario.logout ? 0 : 1, 'permission denial is reported');
                if (!scenario.logout) {
                    assert.strictEqual(errors[0], 'Forbidden', 'shows permission feedback');
                }
                done();
            });
        });
    });
});