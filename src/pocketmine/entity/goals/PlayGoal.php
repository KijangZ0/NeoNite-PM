<?php

/*
 * PlayGoal - PHP port of the MCPE 0.14.3 PlayGoal (villager children
 * playing; Java 1.8 EntityAIPlay).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 021:
 *   PlayGoal::canUse()             addr 0x004d7dcc
 *   PlayGoal::canContinueToUse()   addr 0x0049e324
 *   PlayGoal::start()              addr 0x004a5760
 *   PlayGoal::tick()               addr 0x004d7f28
 *   PlayGoal::stop()               addr 0x004a45ac
 *   PlayGoal ctor(Villager*, float)  addr 0x004d5da4  (flags 1)
 *
 * A baby villager (age < 0) starts playing every 400 ticks on average:
 * it either chases the nearest other free child villager within
 * 6/3/6 blocks (Villager::setChasing(true) - the "is playing" flag),
 * or strolls to a random position (RandomPos::getPos(mob, 16, 3)).
 * While playing it keeps following the playmate while more than 2
 * blocks apart (distanceSq > 4.0) for up to 1000 ticks.
 *
 * Villager registration (src/world/Villager.cpp):
 *   Villager::init priority 8:          PlayGoal(villager, 0.32)
 *   Villager::finalizeMobSpawn
 *   (addr 0x00513140) priority 8:       PlayGoal(villager, 0.72) for
 *                                      children only
 *
 * Engine deviation: Villager::isChasing/setChasing is tracked as the
 * dynamic entity property "aiChasing" (the entity class carries no
 * such field); the temporary unique-id pointer is a plain reference.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Villager;

class PlayGoal extends Goal{

	/** @var Creature */
	private $villager;
	/** @var float */
	private $speed;
	/** @var Creature|null the child being chased (PlayGoal+0x14) */
	private $playmate = null;
	/** @var int remaining play time, start() sets 1000 (PlayGoal+0x2c) */
	private $playTime = 0;

	public function __construct(Creature $villager, $speed){
		$this->villager = $villager;
		$this->speed = (float) $speed;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE); // ctor addr 0x004d5da4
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
	 * @param Creature $villager
	 *
	 * @return bool
	 */
	private function isChasing(Creature $villager){
		return isset($villager->aiChasing) and $villager->aiChasing;
	}

	public function canUse(){
		$villager = $this->villager;

		if($villager->getAge() >= 0){
			return false; // adults never play (AgableMob::getAge < 0)
		}
		if($this->randBoundedInt(400) !== 0){
			return false;
		}

		// nearest other free child villager inside AABB grow(6, 3, 6)
		$best = null;
		$bestDistSq = PHP_INT_MAX;
		foreach($villager->getLevel()->getEntities() as $entity){
			if(!$entity instanceof Villager or $entity === $villager or !$entity->isAlive()){
				continue;
			}
			if($this->isChasing($entity)){
				continue; // Villager::isChasing == 0
			}
			if($entity->getAge() >= 0){
				continue; // AgableMob::getAge < 0
			}
			$dx = $entity->x - $villager->x;
			$dy = $entity->y - $villager->y;
			$dz = $entity->z - $villager->z;
			if(abs($dx) > 6.0 or abs($dy) > 3.0 or abs($dz) > 6.0){
				continue;
			}
			$distSq = $dx * $dx + $dy * $dy + $dz * $dz;
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}

		if($best !== null){
			if($this->playmate === $best){
				return true;
			}
			$this->playmate = $best;
			return true;
		}

		// no playmate: stroll around instead (RandomPos::getPos(mob, 16, 3))
		$pos = RandomPos::getPos($villager, 16, 3);
		if($pos === null){
			return false;
		}
		if($this->playmate === null){
			return true;
		}
		$this->playmate = null;
		return true;
	}

	public function canContinueToUse(){
		return $this->playTime > 0; // addr 0x0049e324
	}

	public function start(){
		// addr 0x004a5760
		if($this->playmate !== null and $this->playmate->isAlive()){
			$this->playmate->aiChasing = true; // Villager::setChasing(1)
		}
		$this->playTime = 1000;
	}

	public function tick(){
		$this->playTime--;

		$villager = $this->villager;
		$playmate = $this->playmate;
		if($playmate !== null and (!$playmate->isAlive() or $playmate->closed)){
			$playmate = null;
		}

		if($playmate === null){
			// wander while the current path is used up (PathNavigation::noPath)
			$navigation = $villager->getNavigation();
			if($navigation->isDone()){
				$pos = RandomPos::getPos($villager, 16, 3);
				if($pos !== null){
					$navigation->moveTo($pos->x, $pos->y, $pos->z, $this->speed);
				}
			}
		}elseif($villager->distanceSquared($playmate) > 4.0){
			// follow the playmate while more than 2 blocks apart
			$villager->getNavigation()->moveTo($playmate->x, $playmate->y, $playmate->z, $this->speed);
		}
	}

	public function stop(){
		// addr 0x004a45ac: Villager::setChasing(0) + clear the playmate id
		$villager = $this->villager;
		if(isset($villager->aiChasing)){
			$villager->aiChasing = false;
		}
		$this->playmate = null;
	}
}
