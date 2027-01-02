<?php

/*
 * SpiderAttackGoal - PHP port of the MCPE 0.14.3 SpiderAttackGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SpiderAttackGoal::canContinueToUse()       addr 0x0057d1d0
 *   SpiderAttackGoal::_getAttackReachSqr()     addr 0x0052be98
 *   SpiderAttackGoal ctor (PathfinderMob&)     addr 0x00512ec0
 *     -> MeleeAttackGoal(mob, 1.0, longMemory = true, Player)
 *
 * Spider ctor registers SpiderAttackGoal(spider) at priority 3, next
 * to LeapAtTargetGoal(spider, 0.4, false) at priority 4 (the leap
 * goal provides the pounce - SpiderAttackGoal itself adds no tick).
 *
 * canContinueToUse: getBrightness(1.0) >= 0.5 (daylight) and the
 *   mob's genrand % 100 == 0 -> drop the target and stop chasing;
 *   otherwise MeleeAttackGoal::canContinueToUse.
 * _getAttackReachSqr: 4.0 + target->width (Java 1.8 EntityAISpider).
 *
 * Deviation: getBrightness(1.0F) is ported as getFullLight(pos)/15
 * (the convention used by Monster::_getWalkTargetValue).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;
use pocketmine\Player;

class SpiderAttackGoal extends MeleeAttackGoal{

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, 1.0, true, Player::class);
	}

	public function canContinueToUse(){
		$light = $this->mob->getLevel()->getFullLight(new Vector3($this->mob->x, $this->mob->y, $this->mob->z)) / 15.0;

		if($light >= 0.5){
			$rand = $this->mob->aiRandom;
			$roll = $rand !== null ? $rand->nextBoundedInt(100) : mt_rand(0, 99);
			if($roll === 0){
				// daylight and 1-in-100: forget the target
				$this->mob->setTarget(null);
				return false;
			}
		}

		return parent::canContinueToUse();
	}

	/**
	 * SpiderAttackGoal::_getAttackReachSqr() addr 0x0052be98:
	 * target->width + 4.0.
	 *
	 * @param Creature|Player $target
	 *
	 * @return float
	 */
	protected function getAttackReachSqr($target){
		return 4.0 + $target->width;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "melee_attack";
	}
}
