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

use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\ExplosionPrimeEvent;
use pocketmine\level\Explosion;

/*
 * LargeFireball (EntityFactory id 85, GhastFireball in the engine):
 * what a ghast spits. Vanilla EntityLargeFireball::onImpact:
 *  - a living target takes 6.0F direct damage and burns for 5 seconds
 *  - and the fireball EXPLODES on ANY impact (entity or block), with
 *    the shooter's explosion power (Ghast::setExplosionPower = 1)
 */
class LargeFireball extends Fireball{
	const NETWORK_ID = 85;

	/** Ghast::setExplosionPower (Ghast+0x343) - vanilla ghasts shoot power 1 */
	public $explosionPower = 1;

	public function getName() : string{
		return "Ghast Fireball";
	}

	protected function onImpactEntity(Entity $target){
		if($this->shootingEntity === null){
			$ev = new EntityDamageByEntityEvent($this, $target, EntityDamageEvent::CAUSE_PROJECTILE, 6);
		}else{
			$ev = new EntityDamageByChildEntityEvent($this->shootingEntity, $this, $target, EntityDamageEvent::CAUSE_PROJECTILE, 6);
		}

		/*
		 * attack() returns void - see SmallFireball. The burn only
		 * applies when the damage landed, but the EXPLOSION happens
		 * on ANY impact (vanilla EntityLargeFireball::onImpact calls
		 * explode() unconditionally after the direct hit).
		 */
		$target->attack($ev->getFinalDamage(), $ev);
		if(!$ev->isCancelled()){
			$target->setOnFire(5);
			$ev->useArmors();
		}

		$this->explode();
	}

	protected function onImpactBlock(){
		$this->explode();
	}

	/**
	 * The impact explosion (EntityLargeFireball::onImpact tail):
	 * new Explosion(world, this, x, y, z, explosionPower, false, mobGriefing).
	 */
	private function explode(){
		$this->server->getPluginManager()->callEvent($ev = new ExplosionPrimeEvent($this, $this->explosionPower, false));

		if(!$ev->isCancelled()){
			$explosion = new Explosion($this, $ev->getForce(), $this, $ev->dropItem());
			$explosion->explodeA();
			$explosion->explodeB();
		}
	}
}
