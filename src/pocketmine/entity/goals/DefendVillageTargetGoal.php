<?php

/*
 * DefendVillageTargetGoal - PHP port of the MCPE 0.14.3
 * DefendVillageTargetGoal (EntityAIDefendVillage).
 *
 * Reconstructed from libminecraftpe.so (Ghidra): no function bodies were
 * extracted for this class (only the header stub survives - ctor
 * DefendVillageTargetGoal(IronGolem*), virtual canUse() and start()).
 * Its registration is in the decompiled IronGolem ctor (addr 0x004ed694):
 * the target selector gets DefendVillageTargetGoal(golem) at priority 1,
 * before HurtByTargetGoal at 2 and NearestAttackableTargetGoal at 3.
 * The class extends TargetGoal with no extra fields (allocation size
 * 0x28 equals the TargetGoal base), so the aggressor is looked up fresh
 * on every canUse() call and start() applies it as the attack target.
 *
 * Ported from the Java 1.8 EntityAIDefendVillage semantics: the golem
 * targets the nearest village aggressor - whoever most recently hurt a
 * villager nearby - when that target passes the TargetGoal attack
 * checks. MCPE 0.14 has no Village data structure, so the "village"
 * is approximated by the villagers within the follow distance of the
 * golem; the 1-in-20 second chance of the Java version (retargeting
 * the nearest player-hurt villager) is not applicable here.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Villager;

class DefendVillageTargetGoal extends TargetGoal{

	/** @var Creature|Player|null the village aggressor */
	private $aggressor = null;

	/**
	 * @param Creature $mob the iron golem
	 */
	public function __construct(Creature $mob){
		// Java EntityAIDefendVillage: super(golem, checkSight=false, onlyNearby=true)
		parent::__construct($mob, false, true, 32.0);
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		$aggressor = $this->findVillageAggressor();

		if($aggressor === null){
			return false;
		}

		if(!$this->canAttack($aggressor, false)){
			return false;
		}

		$this->aggressor = $aggressor;
		return true;
	}

	public function start(){
		parent::start();

		if($this->aggressor !== null){
			$this->mob->setTarget($this->aggressor);
		}
	}

	/**
	 * Village::findNearestVillageAggressor equivalent - scan the
	 * villagers near the golem for the closest one whose last attacker is
	 * still around, then defend them.
	 *
	 * @return Creature|Player|null
	 */
	protected function findVillageAggressor(){
		$rangeSq = $this->getFollowDistance() * $this->getFollowDistance();

		$best = null;
		$bestDistSq = $rangeSq;

		foreach($this->mob->getLevel()->getEntities() as $entity){
			if(!$entity instanceof Villager or $entity->closed or !$entity->isAlive()){
				continue;
			}

			$distSq = $this->mob->distanceSquared($entity);
			if($distSq > $rangeSq){
				continue;
			}

			$attacker = $entity->getLastHurtByMob();
			if($attacker === null or $attacker === $this->mob){
				continue;
			}

			// rank by the aggressor's distance to the golem
			$aggressorDistSq = $this->mob->distanceSquared($attacker);
			if($aggressorDistSq <= $bestDistSq){
				$bestDistSq = $aggressorDistSq;
				$best = $attacker;
			}
		}

		return $best;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "defend_village";
	}
}
