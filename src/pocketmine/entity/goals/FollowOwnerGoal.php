<?php

/*
 * FollowOwnerGoal - PHP port of the MCPE 0.14.3 FollowOwnerGoal (EntityAIFollowOwner).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   FollowOwnerGoal::canUse()             addr 0x004dedd8
 *   FollowOwnerGoal::canContinueToUse()   addr 0x004cf220
 *   FollowOwnerGoal::tick()               addr 0x004d3f7c
 *   FollowOwnerGoal::start()              addr 0x004d6758
 *   FollowOwnerGoal::stop()               addr 0x004d66b0
 *   ctor(TamableAnimal*, float, float, float) addr 0x004d4e80
 *
 * Mob registrations (decompiled ctors):
 *   Wolf:   FollowOwnerGoal(mob, 1.0f, minDistance 10.0f, maxDistance 2.0f) at 6
 *   Ocelot: FollowOwnerGoal(mob, 1.0f, minDistance 10.0f, maxDistance 5.0f) at 4
 *
 * A tamed, non-sitting pet starts following its owner when it is at
 * least minDistance away, keeps following until it is within
 * maxDistance, re-paths every 10 ticks, and teleports next to the owner
 * (scanning a 4x4 ring around the owner's block for a spot with solid
 * ground and two air blocks) when no path exists and the owner is over
 * 12 blocks away. Deviations: the binary ctor sets no required control
 * flags (kept); Entity::moveTo is emulated with setPosition since the
 * engine teleports differently; isRiding falls back to the entity
 * DATA_FLAG_RIDING bit.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;

class FollowOwnerGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var float start following beyond this distance */
	private $minDistance;
	/** @var float stop following within this distance */
	private $maxDistance;
	/** @var Creature|Entity|null */
	private $owner = null;
	/** @var int */
	private $pathDelay = 0;
	/** @var bool */
	private $avoidWaterSaved = false;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 * @param float    $minDistance
	 * @param float    $maxDistance
	 */
	public function __construct(Creature $mob, $speed, $minDistance, $maxDistance){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->minDistance = (float) $minDistance;
		$this->maxDistance = (float) $maxDistance;
		/*
		 * NOTE: the decompiled ctor sets no required control flags, but
		 * without MOVE|LOOK this goal co-runs with MeleeAttackGoal
		 * (priority 5 on the wolf) - both goals then call
		 * PathNavigation::moveTo every few ticks, the wolf's path flips
		 * between the owner and the attack target and it runs in place,
		 * "stuck picking" between the two. The vanilla behaviour (Java
		 * EntityAIFollowOwner sets the MOVE|LOOK mutex bits) is exclusive
		 * ownership of the walk controller, so the goal arbiter stops
		 * follow-owner while a chase is running and re-arms it when the
		 * target is cleared.
		 */
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
	}

	public function canUse(){
		if(!method_exists($this->mob, "isTamed") or !$this->mob->isTamed()){
			return false;
		}

		if(method_exists($this->mob, "isSitting") and $this->mob->isSitting()){
			return false;
		}

		$owner = $this->getOwner();
		if($owner === null){
			return false;
		}

		if($this->mob->distanceSquared($owner) < $this->minDistance * $this->minDistance){
			return false;
		}

		$this->owner = $owner;
		return true;
	}

	public function canContinueToUse(){
		$owner = $this->owner;
		if($owner === null or $owner->closed or !$owner->isAlive()){
			return false;
		}

		if(method_exists($this->mob, "isSitting") and $this->mob->isSitting()){
			return false;
		}

		if($this->mob->getNavigation()->isDone()){
			return false;
		}

		return $this->mob->distanceSquared($owner) > $this->maxDistance * $this->maxDistance;
	}

	public function start(){
		$this->pathDelay = 0;

		$nav = $this->mob->getNavigation();
		$this->avoidWaterSaved = $nav->getAvoidWater();
		$nav->setAvoidWater(false);
	}

	public function stop(){
		$this->owner = null;

		$nav = $this->mob->getNavigation();
		$nav->stop();
		$nav->setAvoidWater($this->avoidWaterSaved);
	}

	public function tick(){
		$owner = $this->owner;
		if($owner === null or $owner->closed or !$owner->isAlive()){
			return;
		}

		$this->mob->getLookControl()->setLookAtEntity($owner, 10.0, 10.0);

		if(method_exists($this->mob, "isSitting") and $this->mob->isSitting()){
			return;
		}

		if($this->isRiding()){
			return;
		}

		$this->pathDelay = $this->pathDelay - 1;
		if($this->pathDelay >= 1){
			return;
		}

		$this->pathDelay = 10;

		if($this->mob->getNavigation()->moveTo($owner->x, $owner->y, $owner->z, $this->speed)){
			return;
		}

		if($this->mob->distanceSquared($owner) >= 144.0){ // 12 blocks - teleport instead
			$this->tryToTeleportNearOwner();
		}
	}

	/**
	 * Entity::isRiding check of the listing.
	 *
	 * @return bool
	 */
	private function isRiding(){
		if(method_exists($this->mob, "isRiding")){
			return (bool) $this->mob->isRiding();
		}
		return (bool) $this->mob->getDataFlag(Entity::DATA_FLAGS, Entity::DATA_FLAG_RIDING);
	}

	/**
	 * @return Creature|Entity|null
	 */
	private function getOwner(){
		if(method_exists($this->mob, "getOwner")){
			return $this->mob->getOwner();
		}
		return null;
	}

	/**
	 * FollowOwnerGoal::tryToTeleportNearOwner - scan a 4x4 block ring
	 * around the owner for a standable spot and move the pet onto it.
	 */
	private function tryToTeleportNearOwner(){
		$owner = $this->owner;
		$ox = (int) floor($owner->x);
		$oy = (int) floor($owner->y);
		$oz = (int) floor($owner->z);

		for($xOff = -1; $xOff <= 2; $xOff++){
			for($zOff = -1; $zOff <= 2; $zOff++){
				if($this->isTeleportFriendlyBlock($ox + $xOff, $oy, $oz + $zOff)){
					$this->mob->setPosition(new Vector3($ox + $xOff + 0.5, $oy, $oz + $zOff + 0.5));
					$this->mob->getNavigation()->stop();
					return;
				}
			}
		}
	}

	/**
	 * isTopSolidBlocking below plus two non-solid blocks above it.
	 *
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 *
	 * @return bool
	 */
	private function isTeleportFriendlyBlock($x, $y, $z){
		$level = $this->mob->getLevel();

		$below = $this->mob->whatBlock($level, new Vector3($x, $y - 1, $z));
		if($below !== "block"){
			return false;
		}

		$feet = $this->mob->whatBlock($level, new Vector3($x, $y, $z));
		$head = $this->mob->whatBlock($level, new Vector3($x, $y + 1, $z));

		return $feet === "air" and $head === "air";
	}

	public function appendDebugInfo(&$builder){
		$builder .= "follow_owner";
	}
}
