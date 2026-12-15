define([
    'Amwal_Payments/js/view/payment/method-renderer/amwal-method',
    'mage/translate'
], function (Component, $t) {
    'use strict';

    // Same look as V1 (titles, card logos, secure text); the payment itself starts on our own button.
    return Component.extend({
        defaults: {
            template: 'Amwal_Payments/payment/amwal-payment/form'
        },

        getTitle: function () {
            return $t('Quick checkout (Amwal)');
        },

        supportsApplePay: function () {
            return !!(window.ApplePaySession && window.ApplePaySession.canMakePayments());
        },

        getSecureText: function () {
            return this.supportsApplePay()
                ? $t('Pay securely with MADA, credit cards or with Apple Pay')
                : $t('Pay securely with MADA and credit cards');
        }
    });
});
