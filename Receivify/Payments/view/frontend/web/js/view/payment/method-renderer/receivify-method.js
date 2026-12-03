/**
 * Receivify for Magento 2 — the checkout method renderer.
 *
 * The customer picks a coin and network (radio cards with logos, from the coins
 * the store owner enabled — window.checkoutConfig, see Model/Ui/ConfigProvider).
 * Magento places the order, then we send the browser to
 * /receivify/checkout/start?coin=<ticker>, which RE-VALIDATES the coin against
 * the enabled list, creates the Receivify invoice server-side and redirects on
 * to the hosted checkout. The API key never reaches the browser.
 *
 * Appearance (from the settings): layout grid | list | compact dropdown, logos
 * and network badges on/off, an accent colour, custom CSS scoped under
 * .receivify-scope, optional grouping by category, and a search box when more
 * than `searchThreshold` coins are shown. Searching only hides cards: the
 * selected coin stays selected.
 */
define([
    'ko',
    'Magento_Checkout/js/view/payment/default',
    'Magento_Ui/js/model/messageList',
    'mage/translate',
    'mage/url'
], function (ko, Component, messageList, $t, url) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Receivify_Payments/payment/receivify',
            // Without this the default component sends the browser to
            // checkout/onepage/success right after afterPlaceOrder(), and that
            // redirect wins: the customer never reaches the hosted checkout.
            redirectAfterPlaceOrder: false
        },

        initialize: function () {
            this._super();
            var coins = this.getCoins();
            this.selectedCoin = ko.observable(coins.length ? coins[0].id : '');
            this.searchQuery = ko.observable('');
            return this;
        },

        config: function () {
            return window.checkoutConfig.payment[this.getCode()] || {};
        },

        /** The text under the radio button, from ConfigProvider. */
        getInstructions: function () {
            return this.config().instructions || '';
        },

        /** Picker cards; empty in "One fixed coin" mode (no picker). */
        getCoins: function () {
            var coins = this.config().coins;
            return Array.isArray(coins) ? coins : [];
        },

        hasPicker: function () {
            return this.getCoins().length > 0;
        },

        getLegend: function () {
            return this.config().legend || $t('Pay with');
        },

        /* ---------------------------------------------------- appearance */

        getLayout: function () {
            var l = this.config().layout;
            return l === 'list' || l === 'compact' ? l : 'grid';
        },

        isCompact: function () {
            return this.getLayout() === 'compact';
        },

        /** Modifier classes on the fieldset (see receivify-coins.css). */
        pickerCss: function () {
            var c = this.config();
            return {
                'receivify-coins--list': this.getLayout() === 'list',
                'receivify-coins--compact': this.isCompact(),
                'receivify-coins--no-logos': c.showLogos === false,
                'receivify-coins--no-badges': c.showBadges === false
            };
        },

        /** `--receivify-accent: #rrggbb`, re-checked here as well as on save. */
        accentStyle: function () {
            var a = String(this.config().accent || '');
            return /^#[0-9a-fA-F]{6}$/.test(a) ? '--receivify-accent: ' + a : '';
        },

        /** Already cleaned and scoped server-side; placed with a text binding (never parsed as HTML). */
        getCustomCss: function () {
            return String(this.config().customCss || '');
        },

        hasCustomCss: function () {
            return this.getCustomCss() !== '';
        },

        /* ------------------------------------------- categories + search */

        /**
         * What the cards are rendered from: the category groups when grouping
         * is on, else one untitled section with every coin.
         */
        getSections: function () {
            var groups = this.config().groups;
            if (Array.isArray(groups) && groups.length) {
                return groups;
            }
            return [{ id: 'all', label: '', coins: this.getCoins() }];
        },

        showSearch: function () {
            return !this.isCompact() && this.getCoins().length > (parseInt(this.config().searchThreshold, 10) || 8);
        },

        getSearchPlaceholder: function () {
            return this.config().searchPlaceholder || $t('Search coins');
        },

        getNoMatch: function () {
            return this.config().noMatch || $t('No coin matches your search.');
        },

        /** Every word typed must appear in the card's search text. */
        matches: function (coin) {
            var words = String(this.searchQuery() || '').toLowerCase().split(/\s+/);
            var hay = String(coin.search || (coin.symbol + ' ' + coin.network)).toLowerCase();
            for (var i = 0; i < words.length; i++) {
                if (words[i] && hay.indexOf(words[i]) === -1) {
                    return false;
                }
            }
            return true;
        },

        sectionVisible: function (section) {
            var self = this;
            return (section.coins || []).some(function (c) { return self.matches(c); });
        },

        noMatch: function () {
            var self = this;
            return !this.getCoins().some(function (c) { return self.matches(c); });
        },

        /** Enter in the search box must not submit the checkout. */
        searchKeydown: function (data, event) {
            return !(event && (event.key === 'Enter' || event.keyCode === 13));
        },

        /** A unique id per radio, for label association. */
        coinInputId: function (coin) {
            return 'receivify_coin_' + coin.id;
        },

        getCode: function () {
            return 'receivify_payments';
        },

        /** No order is placed without a coin when the picker is shown. */
        validate: function () {
            if (this.hasPicker() && !this.selectedCoin()) {
                messageList.addErrorMessage({ message: $t('Please choose a coin to pay with.') });
                return false;
            }
            return this._super();
        },

        /** Hand off to the server-side controller once the order exists. */
        afterPlaceOrder: function () {
            var target = this.config().redirectUrl || url.build('receivify/checkout/start');

            if (this.hasPicker() && this.selectedCoin()) {
                target += (target.indexOf('?') === -1 ? '?' : '&') + 'coin=' + encodeURIComponent(this.selectedCoin());
            }
            window.location.replace(target);
        }
    });
});
