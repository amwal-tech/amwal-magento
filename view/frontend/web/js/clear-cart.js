/**
 * Empties the mini-cart on the order success page: the cart section is cached in the browser and
 * is only refreshed by Magento's own JS, which did not place this order.
 */
define(['Magento_Customer/js/customer-data', 'Amwal_Payments/js/pending'], function (customerData, pending) {
    'use strict';

    return function () {
        pending.clear();
        customerData.invalidate(['cart']);
        customerData.reload(['cart'], true);
    };
});
