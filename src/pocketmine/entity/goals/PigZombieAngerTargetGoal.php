<?php

/*
 * PigZombieAngerTargetGoal - PHP port of the MCPE 0.14.3 PigZombieAngerTargetGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   PigZombieAngerTargetGoal::canUse()   addr 0x005124d4
 *   PigZombieAngerTargetGoal ctor         addr 0x005121b0
 *     -> NearestAttackableTargetGoal(mob, Player (0x13f), 16.0
 *        (0x41800000), randomInterval = 0, mustSee = true,
 *        useReachCheck = false)
 *
 * PigZombie::postInit registers PigZombieAngerTargetGoal(pigZombie)
 * at priority 2 in the target selector (after
 * PigZombieHurtByOtherGoal at 1).
 *
 * canUse: PigZombie::isAngry() (angerLevel > 0, PigZombie +0x34b)
 *   must hold; then the listing inlines
 *   NearestAttackableTargetGoal::canUse: random interval gate,
 *   nearest attackable player within followDistance,
 *   TargetGoal::_canAttack(target, 0), setPersistent for players.
 *
 * Deviations: extends TargetGoal directly instead of
 * NearestAttackableTargetGoal - the framework class redeclares the
 * inherited protected $mob as private (a fatal PHP error), so the
 * (fully readable, inlined) base logic is implemented here.  The
 * anger level normally ticks down in PigZombie::aiStep (entity
 * side); this fork has no such code, so the goal decrements it once
 * per AI step (in canUse while idle, in canContinueToUse while
 * running), and calm pigs drop their target when it reaches 0 (Java
 * 1.8 EntityPigZombie.onLivingUpdate).  The anger state lives in the
 * dynamic public property $mob->angerLevel, written by
 * PigZombieHurtByOtherGoal.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class PigZombieAngerTargetGoal extends TargetGoal{

	/** @var Player|null */
	private $target = null;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, true, false, 16.0);
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		if(!$this->tickAnger()){
			return false;
		}

		$target = $this->findNearestPlayer();
		if(!$this->canAttack($target, false)){
			return false;
		}

		$this->mob->setPersistent();
		$this->target = $target;
		return true;
	}

	public function canContinueToUse(){
		if(!$this->tickAnger()){
			return false;
		}

		return parent::canContinueToUse();
	}

	public function start(){
		parent::start();
		$this->mob->setTarget($this->target);
	}

	/**
	 * PigZombie::isAngry() + the aiStep anger countdown: decrement the
	 * anger level once per AI step and report whether the pig zombie
	 * is still angry.  Calming down drops the target.
	 *
	 * @return bool
	 */
	private function tickAnger(){
		$mob = $this->mob;

		if(isset($mob->angerLevel) and $mob->angerLevel > 0){
			$mob->angerLevel = $mob->angerLevel - 1;
			if($mob->angerLevel === 0){
				// anger ran out: forget the target
				$mob->setTarget(null);
				return false;
			}
			return true;
		}

		return false;
	}

	/**
	 * Level::getNearestAttackablePlayer - nearest online, living,
	 * non-creative/spectator player within the follow distance.
	 *
	 * @return Player|null
	 */
	private function findNearestPlayer(){
		$mob = $this->mob;
		$range = $this->getFollowDistance();
		$best = null;
		$bestDistSq = $range * $range;

		foreach($mob->getLevel()->getPlayers() as $player){
			if(!$player->isOnline() or !$player->isAlive() or $player->isCreative() or $player->isSpectator()){
				continue;
			}
			$distSq = ($player->x - $mob->x) ** 2 + ($player->y - $mob->y) ** 2 + ($player->z - $mob->z) ** 2;
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $player;
			}
		}

		return $best;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "NearestAttackableTarget";
	}
}
