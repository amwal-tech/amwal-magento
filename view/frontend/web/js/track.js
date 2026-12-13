/**
 * Funnel counters: tells the store which step a shopper reached. Sends only the step name, the button
 * position and a random id kept for this browser visit (no personal data). Never blocks the page.
 */
define(['jquery', 'mage/cookies'], function ($) {
    'use strict';

    var sent = {}, key = '';

    function visitKey() {
        if (key) {
            return key;
        }
        try {
            key = window.sessionStorage.getItem('amwalVisit') || '';
        } catch (err) {
            key = '';
        }
        if (!/^[a-f0-9]{32}$/.test(key)) {
            key = Array.apply(null, new Array(16)).map(function () {
                return ('0' + Math.floor(Math.random() * 256).toString(16)).slice(-2);
            }).join('');
            try {
                window.sessionStorage.setItem('amwalVisit', key);
            } catch (err) {
                // The id then only lives for this page.
            }
        }

        return key;
    }

    /**
     * @param {String} url track endpoint
     * @param {String} event step name
     * @param {String} entry product|cart|minicart
     * @param {String} [variant]
     */
    function track(url, event, entry, variant) {
        var id = entry + ':' + event, data;

        if (!url || sent[id]) {
            return;
        }
        sent[id] = true;
        data = new window.FormData();
        data.append('form_key', $.mage.cookies.get('form_key') || '');
        data.append('event', event);
        data.append('entry', entry);
        data.append('key', visitKey());
        if (variant) {
            data.append('variant', variant);
        }
        try {
            if (!(navigator.sendBeacon && navigator.sendBeacon(url, data))) {
                window.fetch(url, {method: 'POST', body: data, credentials: 'same-origin', keepalive: true});
            }
        } catch (err) {
            // Statistics are optional.
        }
    }

    track.visitKey = visitKey;

    return track;
});
