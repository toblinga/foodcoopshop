/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 3.1.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
foodcoopshop.ModalImage = {

    init : function(button) {

        var modalSelector = '#modal-image';

        $(button).on('click', function () {
            foodcoopshop.ModalImage.getOpenHandler(modalSelector, $(this));
        });

    },

    getCloseHandler : function(modalSelector) {
        $(modalSelector).remove();
    },

    addLightboxToWysiwygEditorImages: function(selector) {
        $(selector).each(function () {
            $(this).wrap('<a class="open-with-modal" href="javascript:void(0);" data-modal-image="' + $(this).attr('src') + '"></a>');
        });
    },

    getOpenHandler : function(modalSelector, button) {

        foodcoopshop.Modal.appendModalToDom(
            modalSelector,
            '',
            '',
            []
        );

        new bootstrap.Modal(document.getElementById(modalSelector.replace(/#/, ''))).show();

        $(modalSelector).on('hidden.bs.modal', function (e) {
            foodcoopshop.ModalImage.getCloseHandler(modalSelector);
        });

        var image = $('<img />');
        image.attr('src', button.data('modal-image'));
        var srcset = button.data('modal-srcset');
        if (srcset) {
            // hochaufloesende Stufen: Lightbox bis 766 px breit (Handy: volle Breite)
            var sizes = '(max-width: 767px) 100vw, 766px';
            image.attr('srcset', srcset).attr('sizes', sizes);
            var webpSrcset = button.data('modal-webp-srcset');
            if (webpSrcset) {
                var picture = $('<picture class="responsive-picture" />');
                picture.append($('<source type="image/webp" />').attr('srcset', webpSrcset).attr('sizes', sizes));
                picture.append(image);
                image = picture;
            }
        }
        $(modalSelector + ' .modal-body').append(image);
        var credit = button.data('modal-credit');
        if (credit) {
            $(modalSelector + ' .modal-body').append($('<p class="modal-image-credit" />').text(credit));
        }
        $(modalSelector + ' .modal-title').html(foodcoopshop.Helper.escapeHtml(button.data('modal-title') || ''));
        $(modalSelector + ' .modal-dialog').addClass('modal-dialog-centered');

    }

};