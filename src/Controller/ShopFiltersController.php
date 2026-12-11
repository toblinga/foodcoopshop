<?php
declare(strict_types=1);

namespace App\Controller;

use App\Services\ShopFilterService;
use Cake\Event\EventInterface;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;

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
 * Shop-Filter der Seitenleiste umschalten (Favoriten, Angebot, neu) und zurück zur vorigen Seite.
 */
class ShopFiltersController extends FrontendController
{

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated([
            'toggle',
        ]);
    }

    public function toggle(string $filter): Response
    {
        if (!ShopFilterService::isValidFilter($filter)) {
            throw new NotFoundException('filter not found');
        }
        if (!ShopFilterService::isFilterAvailable($filter, $this->identity)) {
            throw new ForbiddenException('filter not available');
        }

        ShopFilterService::toggle($filter, $this->getRequest()->getSession());

        return $this->redirect($this->getRedirectUrl());
    }

    /**
     * Vorige Seite (nur lokal), ohne Seitenzahl: nach dem Filtern gibt es evtl. weniger Seiten.
     */
    protected function getRedirectUrl(): string
    {
        $referer = $this->referer('/', true);
        $parts = parse_url($referer);
        $path = $parts['path'] ?? '/';
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_starts_with($path, '/shop-filter/')) {
            $path = '/';
        }
        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
            unset($query['page']);
        }
        return $path . (!empty($query) ? '?' . http_build_query($query) : '');
    }

}
