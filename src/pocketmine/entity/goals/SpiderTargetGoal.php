<?php

/*
 * SpiderTargetGoal - PHP port of the MCPE 0.14.3 SpiderTargetGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SpiderTargetGoal::canUse()   addr 0x0050125c
 *   SpiderTargetGoal ctor        addr 0x00512eec
 *     -> NearestAttackableTargetGoal(mob, Player, followDistance,
 *        randomInterval, mustSee, useReachCheck)
 *
 * Spider ctor registers SpiderTargetGoal(spider) at priority 2 in
 * the target selector (next to HurtByTargetGoal at 1).
 *
 * canUse: getBrightness(1.0) >= 0.5 -> false; otherwise the listing
 *   inlines NearestAttackableTargetGoal::canUse: random interval
 *   gate, Level::getNearestAttackablePlayer(mob, followDistance),
 *   TargetGoal::_canAttack(target, useSight = 0), setPersistent for
 *   players, remember the target (start() sets it as attack target).
 *
 * Deviation: extends TargetGoal directly instead of
 * NearestAttackableTargetGoal - the framework class redeclares the
 * inherited protected $mob field as private, which is a fatal
 * class-declaration error in PHP - so the (fully readable, inlined)
 * base logic is implemented here.  getBrightness(1.0F) is ported as
 * getFullLight(pos)/15.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;
use pocketmine\Player;

class SpiderTargetGoal extends TargetGoal{

	/** @var int */
	private $randomInterval;
	/** @var Player|null */
	private $target = null;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, false, false, 16.0);
		$this->randomInterval = 0;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		// spiders only hunt in the dark
		$light = $this->mob->getLevel()->getFullLight(new Vector3($this->mob->x, $this->mob->y, $this->mob->z)) / 15.0;
		if($light >= 0.5){
			return false;
		}

		if($this->randomInterval > 0){
			$rand = $this->mob->aiRandom;
			$roll = $rand !== null ? $rand->nextBoundedInt($this->randomInterval) : mt_rand(0, $this->randomInterval - 1);
			if($roll !== 0){
				return false;
			}
		}

		$target = $this->findNearestPlayer();
		if(!$this->canAttack($target, false)){
			return false;
		}

		$this->mob->setPersistent();
		$this->target = $target;
		return true;
	}

	public function start(){
		parent::start();
		$this->mob->setTarget($this->target);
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
