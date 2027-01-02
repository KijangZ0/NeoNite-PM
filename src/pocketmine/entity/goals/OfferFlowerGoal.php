<?php

/*
 * OfferFlowerGoal - PHP port of the MCPE 0.14.3 OfferFlowerGoal
 * (iron golem offering a poppy to a villager).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 021:
 *   OfferFlowerGoal::canUse()             addr 0x004c83b8
 *   OfferFlowerGoal::canContinueToUse()   addr 0x004a5700
 *   OfferFlowerGoal::start()              addr 0x004dbffc
 *   OfferFlowerGoal::tick()               addr 0x004d438c
 *   OfferFlowerGoal::stop()               addr 0x004dc00c
 *   OfferFlowerGoal ctor(IronGolem&)      addr 0x004d5d04  (flags 3)
 *
 * During the day, once every 8000 ticks on average, the golem picks the
 * nearest villager inside 6/2/6 blocks, holds the flower out for 400
 * ticks (broadcasting entity event 0x13 for the client animation) and
 * faces the villager.  The villager child answers with TakeFlowerGoal.
 *
 * Engine deviations:
 *   - IronGolem carries no mOfferFlowerTick field in the engine, so the
 *     counter is kept on the golem as the dynamic entity property
 *     "aiOfferFlowerTick" (mirroring IronGolem::getOfferFlowerTick /
 *     offerFlower) and is synced every tick for TakeFlowerGoal to read.
 *   - the temporary unique-id pointer is a plain entity reference.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Villager;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\Server;

class OfferFlowerGoal extends Goal{

	/** @var Creature the iron golem */
	private $golem;
	/** @var Creature|null the villager being offered the flower (OfferFlowerGoal+0xc) */
	private $villager = null;
	/** @var int remaining offer duration, start() sets 400 (OfferFlowerGoal+0x20) */
	private $offerDuration = 0;

	public function __construct(Creature $golem){
		$this->golem = $golem;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK); // ctor addr 0x004d5d04
	}

	/**
	 * @param int $bound
	 *
	 * @return int
	 */
	private function randBoundedInt($bound){
		$random = $this->golem->aiRandom;
		return $random !== null ? $random->nextBoundedInt($bound) : mt_rand(0, $bound - 1);
	}

	public function canUse(){
		// Dimension::isDay gate + rand % 8000 == 0
		$level = $this->golem->getLevel();
		if(($level->getTime() % 24000) >= 12000){
			return false; // night
		}
		if($this->randBoundedInt(8000) !== 0){
			return false;
		}

		// BlockSource::getNearestEntityOfType(0x70f) inside AABB grow(6, 2, 6)
		$best = null;
		$bestDistSq = PHP_INT_MAX;
		foreach($level->getEntities() as $entity){
			if(!$entity instanceof Villager or !$entity->isAlive()){
				continue;
			}
			$dx = $entity->x - $this->golem->x;
			$dy = $entity->y - $this->golem->y;
			$dz = $entity->z - $this->golem->z;
			if(abs($dx) > 6.0 or abs($dy) > 2.0 or abs($dz) > 6.0){
				continue;
			}
			$distSq = $dx * $dx + $dy * $dy + $dz * $dz;
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}

		if($best === null){
			return false;
		}
		if($this->villager === $best){
			return true;
		}
		$this->villager = $best;
		return true;
	}

	public function canContinueToUse(){
		$villager = $this->villager;
		if($villager === null or !$villager->isAlive() or $villager->closed){
			return false;
		}
		return $this->offerDuration >= 1; // addr 0x004a5700
	}

	public function start(){
		$this->offerDuration = 400; // addr 0x004dbffc
		$this->golem->aiOfferFlowerTick = 400;

		// broadcastEntityEvent(golem, 0x13) - the "hold out flower"
		// animation for every nearby player
		$pk = new EntityEventPacket();
		$pk->eid = $this->golem->getId();
		$pk->event = 19; // 0x13 - iron golem offers a flower
		Server::broadcastPacket($this->golem->getViewers(), $pk);
	}

	public function tick(){
		$villager = $this->villager;
		if($villager !== null and $villager->isAlive() and !$villager->closed){
			$this->golem->getLookControl()->setLookAtEntity($villager, 30.0, 30.0);
		}

		$this->offerDuration--;
		// keep the engine-side flower counter in sync for TakeFlowerGoal
		$this->golem->aiOfferFlowerTick = $this->offerDuration;
	}

	public function stop(){
		// addr 0x004dc00c: IronGolem::offerFlower(golem, false)
		$this->golem->aiOfferFlowerTick = 0;
		if(method_exists($this->golem, "offerFlower")){
			$this->golem->offerFlower(false);
		}
		$this->villager = null;
	}
}
