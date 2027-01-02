<?php

/*
 * LeapAtTargetGoal - PHP port of the MCPE 0.14.3 LeapAtTargetGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   LeapAtTargetGoal::canUse()             addr 0x004d0678
 *   LeapAtTargetGoal::canContinueToUse()   addr 0x0049e2ac  (!onGround)
 *   LeapAtTargetGoal::start()              addr 0x004a7fec
 *   LeapAtTargetGoal ctor (Mob&, float leapMotionY, bool
 *     mustBeOnGround)               addr 0x004d56b8
 *     setRequiredControlFlags(JUMP|MOVE = 5)
 *
 * Spider ctor registers LeapAtTargetGoal(mob, 0.4, false) at
 * priority 4 (0x3ecccccd = 0.4f).
 *
 * canUse: attack target exists, distSq in [4.0, 16.0] (i.e. 2-4
 * blocks), the onGround requirement (ctor bool) holds, and the mob's
 * genrand % 5 == 0 (1-in-5 chance each check).
 * start(): motionY = leapMotionY and motionX/Z += direction*0.4 +
 * current motion * 0.2 (Java 1.8 EntityAILeapAtTarget).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class LeapAtTargetGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $leapMotionY;
	/** @var bool */
	private $mustBeOnGround;

	/**
	 * @param Creature $mob
	 * @param float    $leapMotionY
	 * @param bool     $mustBeOnGround
	 */
	public function __construct(Creature $mob, $leapMotionY, $mustBeOnGround = true){
		$this->mob = $mob;
		$this->leapMotionY = (float) $leapMotionY;
		$this->mustBeOnGround = (bool) $mustBeOnGround;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE | Goal::FLAG_JUMP);
	}

	public function canUse(){
		$target = $this->mob->getTarget();
		if($target === null or !$target->isAlive()){
			return false;
		}

		$distSq = ($target->x - $this->mob->x) ** 2
			+ ($target->y - $this->mob->y) ** 2
			+ ($target->z - $this->mob->z) ** 2;

		// 4.0 <= distSq <= 16.0
		if($distSq < 4.0 or $distSq > 16.0){
			return false;
		}

		if($this->mustBeOnGround and !$this->mob->onGround){
			return false;
		}

		$rand = $this->mob->aiRandom;
		if($rand !== null){
			return $rand->nextBoundedInt(5) === 0;
		}
		return mt_rand(0, 4) === 0;
	}

	public function canContinueToUse(){
		return !$this->mob->onGround;
	}

	public function start(){
		$target = $this->mob->getTarget();
		if($target === null){
			return;
		}

		$dx = $target->x - $this->mob->x;
		$dz = $target->z - $this->mob->z;
		$dist = sqrt($dx * $dx + $dz * $dz);

		// guard: the original divides unguarded (NaN at 0 distance)
		if($dist < 0.0001){
			return;
		}

		$this->mob->motionX = $this->mob->motionX
			+ $this->mob->motionX * 0.2
			+ ($dx / $dist) * 0.4;
		$this->mob->motionZ = $this->mob->motionZ
			+ $this->mob->motionZ * 0.2
			+ ($dz / $dist) * 0.4;
		$this->mob->motionY = $this->leapMotionY;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "leap";
	}
}
