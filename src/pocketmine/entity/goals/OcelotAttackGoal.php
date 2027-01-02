<?php

/*
 * OcelotAttackGoal - PHP port of the MCPE 0.14.3 OcelotAttackGoal
 * (EntityAIOcelotAttack).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   OcelotAttackGoal::canUse()             addr 0x0049e2cc
 *   OcelotAttackGoal::canContinueToUse()   addr 0x004cf878
 *   OcelotAttackGoal::tick()               addr 0x004d42a4
 *   OcelotAttackGoal::stop()               addr 0x004cf8c8
 *   ctor(Mob&)                             addr 0x004d5c9c  (flags MOVE|LOOK)
 *
 * Mob registration (decompiled Ocelot ctor): OcelotAttackGoal(mob) at
 * priority 8. The class is standalone (it extends Goal directly, not
 * MeleeAttackGoal, and models its own simpler stalking attack).
 *
 * The ocelot stalks its attack target at 0.6/0.8 speed (1.3 when within
 * 4 blocks but out of reach - the pounce), and once inside the reach of
 * (2 * body width)^2 it scratches with a 20 tick cooldown.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class OcelotAttackGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var Creature|Player|null */
	private $target = null;
	/** @var int */
	private $attackCooldown = 0;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
	}

	public function canUse(){
		$target = $this->mob->getTarget();

		if($target !== null){
			$this->target = $target;
		}

		return $target !== null;
	}

	public function canContinueToUse(){
		$target = $this->target;

		if($target === null or $target->closed or !$target->isAlive()){
			return false;
		}

		if($this->mob->distanceSquared($target) > 225.0){ // 15 blocks
			return false;
		}

		if(!$this->mob->getNavigation()->isDone()){
			return true; // still has a path
		}

		return $this->canUse();
	}

	public function stop(){
		$this->target = null;
		$this->mob->getNavigation()->stop();
	}

	public function tick(){
		$target = $this->target;
		if($target === null or $target->closed or !$target->isAlive()){
			return;
		}

		$this->mob->getLookControl()->setLookAtEntity($target, 30.0, 30.0);

		$attackReach = $this->mob->width * $this->mob->width * 4.0; // (2 * width)^2

		$dx = $target->x - $this->mob->x;
		$dy = $target->y - $this->mob->y;
		$dz = $target->z - $this->mob->z;
		$distSq = $dx * $dx + $dy * $dy + $dz * $dz;

		// speed selection: 1.3 to pounce when close but out of reach,
		// otherwise 0.8 within 15 blocks and 0.6 beyond
		$inPounceRange = ($distSq > $attackReach and $distSq < 16.0);
		if($inPounceRange){
			$speed = 1.3;
		}elseif($distSq < 225.0){
			$speed = 0.8;
		}else{
			$speed = 0.6;
		}

		$this->mob->getNavigation()->moveTo($target->x, $target->y, $target->z, $speed);

		if($this->attackCooldown > 0){
			$this->attackCooldown = $this->attackCooldown - 1;
		}

		if($distSq <= $attackReach and $this->attackCooldown === 0){
			$this->attackCooldown = 20;
			$this->mob->doHurtTarget($target); // Mob vtable +0x2b8
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "ocelot_attack";
	}
}
