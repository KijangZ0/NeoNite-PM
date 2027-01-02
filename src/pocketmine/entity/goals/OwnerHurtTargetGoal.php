<?php

/*
 * OwnerHurtTargetGoal - PHP port of the MCPE 0.14.3 OwnerHurtTargetGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   OwnerHurtTargetGoal::canUse()  addr 0x004dee38
 *   OwnerHurtTargetGoal::start()   addr 0x004a79a8
 *   ctor(Wolf*)                    addr 0x004d6304
 *     TargetGoal(mob, mustSee=true, useReachCheck=false, followDistance=16.0),
 *     required control flags MOVE(1)
 *
 * Mob registration (decompiled Wolf ctor): target selector priority 2.
 *
 * A tamed, non-sitting wolf that is not already fighting attacks
 * whoever its owner last hurt (owner->getLastHurtMob, vtable +0x2a0),
 * but never creepers (EntityType 0xb21). The binary gates this on the
 * owner's lastHurtMob timestamp changing (Mob::getLastHurtMobTimestamp,
 * stored at goal+0x3c); this port compares the hurt entity identity
 * instead, since PocketMine mobs keep no hurt timestamp.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Creeper;

class OwnerHurtTargetGoal extends TargetGoal{

	/** @var Creature|null the entity the owner last hurt */
	private $target = null;
	/** @var Creature|null last hurt entity already reacted to (timestamp +0x3c) */
	private $lastHurtSeen = null;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, true, false, 16.0);
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		if(!method_exists($this->mob, "isTamed") or !$this->mob->isTamed()){
			return false;
		}

		// PathfinderMob::getAttackTarget already set - do not override it
		if($this->mob->getTarget() !== null){
			return false;
		}

		if(method_exists($this->mob, "isSitting") and $this->mob->isSitting()){
			return false;
		}

		$owner = $this->getOwner();
		if($owner === null){
			return false;
		}

		$hurt = $owner->getLastHurtMob();

		// timestamp check: only a NEW hurt event (identity change here) retriggers
		if($hurt === null or $hurt === $this->lastHurtSeen){
			return false;
		}

		if($hurt instanceof Creeper){
			return false; // wolves never defend against creepers (EntityType 0xb21)
		}

		if(!$this->canAttack($hurt, false)){
			return false;
		}

		$this->target = $hurt;
		$this->lastHurtSeen = $hurt;
		return true;
	}

	public function start(){
		parent::start();

		if($this->target !== null){
			$this->mob->setTarget($this->target);
		}
	}

	/**
	 * @return Creature|null
	 */
	private function getOwner(){
		if(method_exists($this->mob, "getOwner")){
			return $this->mob->getOwner();
		}
		return null;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "owner_hurt_target";
	}
}
