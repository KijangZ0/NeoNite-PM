<?php

/*
 * BlazeFireballAttackGoal - the vanilla blaze fireball cadence.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   Blaze::checkHurtTarget (addr 0x005470f8) is the blaze's attack
 *   step - NOT a plain performRangedAttack. It runs a shot counter
 *   (Blaze+0xd10) against a per-shot interval (Blaze+0x198):
 *
 *     melee:    interval < 1 && horizontal dist < 2 && heights
 *               overlap -> interval = 20, melee attack (the vanilla
 *               blaze sets the target on fire on touch)
 *     counter 1 (first shot of a cycle):
 *               interval = 60, setCharged(true) - the burning aura
 *               comes on and NO fireball flies yet
 *     counters 2, 3, 4: interval = 6, FIRE a SmallFireball each
 *               (three shots 6 ticks apart - the "rapid 3-shot
 *               burst" players remember)
 *     counter 5: counter = 0, interval = 100, setCharged(false) -
 *               the ~5s reload
 *
 *   Blaze::setCharged (addr 0x0055702c region) writes synched key
 *   0x10 (16) bit 0 - the 0.14-0.15 wire takes the byte as-is; on
 *   0.16+ it folds into DATA_FLAG_CHARGED (23, +3 to 26 on 1.1).
 *   The aura drives the smoke/fire particles on the client.
 *
 * Confirmed by the vanilla behaviour pack (bedrock-samples blaze):
 *   "minecraft:behavior.ranged_attack": burst_shots 3,
 *   burst_interval 0.3 (6 ticks), attack_interval 3.0-5.0s.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Blaze;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\Player;

class BlazeFireballAttackGoal extends FireballAttackGoal{

	/** @var int Blaze+0x198 - ticks until the next attack step */
	private $blazeInterval = 0;

	/** @var int Blaze+0xd10 - the shot counter (1..5 within a cycle) */
	private $shotCounter = 0;

	public function __construct(Creature $mob, $moveSpeed, $maxAttackDistance){
		parent::__construct($mob, $moveSpeed, 60, 100, $maxAttackDistance);
	}

	public function stop(){
		parent::stop();
		$this->shotCounter = 0;
		$this->blazeInterval = 0;
		$this->setCharged(false);
	}

	public function tick(){
		$target = $this->target;
		if($target === null or $target->closed or !$target->isAlive()){
			return;
		}

		$mob = $this->mob;
		$dx = $target->x - $mob->x;
		$dz = $target->z - $mob->z;
		$dy = $target->y - $mob->y;
		$distSq = $dx * $dx + $dy * $dy + $dz * $dz;
		$horizontal = sqrt($dx * $dx + $dz * $dz); //vanilla measures the potion/burst distance horizontally

		$canSee = $mob->getSensing()->canSee($target);

		if($distSq <= $this->maxAttackDistanceSq and $canSee){
			$this->seeTicks++;
		}else{
			$this->seeTicks = 0;
		}

		if($distSq <= $this->maxAttackDistanceSq and $this->seeTicks >= 20){
			$mob->getNavigation()->stop();
		}else{
			$mob->getNavigation()->moveTo($target->x, $target->y, $target->z, $this->moveSpeed);
		}

		$mob->getLookControl()->setLookAtEntity($target, 30.0, 30.0);
		$mob->setAiming($distSq <= $this->maxAttackDistanceSq and $canSee);

		/*
		 * The vanilla melee branch: point-blank targets get burned
		 * instead of shot at (Blaze attackEntityAsMob sets the fire).
		 */
		if($this->blazeInterval < 1 and $horizontal < 2.0
				and $mob->y < $target->y + $target->height and $target->y < $mob->y + $mob->height){
			$this->blazeInterval = 20;
			$this->melee($target);
			return;
		}

		if($this->blazeInterval > 0){
			--$this->blazeInterval;
			return;
		}

		/*
		 * The counter cadence: charge 60 (aura on), three shots 6
		 * ticks apart, reset + 100-tick reload (aura off).
		 */
		++$this->shotCounter;
		if($this->shotCounter === 1){
			$this->blazeInterval = 60;
			$this->setCharged(true);
			return; //counter 1 arms only - no shot
		}elseif($this->shotCounter < 5){
			$this->blazeInterval = 6;
		}else{
			$this->shotCounter = 0;
			$this->blazeInterval = 100;
			$this->setCharged(false);
			return;
		}

		if($distSq > $this->maxAttackDistanceSq or !$canSee){
			return;
		}

		$distFactor = sqrt($distSq) / $this->maxAttackDistance;
		$clamped = max(0.1, min(1.0, $distFactor));
		$this->shootTarget($target, $clamped);
	}

	/**
	 * Blaze::attackEntityAsMob: 6 damage plus 5 seconds of fire.
	 *
	 * @param Entity $target
	 */
	private function melee(Entity $target){
		$ev = new EntityDamageByEntityEvent($this->mob, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 6);
		$target->attack($ev->getFinalDamage(), $ev);
		if(!$ev->isCancelled()){
			$target->setOnFire(5);
		}
	}

	/**
	 * Blaze::setCharged - synched key 16 bit 0 (the burning aura).
	 *
	 * @param bool $charged
	 */
	private function setCharged($charged){
		$mob = $this->mob;
		if($mob instanceof Blaze){
			$mob->setCharged($charged);
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "blaze_fireball_attack";
	}
}
