<?php
declare(strict_types=1);

namespace App\Policy;

use Cake\Http\ServerRequest;
use Authorization\Policy\RequestPolicyInterface;
use Authorization\Policy\ResultInterface;
use Authorization\IdentityInterface;
use Cake\ORM\TableRegistry;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
class PagesPolicy implements RequestPolicyInterface
{

    public function canAccess(?IdentityInterface $identity, ServerRequest $request): bool|ResultInterface
    {

        switch ($request->getParam('action')) {
            case 'detail':
                // gleiche Adressformen wie PagesController::detail():
                // alte Adresse /content/{id}-{slug} und neue Adresse /ueber-uns/darum-bio
                $idAndSlug = $request->getParam('idAndSlug');
                if ($idAndSlug === null) {
                    $slugPath = implode('/', (array) $request->getParam('pass', []));
                    $conditions = [
                        'Pages.slug' => $slugPath,
                        'Pages.active' => APP_ON,
                    ];
                } else {
                    $conditions = [
                        'Pages.id_page' => (int) $idAndSlug,
                        'Pages.active' => APP_ON,
                    ];
                }
                $pagesTable = TableRegistry::getTableLocator()->get('Pages');
                $page = $pagesTable->find('all', conditions: $conditions)->first();
                if (!empty($page) && $identity === null && $page->is_private) {
                    return false;
                }
                break;
            case 'discourseSso':
                if ($identity === null) {
                    return false;
                }
                break;
        }

        return true;

    }

}