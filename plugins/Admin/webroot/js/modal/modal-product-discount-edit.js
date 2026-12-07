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
 * Aktion (Rabatt in Prozent) bearbeiten: für ein Produkt (Knopf in der Spalte "Aktion")
 * oder für alle markierten Produkte (Aktionen... -> Aktion für markierte Produkte).
 */
foodcoopshop.ModalProductDiscountEdit = {

    modalSelector : '#modal-product-discount-edit',

    init : function() {

        var bulkButton = $('#editDiscountForSelectedProducts');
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
            foodcoopshop.ModalProductDiscountEdit.open(productIds, infoText, '', '', '');
        });

        $('a.product-discount-edit-button').on('click', function () {
            var row = $(this).closest('tr');
            var productId = row.find('td.cell-id').html();
            var label = '<b>' + foodcoopshop.Admin.getProductNameForDialog(row) + '</b>';
            foodcoopshop.ModalProductDiscountEdit.open(
                [productId],
                label,
                $(this).data('percent'),
                $(this).data('from'),
                $(this).data('to')
            );
        });

    },

    getHtml : function(infoText, percent, from, to) {
        var html = '<p>' + infoText + '</p>';
        html += '<label for="dialogDiscountPercent">' + __('Discount_in_percent') + '</label><br />';
        html += '<input type="text" inputmode="decimal" name="dialogDiscountPercent" id="dialogDiscountPercent" value="' + (percent === undefined ? '' : percent) + '" style="width:80px;" /> <b>%</b>';
        html += '<div style="margin-top:10px;">';
        html += '<label for="dialogDiscountFrom">' + __('Discount_from') + '</label><br />';
        html += '<input type="date" name="dialogDiscountFrom" id="dialogDiscountFrom" value="' + (from || '') + '" />';
        html += '</div>';
        html += '<div style="margin-top:10px;">';
        html += '<label for="dialogDiscountTo">' + __('Discount_to') + '</label><br />';
        html += '<input type="date" name="dialogDiscountTo" id="dialogDiscountTo" value="' + (to || '') + '" />';
        html += '</div>';
        html += '<div class="small" style="margin-top:10px;">' + __('Discount_dialog_info_text') + '</div>';
        return html;
    },

    open : function(productIds, infoText, percent, from, to) {

        var modalSelector = this.modalSelector;

        var buttons = [
            foodcoopshop.Modal.createButton(['btn-success'], __('Save'), 'fa-fw fas fa-check'),
            foodcoopshop.Modal.createButton(['btn-danger'], __('End_discount'), 'fa-fw fas fa-minus-circle'),
            foodcoopshop.Modal.createButton(['btn-outline-light'], __('Cancel'), null, true)
        ];

        foodcoopshop.Modal.appendModalToDom(
            modalSelector,
            __('Edit_discount'),
            this.getHtml(infoText, percent, from, to),
            buttons
        );

        foodcoopshop.Modal.bindSuccessButton(modalSelector, function() {
            foodcoopshop.ModalProductDiscountEdit.save(productIds, false);
        });

        $(modalSelector + ' .modal-footer .btn-danger').on('click', function() {
            foodcoopshop.Helper.addSpinnerToButton($(this), 'fa-minus-circle');
            foodcoopshop.Helper.disableButton($(this));
            foodcoopshop.ModalProductDiscountEdit.save(productIds, true);
        });

        $(modalSelector).on('hidden.bs.modal', function () {
            $(modalSelector).remove();
        });

        new bootstrap.Modal(document.getElementById(modalSelector.replace(/#/, ''))).show();
        $('#dialogDiscountPercent').focus();
    },

    save : function(productIds, end) {

        var modalSelector = this.modalSelector;

        foodcoopshop.Helper.ajaxCall(
            '/admin/products/editDiscount/',
            {
                productIds: productIds,
                discountPercent: $('#dialogDiscountPercent').val(),
                discountFrom: $('#dialogDiscountFrom').val(),
                discountTo: $('#dialogDiscountTo').val(),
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
