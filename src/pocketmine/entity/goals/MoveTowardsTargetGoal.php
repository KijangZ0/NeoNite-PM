<?php

/*
 * MoveTowardsTargetGoal - PHP port of the MCPE 0.14.3 MoveTowardsTargetGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   MoveTowardsTargetGoal::canUse()             addr 0x004d80dc
 *   MoveTowardsTargetGoal::canContinueToUse()   addr 0x004cf7b8
 *   MoveTowardsTargetGoal::start()              addr 0x004cf850
 *   MoveTowardsTargetGoal::stop()               addr 0x004a42d8
 *   MoveTowardsTargetGoal ctor                  addr 0x004d5c3c
 *     (PathfinderMob&, float speed, float maxDistance,
 *      setRequiredControlFlags(MOVE=1))
 *
 * IronGolem ctor registers MoveTowardsTargetGoal(mob, 0.9, 32.0) at
 * priority 2 (alongside MoveTowardsRestrictionGoal(mob, 1.0) at 4).
 *
 * canUse: resolve the mob's attack target through the level's temporary
 * pointer registry; when it exists, is alive and distanceToSqr <=
 * maxDistance^2, RandomPos::getPosTowards(mob, 16, 7, targetPos) must
 * find a walkable position (that becomes the move target).
 * canContinueToUse: navigation not done && target alive && distSq <
 * maxDistance^2.  start(): navigation->moveTo(pos, speed).
 *
 * Deviation: the engine tracks the target via EntityUniqueID temporary
 * pointers; this port holds the Entity reference directly (the goal
 * selector lifetime matches the mob's anyway) and re-reads
 * getTarget() on every canUse, like the listing re-resolves the id.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class MoveTowardsTargetGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var float */
	private $maxDistance;
	/** @var Creature|null */
	private $target = null;
	/** @var Vector3|null */
	private $movePos = null;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 * @param float    $maxDistance
	 */
	public function __construct(Creature $mob, $speed, $maxDistance){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->maxDistance = (float) $maxDistance;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		$this->target = $this->mob->getTarget();
		if($this->target === null or $this->target->closed or !$this->target->isAlive()){
			return false;
		}

		$distSq = ($this->target->x - $this->mob->x) ** 2
			+ ($this->target->y - $this->mob->y) ** 2
			+ ($this->target->z - $this->mob->z) ** 2;

		if($distSq > $this->maxDistance * $this->maxDistance){
			return false;
		}

		$pos = RandomPos::getPosTowards($this->mob, 16, 7, new Vector3($this->target->x, $this->target->y, $this->target->z));
		if($pos === null){
			return false;
		}

		$this->movePos = $pos;
		return true;
	}

	public function canContinueToUse(){
		$target = $this->target;
		if($target === null or $target->closed or !$target->isAlive()){
			return false;
		}

		$distSq = ($target->x - $this->mob->x) ** 2
			+ ($target->y - $this->mob->y) ** 2
			+ ($target->z - $this->mob->z) ** 2;

		return !$this->mob->getNavigation()->isDone()
			and $distSq <= $this->maxDistance * $this->maxDistance;
	}

	public function start(){
		if($this->movePos !== null){
			$this->mob->getNavigation()->moveTo($this->movePos->x, $this->movePos->y, $this->movePos->z, $this->speed);
		}
	}

	public function stop(){
		$this->target = null;
		$this->movePos = null;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "MoveTowardsTarget";
	}
}
