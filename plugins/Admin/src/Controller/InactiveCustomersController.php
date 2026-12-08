<?php
declare(strict_types=1);

namespace Admin\Controller;

use App\Model\Table\ActionLogsTable;
use App\Services\DataRetention\DataRetentionSettings;
use App\Services\DataRetention\DbBackupRetentionService;
use App\Services\DataRetention\InactiveCustomerService;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Vorschau der automatischen Löschung inaktiver Kund:innen (nur Superadmin, siehe InactiveCustomersPolicy):
 * wer beim nächsten Lauf eine Ankündigung bekäme, wer gelöscht würde, wer gesperrt ist und warum.
 * Außerdem: wie viele Datenbank-Sicherungen und Einträge im Aktionsprotokoll der nächste Lauf löschen würde.
 * Die Seite ändert nichts.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class InactiveCustomersController extends AdminAppController
{

    public function index(): void
    {
        $service = new InactiveCustomerService();
        $this->set('plan', $service->getPlan());
        $this->set('retentionEnabled', DataRetentionSettings::isEnabled());
        $this->set('accountDeletionSwitchedOn', InactiveCustomerService::isAccountDeletionSwitchedOn());

        /** @var ActionLogsTable $actionLogsTable */
        $actionLogsTable = $this->getTableLocator()->get('ActionLogs');
        $this->set('retention', [
            'dbBackups' => (new DbBackupRetentionService())->purge(null, true),
            'dbBackupDays' => DbBackupRetentionService::getRetentionDays(),
            'actionLogs' => $actionLogsTable->purgeExpired(null, true),
            'actionLogMonths' => ActionLogsTable::getRetentionMonths(),
        ]);
        $this->set('title_for_layout', __('Inactive_customers'));
    }

}
