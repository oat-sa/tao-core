define(function () {
    'use strict';
    var stub = function (config) {
        stub.config = config;
        return {
            on: function () { return this; },
            createTask: function () {}
        };
    };
    return stub;
});
