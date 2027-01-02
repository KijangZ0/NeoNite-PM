<?php

/*
 * FollowParentGoal - PHP port of the MCPE 0.14.3 FollowParentGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   FollowParentGoal::canUse()             addr 0x004c93b4
 *   FollowParentGoal::canContinueToUse()   addr 0x004c69b8
 *   FollowParentGoal::tick()               addr 0x004cf2c0
 *   FollowParentGoal::start()               addr 0x0049e21c
 *   FollowParentGoal::stop()                addr 0x004a40bc
 *   ctor(Animal&, float)                    addr 0x004d4e38
 *
 * Mob registrations (decompiled ctors): FollowParentGoal(mob, 1.1f) at
 * priority 5 for Cow, Sheep, Pig, Chicken, Mooshroom (Rabbit uses none).
 *
 * A baby (age < 0) finds the nearest same-type adult within a box of
 * 8x4x8 blocks and follows it while staying between 3 and 16 blocks
 * away, re-pathing every 10 ticks. Deviation: the binary ctor sets no
 * control flags; MOVE is set here so the goal owns the walk controller
 * exclusively - without it RandomStrollGoal co-runs and the baby flips
 * between its parent and the stroll target every few ticks (see the
 * FollowOwnerGoal note). The Level entity-unique-id temporary pointer
 * is a direct entity reference.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class FollowParentGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var Creature|null */
	private $parent = null;
	/** @var int */
	private $pathDelay = 0;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 */
	public function __construct(Creature $mob, $speed){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		if($this->mob->getAge() >= 0){
			return false; // not a baby
		}

		$best = null;
		$bestDistSq = 3.4028235e38;

		foreach($this->mob->getLevel()->getEntities() as $entity){
			if(!$entity instanceof Creature or $entity === $this->mob){
				continue;
			}
			if($entity->closed or !$entity->isAlive()){
				continue;
			}
			// same entity type (EntityClassTree::getEntityTypeId equality check)
			if(get_class($entity) !== get_class($this->mob)){
				continue;
			}
			$dx = $entity->x - $this->mob->x;
			$dy = $entity->y - $this->mob->y;
			$dz = $entity->z - $this->mob->z;
			if(abs($dx) > 8.0 or abs($dy) > 4.0 or abs($dz) > 8.0){
				continue; // AABB grow(8, 4, 8) search box
			}
			if($entity->getAge() < 0){
				continue; // babies never lead
			}
			$distSq = $dx * $dx + $dy * $dy + $dz * $dz;
			if($distSq <= $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}

		if($best === null or $bestDistSq < 9.0){
			return false; // too close - no need to follow
		}

		$this->parent = $best;
		return true;
	}

	public function canContinueToUse(){
		$parent = $this->parent;
		if($parent === null or $parent->closed or !$parent->isAlive()){
			return false;
		}

		$distSq = $this->mob->distanceSquared($parent);
		return $distSq >= 9.0 and $distSq <= 256.0;
	}

	public function start(){
		$this->pathDelay = 0;
	}

	public function stop(){
		$this->parent = null;
	}

	public function tick(){
		$this->pathDelay = $this->pathDelay - 1;
		if($this->pathDelay >= 1){
			return;
		}

		$this->pathDelay = 10;

		$parent = $this->parent;
		if($parent === null or $parent->closed or !$parent->isAlive()){
			return;
		}

		$this->mob->getNavigation()->moveTo($parent->x, $parent->y, $parent->z, $this->speed);
	}

	public function appendDebugInfo(&$builder){
		$builder .= "follow_parent";
	}
}
