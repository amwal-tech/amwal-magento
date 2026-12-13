define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, rendererList) {
    'use strict';

    var config = window.checkoutConfig.payment.amwal_payments || {};

    if (config.isActive) {
        rendererList.push({
            type: 'amwal_payments',
            component: 'Amwal_Payments/js/view/payment/method-renderer/amwal-payment'
        });
    }

    if (config.isBankInstallmentsActive) {
        rendererList.push({
            type: 'amwal_payments_bank_installments',
            component: 'Amwal_Payments/js/view/payment/method-renderer/amwal-payment-bank-installments'
        });
    }

    return Component.extend({});
});
