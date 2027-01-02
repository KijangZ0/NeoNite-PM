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

use pocketmine\event\entity\ProjectileHitEvent;
use pocketmine\level\MovingObjectPosition;
use pocketmine\math\Vector3;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/*
 * Fireball - the shared flight/impact engine of the 0.14.3 fireballs
 * (EntityFactory: LargeFireball id 85 for the ghast, SmallFireball id
 * 94 for the blaze). Both fly perfectly straight - no gravity, no
 * drag, the speed the shooter gave them - and burst on the first
 * entity or block they touch.
 *
 * Deviation from Projectile::onUpdate: the generic engine scales the
 * hit damage by the current speed (ceil(motion * damage)) and applies
 * generic projectile semantics; the fireballs carry fixed vanilla
 * damage (6.0F large / 5.0F small, EntityLargeFireball::onImpact /
 * EntitySmallFireball::onImpact), so the impact handling is split
 * into the onImpactEntity/onImpactBlock hooks below.
 */

abstract class Fireball extends Projectile{

	public $width = 0.5;
	public $length = 0.5;
	public $height = 0.5;

	protected $gravity = 0;
	protected $drag = 0;

	/**
	 * Hit a living target - fixed vanilla damage plus the fire aspect.
	 *
	 * @param Entity $target
	 *
	 * @return void
	 */
	abstract protected function onImpactEntity(Entity $target);

	/**
	 * Hit a block.
	 *
	 * @return void
	 */
	abstract protected function onImpactBlock();

	public function onUpdate($currentTick){
		if($this->closed){
			return false;
		}

		$this->timings->startTiming();

		$tickDiff = $currentTick - $this->lastUpdate;
		if($tickDiff <= 0 and !$this->justCreated){
			return true;
		}
		$this->lastUpdate = $currentTick;

		$hasUpdate = $this->entityBaseTick($tickDiff);

		if($this->isAlive()){
			$movingObjectPosition = null;

			if(!$this->isCollided){
				$this->motionY -= $this->gravity; //fireballs fly straight
			}

			$moveVector = new Vector3($this->x + $this->motionX, $this->y + $this->motionY, $this->z + $this->motionZ);

			$list = $this->getLevel()->getCollidingEntities($this->boundingBox->addCoord($this->motionX, $this->motionY, $this->motionZ)->expand(1, 1, 1), $this);

			$nearDistance = PHP_INT_MAX;
			$nearEntity = null;

			foreach($list as $entity){
				if($entity === $this->shootingEntity and $this->ticksLived < 5){
					continue;
				}
				if(!$entity instanceof Living){
					continue; //fireballs pass through items and other projectiles
				}

				$axisalignedbb = $entity->boundingBox->grow(0.3, 0.3, 0.3);
				$ob = $axisalignedbb->calculateIntercept($this, $moveVector);

				if($ob === null){
					continue;
				}

				$distance = $this->distanceSquared($ob->hitVector);

				if($distance < $nearDistance){
					$nearDistance = $distance;
					$nearEntity = $entity;
				}
			}

			if($nearEntity !== null and $nearEntity->isAlive()){
				$this->server->getPluginManager()->callEvent(new ProjectileHitEvent($this));
				$this->onImpactEntity($nearEntity);

				$this->hadCollision = true;
				$this->kill();

				$this->timings->stopTiming();

				return true;
			}

			$this->move($this->motionX, $this->motionY, $this->motionZ);

			if($this->isCollided and !$this->hadCollision){
				$this->hadCollision = true;
				$this->motionX = 0;
				$this->motionY = 0;
				$this->motionZ = 0;

				$this->server->getPluginManager()->callEvent(new ProjectileHitEvent($this));
				$this->onImpactBlock();

				$this->kill();
				$hasUpdate = true;
			}elseif(!$this->isCollided and $this->hadCollision){
				$this->hadCollision = false;
			}

			if(!$this->onGround or abs($this->motionX) > 0.00001 or abs($this->motionY) > 0.00001 or abs($this->motionZ) > 0.00001){
				$f = sqrt(($this->motionX ** 2) + ($this->motionZ ** 2));
				$this->yaw = (atan2($this->motionX, $this->motionZ) * 180 / M_PI);
				$this->pitch = (atan2($this->motionY, $f) * 180 / M_PI);
				$hasUpdate = true;
			}

			$this->updateMovement();
		}

		if($this->age > 1200){
			$this->kill();
			$hasUpdate = true;
		}

		$this->timings->stopTiming();

		return $hasUpdate;
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->type = static::NETWORK_ID;
		$pk->eid = $this->getId();
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);

		parent::spawnTo($player);
	}
}
