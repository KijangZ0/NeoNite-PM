<?php

/*
 * AvoidMobTypeGoal - PHP port of the MCPE 0.14.3 AvoidMobTypeGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   AvoidMobTypeGoal::findNearestEntityToAvoid() addr 0x004c7540
 *   ctor(PathfinderMob&, EntityType, float, float, float) addr 0x004d5028
 *   appendDebugInfo("AvoidMobType[<type>]")       addr 0x004ccac0
 *
 * Mob registrations (decompiled ctors):
 *   Rabbit:   AvoidMobTypeGoal(mob, Player, 8.0, 2.2, 2.2)    at priority 4
 *             AvoidMobTypeGoal(mob, Wolf(0x570e), 10.0, 2.2, 2.2) at 4
 *             AvoidMobTypeGoal(mob, Monster(0xb00), 4.0, 1.5, 1.5) at 4
 *   Villager: AvoidMobTypeGoal(mob, Zombie, 8.0, 0.6, 0.6)   at priority 1
 *             AvoidMobTypeGoal(mob, ZombieVillager, 8.0, 0.6, 0.6) at 1
 *
 * The EntityType of the binary becomes a PHP class name here: the mob
 * flees from the nearest entity of that class (BlockSource::
 * getNearestEntityOfType); EntityType 0x13f (Player) is routed through
 * Level::getNearestPlayer like in the listing.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class AvoidMobTypeGoal extends AvoidMobGoal{

	/** @var string entity class name (or "player") to avoid */
	protected $entityClass;

	/**
	 * @param Creature $mob
	 * @param string   $entityClass entity class to avoid, Player::class for players
	 * @param float    $searchRange
	 * @param float    $farSpeed
	 * @param float    $nearSpeed
	 */
	public function __construct(Creature $mob, $entityClass, $searchRange, $farSpeed, $nearSpeed){
		parent::__construct($mob, $searchRange, $farSpeed, $nearSpeed);
		$this->entityClass = (string) $entityClass;
	}

	/**
	 * AvoidMobTypeGoal::findNearestEntityToAvoid - nearest entity of the
	 * configured type (players via the nearest-player lookup, matching
	 * the EntityType 0x13f special case of the listing).
	 *
	 * @return Creature|Player|null
	 */
	protected function findNearestEntityToAvoid(){
		$rangeSq = $this->searchRange * $this->searchRange;

		if(is_a($this->entityClass, Player::class, true)){
			$best = null;
			$bestDistSq = $rangeSq;
			foreach($this->mob->getLevel()->getPlayers() as $player){
				if(!$player->isOnline() or !$player->isAlive()){
					continue;
				}
				$distSq = $this->mob->distanceSquared($player);
				if($distSq < $bestDistSq){
					$bestDistSq = $distSq;
					$best = $player;
				}
			}
			return $best;
		}

		$best = null;
		$bestDistSq = $rangeSq;

		foreach($this->mob->getLevel()->getEntities() as $entity){
			if($entity === $this->mob or $entity->closed or !$entity->isAlive()){
				continue;
			}
			if(!is_a($entity, $this->entityClass)){
				continue;
			}
			$distSq = $this->mob->distanceSquared($entity);
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}

		return $best;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "AvoidMobType[" . $this->entityClass . "]";
	}
}
