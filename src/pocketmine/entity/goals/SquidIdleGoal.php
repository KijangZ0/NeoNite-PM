<?php

/*
 * SquidIdleGoal - PHP port of the MCPE 0.14.3 SquidIdleGoal (the
 * squid's random cruising; Java 1.8 EntitySquid.AIRandomDirection).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 022:
 *   SquidIdleGoal::canUse()             addr 0x004fdf30
 *   SquidIdleGoal::canContinueToUse()   addr 0x004fdf40 (calls canUse)
 *   SquidIdleGoal::start()              addr 0x004fdf4c
 *   SquidIdleGoal::tick()               addr 0x00525208
 *   SquidIdleGoal::stop()               addr 0x004fdf54 (empty)
 *
 * While in water the squid keeps swimming towards a target velocity
 * (Squid tx/ty/tz, applied by Squid::aiStep with a 0.22 lerp).  Every
 * 201 ticks a new direction is picked: x/z from rand-0.5 each, y aimed
 * at a random height between the low and high water levels of the
 * squid's column (Squid::getWaterHeights), scaled by 0.1, the vector
 * normalized to length 0.5 and stored as tx/ty/tz * 0.05.  A squid
 * above the water surface still heading upwards re-aims immediately.
 *
 * Squid ctor registration (addr 0x0050efb0): priority 2, no control
 * flags (all five squid goals run side by side over the shared
 * tx/ty/tz state).
 *
 * Engine deviations:
 *   - the engine's Squid has no tx/ty/tz fields; the shared swim
 *     target is the entity's public $swimDirection vector (holding the
 *     target velocity itself) with $swimSpeed left at 1.0, so the
 *     legacy swim physics in Squid::onUpdate applies the same target.
 *   - the 0.22 motion lerp and the 0.1 rotation easing of
 *     Squid::aiStep (addr 0x005310d0) are applied by this goal's
 *     swimStep() every tick, since it is always running in water.
 *   - the water heights are computed by scanning the squid's column
 *     (Squid::getWaterHeights addr 0x00525140).
 *   - of the four genrand draws in the binary's pick code, the second
 *     is discarded (a Ghidra artifact of an unused value); three
 *     random values are used here.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class SquidIdleGoal extends Goal{

	/** @var Creature */
	private $squid;
	/** @var int direction timer, start() sets 200 (SquidIdleGoal+0xc) */
	private $ticks = 0;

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

	/**
	 * Squid::setTx/setTy/setTz (addr 0x0050ead8/0x0050eae8/0x0050eaf0)
	 * - the shared swim target velocity.
	 *
	 * @param float $tx
	 * @param float $ty
	 * @param float $tz
	 */
	private function setSwimTarget($tx, $ty, $tz){
		$this->squid->swimDirection = new Vector3($tx, $ty, $tz);
		$this->squid->swimSpeed = 1.0;
	}

	/**
	 * @return float
	 */
	private function getTy(){
		return $this->squid->swimDirection !== null ? $this->squid->swimDirection->y : 0.0;
	}

	/**
	 * Squid::getWaterHeights (addr 0x00525140): the low/high water
	 * levels of the squid's column, clamped above the seabed.
	 *
	 * @param int   $topSolidY
	 * @param float $low
	 * @param float $high
	 */
	private function getWaterHeights(&$topSolidY, &$low, &$high){
		$squid = $this->squid;
		$level = $squid->getLevel();
		$x = (int) floor($squid->x);
		$z = (int) floor($squid->z);

		// top solid block below the squid (the seabed)
		$topSolidY = 0;
		$from = min(127, (int) floor($squid->y) + 1);
		for($y = $from; $y >= 0; $y--){
			if($squid->whatBlock($level, new Vector3($x, $y, $z)) === "block"){
				$topSolidY = $y;
				break;
			}
		}

		// first non-water block above the seabed = the surface
		$surfaceY = 127;
		for($y = $topSolidY + 1; $y < 128; $y++){
			$id = $level->getBlockIdAt($x, $y, $z);
			if($id !== 8 and $id !== 9){
				$surfaceY = $y;
				break;
			}
		}

		$high = $surfaceY - 1.5;
		$low = $surfaceY - 5.0;
		if($high < $topSolidY){
			$high = $topSolidY + 0.5;
		}
		if($low < $topSolidY){
			$low = $topSolidY + 0.5;
		}
	}

	/**
	 * Squid::aiStep (addr 0x005310d0): the velocity lerps towards the
	 * swim target by 0.22 per tick and the body eases towards the
	 * swim direction by 0.1.
	 */
	private function swimStep(){
		$squid = $this->squid;
		$target = $squid->swimDirection;
		if($target === null){
			return;
		}

		$tx = $target->x * $squid->swimSpeed;
		$ty = $target->y * $squid->swimSpeed;
		$tz = $target->z * $squid->swimSpeed;

		$squid->motionX += ($tx - $squid->motionX) * 0.22;
		$squid->motionY += ($ty - $squid->motionY) * 0.22;
		$squid->motionZ += ($tz - $squid->motionZ) * 0.22;

		$targetYaw = -atan2($tx, $tz) * 180.0 / M_PI;
		$squid->yaw += ($targetYaw - $squid->yaw) * 0.1;

		$horizontal = sqrt($tx * $tx + $tz * $tz);
		$targetPitch = -atan2($horizontal, $ty) * 180.0 / M_PI;
		$squid->pitch += ($targetPitch - $squid->pitch) * 0.1;
	}

	public function canUse(){
		return $this->squid->isInsideOfWater(); // Mob vtable +0x98
	}

	public function canContinueToUse(){
		return $this->canUse(); // addr 0x004fdf40
	}

	public function start(){
		$this->ticks = 200; // addr 0x004fdf4c
	}

	public function tick(){
		$squid = $this->squid;

		$this->getWaterHeights($topSolidY, $low, $high);
		$this->ticks++;

		// above the surface and still heading up: re-aim immediately
		$pickNow = ($squid->y > $high and $this->getTy() > 0.0);
		if(!$pickNow and $this->ticks < 201){ // 0xc9
			$this->swimStep();
			return;
		}

		// pick a new direction (addr 0x00525208)
		$this->ticks = 0;
		$tx = $this->rand01() - 0.5;
		$tz = $this->rand01() - 0.5;
		$r = $this->rand01();
		$ty = (($low - $squid->y) + $r * ($high - $low)) * 0.1;

		$len = sqrt($tx * $tx + $ty * $ty + $tz * $tz);
		if($len > 0.0){
			$s = 0.5 / $len;
			$tx *= $s;
			$ty *= $s;
			$tz *= $s;
		}

		$this->setSwimTarget($tx * 0.05, $ty * 0.05, $tz * 0.05);

		$this->swimStep();
	}
}
