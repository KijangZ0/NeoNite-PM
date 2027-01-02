<?php

/*
 * SlimeAttackGoal - PHP port of the MCPE 0.14.3 SlimeAttackGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SlimeAttackGoal::canUse()             addr 0x00500504
 *   SlimeAttackGoal::canContinueToUse()   addr 0x00501738
 *   SlimeAttackGoal::start()              addr 0x0050138c  (timer = 300)
 *   SlimeAttackGoal::tick()               addr 0x00512b8c
 *   SlimeAttackGoal ctor (Slime&, setRequiredControlFlags(LOOK = 2))
 *                                        addr 0x00512de8
 *
 * Slime ctor registers SlimeAttackGoal(slime) at priority 2.
 *
 * canUse: attack target exists and is alive (players make the slime
 *   persistent).
 * canContinueToUse: target alive && --growTiredTimer > 0 (the 300
 *   tick counter set by start()).
 * tick: lookControl->setLookAt(target, 10, 10) and
 *   SlimeMoveControl::setDirection(mob->yaw, canDealDamage()) - the
 *   look control turns the body first, so the hops (driven by the
 *   always-running SlimeKeepOnJumpingGoal) follow the target.
 *
 * Deviations: MCPE's SlimeAttackGoal only steers - the contact damage
 * lives in Slime::playerTouch, which this fork's Slime entity does
 * not implement, so the goal hurts the target while touching it
 * (MeleeAttackGoal reach, throttled by the engine's hurt resistance).
 * The aggressive hop flag (Slime::canDealDamage() = slime size > 1;
 * sizes do not exist in this fork, big-slime default: true) is shared
 * through the dynamic public property $mob->slimeHopAggressive.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class SlimeAttackGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var int 300 tick give-up timer */
	private $growTiredTimer = 0;
	/** @var int contact damage throttle (engine hurt resistance guard) */
	private $attackCool = 0;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_LOOK);
	}

	public function canUse(){
		$target = $this->mob->getTarget();
		if($target === null or !$target->isAlive()){
			return false;
		}

		if($target instanceof Player){
			$this->mob->setPersistent();
		}

		return true;
	}

	public function canContinueToUse(){
		$target = $this->mob->getTarget();
		if($target === null or !$target->isAlive()){
			return false;
		}

		$this->growTiredTimer--;
		return $this->growTiredTimer > 0;
	}

	public function start(){
		$this->growTiredTimer = 300;
		$this->attackCool = 0;
	}

	public function stop(){
		// the slime hops normally again
		$this->mob->slimeHopAggressive = false;
	}

	public function tick(){
		$mob = $this->mob;
		$target = $mob->getTarget();
		if($target === null or !$target->isAlive()){
			return;
		}

		// face the target (10, 10) - the look control rotates the
		// body, the hop engine then hops towards the facing
		$mob->getLookControl()->setLookAtEntity($target, 10.0, 10.0);

		// SlimeMoveControl::setDirection(mob->yaw, canDealDamage())
		$mob->slimeHopAggressive = true;

		// Slime::playerTouch replacement - hurt while touching
		$this->attackCool = max(0, $this->attackCool - 1);

		$distSq = ($target->x - $mob->x) ** 2
			+ ($target->y - $mob->y) ** 2
			+ ($target->z - $mob->z) ** 2;

		$reach = ($mob->width * 2.0) ** 2 + $target->width;

		if($distSq <= $reach and $this->attackCool === 0){
			$this->attackCool = 10;
			$mob->swing();
			$mob->doHurtTarget($target);
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "SlimeAttack";
	}
}
