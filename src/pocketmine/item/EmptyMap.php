<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine\item;

/**
 * Empty map, item id 395 (0.14.3 EmptyMapItem, "emptyMap").
 *
 * Using it in the air (the touch UI shows the vanilla "Create Map"
 * interact button because EmptyMapItem::requiresInteract() is true)
 * creates a filled map centered on the player; see Player's
 * USE_ITEM_PACKET air branch. Vanilla recipe: a full 3x3 of paper.
 */
class EmptyMap extends Item{

	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::EMPTY_MAP, $meta, $count, "Empty Map");
	}

	public function getMaxStackSize() : int{
		return 64;
	}
}
