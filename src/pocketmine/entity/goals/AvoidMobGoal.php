<?php

/*
 * AvoidMobGoal - PHP port of the MCPE 0.14.3 AvoidMobGoal (EntityAIAvoidEntity).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   AvoidMobGoal::canUse()                  addr 0x004d8244
 *   AvoidMobGoal::canContinueToUse()        addr 0x0049e150
 *   AvoidMobGoal::tick()                    addr 0x004d68c8
 *   AvoidMobGoal::start()                   addr 0x004a5220
 *   AvoidMobGoal::stop()                    addr 0x004a42ac
 *   AvoidMobGoal::findNearestEntityToAvoid() addr 0x004c74ac
 *   ctor(PathfinderMob&, float, float, float) addr 0x004d4fbc  (flags MOVE)
 *
 * Mob registrations: only the AvoidMobTypeGoal subclass is registered by
 * the mobs (Rabbit and Villager); this base class implements the
 * flee search for "any nearby entity that is not of my own type".
 *
 * The mob flees from the nearest scary entity within searchRange by
 * picking a RandomPos position (16 xz, 7 y) away from it that is farther
 * from the threat than the mob itself currently is, and only when a
 * path ending at that spot exists. While fleeing the navigation speed
 * switches between farSpeed (>= 7 blocks) and nearSpeed (< 7 blocks).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;
use pocketmine\Player;

class AvoidMobGoal extends Goal{

	/** @var Creature */
	protected $mob;
	/** @var float */
	protected $searchRange;
	/** @var float */
	protected $farSpeed;
	/** @var float */
	protected $nearSpeed;
	/** @var Creature|Player|null the entity being fled from */
	protected $avoidEntity = null;
	/** @var Vector3|null the computed flee position */
	protected $fleeTarget = null;

	/**
	 * @param Creature $mob
	 * @param float    $searchRange
	 * @param float    $farSpeed
	 * @param float    $nearSpeed
	 */
	public function __construct(Creature $mob, $searchRange, $farSpeed, $nearSpeed){
		$this->mob = $mob;
		$this->searchRange = (float) $searchRange;
		$this->farSpeed = (float) $farSpeed;
		$this->nearSpeed = (float) $nearSpeed;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE);
	}

	public function canUse(){
		$nearest = $this->findNearestEntityToAvoid();

		if($nearest === null){
			$this->avoidEntity = null;
			return false;
		}

		$this->avoidEntity = $nearest;

		$fleePos = RandomPos::getPosAvoid($this->mob, 16, 7, new Vector3($nearest->x, $nearest->y, $nearest->z));
		if($fleePos === null){
			return false;
		}

		// the flee spot must be farther away from the threat than we are
		$threatToPos = $nearest->distanceSquared($fleePos);
		$threatToMob = $nearest->distanceSquared($this->mob);
		if($threatToPos < $threatToMob){
			return false;
		}

		$nav = $this->mob->getNavigation();
		if(!$nav->moveTo($fleePos->x, $fleePos->y, $fleePos->z, $this->farSpeed)){
			return false;
		}

		// Path::endsInXZ(fleePos) - the path must actually reach the spot
		$path = $nav->getPath();
		if(count($path) === 0){
			return false;
		}
		$last = $path[count($path) - 1];
		$dx = $last->x - $fleePos->x;
		$dz = $last->z - $fleePos->z;
		if($dx * $dx + $dz * $dz > 2.25){
			return false;
		}

		$this->fleeTarget = $fleePos;
		return true;
	}

	public function canContinueToUse(){
		return $this->avoidEntity !== null and !$this->mob->getNavigation()->isDone();
	}

	public function start(){
		// the listing re-applies the path computed by canUse at farSpeed
		if($this->fleeTarget !== null){
			$this->mob->getNavigation()->moveTo($this->fleeTarget->x, $this->fleeTarget->y, $this->fleeTarget->z, $this->farSpeed);
		}
	}

	public function stop(){
		$this->avoidEntity = null;
	}

	public function tick(){
		if($this->avoidEntity === null){
			return;
		}

		$distSq = $this->mob->distanceSquared($this->avoidEntity);

		if($distSq < 49.0){ // within 7 blocks - sprint
			$this->mob->getNavigation()->setSpeed($this->nearSpeed);
		}else{
			$this->mob->getNavigation()->setSpeed($this->farSpeed);
		}
	}

	/**
	 * AvoidMobGoal::findNearestEntityToAvoid - the nearest entity not of
	 * the mob's own type within searchRange (BlockSource::
	 * getNearestEntityNotOfType), then the nearest player within the
	 * same range if it is even closer.
	 *
	 * @return Creature|Player|null
	 */
	protected function findNearestEntityToAvoid(){
		$myClass = get_class($this->mob);
		$rangeSq = $this->searchRange * $this->searchRange;

		$best = null;
		$bestDistSq = $rangeSq;

		foreach($this->mob->getLevel()->getEntities() as $entity){
			if($entity === $this->mob or $entity->closed or !$entity->isAlive()){
				continue;
			}
			if(get_class($entity) === $myClass){
				continue; // never flee from one's own kind (exact entity type)
			}
			$distSq = $this->mob->distanceSquared($entity);
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $entity;
			}
		}

		$player = null;
		$playerDistSq = $rangeSq;
		foreach($this->mob->getLevel()->getPlayers() as $p){
			if(!$p->isOnline() or !$p->isAlive()){
				continue;
			}
			$distSq = $this->mob->distanceSquared($p);
			if($distSq < $playerDistSq){
				$playerDistSq = $distSq;
				$player = $p;
			}
		}

		if($player !== null){
			if($best !== null){
				return $bestDistSq <= $playerDistSq ? $best : $player;
			}
			return $player;
		}

		return $best;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "AvoidMob";
	}
}
