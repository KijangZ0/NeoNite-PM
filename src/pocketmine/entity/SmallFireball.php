<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___ | | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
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

namespace pocketmine\entity;

use pocketmine\block\Block as BlockBlock;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\level\particle\FlameParticle;
use pocketmine\math\Vector3;

/*
 * SmallFireball (EntityFactory id 94): what a blaze spits. Vanilla
 * EntitySmallFireball::onImpact:
 *  - a living target takes 5.0F direct damage and burns for 5 seconds
 *  - a block hit does NOT explode - the fireball just sets the block
 *    it landed on alight (Blaze::performRangedAttack fireballs start
 *    the fires players remember from nether fortresses)
 */
class SmallFireball extends Fireball{
	const NETWORK_ID = 94;

	public function getName() : string{
		return "Fireball";
	}

	protected function onImpactEntity(Entity $target){
		if($this->shootingEntity === null){
			$ev = new EntityDamageByEntityEvent($this, $target, EntityDamageEvent::CAUSE_PROJECTILE, 5);
		}else{
			$ev = new EntityDamageByChildEntityEvent($this->shootingEntity, $this, $target, EntityDamageEvent::CAUSE_PROJECTILE, 5);
		}

		/*
		 * Living::attack()/Player::attack() return nothing (void) -
		 * `if($target->attack(...))` was never true, so the burn and
		 * the armor wear NEVER ran and fireballs never set anyone on
		 * fire. The damage event object carries the outcome instead:
		 * attack() cancels it on i-frames / creative / immunity.
		 */
		$target->attack($ev->getFinalDamage(), $ev);
		if(!$ev->isCancelled()){
			$target->setOnFire(5);
			$ev->useArmors();
		}
	}

	protected function onImpactBlock(){
		$level = $this->getLevel();

		for($i = 0; $i < 6; ++$i){
			$level->addParticle(new FlameParticle(new Vector3(
				$this->x + (mt_rand(0, 1000) / 1000 - 0.5) * 0.6,
				$this->y + mt_rand(0, 1000) / 1000 * 0.6,
				$this->z + (mt_rand(0, 1000) / 1000 - 0.5) * 0.6
			)));
		}

		/*
		 * Set the block the fireball landed in alight when it is air
		 * (vanilla: if (!world.isRemote) world.setBlockState(pos, fire)
		 * on the impact block). Fire needs a solid neighbor to survive
		 * or it pops right back off - exactly like a flint & steel.
		 */
		$x = (int) floor($this->x);
		$y = (int) floor($this->y);
		$z = (int) floor($this->z);

		if($level->getBlockIdAt($x, $y, $z) === 0){
			$level->setBlock(new Vector3($x, $y, $z), BlockBlock::get(BlockBlock::FIRE), true);
		}
	}
}
