<?php

/*
 * MoveThroughVillageGoal - PHP port of the MCPE 0.14.3
 * MoveThroughVillageGoal (golem/villager strolling through a village;
 * Java 1.8 EntityAIMoveThroughVillage).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 007
 * (src/world/MoveThroughVillageGoal.cpp):
 *   MoveThroughVillageGoal::canUse()              addr 0x004df970
 *   MoveThroughVillageGoal::canContinueToUse()    addr 0x004d8820
 *   MoveThroughVillageGoal::start()               addr 0x004cf5a0
 *   MoveThroughVillageGoal::stop()                addr 0x004d8934
 *   MoveThroughVillageGoal::_updateVisited()     addr 0x004d5b20
 *   MoveThroughVillageGoal::_hasVisited(...)      addr 0x004d8880
 *   MoveThroughVillageGoal::_getNextDoorInfo(...) addr 0x004d8fb0
 *   ctor(PathfinderMob&, float, bool)             addr 0x004d5ae4  (flags 1)
 *
 * The mob picks the nearest village door it has not visited yet and
 * strolls to it (at night only when the ctor's isNocturnal flag is
 * set).  Doors that were actually reached are remembered in a list of
 * at most 15 entries so the mob circles through the village.  When the
 * direct path is blocked, a random position towards the door is used
 * instead (RandomPos::getPosTowards(mob, 10, 7, doorPos)).
 *
 * Registration (Ghidra):
 *   IronGolem: priority 3: MoveThroughVillageGoal(golem, 0.6, true)
 *   (ZombieVillager registers it with isNocturnal = false)
 *
 * Engine deviations:
 *   - there is no Village door registry: doors (block id 64) are found
 *     with a block scan within 16 blocks and the "indoor" position is
 *     the far side of the door, seen from the mob.
 *   - the door scan is throttled to every 60 ticks (the binary looks
 *     the door up in the village list every tick; a 33x33x5 block scan
 *     every tick is far too expensive in PHP).
 *   - the path is computed and installed directly by
 *     PathNavigation::moveTo in canUse; the binary stores the path in
 *     the goal and installs it in start().
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class MoveThroughVillageGoal extends Goal{

	/** door search radius (village radius) */
	const DOOR_RANGE = 16;
	/** how many doors are remembered (addr 0x004d5b20: list size 15) */
	const MAX_VISITED = 15;

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var bool only stroll through the village at night */
	private $isNocturnal;
	/** @var Vector3|null the door walked to (MoveThroughVillageGoal+0x10) */
	private $doorPos = null;
	/** @var Vector3|null indoor position of that door */
	private $insidePos = null;
	/** @var string door key of $doorPos for the visited list */
	private $doorKey = "";
	/** @var array visited door keys, "x,y,z" strings (MoveThroughVillageGoal+0x18 list) */
	private $visited = [];
	/** @var int door scan throttle (see header deviations) */
	private $searchDelay = 0;

	public function __construct(Creature $mob, $speed, $isNocturnal = false){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->isNocturnal = (bool) $isNocturnal;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE); // ctor addr 0x004d5ae4
	}

	/**
	 * MoveThroughVillageGoal::_updateVisited (addr 0x004d5b20): trim
	 * the visited list to MAX_VISITED entries.
	 */
	private function updateVisited(){
		while(count($this->visited) > self::MAX_VISITED){
			array_shift($this->visited);
		}
	}

	/**
	 * MoveThroughVillageGoal::_hasVisited (addr 0x004d8880).
	 *
	 * @param Vector3 $door
	 *
	 * @return bool
	 */
	private function hasVisited(Vector3 $door){
		return in_array($this->doorKeyOf($door), $this->visited, true);
	}

	/**
	 * @param Vector3 $door
	 *
	 * @return string
	 */
	private function doorKeyOf(Vector3 $door){
		return $door->x . "," . $door->y . "," . $door->z;
	}

	/**
	 * MoveThroughVillageGoal::_getNextDoorInfo (addr 0x004d8fb0): the
	 * nearest door that was not visited yet.
	 *
	 * @return Vector3|null
	 */
	private function getNextDoor(){
		$level = $this->mob->getLevel();
		$x = (int) floor($this->mob->x);
		$y = (int) floor($this->mob->y);
		$z = (int) floor($this->mob->z);

		$best = null;
		$bestDistSq = PHP_INT_MAX;
		for($dx = -self::DOOR_RANGE; $dx <= self::DOOR_RANGE; $dx++){
			for($dz = -self::DOOR_RANGE; $dz <= self::DOOR_RANGE; $dz++){
				for($dy = 1; $dy >= -2; $dy--){
					$door = new Vector3($x + $dx, $y + $dy, $z + $dz);
					if($level->getBlockIdAt($door->x, $door->y, $door->z) !== DoorInteractGoal::DOOR_BLOCK){
						continue;
					}
					if($this->hasVisited($door)){
						continue;
					}
					$dxm = $door->x + 0.5 - $this->mob->x;
					$dzm = $door->z + 0.5 - $this->mob->z;
					$distSq = $dxm * $dxm + $dzm * $dzm;
					if($distSq < $bestDistSq){
						$bestDistSq = $distSq;
						$best = $door;
					}
					break; // one hit per door column is enough
				}
			}
		}
		return $best;
	}

	/**
	 * The far side of the door, seen from the mob (DoorInfo indoor
	 * position).
	 *
	 * @param Vector3 $door
	 *
	 * @return Vector3
	 */
	private function getInsidePos(Vector3 $door){
		$dx = $door->x + 0.5 - $this->mob->x;
		$dz = $door->z + 0.5 - $this->mob->z;
		if(abs($dx) > abs($dz)){
			$stepX = $dx > 0 ? 1 : -1;
			$stepZ = 0;
		}else{
			$stepX = 0;
			$stepZ = $dz > 0 ? 1 : -1;
		}
		return new Vector3($door->x + $stepX, $door->y, $door->z + $stepZ);
	}

	public function canUse(){
		$this->updateVisited();

		// only at night when nocturnal (Dimension::isDay)
		if($this->isNocturnal and ($this->mob->getLevel()->getTime() % 24000) < 12000){
			return false;
		}

		// throttle the (expensive) door scan
		if($this->searchDelay > 0){
			$this->searchDelay--;
			return false;
		}
		$this->searchDelay = 60;

		$door = $this->getNextDoor();
		if($door === null){
			return false;
		}

		$this->doorPos = $door;
		$this->insidePos = $this->getInsidePos($door);
		$this->doorKey = $this->doorKeyOf($door);

		// try to path straight to the door; when blocked, stroll
		// towards a random position near it
		if($this->mob->getNavigation()->moveTo($door->x + 0.5, $door->y, $door->z + 0.5, $this->speed)){
			return true;
		}
		$pos = RandomPos::getPosTowards($this->mob, 10, 7, new Vector3($door->x + 0.5, $door->y, $door->z + 0.5));
		if($pos === null){
			return false;
		}
		return $this->mob->getNavigation()->moveTo($pos->x, $pos->y, $pos->z, $this->speed);
	}

	public function canContinueToUse(){
		// addr 0x004d8820: !noPath() && distSq(door) > (width + 4)^2
		if($this->doorPos === null){
			return false;
		}
		if($this->mob->getNavigation()->isDone()){
			return false;
		}
		$limit = $this->mob->width + 4.0;
		return $this->mob->distanceSquared($this->doorPos) > $limit * $limit;
	}

	public function start(){
		// addr 0x004cf5a0 installs the path computed in canUse; the
		// engine port issues PathNavigation::moveTo directly in
		// canUse (see header deviations)
	}

	public function stop(){
		// addr 0x004d8934: remember the door only when it was reached
		// (path finished, or the mob is within 4 blocks of it)
		$navigation = $this->mob->getNavigation();
		if($this->doorPos === null){
			return;
		}
		if(!$navigation->isDone()){
			if($this->insidePos !== null and $this->mob->distanceSquared($this->insidePos) >= 16.0){
				return;
			}
			if($this->mob->distanceSquared($this->doorPos) >= 16.0){
				return;
			}
		}
		$this->visited[] = $this->doorKey;
		$this->updateVisited();
	}
}
