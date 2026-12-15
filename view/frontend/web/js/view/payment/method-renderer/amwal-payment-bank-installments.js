define([
    'Amwal_Payments/js/view/payment/method-renderer/amwal-method',
    'mage/translate'
], function (Component, $t) {
    'use strict';

    // The Amwal page is opened with only the 0% bank installment plans (server side).
    return Component.extend({
        defaults: {
            template: 'Amwal_Payments/payment/amwal-payment-bank-installments/form'
        },

        getTitle: function () {
            return $t('0% credit card installments, up to 2% miles/rewards');
        },

        getDescription: function () {
            return $t('0% bank installment, up to 12 months with instant approval.');
        }
    });
});
