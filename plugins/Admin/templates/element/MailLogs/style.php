<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Gemeinsame Styles für das Mail-Protokoll (Liste und Detail), inkl. Handy-Ansicht.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
?>
<style>
    .ml-hint { color: #6b6b6b; margin: 4px 0 10px; }
    .ml-badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; white-space: nowrap; background: #eee; }
    .ml-badge.queued { background: #fff4e0; color: #a86400; }
    .ml-badge.sent { background: #e8f4ea; color: #2f7a3a; }
    .ml-badge.failed { background: #fdecea; color: #b3261e; }
    .ml-badge.ses-ok { background: #e8f4ea; color: #2f7a3a; }
    .ml-badge.ses-warn { background: #fff4e0; color: #a86400; }
    .ml-badge.ses-bad { background: #fdecea; color: #b3261e; }
    .ml-ses-markers { display: inline-flex; flex-wrap: wrap; gap: 4px; margin-left: 4px; vertical-align: middle; }
    .ml-ses td .ml-recipients { display: inline-block; margin-left: 4px; }
    .ml-recipients { word-break: break-all; }
    .ml-pages { display: inline-flex; flex-wrap: wrap; gap: 8px; list-style: none; margin: 0 0 0 12px; padding: 0; }
    .ml-filter form { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .ml-filter form .input { margin: 0; }
    .ml-meta { border-collapse: collapse; width: 100%; max-width: 900px; }
    .ml-meta th, .ml-meta td { text-align: left; vertical-align: top; padding: 4px 8px; border-bottom: 1px solid #eee; }
    .ml-meta th { width: 190px; white-space: nowrap; font-weight: bold; }
    .ml-meta td { word-break: break-word; }
    .ml-meta td pre, .ml-text { white-space: pre-wrap; word-break: break-word; margin: 0; font-size: 13px; }
    .ml-error { color: #b3261e; }
    .ml-switch { display: flex; gap: 6px; margin: 14px 0 6px; flex-wrap: wrap; }
    .ml-switch a.active { font-weight: bold; text-decoration: underline; }
    .ml-frame { width: 100%; height: 70vh; min-height: 400px; border: 1px solid #ddd; background: #fff; }
    .ml-text { border: 1px solid #ddd; padding: 10px; max-height: 70vh; overflow: auto; background: #fff; color: #222; }
    @media (max-width: 767px) {
        table.list.ml-responsive, table.list.ml-responsive tbody { display: block; width: 100% !important; max-width: 100%; }
        table.list.ml-responsive tr { display: block; }
        table.list.ml-responsive td { white-space: normal !important; overflow-wrap: anywhere; word-break: break-word; }
        table.list.ml-responsive tr.sort { display: none; }
        table.list.ml-responsive tr.data { display: block; border-bottom: 1px solid #ddd; padding: 6px 0; }
        table.list.ml-responsive tr.data td { display: block; border: 0; padding: 2px 6px; text-align: left; }
        table.list.ml-responsive tr.data td.ml-date { font-size: 12px; color: #6b6b6b; }
        .ml-filter form input[type=search], .ml-filter form select { width: 100%; max-width: 100%; }
        .ml-filter form .input { width: 100%; }
        .ml-meta th, .ml-meta td { display: block; width: auto; border: 0; padding: 2px 4px; }
        .ml-meta th { padding-top: 8px; }
        .ml-meta tr { border-bottom: 1px solid #eee; display: block; }
        .ml-frame { height: 65vh; }
    }
</style>
