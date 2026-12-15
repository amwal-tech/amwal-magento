/**
 * Loads Amwal's <amwal-widget> web component once and configures widget elements.
 */
define([], function () {
    'use strict';

    // An exact version: whatever is published as "latest" would run on the store's product, cart and checkout
    // pages without anyone having looked at it. Raise it on purpose, after trying the new release.
    var SDK = 'https://cdn.jsdelivr.net/npm/@amwaljs/checkout-button@0.3.6/dist/checkout/checkout.esm.js',
        loaded = false;

    function load() {
        var script;

        if (loaded || document.querySelector('script[data-amwal-widget]')) {
            loaded = true;

            return;
        }

        script = document.createElement('script');
        script.type = 'module';
        script.src = SDK;
        script.setAttribute('data-amwal-widget', '1');
        document.head.appendChild(script);
        loaded = true;
    }

    /**
     * @param {HTMLElement} el the <amwal-widget> element
     * @param {Object} cfg {price, currency, installmentsCount, locale}
     */
    function configure(el, cfg) {
        load();
        el.config = {
            price: cfg.price,
            installmentsCount: cfg.installmentsCount || 6,
            currency: cfg.currency || 'SAR'
        };
        el.locale = cfg.locale || 'en';
        el.showMonthlyPayment = true;
        el.showGreenBorder = true;
    }

    return {load: load, configure: configure};
});
