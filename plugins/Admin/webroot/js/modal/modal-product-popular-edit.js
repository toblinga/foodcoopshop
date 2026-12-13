/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 *
 * Kennzeichen "Beliebt" manuell setzen: für ein Produkt (Knopf in der Spalte "Beliebt")
 * oder für alle markierten Produkte (Aktionen... -> Beliebt für markierte Produkte). Muster wie ModalProductDiscountEdit.
 */
foodcoopshop.ModalProductPopularEdit = {

    modalSelector : '#modal-product-popular-edit',

    init : function() {

        var bulkButton = $('#editPopularForSelectedProducts');
        foodcoopshop.Helper.disableButton(bulkButton);
        $('table.list').find('input.row-marker[type="checkbox"],#row-marker-all').on('click', function () {
            foodcoopshop.Admin.updateObjectSelectionActionButton(bulkButton);
        });

        bulkButton.on('click', function () {
            var productIds = foodcoopshop.Admin.getSelectedProductIds();
            var products = [];
            for (var i in productIds) {
                products.push($('tr#product-' + productIds[i] + ' span.product-name').html());
            }
            var infoText = productIds.length == 1 ? __('You_selected_1_product.') : __('You_selected_{0}_products.', '<b>' + productIds.length + '</b>');
            infoText += '<ul><li>' + products.join('</li><li>') + '</li></ul>';
            foodcoopshop.ModalProductPopularEdit.open(productIds, infoText, '', '');
        });

        $('a.product-popular-edit-button').on('click', function () {
            var row = $(this).closest('tr');
            var productId = row.find('td.cell-id').html();
            var label = '<b>' + foodcoopshop.Admin.getProductNameForDialog(row) + '</b>';
            foodcoopshop.ModalProductPopularEdit.open(
                [productId],
                label,
                $(this).data('from'),
                $(this).data('to')
            );
        });

    },

    getHtml : function(infoText, from, to) {
        var html = '<p>' + infoText + '</p>';
        html += '<div style="margin-top:10px;">';
        html += '<label for="dialogPopularFrom">' + __('Discount_from') + '</label><br />';
        html += '<input type="date" name="dialogPopularFrom" id="dialogPopularFrom" value="' + (from || '') + '" />';
        html += '</div>';
        html += '<div style="margin-top:10px;">';
        html += '<label for="dialogPopularTo">' + __('Discount_to') + '</label><br />';
        html += '<input type="date" name="dialogPopularTo" id="dialogPopularTo" value="' + (to || '') + '" />';
        html += '</div>';
        html += '<div class="small" style="margin-top:10px;">' + __('Popular_dialog_info_text') + '</div>';
        return html;
    },

    open : function(productIds, infoText, from, to) {

        var modalSelector = this.modalSelector;

        var buttons = [
            foodcoopshop.Modal.createButton(['btn-success'], __('Mark_as_popular'), 'fa-fw fas fa-check'),
            foodcoopshop.Modal.createButton(['btn-danger'], __('Remove_popular_mark'), 'fa-fw fas fa-minus-circle'),
            foodcoopshop.Modal.createButton(['btn-outline-light'], __('Cancel'), null, true)
        ];

        foodcoopshop.Modal.appendModalToDom(
            modalSelector,
            __('Edit_popular'),
            this.getHtml(infoText, from, to),
            buttons
        );

        foodcoopshop.Modal.bindSuccessButton(modalSelector, function() {
            foodcoopshop.ModalProductPopularEdit.save(productIds, false);
        });

        $(modalSelector + ' .modal-footer .btn-danger').on('click', function() {
            foodcoopshop.Helper.addSpinnerToButton($(this), 'fa-minus-circle');
            foodcoopshop.Helper.disableButton($(this));
            foodcoopshop.ModalProductPopularEdit.save(productIds, true);
        });

        $(modalSelector).on('hidden.bs.modal', function () {
            $(modalSelector).remove();
        });

        new bootstrap.Modal(document.getElementById(modalSelector.replace(/#/, ''))).show();
    },

    save : function(productIds, end) {

        var modalSelector = this.modalSelector;

        foodcoopshop.Helper.ajaxCall(
            '/admin/products/editPopular/',
            {
                productIds: productIds,
                popularFrom: $('#dialogPopularFrom').val(),
                popularTo: $('#dialogPopularTo').val(),
                end: end ? 1 : 0
            },
            {
                onOk: function () {
                    document.location.reload();
                },
                onError: function (data) {
                    foodcoopshop.Modal.appendFlashMessageError(modalSelector, data.msg);
                    foodcoopshop.Modal.resetButtons(modalSelector);
                    var endButton = $(modalSelector + ' .modal-footer .btn-danger');
                    foodcoopshop.Helper.removeSpinnerFromButton(endButton, 'fa-minus-circle');
                    foodcoopshop.Helper.enableButton(endButton);
                }
            }
        );
    }

};
