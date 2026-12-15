/**
 * Console logging for troubleshooting, on only when Debug Mode is enabled in the admin settings.
 * Never logs personal data: callers pass event names, URLs, status codes and amounts.
 */
define([], function () {
    'use strict';

    var on = false;

    function log() {
        var args;

        if (on && window.console && console.log) {
            args = Array.prototype.slice.call(arguments);
            args.unshift('%c[Amwal]', 'color:#514943;font-weight:700');
            console.log.apply(console, args);
        }
    }

    log.enable = function (flag) {
        on = !!flag;
    };

    return log;
});
