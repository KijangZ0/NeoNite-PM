<?php

/*
 * SquidDiveGoal - PHP port of the MCPE 0.14.3 SquidDiveGoal (a squid
 * in mid-air diving back towards the water).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 022:
 *   SquidDiveGoal::canUse()             addr 0x00525ba4
 *   SquidDiveGoal::canContinueToUse()   addr 0x004fdfb8 (calls canUse)
 *   SquidDiveGoal::start()              addr 0x0050eb30
 *   SquidDiveGoal::tick()               addr 0x004fdfc8 (empty)
 *   SquidDiveGoal::stop()               addr 0x004fdfc4 (empty)
 *
 * When the squid is NOT in water and has no solid block directly below
 * (BlockSource::isSolidBlockingBlock of the block at y-1), it picks a
 * dive direction: x/z from rand-0.5 each with a fixed downward y, the
 * vector normalized (len = sqrt(x^2 + 1 + z^2), ty = -1/len) and stored
 * as the swim target scaled by 0.025.  Once the squid reaches water
 * again, Squid::aiStep keeps steering along that target until the idle
 * goal re-aims.
 *
 * Squid ctor registration (addr 0x0050efb0): priority 3, no control
 * flags.
 *
 * Engine deviations:
 *   - the shared swim target is the entity's public $swimDirection
 *     (target velocity) with $swimSpeed 1.0, like SquidIdleGoal.
 *   - the target is also applied straight to motionX/Y/Z: out of the
 *     water no goal runs the aiStep lerp, so the dive would otherwise
 *     not be visible while falling (the binary keeps the t values and
 *     only applies them once back in water).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class SquidDiveGoal extends Goal{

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
		// addr 0x00525ba4: not in water AND no solid block below
		if($this->squid->isInsideOfWater()){
			return false;
		}

		$level = $this->squid->getLevel();
		$below = new Vector3((int) floor($this->squid->x), (int) floor($this->squid->y) - 1, (int) floor($this->squid->z));
		return $this->squid->whatBlock($level, $below) !== "block";
	}

	public function canContinueToUse(){
		return $this->canUse(); // addr 0x004fdfb8
	}

	public function start(){
		// addr 0x0050eb30
		$tx = $this->rand01() - 0.5;
		$tz = $this->rand01() - 0.5;

		$len = sqrt($tx * $tx + 1.0 + $tz * $tz);
		$ty = 0.0;
		if($len >= 0.0001){
			$inv = 1.0 / $len;
			$tx *= $inv;
			$ty = -$inv; // straight down
			$tz *= $inv;
		}

		$tx *= 0.025;
		$ty *= 0.025;
		$tz *= 0.025;

		// store the dive as the shared swim target
		$this->squid->swimDirection = new Vector3($tx, $ty, $tz);
		$this->squid->swimSpeed = 1.0;

		// and steer with it right away while falling (see header)
		$this->squid->motionX = $tx;
		$this->squid->motionY = $ty;
		$this->squid->motionZ = $tz;
	}
}
