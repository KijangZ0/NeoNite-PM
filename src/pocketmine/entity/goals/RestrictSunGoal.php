<?php

/*
 * RestrictSunGoal - PHP port of the MCPE 0.14.3 RestrictSunGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RestrictSunGoal::canUse()   addr 0x004c76d0
 *   RestrictSunGoal::start()    addr 0x004d689c
 *   RestrictSunGoal::stop()     addr 0x004d68b0
 *   RestrictSunGoal ctor        addr 0x004d5fa8 (no control flags)
 *
 * Skeleton ctor registers RestrictSunGoal(mob) at priority 2.
 *
 * canUse: Dimension::isDay() (the listing inlines it as
 * getDimension()->mOldSkyDarken < 4).  start(): navigation->avoidSun
 * (+0x10) = true; stop(): = false.  A passive goal - while it runs the
 * pathfinder prefers shaded paths (PathNavigation::setAvoidSun).
 *
 * Deviation: isDay() is computed from the level time like
 * Dimension::isDay (getOldSkyDarken < 4, the Java isDaytime chain) -
 * see FleeSunGoal for the formula.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class RestrictSunGoal extends Goal{

	/** @var Creature */
	private $mob;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
	}

	public function canUse(){
		return $this->isDay();
	}

	public function start(){
		$this->mob->getNavigation()->setAvoidSun(true);
	}

	public function stop(){
		$this->mob->getNavigation()->setAvoidSun(false);
	}

	/**
	 * Dimension::isDay() (addr 0x005eca08): the per-tick cached
	 * getOldSkyDarken(1.0f) byte is < 4.  Ported from the Java
	 * isDaytime()/calculateSkylightSubtracted chain.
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
		$builder .= "restrict_sun";
	}
}
