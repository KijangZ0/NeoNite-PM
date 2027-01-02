<?php

/*
 * OwnerHurtByTargetGoal - PHP port of the MCPE 0.14.3 OwnerHurtByTargetGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   OwnerHurtByTargetGoal::canUse()  addr 0x004d64e0
 *   OwnerHurtByTargetGoal::start()   addr 0x004a7a18
 *   ctor(Wolf*)                      addr 0x004d62ac
 *     TargetGoal(mob, mustSee=true, useReachCheck=false, followDistance=16.0),
 *     required control flags MOVE(1)
 *
 * Mob registration (decompiled Wolf ctor): target selector priority 1.
 *
 * A tamed wolf that is not sitting and has no current target attacks
 * whoever last hurt its owner (owner->getLastHurtByMob, vtable +0x290).
 * The goal only fires when that attacker is different from the stored
 * one, so the same attacker is not re-targeted while already engaged.
 * start() applies the attacker as the mob's attack target (vtable +0x2ac).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class OwnerHurtByTargetGoal extends TargetGoal{

	/** @var Creature|null the owner's last attacker */
	private $attacker = null;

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

		$attacker = $owner->getLastHurtByMob();
		if($attacker === null){
			return false;
		}

		if(!$this->canAttack($attacker, false)){
			return false;
		}

		if($attacker === $this->attacker){
			return false; // already stored - the listing requires a different attacker
		}

		$this->attacker = $attacker;
		return true;
	}

	public function start(){
		parent::start();

		if($this->attacker !== null){
			$this->mob->setTarget($this->attacker);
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
		$builder .= "owner_hurt_by_target";
	}
}
