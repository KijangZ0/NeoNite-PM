<?php

/*
 * RecieveLoveGoal - PHP port of the MCPE 0.14.3 RecieveLoveGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RecieveLoveGoal::canUse()             addr 0x004a0c1c
 *   RecieveLoveGoal::canContinueToUse()   addr 0x004a0c24
 *   RecieveLoveGoal::tick()               addr 0x004d41e8
 *   ctor(Villager&)                       addr 0x004d5988  (flags MOVE|LOOK|JUMP)
 *
 * The passive half of the villager breeding pair (MakeLoveGoal is the
 * active half): the villager with a love partner id set looks at its
 * partner, walks towards it at 0.25 speed when more than 3 blocks
 * apart, and emits a heart particle every 35 ticks. Both canUse() and
 * canContinueToUse() test the love-partner id (the listing compares the
 * two unique-id halves against 0xffffffff).
 *
 * Deviations: PocketMine's Villager has no lovePartnerId()/MakeLoveGoal
 * wiring yet, so the partner is resolved through getLovePartner() when
 * the mob provides it; otherwise the goal falls back to the nearest
 * other villager in love within 32 blocks (which is exactly the villager
 * the MakeLoveGoal side would pair with).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Villager;
use pocketmine\level\particle\HeartParticle;
use pocketmine\math\Vector3;

class RecieveLoveGoal extends Goal{

	/** @var Villager */
	private $villager;

	/**
	 * @param Creature $villager
	 */
	public function __construct(Creature $villager){
		$this->villager = $villager;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK | Goal::FLAG_JUMP);
	}

	public function canUse(){
		return $this->getPartner() !== null;
	}

	public function canContinueToUse(){
		return $this->getPartner() !== null;
	}

	public function tick(){
		$partner = $this->getPartner();

		if($partner === null or !$partner instanceof Villager){
			return;
		}

		$this->villager->getLookControl()->setLookAtEntity($partner, 10.0, 30.0);

		$distSq = $this->villager->distanceSquared($partner);
		if($distSq > 9.0){ // farther than 3 blocks - walk to the partner
			$this->villager->getNavigation()->moveTo($partner->x, $partner->y, $partner->z, 0.25);
		}

		if(mt_rand(0, 34) === 0){ // every ~35 ticks
			$this->villager->getLevel()->addParticle(new HeartParticle(new Vector3(
				$this->villager->x,
				$this->villager->y + $this->villager->height + 0.5,
				$this->villager->z
			)));
		}
	}

	/**
	 * Resolve the love partner (Villager::lovePartnerId + Level::getEntity).
	 *
	 * @return Villager|null
	 */
	protected function getPartner(){
		if(method_exists($this->villager, "getLovePartner")){
			$partner = $this->villager->getLovePartner();
			if($partner instanceof Villager and !$partner->closed and $partner->isAlive()){
				return $partner;
			}
			return null;
		}

		if(!$this->villager->isInLove()){
			return null;
		}

		$best = null;
		$bestDistSq = 1024.0; // 32 blocks squared

		foreach($this->villager->getLevel()->getEntities() as $entity){
			if(!$entity instanceof Villager or $entity === $this->villager){
				continue;
			}
			if($entity->closed or !$entity->isAlive() or !$entity->isInLove()){
				continue;
			}
			$distSq = $this->villager->distanceSquared($entity);
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}

		return $best;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "recieve_love";
	}
}
