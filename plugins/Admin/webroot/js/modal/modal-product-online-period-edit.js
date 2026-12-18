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
 * Online-Zeitraum bearbeiten: für ein Produkt (Uhr-Knopf in der Spalte "Status")
 * oder für alle markierten Produkte (Aktionen... -> Online-Zeitraum für markierte Produkte).
 * Speichern (Zeitraum), "Nur nächster Bestelltag" oder "Zeitraum entfernen".
 */
foodcoopshop.ModalProductOnlinePeriodEdit = {

    modalSelector : '#modal-product-online-period-edit',

    init : function() {

        var bulkButton = $('#editOnlinePeriodForSelectedProducts');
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
            foodcoopshop.ModalProductOnlinePeriodEdit.open(productIds, infoText, '', '');
        });

        $('a.product-online-period-edit-button').on('click', function () {
            var row = $(this).closest('tr');
            var productId = row.find('td.cell-id').html();
            var label = '<b>' + foodcoopshop.Admin.getProductNameForDialog(row) + '</b>';
            foodcoopshop.ModalProductOnlinePeriodEdit.open(
                [productId],
                label,
                $(this).data('from'),
                $(this).data('to')
            );
        });

    },

    // nur das Datum (Y-m-d) übernehmen, vorhandene Uhrzeiten entfallen
    onlinePeriodDay : function(value) {
        return (value || '').substr(0, 10);
    },

    getHtml : function(infoText, from, to) {
        var html = '<p>' + infoText + '</p>';
        html += '<div class="online-period-fields">';
        html += '<div><label for="dialogOnlinePeriodFrom">' + __('Online_from') + '</label><br />';
        html += '<input type="date" name="dialogOnlinePeriodFrom" id="dialogOnlinePeriodFrom" value="' + this.onlinePeriodDay(from) + '" /></div>';
        html += '<div><label for="dialogOnlinePeriodTo">' + __('Online_until') + '</label><br />';
        html += '<input type="date" name="dialogOnlinePeriodTo" id="dialogOnlinePeriodTo" value="' + this.onlinePeriodDay(to) + '" /></div>';
        html += '</div>';
        html += '<p class="small online-period-dialog-info">' + __('Online_period_dialog_info_text') + '</p>';
        html += '<button type="button" class="btn btn-outline-light online-period-next-order-day-button"><i class="fa-fw fas fa-calendar-day"></i> ' + __('Online_only_for_the_next_order_day') + '</button>';
        html += '<p class="small online-period-dialog-info">' + __('Online_only_for_the_next_order_day_info_text') + '</p>';
        return html;
    },

    open : function(productIds, infoText, from, to) {

        var modalSelector = this.modalSelector;

        var buttons = [
            foodcoopshop.Modal.createButton(['btn-success'], __('Save'), 'fa-fw fas fa-check'),
            foodcoopshop.Modal.createButton(['btn-danger'], __('Remove_online_period'), 'fa-fw fas fa-minus-circle'),
            foodcoopshop.Modal.createButton(['btn-outline-light'], __('Cancel'), null, true)
        ];

        foodcoopshop.Modal.appendModalToDom(
            modalSelector,
            __('Edit_online_period'),
            this.getHtml(infoText, from, to),
            buttons
        );

        foodcoopshop.Modal.bindSuccessButton(modalSelector, function() {
            foodcoopshop.ModalProductOnlinePeriodEdit.save(productIds, 'period');
        });

        $(modalSelector + ' .modal-footer .btn-danger').on('click', function() {
            foodcoopshop.Helper.addSpinnerToButton($(this), 'fa-minus-circle');
            foodcoopshop.Helper.disableButton($(this));
            foodcoopshop.ModalProductOnlinePeriodEdit.save(productIds, 'remove');
        });

        $(modalSelector + ' .online-period-next-order-day-button').on('click', function() {
            foodcoopshop.Helper.addSpinnerToButton($(this), 'fa-calendar-day');
            foodcoopshop.Helper.disableButton($(this));
            foodcoopshop.ModalProductOnlinePeriodEdit.save(productIds, 'next_order_day');
        });

        $(modalSelector).on('hidden.bs.modal', function () {
            $(modalSelector).remove();
        });

        new bootstrap.Modal(document.getElementById(modalSelector.replace(/#/, ''))).show();
    },

    save : function(productIds, mode) {

        var modalSelector = this.modalSelector;

        foodcoopshop.Helper.ajaxCall(
            '/admin/products/editOnlinePeriod/',
            {
                productIds: productIds,
                mode: mode,
                onlineFrom: $('#dialogOnlinePeriodFrom').val(),
                onlineTo: $('#dialogOnlinePeriodTo').val()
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
                    var nextOrderDayButton = $(modalSelector + ' .online-period-next-order-day-button');
                    foodcoopshop.Helper.removeSpinnerFromButton(nextOrderDayButton, 'fa-calendar-day');
                    foodcoopshop.Helper.enableButton(nextOrderDayButton);
                }
            }
        );
    }

};
