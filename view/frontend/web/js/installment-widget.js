/**
 * Product / cart page widget. On the product page the price follows option changes.
 */
define(['jquery', 'Amwal_Payments/js/widget-loader'], function ($, loader) {
    'use strict';

    return function (config) {
        var el = document.querySelector('.amwal-installment-widget amwal-widget');

        if (!el || !config) {
            return;
        }

        loader.configure(el, config);

        if (config.tracksProductPrice) {
            $('[data-role=priceBox]').on('priceUpdated', function (event, prices) {
                var amount = prices && prices.finalPrice ? Number(prices.finalPrice.amount) : 0;

                if (amount > 0) {
                    loader.configure(el, $.extend({}, config, {price: Math.round(amount * 100) / 100}));
                }
            });
        }
    };
});
