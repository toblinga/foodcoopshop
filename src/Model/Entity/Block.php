<?php
declare(strict_types=1);

namespace App\Model\Entity;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) FoodCoopShop, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
class Block extends AppEntity
{
	public const string ALLOWED_TAGS = '<h2><h3><b><i><strong><em><p><ul><ol><li><br><hr><a>';
	public const int IMAGE_POSITION_LEFT = 1;
	public const int IMAGE_POSITION_RIGHT = 2;
	public const string VISIBILITY_BOTH = 'both';
	public const string VISIBILITY_LOGGED_IN = 'logged_in';
	public const string VISIBILITY_LOGGED_OUT = 'logged_out';
	public const array VISIBILITIES = [
		self::VISIBILITY_BOTH,
		self::VISIBILITY_LOGGED_IN,
		self::VISIBILITY_LOGGED_OUT,
	];

	// Blockart: Text/Bild/Buttons oder Produkt-Slider (Inhalt Beliebt oder Neu)
	public const string TYPE_CONTENT = 'content';
	public const string TYPE_PRODUCTS = 'products';
	public const array TYPES = [
		self::TYPE_CONTENT,
		self::TYPE_PRODUCTS,
	];
	public const string PRODUCT_SOURCE_POPULAR = 'popular';
	public const string PRODUCT_SOURCE_NEW = 'new';
	public const array PRODUCT_SOURCES = [
		self::PRODUCT_SOURCE_POPULAR,
		self::PRODUCT_SOURCE_NEW,
	];

	public function isProductBlock(): bool
	{
		return ($this->type ?? self::TYPE_CONTENT) === self::TYPE_PRODUCTS;
	}
}
