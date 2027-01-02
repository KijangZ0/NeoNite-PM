<?php

/*
 * SquidOutOfWaterGoal - PHP port of the MCPE 0.14.3
 * SquidOutOfWaterGoal (a beached squid wiggling around on land).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 022:
 *   SquidOutOfWaterGoal::canUse()             addr 0x004fdf88
 *   SquidOutOfWaterGoal::canContinueToUse()   addr 0x004fdf9c
 *   SquidOutOfWaterGoal::start()              addr 0x0050eaf8
 *   SquidOutOfWaterGoal::tick()               addr 0x004fdfb4 (empty)
 *   SquidOutOfWaterGoal::stop()               addr 0x004fdfb0 (empty)
 *
 * While the squid is out of the water it picks a random horizontal
 * direction (Squid::chooseRandomDirection) once and stores it as the
 * swim target with ty = 0 - the squid flops around helplessly until it
 * either slides back into water (where SquidIdleGoal takes over with
 * the persisted direction) or starts suffocating (Squid::normalTick,
 * 1 damage every 20 ticks out of water).
 *
 * Squid ctor registration (addr 0x0050efb0): priority 4, no control
 * flags.
 *
 * Engine deviations:
 *   - the shared swim target is the entity's public $swimDirection
 *     (target velocity) with $swimSpeed 1.0, like SquidIdleGoal.
 *   - the raw direction (~0.2 blocks/tick horizontal) is also applied
 *     straight to motionX/motionZ so the flopping is visible; the
 *     binary leaves the t values for the water physics to pick up.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class SquidOutOfWaterGoal extends Goal{

	/** @var Creature */
	private $squid;

	public function __construct(Creature $squid){
		$this->squid = $squid;
	}

	/**
	 * @return float
	 */
	private function rand01(){
		$random = $this->squid->aiRandom;
		return $random !== null ? $random->nextFloat() : (mt_rand() / mt_getrandmax());
	}

	public function canUse(){
		return !$this->squid->isInsideOfWater(); // Mob vtable +0x98
	}

	public function canContinueToUse(){
		return $this->canUse(); // addr 0x004fdf9c
	}

	public function start(){
		// addr 0x0050eaf8: Squid::chooseRandomDirection with ty = 0
		$angle = $this->rand01() * 2.0 * M_PI;

		// horizontal direction (radius 0.2 circle) - the random y of
		// chooseRandomDirection is discarded in the binary too
		$tx = cos($angle) * 0.2;
		$ty = 0.0;
		$tz = sin($angle) * 0.2;

		$this->squid->swimDirection = new Vector3($tx, $ty, $tz);
		$this->squid->swimSpeed = 1.0;

		// flop with it right away (see header)
		$this->squid->motionX = $tx;
		$this->squid->motionZ = $tz;
	}
}
