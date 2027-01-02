<?php

/*
 * MoveTowardsRestrictionGoal - PHP port of the MCPE 0.14.3 MoveTowardsRestrictionGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   MoveTowardsRestrictionGoal::canUse()             addr 0x004d8058
 *   MoveTowardsRestrictionGoal::canContinueToUse()   addr 0x004cf778
 *   MoveTowardsRestrictionGoal::start()              addr 0x004cf790
 *   MoveTowardsRestrictionGoal ctor                  addr 0x004d5c08
 *     (PathfinderMob&, float speed, setRequiredControlFlags(MOVE=1))
 *
 * Zombie ctor (addr 0x00541650) registers MoveTowardsRestrictionGoal
 * (mob, 1.0) at priority 4; IronGolem registers it at priority 4 as
 * well.  The goal walks the mob back inside its home circle
 * (PathfinderMob restrictTo center/radius).
 *
 * canUse: NOT isWithinRestriction(currentPos) &&, for Villagers
 * (EntityType 0x70f), NOT in love, then RandomPos::getPosTowards
 * (mob, 16, 7, restrictCenter) must find a position.
 * canContinueToUse: !navigation->isDone().
 *
 * Deviation: the villager-in-love exemption is kept behind a
 * class_exists() guard because this fork ships no Villager entity.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class MoveTowardsRestrictionGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var Vector3|null */
	private $movePos = null;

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
		if($this->mob->isWithinRestriction(new Vector3($this->mob->x, $this->mob->y, $this->mob->z))){
			return false;
		}

		// MCPE: villager mobs that are in love skip walking home
		if(class_exists("\\pocketmine\\entity\\Villager")
			and $this->mob instanceof \pocketmine\entity\Villager
			and $this->mob->isInLove()){
			return false;
		}

		$center = $this->mob->getRestrictCenter();
		$pos = RandomPos::getPosTowards($this->mob, 16, 7, new Vector3($center->x, $center->y, $center->z));
		if($pos === null){
			return false;
		}

		$this->movePos = $pos;
		return true;
	}

	public function canContinueToUse(){
		return !$this->mob->getNavigation()->isDone();
	}

	public function start(){
		if($this->movePos !== null){
			$this->mob->getNavigation()->moveTo($this->movePos->x, $this->movePos->y, $this->movePos->z, $this->speed);
		}
	}

	public function stop(){
		$this->movePos = null;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "MoveTowardsRestriction";
	}
}
