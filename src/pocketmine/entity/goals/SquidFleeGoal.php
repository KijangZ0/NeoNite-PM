<?php

/*
 * SquidFleeGoal - PHP port of the MCPE 0.14.3 SquidFleeGoal (a hurt
 * squid swimming away from its attacker, ink trail included).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 022:
 *   SquidFleeGoal::canUse()             addr 0x0050053c
 *   SquidFleeGoal::canContinueToUse()   addr 0x004fdf58 (calls canUse)
 *   SquidFleeGoal::start()              addr 0x004fdf64
 *   SquidFleeGoal::tick()               addr 0x0052b978
 *   SquidFleeGoal::stop()               addr 0x004fdf6c (empty)
 *
 * While in water and hurt by a mob within 10 blocks
 * (Mob::getLastHurtByMob, vtable +0x290), the squid swims away from the
 * attacker each tick: the away vector is normalized, scaled by 3 (less
 * when the attacker is far) and stored as the swim target * 0.05.
 * Blocked escape routes are steered around with
 * Squid::checkForSteeringCollision (a BlockSource::clip ray of 3 blocks
 * with +/-30 degree detours).  When the squid is above the high water
 * level the upward component is cancelled so it never beaches itself.
 * Every 10 ticks a bubble particle is spawned at the squid.
 *
 * Squid ctor registration (addr 0x0050efb0): priority 1, no control
 * flags.
 *
 * Engine deviations:
 *   - the shared swim target is the entity's public $swimDirection
 *     (target velocity) with $swimSpeed 1.0, like SquidIdleGoal; the
 *     aiStep lerp is re-applied by this goal so the flee works even
 *     without the idle goal registered.
 *   - checkForSteeringCollision is ported as a 0.5 block step ray
 *     test using the engine's Creature::whatBlock; the binary's
 *     "both detours clear" 50% coin and the "only the +30 detour
 *     clear returns blocked" quirk are simplified: any clear detour
 *     is used.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\level\particle\BubbleParticle;
use pocketmine\math\Vector3;

class SquidFleeGoal extends Goal{

	/** @var Creature */
	private $squid;
	/** @var int flee tick counter (SquidFleeGoal+0xc) */
	private $fleeTicks = 0;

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

		$topSolidY = 0;
		$from = min(127, (int) floor($squid->y) + 1);
		for($y = $from; $y >= 0; $y--){
			if($squid->whatBlock($level, new Vector3($x, $y, $z)) === "block"){
				$topSolidY = $y;
				break;
			}
		}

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

		// +/- 30 degree rotations around the Y axis
		$rad = 30.0 * M_PI / 180.0;
		$cos = cos($rad);
		$sin = sin($rad);
		$a = new Vector3($nx * $cos + $nz * $sin, $ny, -$nx * $sin + $nz * $cos);
		$b = new Vector3($nx * $cos - $nz * $sin, $ny, $nx * $sin + $nz * $cos);

		$aClear = $this->isRayClear($a->x, $a->y, $a->z, $dist);
		$bClear = $this->isRayClear($b->x, $b->y, $b->z, $dist);

		if($aClear and $bClear){
			// 50% coin between the two clear detours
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
		return true; // boxed in - keep the previous swim target
	}

	/**
	 * Squid::aiStep velocity lerp (addr 0x005310d0).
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
		// addr 0x0050053c: in water, hurt by a mob within 10 blocks
		if(!$this->squid->isInsideOfWater()){
			return false;
		}
		$attacker = $this->squid->getLastHurtByMob();
		if($attacker === null){
			return false;
		}
		return $this->squid->distanceSquared($attacker) < 100.0;
	}

	public function canContinueToUse(){
		return $this->canUse(); // addr 0x004fdf58
	}

	public function start(){
		$this->fleeTicks = 0; // addr 0x004fdf64
	}

	public function tick(){
		$squid = $this->squid;
		$this->fleeTicks++;

		$attacker = $squid->getLastHurtByMob();
		if($attacker === null){
			return;
		}

		// direction away from the attacker
		$dir = new Vector3(
			$squid->x - $attacker->x,
			$squid->y - $attacker->y,
			$squid->z - $attacker->z
		);

		$this->getWaterHeights($topSolidY, $low, $high);

		$blocked = $this->checkForSteeringCollision($dir, 3.0); // 0x40400000
		if(!$blocked){
			$len = sqrt($dir->x * $dir->x + $dir->y * $dir->y + $dir->z * $dir->z);
			if($len > 0.0){
				$dir->x /= $len;
				$dir->y /= $len;
				$dir->z /= $len;

				$factor = 3.0;
				if($len > 5.0){
					$factor = (5.0 - $len) * 0.2 + 3.0;
				}
				if($factor > 0.0){
					$dir->x *= $factor;
					$dir->y *= $factor;
					$dir->z *= $factor;
				}
			}

			// never swim up out of the water while fleeing
			if($high < $squid->y and $dir->y > 0.0){
				$dir->y = 0.0;
			}

			$squid->swimDirection = new Vector3($dir->x * 0.05, $dir->y * 0.05, $dir->z * 0.05);
			$squid->swimSpeed = 1.0;

			$this->swimStep();
		}

		// bubble trail every 10 ticks (fleeTicks % 10 == 5)
		if($this->fleeTicks % 10 === 5){
			$squid->getLevel()->addParticle(new BubbleParticle(new Vector3($squid->x, $squid->y, $squid->z)));
		}
	}
}
