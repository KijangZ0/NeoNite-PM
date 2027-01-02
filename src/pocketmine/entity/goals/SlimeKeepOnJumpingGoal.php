<?php

/*
 * SlimeKeepOnJumpingGoal - PHP port of the MCPE 0.14.3 SlimeKeepOnJumpingGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SlimeKeepOnJumpingGoal::tick()     addr 0x00512bd8
 *   SlimeKeepOnJumpingGoal::canUse()   addr 0x004fe3a8 (returns true)
 *   SlimeKeepOnJumpingGoal ctor        addr 0x00512d90
 *     (Slime&, setRequiredControlFlags(JUMP|MOVE = 5))
 *
 * Slime ctor registers SlimeKeepOnJumpingGoal(slime) at priority 5.
 *
 * tick: SlimeMoveControl::setWantedMovement(1.0) - the move control
 * stays active every tick, so the hop pattern of
 * SlimeMoveControl::tick (addr 0x00502034) keeps running:
 *   - airborne: setAIMoveSpeed(movementSpeed * wantedSpeed)
 *   - on ground: jumpDelay--; on < 1: jumpDelay = Slime::getJumpDelay
 *     (addr 0x0050b800: genrand % 20 + 10, i.e. 10-29 ticks; / 3 when
 *     aggressive - set by SlimeAttackGoal with Slime::canDealDamage),
 *     JumpControl::jump() and the hop launch; otherwise the horizontal
 *     speed is zeroed (the slime sits still between hops).
 *
 * Deviations: this fork has no SlimeMoveControl, so the hop engine
 * itself lives in this goal (it runs every AI tick because canUse()
 * is always true, exactly like the always-active wanted movement in
 * MCPE).  The hop is applied with jumpFromGround() + horizontal
 * motion along the mob's facing instead of routing through
 * JumpControl, because the engine's JumpControl applies its flag one
 * tick later, which would wipe the hop motion.  The direction comes
 * from the mob's yaw: SlimeRandomDirectionGoal rotates it when idle,
 * SlimeAttackGoal's look control rotates it when attacking.  The
 * aggressive flag is shared through the dynamic public property
 * $mob->slimeHopAggressive (set by SlimeAttackGoal).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class SlimeKeepOnJumpingGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var int SlimeMoveControl +0x24 jump delay */
	private $jumpDelay = 0;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE | Goal::FLAG_JUMP);
	}

	public function canUse(){
		return true;
	}

	public function tick(){
		$mob = $this->mob;

		if(!$mob->onGround){
			// mid-hop: keep the horizontal AI speed
			$mob->setAiMoveSpeed($mob->getMovementSpeed());
			return;
		}

		$this->jumpDelay--;

		if($this->jumpDelay < 1){
			$this->jumpDelay = $this->getJumpDelay();

			// hop: launch along the current facing at movement speed
			$speed = $mob->getMovementSpeed(); // * wantedSpeed 1.0
			$yaw = deg2rad($mob->yaw);
			$mob->jumpFromGround();
			$mob->motionX = -sin($yaw) * $speed;
			$mob->motionZ = cos($yaw) * $speed;
		}else{
			// standing still between hops
			$mob->setAiMoveSpeed(0);
			$mob->motionX = 0;
			$mob->motionZ = 0;
		}
	}

	/**
	 * Slime::getJumpDelay() (addr 0x0050b800): genrand % 20 + 10.
	 * SlimeMoveControl::tick divides it by 3 when aggressive.
	 *
	 * @return int
	 */
	private function getJumpDelay(){
		$rand = $this->mob->aiRandom;
		$delay = $rand !== null ? $rand->nextBoundedInt(20) + 10 : mt_rand(10, 29);

		$aggressive = isset($this->mob->slimeHopAggressive) ? (bool) $this->mob->slimeHopAggressive : false;
		if($aggressive){
			$delay = (int) ($delay / 3);
		}

		return $delay;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "SlimeKeepOnJumping";
	}
}
