<?php

/*
 * TakeFlowerGoal - PHP port of the MCPE 0.14.3 TakeFlowerGoal
 * (villager child accepting the flower an iron golem holds out).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 022:
 *   TakeFlowerGoal::canUse()             addr 0x004dc174
 *   TakeFlowerGoal::canContinueToUse()   addr 0x004dc044
 *   TakeFlowerGoal::start()              addr 0x004cfa10
 *   TakeFlowerGoal::tick()               addr 0x004dc0a8
 *   TakeFlowerGoal::stop()               addr 0x004cfa98
 *   TakeFlowerGoal ctor(Villager&)       addr 0x004d60a8  (flags 3)
 *
 * A child villager (age < 0) looks for an iron golem (EntityType
 * 0x314) within 6/2/6 blocks that is currently holding out a flower
 * (IronGolem::getOfferFlowerTick() >= 1).  It waits a random 0-319
 * ticks, then walks to the golem (speed 0.5) and, once within 2
 * blocks (distanceSq < 4.0), makes the golem stop offering the flower
 * (IronGolem::offerFlower(false)), which ends both goals.
 *
 * Engine deviation: the golem's flower counter is the dynamic entity
 * property "aiOfferFlowerTick" kept in sync by OfferFlowerGoal (the
 * engine's IronGolem carries no such field).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\IronGolem;

class TakeFlowerGoal extends Goal{

	/** @var Creature */
	private $villager;
	/** @var Creature|null the golem offering the flower (TakeFlowerGoal+0xc) */
	private $golem = null;
	/** @var int random wait before walking over (TakeFlowerGoal+0x20) */
	private $checkTimer = 0;
	/** @var bool whether the child started walking to the golem (TakeFlowerGoal+0x24) */
	private $tookFlower = false;

	public function __construct(Creature $villager){
		$this->villager = $villager;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK); // ctor addr 0x004d60a8
	}

	/**
	 * @param int $bound
	 *
	 * @return int
	 */
	private function randBoundedInt($bound){
		$random = $this->villager->aiRandom;
		return $random !== null ? $random->nextBoundedInt($bound) : mt_rand(0, $bound - 1);
	}

	/**
	 * IronGolem::getOfferFlowerTick() for the engine's golem.
	 *
	 * @param Creature $golem
	 *
	 * @return int
	 */
	private function getOfferFlowerTick(Creature $golem){
		if(method_exists($golem, "getOfferFlowerTick")){
			return (int) $golem->getOfferFlowerTick();
		}
		return isset($golem->aiOfferFlowerTick) ? (int) $golem->aiOfferFlowerTick : 0;
	}

	public function canUse(){
		$villager = $this->villager;

		if($villager->getAge() >= 0){
			return false; // only children take flowers
		}

		$level = $villager->getLevel();
		if(($level->getTime() % 24000) >= 12000){
			return false; // Dimension::isDay
		}

		// first golem holding out a flower inside AABB grow(6, 2, 6)
		foreach($level->getEntities() as $entity){
			if(!$entity instanceof IronGolem or !$entity->isAlive()){
				continue;
			}
			$dx = $entity->x - $villager->x;
			$dy = $entity->y - $villager->y;
			$dz = $entity->z - $villager->z;
			if(abs($dx) > 6.0 or abs($dy) > 2.0 or abs($dz) > 6.0){
				continue;
			}
			if($this->getOfferFlowerTick($entity) < 1){
				continue;
			}
			if($this->golem === $entity){
				return true;
			}
			$this->golem = $entity;
			return true;
		}
		return false;
	}

	public function canContinueToUse(){
		$golem = $this->golem;
		if($golem === null or !$golem->isAlive() or $golem->closed){
			return false;
		}
		return $this->getOfferFlowerTick($golem) >= 1; // addr 0x004dc044
	}

	public function start(){
		// addr 0x004cfa10
		$this->tookFlower = false;
		$this->checkTimer = $this->randBoundedInt(320); // rand % 0x140

		$golem = $this->golem;
		if($golem !== null and $golem->isAlive()){
			$this->villager->getNavigation()->stop();
		}
	}

	public function tick(){
		$golem = $this->golem;
		if($golem === null or !$golem->isAlive() or $golem->closed){
			return;
		}

		$villager = $this->villager;
		$villager->getLookControl()->setLookAtEntity($golem, 30.0, 30.0);

		$offerTick = $this->getOfferFlowerTick($golem);
		if($offerTick === $this->checkTimer){
			// start walking to the golem (speed 0x3f000000 = 0.5)
			$villager->getNavigation()->moveTo($golem->x, $golem->y, $golem->z, 0.5);
			$this->tookFlower = true;
		}elseif(!$this->tookFlower){
			return;
		}

		if($villager->distanceSquared($golem) < 4.0){
			// close enough: take the flower - IronGolem::offerFlower(false)
			$golem->aiOfferFlowerTick = 0;
			if(method_exists($golem, "offerFlower")){
				$golem->offerFlower(false);
			}
			$villager->getNavigation()->stop();
		}
	}

	public function stop(){
		// addr 0x004cfa98
		$this->villager->getNavigation()->stop();
		$this->golem = null;
	}
}
