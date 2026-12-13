/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

/**
 * Favoriten-Herz rechts oben am Produktbild.
 * Die Daten stehen im Meta-Tag "fcsFavorites" (nur für eingeloggte Kunden, Gäste sehen kein Herz).
 * Klick schaltet per AJAX um, das Symbol wechselt sofort; schlägt die Anfrage fehl, wird es zurückgesetzt.
 */
foodcoopshop.Favorite = {

    config: null,

    getConfig: function () {
        if (this.config === null) {
            var meta = $('meta[name="fcsFavorites"]');
            if (meta.length === 0) {
                this.config = false;
            } else {
                var ids = (meta.attr('content') || '').split(',').filter(function (id) {
                    return id !== '';
                }).map(function (id) {
                    return parseInt(id, 10);
                });
                this.config = {
                    url: meta.data('url'),
                    ids: ids
                };
            }
        }
        return this.config;
    },

    isEnabled: function () {
        return this.getConfig() !== false;
    },

    isFavorite: function (productId) {
        if (!this.isEnabled()) {
            return false;
        }
        return this.getConfig().ids.indexOf(parseInt(productId, 10)) !== -1;
    },

    /**
     * Gegenstück zum Element catalog/favoriteHeart (z. B. für die Positionen im Warenkorb)
     * productId kann auch "123-4" (Produkt mit Variante) sein, der Favorit gilt fürs ganze Produkt
     */
    getHeartHtml: function (productId, variant) {
        if (!this.isEnabled()) {
            return '';
        }
        productId = parseInt(productId, 10);
        var isFavorite = this.isFavorite(productId);
        var title = isFavorite ? __('Favorites_remove') : __('Favorites_add');
        var classes = ['favorite-heart'];
        if (variant) {
            classes.push('favorite-heart-' + variant);
        }
        if (isFavorite) {
            classes.push('is-favorite');
        }
        return '<button type="button" class="' + classes.join(' ') + '" data-product-id="' + productId + '"' +
            ' aria-pressed="' + (isFavorite ? 'true' : 'false') + '" title="' + title + '" aria-label="' + title + '">' +
                '<i class="fas fa-heart favorite-heart-fill" aria-hidden="true"></i>' +
                '<i class="far fa-heart favorite-heart-outline" aria-hidden="true"></i>' +
            '</button>';
    },

    /**
     * alle Herzen desselben Produkts auf der Seite (Liste, Warenkorb, Startseite) gleich anzeigen
     */
    setState: function (productId, isFavorite) {
        productId = parseInt(productId, 10);
        var config = this.getConfig();
        var index = config.ids.indexOf(productId);
        if (isFavorite && index === -1) {
            config.ids.push(productId);
        }
        if (!isFavorite && index !== -1) {
            config.ids.splice(index, 1);
        }
        var title = isFavorite ? __('Favorites_remove') : __('Favorites_add');
        $('.favorite-heart[data-product-id="' + productId + '"]')
            .toggleClass('is-favorite', isFavorite)
            .attr('aria-pressed', isFavorite ? 'true' : 'false')
            .attr('title', title)
            .attr('aria-label', title);
    },

    init: function () {
        if (!this.isEnabled()) {
            return;
        }
        $(document).off('click.favorite').on('click.favorite', '.favorite-heart', function (event) {
            event.preventDefault();
            event.stopPropagation();
            var button = $(this);
            var productId = button.data('product-id');
            var newState = !button.hasClass('is-favorite');
            foodcoopshop.Favorite.setState(productId, newState);
            foodcoopshop.Helper.ajaxCall(
                foodcoopshop.Favorite.getConfig().url,
                {
                    productId: productId,
                    favorite: newState ? 1 : 0
                },
                {
                    onOk: function (data) {
                        foodcoopshop.Favorite.setState(productId, data.isFavorite);
                    },
                    onError: function (data) {
                        foodcoopshop.Favorite.setState(productId, !newState);
                        foodcoopshop.Helper.showErrorMessage(data.msg);
                    }
                }
            );
        });
    }

};
