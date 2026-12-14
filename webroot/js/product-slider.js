/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Produkt-Slider (Produktdetailseite, Warenkorb, Startseite): Pfeile, wischen und In-den-Warenkorb.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
foodcoopshop.ProductSlider = {

    initialized: false,

    init: function () {

        // das Element kann mehrmals auf einer Seite stehen, das Script wird aber nur einmal gebunden
        if (this.initialized) {
            return;
        }
        this.initialized = true;

        var self = this;

        $('.product-slider').each(function () {
            self.updateNavigation($(this));
        });

        $('.product-slider-track').on('scroll', function () {
            self.updateNavigation($(this).closest('.product-slider'));
        });

        $(window).on('resize', function () {
            $('.product-slider').each(function () {
                self.updateNavigation($(this));
            });
        });

        $('.product-slider-nav').on('click', function () {
            var slider = $(this).closest('.product-slider');
            var track = slider.find('.product-slider-track');
            var direction = $(this).hasClass('product-slider-prev') ? -1 : 1;
            track[0].scrollBy({left: direction * self.getPageWidth(track), behavior: 'smooth'});
        });

        $('.product-slider a.btn-slider-cart:not(.btn-slider-cart-link)').on('click', function () {
            self.addToCart($(this));
        });

    },

    /**
     * Pfeile blättern um so viele Karten, wie gerade sichtbar sind.
     */
    getPageWidth: function (track) {
        var card = track.find('.product-slider-card').first();
        if (card.length === 0) {
            return track.innerWidth();
        }
        var gap = parseFloat(track.css('column-gap')) || 0;
        var cardWidth = card.outerWidth() + gap;
        var visibleCards = Math.max(1, Math.floor((track.innerWidth() + gap) / cardWidth));
        return visibleCards * cardWidth;
    },

    updateNavigation: function (slider) {
        var track = slider.find('.product-slider-track');
        if (track.length === 0) {
            return;
        }
        var element = track[0];
        var maxScrollLeft = element.scrollWidth - element.clientWidth;
        var isScrollable = maxScrollLeft > 2;
        slider.toggleClass('is-scrollable', isScrollable);
        slider.find('.product-slider-prev').prop('disabled', !isScrollable || element.scrollLeft <= 2);
        slider.find('.product-slider-next').prop('disabled', !isScrollable || element.scrollLeft >= maxScrollLeft - 2);
    },

    addToCart: function (button) {

        var self = this;
        if (button.hasClass('disabled')) {
            return;
        }

        foodcoopshop.Helper.removeFlashMessage();
        foodcoopshop.Helper.disableButton(button);
        foodcoopshop.Helper.addSpinnerToButton(button, 'fa-cart-plus');

        var productId = button.data('product-id');
        var productName = String(button.data('product-name'));

        foodcoopshop.Helper.ajaxCall(
            '/' + __('route_cart') + '/ajaxAdd/',
            {
                productId: productId,
                amount: 1,
                orderedQuantityInUnits: -1
            },
            {
                onOk: function (data) {
                    // Warenkorb-Seite: Positionen und Summen kommen vom Server, daher neu laden
                    if ($('body').hasClass('carts')) {
                        document.location.reload();
                        return;
                    }
                    foodcoopshop.Cart.refreshCartProducts(data.cartProducts);
                    foodcoopshop.Cart.showMovedIntoCartSuccessMessage(productName);
                    self.removeCard(button);
                },
                onError: function (data) {
                    foodcoopshop.Helper.enableButton(button);
                    foodcoopshop.Helper.removeSpinnerFromButton(button, 'fa-cart-plus');
                    foodcoopshop.Helper.showErrorMessage(data.msg);
                }
            }
        );
    },

    /**
     * Ein Vorschlag, der im Warenkorb liegt, verschwindet aus dem Slider. Der Slider bleibt, solange noch Karten übrig sind.
     */
    removeCard: function (button) {
        var self = this;
        var slider = button.closest('.product-slider');
        var card = button.closest('.product-slider-card');
        card.fadeOut(250, function () {
            card.remove();
            if (slider.find('.product-slider-card').length === 0) {
                slider.remove();
                return;
            }
            self.updateNavigation(slider);
        });
    }

};
