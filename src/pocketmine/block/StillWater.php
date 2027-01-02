<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/  | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_| |_| |_|\___|     |_|  |_|_|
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

namespace pocketmine\block;

use pocketmine\level\Level;

/*
 * StillWater - the "static" half of the vanilla pair (block 9).
 *
 * Vanilla MCPE 0.14.3 (libminecraftpe.so):
 *   LiquidBlockStatic::neighborChanged  addr 0x005ac570
 *     -> LiquidBlockStatic::_setDynamic  addr 0x005ac510:
 *        the block turns into its FLOWING variant ("this->id - 1"),
 *        keeps the level and gets scheduled, and from then on the
 *        dynamic tick engine (see Liquid) drives it.
 *
 * The generator no longer places still water (it places FLOWING
 * water everywhere, meta 0), so this block only appears in chunks
 * generated before that switch - and the moment anything disturbs
 * it, it becomes flowing water for good.
 */

class StillWater extends Water{

        protected $id = self::STILL_WATER;

        public function getName() : string{
                return "Still Water";
        }

        public function onUpdate($type){
                if($type === Level::BLOCK_UPDATE_NORMAL){
                        /* _setDynamic: same level, flowing id, schedule it */
                        $this->getLevel()->setBlock($this, Block::get(Block::WATER, $this->getDamage()), false, false);
                        $this->getLevel()->scheduleUpdate($this, $this->tickRate());
                        return;
                }

                return parent::onUpdate($type);
        }
}
