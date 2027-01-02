<?php

/*
 * SlimeFloatGoal - PHP port of the MCPE 0.14.3 SlimeFloatGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SlimeFloatGoal::tick()     addr 0x00512bf0
 *   SlimeFloatGoal::canUse()   addr 0x00501768
 *   SlimeFloatGoal ctor        addr 0x00512e14
 *     (Slime&, setRequiredControlFlags(JUMP|MOVE = 5),
 *      navigation->setCanFloat(true))
 *
 * Slime ctor (addr 0x00542204) registers SlimeFloatGoal(slime) at
 * priority 1; it replaces the slime's move control with a
 * SlimeMoveControl (addr 0x00512ae0) before registering the goals.
 *
 * canUse: inWater (vtable +0x98) || handleLavaMovement (vtable +0xa0).
 * tick: genrand float < 0.8 -> JumpControl::jump(); always
 *   SlimeMoveControl::setWantedMovement(1.2): speed 1.2 (0x3f99999a)
 *   on the slime move control.
 *
 * Deviation: MCPE stores the 1.2 wanted speed on the shared
 * SlimeMoveControl; the engine's MoveControl::setSpeed() is used here
 * (the hop motion itself is driven by SlimeKeepOnJumpingGoal, which
 * is blocked by this goal's JUMP|MOVE flags while floating).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class SlimeFloatGoal extends Goal{

	/** @var Creature */
	private $mob;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE | Goal::FLAG_JUMP);
		$mob->getNavigation()->setCanFloat(true);
	}

	public function canUse(){
		if($this->mob->isInsideOfWater()){
			return true;
		}

		// Mob::handleLavaMovement()
		$id = $this->mob->getLevel()->getBlockIdAt(
			(int) floor($this->mob->x),
			(int) floor($this->mob->y),
			(int) floor($this->mob->z)
		);
		return $id === 10 or $id === 11;
	}

	public function tick(){
		// 80% of ticks request a jump to bob at the surface
		$rand = $this->mob->aiRandom;
		$f = $rand !== null ? $rand->nextFloat() : mt_rand() / mt_getrandmax();

		if($f < 0.8){
			$this->mob->getJumpControl()->jump();
		}

		// SlimeMoveControl::setWantedMovement(1.2)
		$this->mob->getMoveControl()->setSpeed(1.2);
	}

	public function appendDebugInfo(&$builder){
		$builder .= "SlimeFloat";
	}
}
