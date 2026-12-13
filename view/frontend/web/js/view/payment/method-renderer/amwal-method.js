define([
    'jquery',
    'Magento_Checkout/js/view/payment/default',
    'Magento_Checkout/js/action/set-payment-information',
    'Magento_Checkout/js/model/full-screen-loader',
    'Amwal_Payments/js/amwal-modal',
    'mage/translate'
], function ($, Component, setPaymentInformation, fullScreenLoader, amwalModal, $t) {
    'use strict';

    // No order is placed here: the order is created on the server once Amwal confirms the payment.
    return Component.extend({
        defaults: {
            template: 'Amwal_Payments/payment/amwal-payment/form'
        },

        getCreateUrl: function () {
            return window.checkoutConfig.payment.amwal_payments.createUrl;
        },

        continueToAmwal: function () {
            var self = this;

            if (!this.validate() || !this.isPlaceOrderActionAllowed()) {
                return;
            }

            this.isPlaceOrderActionAllowed(false);
            fullScreenLoader.startLoader();

            // Saves the billing address and the selected method on the quote first.
            setPaymentInformation(this.messageContainer, this.getData())
                .done(function () {
                    $.ajax({
                        url: self.getCreateUrl(),
                        type: 'POST',
                        dataType: 'json',
                        data: {form_key: $.mage.cookies.get('form_key')}
                    }).done(function (response) {
                        // The mode comes from the server (admin setting), not from the page.
                        if (response.mode === 'modal') {
                            self.openModal(response.redirect_url);
                        } else {
                            window.location.assign(response.redirect_url);
                        }
                    }).fail(function (xhr) {
                        var message = xhr.responseJSON && xhr.responseJSON.message;

                        self.messageContainer.addErrorMessage({
                            message: message || $t('Unable to start the payment. Please try again.')
                        });
                        self.release();
                    });
                })
                .fail(function () {
                    self.release();
                });
        },

        /**
         * Shows the Amwal payment page in a one-click-checkout style overlay. When the payment
         * finishes, the return page moves the whole window on (see breakout.js). Closing the
         * overlay without paying just gives the button back.
         */
        openModal: function (url) {
            var self = this;

            fullScreenLoader.stopLoader();
            amwalModal.open(url, function () {
                self.release();
            });
        },

        release: function () {
            this.isPlaceOrderActionAllowed(true);
            fullScreenLoader.stopLoader();
        }
    });
});
