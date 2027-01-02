<?php

/*
 * SlimeRandomDirectionGoal - PHP port of the MCPE 0.14.3 SlimeRandomDirectionGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SlimeRandomDirectionGoal::tick()     addr 0x00512b14
 *   SlimeRandomDirectionGoal::canUse()   addr 0x00501700
 *   SlimeRandomDirectionGoal ctor        addr 0x00512db8
 *     (Slime&, setRequiredControlFlags(LOOK = 2))
 *
 * Slime ctor registers SlimeRandomDirectionGoal(slime) at priority 3.
 *
 * canUse: attack target == null && (onGround || inWater ||
 *   handleLavaMovement).
 * tick: --directionChangeTimer; when < 1: timer = genrand % 60 + 40
 *   (40-99 ticks) and chosenDegrees = genrand % 360; then
 *   SlimeMoveControl::setDirection(chosenDegrees, false).
 *
 * Deviation: MCPE only stores the wanted direction in the
 * SlimeMoveControl (its tick rotates the body by at most 30 deg per
 * tick); this fork has no slime move control, so the rotation is
 * applied here directly to the mob's yaw - SlimeKeepOnJumpingGoal
 * then hops along that facing.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class SlimeRandomDirectionGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var int direction change timer */
	private $directionChangeTimer = 0;
	/** @var float the chosen body yaw */
	private $chosenDegrees = 0.0;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_LOOK);
	}

	public function canUse(){
		if($this->mob->getTarget() !== null){
			return false;
		}

		if($this->mob->onGround){
			return true;
		}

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
		$rand = $this->mob->aiRandom;

		$this->directionChangeTimer--;

		if($this->directionChangeTimer < 1){
			if($rand !== null){
				$this->directionChangeTimer = $rand->nextBoundedInt(60) + 40;
				$this->chosenDegrees = (float) $rand->nextBoundedInt(360);
			}else{
				$this->directionChangeTimer = mt_rand(40, 99);
				$this->chosenDegrees = (float) mt_rand(0, 359);
			}
		}

		// SlimeMoveControl::tick rotation: turn the body towards the
		// chosen direction by at most 30 deg per tick
		$mob = $this->mob;
		$delta = fmod($this->chosenDegrees - $mob->yaw, 360.0);
		if($delta >= 180.0){
			$delta -= 360.0;
		}
		if($delta < -180.0){
			$delta += 360.0;
		}
		if($delta > 30.0){
			$delta = 30.0;
		}
		if($delta < -30.0){
			$delta = -30.0;
		}

		$mob->yaw = $mob->yaw + $delta;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "SlimeRandomDirection";
	}
}
