<?php

/*
 * FleeSunGoal - PHP port of the MCPE 0.14.3 FleeSunGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   FleeSunGoal::canUse()             addr 0x004d4cf4
 *   FleeSunGoal::canContinueToUse()   addr 0x004cf1e0  (!nav.isDone())
 *   FleeSunGoal::start()              addr 0x004cf1f8  nav.moveTo(hidePos)
 *   FleeSunGoal::getHidePos(Vec3*)    addr 0x004d4b74
 *   FleeSunGoal ctor (PathfinderMob&, float speed)  addr 0x004d4f40
 *     setRequiredControlFlags(MOVE = 1)
 *
 * Skeleton ctor registers FleeSunGoal(mob, 1.0) at priority 3.
 *
 * canUse: Dimension::isDay() && mob->isBurning() &&
 * canSeeSky(floor(x), floor(y), floor(z)) && getHidePos() != null.
 *
 * getHidePos (10 attempts, Level random):
 *   x = floor(posX) - 10 + rand % 20, y = floor(posY) - 3 + rand % 6,
 *   z = floor(posZ) - 10 + rand % 20; a candidate is a hide spot when
 *   it cannot see the sky AND _getWalkTargetValue(pos) < 0 (Monster
 *   override: 0.5 - brightness, i.e. a dark enough spot).
 *
 * Deviations: isDay() is computed from the level time exactly like
 * Dimension::isDay (getOldSkyDarken < 4, the Java isDaytime chain);
 * canSeeSky uses the chunk skylight == 15; isBurning is fireTicks > 0.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\level\Level;
use pocketmine\math\Vector3;

class FleeSunGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var Vector3|null */
	private $hidePos = null;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 */
	public function __construct(Creature $mob, $speed){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		if(!$this->isDay()){
			return false;
		}

		if($this->mob->fireTicks <= 0){ // Mob::isBurning
			return false;
		}

		$level = $this->mob->getLevel();
		$x = (int) floor($this->mob->x);
		$y = (int) floor($this->mob->y);
		$z = (int) floor($this->mob->z);

		if(!$this->canSeeSky($level, $x, $y, $z)){
			return false;
		}

		$hidePos = $this->getHidePos();
		if($hidePos === null){
			return false;
		}

		$this->hidePos = $hidePos;
		return true;
	}

	public function canContinueToUse(){
		return !$this->mob->getNavigation()->isDone();
	}

	public function start(){
		if($this->hidePos !== null){
			$this->mob->getNavigation()->moveTo($this->hidePos->x, $this->hidePos->y, $this->hidePos->z, $this->speed);
		}
	}

	public function stop(){
		$this->hidePos = null;
	}

	/**
	 * FleeSunGoal::getHidePos - 10 attempts to find a dark, roofed
	 * position near the mob.
	 *
	 * @return Vector3|null
	 */
	private function getHidePos(){
		$mob = $this->mob;
		$level = $mob->getLevel();
		$rand = $mob->aiRandom;

		$bx = (int) floor($mob->x);
		$by = (int) floor($mob->y);
		$bz = (int) floor($mob->z);

		for($attempt = 10; $attempt > 0; $attempt--){
			if($rand !== null){
				$x = $bx - 10 + $rand->nextBoundedInt(20);
				$y = $by - 3 + $rand->nextBoundedInt(6);
				$z = $bz - 10 + $rand->nextBoundedInt(20);
			}else{
				$x = $bx - 10 + mt_rand(0, 19);
				$y = $by - 3 + mt_rand(0, 5);
				$z = $bz - 10 + mt_rand(0, 19);
			}

			if(!$this->canSeeSky($level, $x, $y, $z)
				and $mob->getWalkTargetValue($x, $y, $z) < 0.0){
				return new Vector3($x, $y, $z);
			}
		}

		return null;
	}

	/**
	 * BlockSource::canSeeSky - a column position is exposed when its
	 * skylight is full.
	 *
	 * @param Level $level
	 * @param int   $x
	 * @param int   $y
	 * @param int   $z
	 *
	 * @return bool
	 */
	private function canSeeSky(Level $level, $x, $y, $z){
		return $level->getBlockSkyLightAt($x, $y, $z) >= 15;
	}

	/**
	 * Dimension::isDay() (addr 0x005eca08): the cached
	 * getOldSkyDarken(1.0f) byte is < 4.  Ported from the Java
	 * isDaytime()/calculateSkylightSubtracted chain the byte comes from.
	 *
	 * @return bool
	 */
	private function isDay(){
		$time = $this->mob->getLevel()->getTime() % 24000;

		// World.getCelestialAngle(1.0F)
		$f = ((float) $time) / 24000.0 - 0.25;
		if($f < 0.0){
			$f += 1.0;
		}
		$f1 = 1.0 - (cos($f * M_PI) + 1.0) / 2.0;
		$angle = $f + ($f1 - $f) / 3.0;

		// World.calculateSkylightSubtracted(1.0F)
		$subtracted = 1.0 - (cos($angle * 2.0 * M_PI) * 2.0 + 0.5);
		$subtracted = max(0.0, min(1.0, $subtracted)) * 11.0;

		return (int) $subtracted < 4;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "flee_sun";
	}
}
