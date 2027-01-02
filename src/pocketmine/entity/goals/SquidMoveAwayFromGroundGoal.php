<?php

/*
 * SquidMoveAwayFromGroundGoal - PHP port of the MCPE 0.14.3
 * SquidMoveAwayFromGroundGoal (a squid resting on the seabed drifting
 * off the ground).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 022:
 *   SquidMoveAwayFromGroundGoal::canUse()             addr 0x004fdf70
 *   SquidMoveAwayFromGroundGoal::canContinueToUse()   addr 0x004fdf78
 *   SquidMoveAwayFromGroundGoal::start()              addr 0x00527bd4
 *   SquidMoveAwayFromGroundGoal::tick()               addr 0x004fdf84 (empty)
 *   SquidMoveAwayFromGroundGoal::stop()               addr 0x004fdf80 (empty)
 *
 * While the squid's ground flag is set (Squid+0x12d - it is touching
 * the ground), a random horizontal direction is chosen
 * (Squid::chooseRandomDirection: x/z on a 0.2 radius circle, y in
 * [-0.1, 0.1)) and steered around obstacles with
 * Squid::checkForSteeringCollision (5 block ray, +/-30 degree
 * detours).  The resulting vector, scaled by the tiny 0.0025, becomes
 * the swim target - a gentle drift off the seabed.
 *
 * Squid ctor registration (addr 0x0050efb0): priority 0 (first), no
 * control flags.
 *
 * Engine deviations:
 *   - the engine's Squid has no +0x12d ground flag; Entity::$onGround
 *     is used as the trigger.
 *   - the shared swim target is the entity's public $swimDirection
 *     (target velocity) with $swimSpeed 1.0, like SquidIdleGoal; the
 *     drift is also applied straight to the motion since no other
 *     goal may be running the aiStep lerp.
 *   - checkForSteeringCollision is ported as a stepped ray test using
 *     the engine's Creature::whatBlock.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class SquidMoveAwayFromGroundGoal extends Goal{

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

	/**
	 * @param float $dx
	 * @param float $dy
	 * @param float $dz
	 * @param float $dist
	 *
	 * @return bool
	 */
	private function isRayClear($dx, $dy, $dz, $dist){
		$squid = $this->squid;
		$level = $squid->getLevel();
		for($t = 0.5; $t <= $dist; $t += 0.5){
			$x = (int) floor($squid->x + $dx * $t);
			$y = (int) floor($squid->y + $dy * $t);
			$z = (int) floor($squid->z + $dz * $t);
			if($squid->whatBlock($level, new Vector3($x, $y, $z)) === "block"){
				return false;
			}
		}
		return true;
	}

	/**
	 * Squid::checkForSteeringCollision (addr 0x005278e0): checks
	 * whether the squid can swim $dist blocks along the direction;
	 * when blocked, the +/-30 degree rotated detours are tried.
	 * Returns true when no clear direction was found; $dir is replaced
	 * with the chosen (normalized) direction.
	 *
	 * @param Vector3 $dir
	 * @param float   $dist
	 *
	 * @return bool
	 */
	private function checkForSteeringCollision(Vector3 $dir, $dist){
		$len = sqrt($dir->x * $dir->x + $dir->y * $dir->y + $dir->z * $dir->z);
		if($len <= 0.0){
			return false;
		}

		$nx = $dir->x / $len;
		$ny = $dir->y / $len;
		$nz = $dir->z / $len;

		if($this->isRayClear($nx, $ny, $nz, $dist)){
			$dir->x = $nx;
			$dir->y = $ny;
			$dir->z = $nz;
			return false;
		}

		$rad = 30.0 * M_PI / 180.0;
		$cos = cos($rad);
		$sin = sin($rad);
		$a = new Vector3($nx * $cos + $nz * $sin, $ny, -$nx * $sin + $nz * $cos);
		$b = new Vector3($nx * $cos - $nz * $sin, $ny, $nx * $sin + $nz * $cos);

		$aClear = $this->isRayClear($a->x, $a->y, $a->z, $dist);
		$bClear = $this->isRayClear($b->x, $b->y, $b->z, $dist);

		if($aClear and $bClear){
			if($this->rand01() < 0.5){
				$dir->x = $b->x;
				$dir->y = $b->y;
				$dir->z = $b->z;
			}else{
				$dir->x = $a->x;
				$dir->y = $a->y;
				$dir->z = $a->z;
			}
			return false;
		}
		if($bClear){
			$dir->x = $b->x;
			$dir->y = $b->y;
			$dir->z = $b->z;
			return false;
		}
		if($aClear){
			$dir->x = $a->x;
			$dir->y = $a->y;
			$dir->z = $a->z;
			return false;
		}
		return true;
	}

	public function canUse(){
		return (bool) $this->squid->onGround; // Squid+0x12d ground flag
	}

	public function canContinueToUse(){
		return $this->canUse(); // addr 0x004fdf78
	}

	public function start(){
		// addr 0x00527bd4
		$angle = $this->rand01() * 2.0 * M_PI;

		// Squid::chooseRandomDirection (addr 0x0050e7d0):
		// horizontal direction (radius 0.2), y in [-0.1, 0.1)
		$dir = new Vector3(
			cos($angle) * 0.2,
			$this->rand01() * 0.2 - 0.1,
			sin($angle) * 0.2
		);

		$this->checkForSteeringCollision($dir, 5.0); // 0x40a00000

		// a very gentle drift away from the ground (0.0025 scale)
		$tx = $dir->x * 0.0025;
		$ty = $dir->y * 0.0025;
		$tz = $dir->z * 0.0025;

		$this->squid->swimDirection = new Vector3($tx, $ty, $tz);
		$this->squid->swimSpeed = 1.0;

		$this->squid->motionX += $tx;
		$this->squid->motionY += $ty;
		$this->squid->motionZ += $tz;
	}
}
