<?php

/*
 * PigZombieHurtByOtherGoal - PHP port of the MCPE 0.14.3 PigZombieHurtByOtherGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   PigZombieHurtByOtherGoal::_canAttack(PathfinderMob*, Mob*, ...) addr 0x00501224
 *   PigZombieHurtByOtherGoal::alertOther(PathfinderMob*, Mob*)    addr 0x00512480
 *   PigZombieHurtByOtherGoal ctor (PigZombie&) -> HurtByTargetGoal
 *     (mob, alertOthers = true)                   addr 0x00512194
 *
 * PigZombie::postInit (addr 0x0052e430) registers
 * PigZombieHurtByOtherGoal(pigZombie) at priority 1 and
 * PigZombieAngerTargetGoal(pigZombie) at priority 2 in the target
 * selector.
 *
 * _canAttack override: pig zombies only retaliate against PLAYERS
 * (EntityType 0x13f); everything else is the TargetGoal check.
 * alertOther(other, attacker): only for player attackers -
 * HurtByTargetGoal::alertOther (alert the nearby same-class mobs),
 * then, when the alerted mob is a pig zombie: angerTargetId =
 * attacker, angerLevel = genrand % 400 + 400 (PigZombie::_alert,
 * addr 0x005121e4 / Java 1.8 becomeAngryAt) and the anger sound
 * delay genrand % 40.
 *
 * Deviations: extends TargetGoal directly instead of
 * HurtByTargetGoal - the framework class redeclares the inherited
 * protected $mob as private (a fatal PHP error), so the (fully
 * readable) base behaviour is inlined.  The anger state (PigZombie
 * +0x34b/+0x34c) is stored in the dynamic public properties
 * $mob->angerLevel / $mob->angerTargetId on the alerted mobs, where
 * PigZombieAngerTargetGoal reads it; angering the mob itself normally
 * happens in PigZombie::hurt (entity side), which this fork does not
 * implement - the goal does it in start().  No anger sounds (the
 * engine has no generic named-sound API).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;
use pocketmine\Player;

class PigZombieHurtByOtherGoal extends TargetGoal{

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, false, false, 16.0);
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		$target = $this->mob->getLastHurtByMob();
		if($target === null){
			return false;
		}

		if(!$this->checkCanAttack($this->mob, $target, false)){
			return false;
		}

		if(!$this->mob->isWithinRestriction(new Vector3($this->mob->x, $this->mob->y, $this->mob->z))){
			return true;
		}

		return $this->canAttack($target, false);
	}

	public function start(){
		parent::start();

		$attacker = $this->mob->getLastHurtByMob();
		if($attacker !== null){
			// hurt by a player: become angry and hunt them down
			$this->becomeAngryAt($this->mob, $attacker);
			$this->mob->setTarget($attacker);
		}

		$this->alertOthers();
	}

	/**
	 * PigZombieHurtByOtherGoal::_canAttack - only players.
	 *
	 * @param Creature      $attacker
	 * @param Creature|null $target
	 * @param bool          $useSight
	 *
	 * @return bool
	 */
	protected function checkCanAttack(Creature $attacker, $target, $useSight){
		if($target !== null and !$target instanceof Player){
			return false;
		}
		return parent::checkCanAttack($attacker, $target, $useSight);
	}

	/**
	 * PigZombieHurtByOtherGoal::alertOther / PigZombie::_alert - alert
	 * every nearby pig zombie (same class, 12 block grown AABB) about
	 * the player attacker.
	 */
	private function alertOthers(){
		$attacker = $this->mob->getLastHurtByMob();
		if($attacker === null or !$attacker instanceof Player){
			// only players anger pig zombies
			return;
		}

		$class = get_class($this->mob);
		foreach($this->mob->getLevel()->getEntities() as $entity){
			if(!$entity instanceof $class or $entity === $this->mob or !$entity->isAlive()){
				continue;
			}
			if($entity->getTarget() !== null){
				continue;
			}

			$dx = $entity->x - $this->mob->x;
			$dy = $entity->y - $this->mob->y;
			$dz = $entity->z - $this->mob->z;
			if($dx * $dx + $dy * $dy + $dz * $dz > 144.0){ // 12 blocks
				continue;
			}

			if(!$this->checkCanAttack($entity, $attacker, false)){
				continue;
			}

			$entity->setTarget($attacker);
			$this->becomeAngryAt($entity, $attacker);
		}
	}

	/**
	 * PigZombie::_alert / Java 1.8 EntityPigZombie.becomeAngryAt:
	 * angerLevel = 400 + rand(400) ticks, random sound delay = rand(40).
	 * The level is stored in the dynamic public property $mob->angerLevel
	 * where PigZombieAngerTargetGoal reads and ticks it.
	 *
	 * @param Creature $mob
	 * @param Player   $attacker
	 */
	private function becomeAngryAt(Creature $mob, Player $attacker){
		$rand = $mob->aiRandom;
		if($rand !== null){
			$mob->angerLevel = 400 + $rand->nextBoundedInt(400);
			$rand->nextBoundedInt(40); // randomSoundDelay (no sounds in this port)
		}else{
			$mob->angerLevel = 400 + mt_rand(0, 399);
			mt_rand(0, 39);
		}
		$mob->angerTargetId = $attacker->getId();
	}

	public function appendDebugInfo(&$builder){
		$builder .= "HurtByTarget";
	}
}
