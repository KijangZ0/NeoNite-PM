<?php

/*
 * MountPathingGoal - PHP port of the MCPE 0.14.3 MountPathingGoal (the
 * mount of a rider chasing the rider's attack target; chicken jockey
 * pathing).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 020:
 *   MountPathingGoal::canUse()              addr 0x004cf3b0
 *   MountPathingGoal::canContinueToUse()    addr 0x004cf49c
 *   MountPathingGoal::start()               addr 0x0049e2c0
 *   MountPathingGoal::tick()                 addr 0x004fbc08
 *   MountPathingGoal::stop()                 addr 0x004cf554
 *   MountPathingGoal::_getAttackReachSqr()  addr 0x004a76d8
 *   MountPathingGoal::_init(float,float,bool) addr 0x004d5a20
 *   ctor(Mob&, float, float, bool)          addr 0x004d5a44  (flags 3)
 *
 * While the goal's mob is ridden by another mob that has an attack
 * target (EntityClassTree isInstanceOf(rider, 0x100 Mob) &&
 * rider->getAttackTarget() != 0), the mount chases that target: every
 * 4-10 ticks (rand % 7 + 4) it re-paths to the target while it is out
 * of attack reach, keeps looking at it (LookControl 30/30) and stops
 * once the rider is gone or its target cleared.  With longMemory the
 * chase continues without line of sight; otherwise the goal pauses
 * whenever the mount cannot see the target (Sensing::canSee).
 *
 * Registration (Ghidra):
 *   Zombie ctor addr 0x00541650:     priority 2, MountPathingGoal(zombie, 1.25, 0, true)
 *   (the engine's Chicken registers the same goal - the chicken is
 *   steered by its baby zombie rider, the classic chicken jockey)
 *
 * Engine deviation: MCPE tracks the riders in a vector at Mob+0x108;
 * the engine links rider and mount symmetrically through
 * Entity::setLinked(1, ...) / getLinkedEntity(), so "my rider" is the
 * linked entity when it is a creature.  When the linked partner has no
 * attack target, the mob's own target is used instead (both chase the
 * same way).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Entity;

class MountPathingGoal extends Goal{

	/** @var Creature the mount */
	private $mob;
	/** @var float */
	private $speed;
	/** @var float attack reach squared (MountPathingGoal+0x24) */
	private $attackReachSqr = 0.0;
	/** @var bool keep chasing without line of sight (MountPathingGoal+0x28) */
	private $longMemory;
	/** @var Creature|Player|null the chase target (MountPathingGoal+0xc) */
	private $target = null;
	/** @var int repath timer (MountPathingGoal+0x2c) */
	private $lookTimer = 0;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 * @param float    $attackReach
	 * @param bool     $longMemory
	 */
	public function __construct(Creature $mob, $speed = 1.25, $attackReach = 0.0, $longMemory = true){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->attackReachSqr = (float) $attackReach * (float) $attackReach; // _init: attackReach^2
		$this->longMemory = (bool) $longMemory;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK); // _init addr 0x004d5a20
	}

	/**
	 * @param int $bound
	 *
	 * @return int
	 */
	private function randBoundedInt($bound){
		$random = $this->mob->aiRandom;
		return $random !== null ? $random->nextBoundedInt($bound) : mt_rand(0, $bound - 1);
	}

	/**
	 * The linked rider of this mount (Mob+0x108 rider vector).
	 *
	 * @return Creature|null
	 */
	private function getRider(){
		if(!method_exists($this->mob, "getLinkedEntity")){
			return null;
		}
		$linked = $this->mob->getLinkedEntity();
		if($linked instanceof Creature and $linked !== $this->mob and $linked->isAlive() and !$linked->closed){
			return $linked;
		}
		return null;
	}

	/**
	 * MountPathingGoal::_getAttackReachSqr (addr 0x004a76d8):
	 * attackReachSqr + target width + own width^2 * 4.
	 *
	 * @param \pocketmine\entity\Entity $target
	 *
	 * @return float
	 */
	private function getAttackReachSqr(Entity $target){
		$width = $this->mob->width;
		return $this->attackReachSqr + $target->width + $width * $width * 4.0;
	}

	/**
	 * Resolves the chase target: the rider's attack target, or the
	 * mount's own target when the rider has none.
	 *
	 * @return \pocketmine\entity\Entity|null
	 */
	private function resolveTarget(){
		$rider = $this->getRider();
		if($rider !== null and $rider->getTarget() !== null){
			return $rider->getTarget();
		}
		return $this->mob->getTarget();
	}

	public function canUse(){
		$rider = $this->getRider();
		if($rider === null){
			return false;
		}

		$target = $this->resolveTarget();
		if($target === null or !$target->isAlive()){
			return false;
		}

		$this->target = $target;
		$this->lookTimer = $this->randBoundedInt(7) + 4;

		// PathNavigation::moveTo(target, speed) - only start when a
		// path towards the target exists
		return $this->mob->getNavigation()->moveTo($target->x, $target->y, $target->z, $this->speed);
	}

	public function canContinueToUse(){
		// addr 0x004cf49c: rider still riding, rider target alive,
		// and (with longMemory) always, otherwise only while a path
		// exists
		$rider = $this->getRider();
		if($rider === null){
			return false;
		}
		if($rider->getTarget() === null and $this->mob->getTarget() === null){
			return false;
		}
		if($this->target === null or !$this->target->isAlive() or $this->target->closed){
			return false;
		}
		if($this->longMemory){
			return true;
		}
		return !$this->mob->getNavigation()->isDone();
	}

	public function start(){
		$this->lookTimer = 0; // addr 0x0049e2c0
	}

	public function tick(){
		$target = $this->target;
		if($target === null or !$target->isAlive() or $target->closed){
			return;
		}

		$this->mob->getLookControl()->setLookAtEntity($target, 30.0, 30.0);

		if(!$this->longMemory){
			// pause without line of sight (Sensing::canSee)
			if(!$this->mob->getSensing()->canSee($target)){
				return;
			}
			$this->lookTimer--;
		}else{
			$this->lookTimer--;
		}

		if($this->lookTimer < 1){
			$this->lookTimer = $this->randBoundedInt(7) + 4;

			// re-path while the target is out of attack reach
			$reach = $this->getAttackReachSqr($target);
			$distSq = $this->mob->distanceSquared($target);
			if($reach <= $distSq){
				$this->mob->getNavigation()->moveTo($target->x, $target->y, $target->z, $this->speed);
			}
		}
	}

	public function stop(){
		// addr 0x004cf554
		$this->target = null;
		$this->mob->getNavigation()->stop();
	}
}
