define([
    'jquery',
    'Magento_Ui/js/grid/columns/column',
    'mage/translate'
], function ($, Column, $t) {
    'use strict';

    function copyText(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text);
        }
        var $t_ = $('<textarea>').val(text).css({position: 'fixed', opacity: 0}).appendTo('body');

        $t_[0].select();
        document.execCommand('copy');
        $t_.remove();

        return $.Deferred().resolve().promise();
    }

    return Column.extend({
        defaults: {
            bodyTmpl: 'Amwal_Payments/template/grid/cells/actions',
            sortable: false
        },

        copyLabel: function () {
            return $t('Copy link');
        },

        copy: function (row, event) {
            var $btn = $(event.currentTarget), old = $btn.text();

            copyText(row.amwal_link).then(function () {
                $btn.text($t('Copied'));
                setTimeout(function () { $btn.text(old); }, 1500);
            });
        },

        whatsApp: function (row) {
            window.open(row.amwal_wa, '_blank', 'noopener');
        },

        canWhatsApp: function (row) {
            return !!row.amwal_wa;
        },

        isHandled: function (row) {
            return String(row.handled) === '1';
        },

        handle: function (row) {
            var source = this.source;

            $.post(row.amwal_handle_url, {form_key: window.FORM_KEY, id: row.entity_id}).done(function () {
                source.reload({refresh: true});
            });
        }
    });
});
