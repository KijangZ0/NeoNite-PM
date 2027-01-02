<?php

/*
 * RestrictOpenDoorGoal - PHP port of the MCPE 0.14.3
 * RestrictOpenDoorGoal (villagers staying inside at night; Java 1.8
 * EntityAIRestrictOpenDoor).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 021:
 *   RestrictOpenDoorGoal::canUse()             addr 0x004df6f4
 *   RestrictOpenDoorGoal::canContinueToUse()   addr 0x004d8a48
 *   RestrictOpenDoorGoal::start()              addr 0x004d684c
 *   RestrictOpenDoorGoal::tick()               addr 0x004d87e8
 *   RestrictOpenDoorGoal::stop()               addr 0x004d686c
 *   RestrictOpenDoorGoal ctor(PathfinderMob&)  addr 0x004d5f88  (no flags)
 *
 * At night, when a villager stands right next to the inside of a
 * village door (distanceToInsideSqr < 2.25), it stops opening doors
 * itself (PathNavigation::setCanOpenDoors(false) /
 * setCanPassDoors(false)) while the door's opening restriction counter
 * grows every tick (DoorInfo::incrementDoorOpeningRestrictionCounter),
 * keeping the door closed behind it.  In the morning everything is
 * restored.
 *
 * Registration (src/world/Villager.cpp, Villager::init):
 *   priority 3: RestrictOpenDoorGoal(villager)
 *
 * Engine deviations:
 *   - there is no Village/DoorInfo registry: the door is found with a
 *     block scan within 8 blocks; the "inside" is the far side of the
 *     door, seen from the villager, and the DoorInfo counter lives in
 *     this goal.
 *   - the villager is additionally restricted to the door's inside
 *     (PathfinderMob::restrictTo(inside, 3)) for the night and the
 *     restriction is cleared in stop() - the binary has no such
 *     restriction of its own (see task notes).
 *   - the door scan is throttled to every 20 ticks (the binary looks
 *     the door up in the village list every tick).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class RestrictOpenDoorGoal extends Goal{

	/** door search radius */
	const DOOR_RANGE = 8;

	/** @var Creature */
	private $mob;
	/** @var Vector3|null the door (RestrictOpenDoorGoal+0x8 DoorInfo) */
	private $doorInfo = null;
	/** @var Vector3|null indoor side of the door */
	private $insidePos = null;
	/** @var int DoorInfo door opening restriction counter */
	private $doorOpeningRestrictionCounter = 0;
	/** @var int door scan throttle (see header deviations) */
	private $searchDelay = 0;

	public function __construct(Creature $mob){
		$this->mob = $mob;
		// ctor addr 0x004d5f88 - no required control flags (mutex 0)
	}

	/**
	 * @return bool
	 */
	private function isDay(){
		return ($this->mob->getLevel()->getTime() % 24000) < 12000;
	}

	/**
	 * Village::getClosestDoorInfo approximation: the nearest door
	 * block within DOOR_RANGE.
	 *
	 * @return Vector3|null
	 */
	private function findDoor(){
		$level = $this->mob->getLevel();
		$x = (int) floor($this->mob->x);
		$y = (int) floor($this->mob->y);
		$z = (int) floor($this->mob->z);

		$best = null;
		$bestDistSq = PHP_INT_MAX;
		for($dx = -self::DOOR_RANGE; $dx <= self::DOOR_RANGE; $dx++){
			for($dz = -self::DOOR_RANGE; $dz <= self::DOOR_RANGE; $dz++){
				for($dy = 1; $dy >= -2; $dy--){
					$bx = $x + $dx;
					$by = $y + $dy;
					$bz = $z + $dz;
					if($level->getBlockIdAt($bx, $by, $bz) !== DoorInteractGoal::DOOR_BLOCK){
						continue;
					}
					$dxm = $bx + 0.5 - $this->mob->x;
					$dzm = $bz + 0.5 - $this->mob->z;
					$distSq = $dxm * $dxm + $dzm * $dzm;
					if($distSq < $bestDistSq){
						$bestDistSq = $distSq;
						$best = new Vector3($bx, $by, $bz);
					}
					break; // one hit per door column is enough
				}
			}
		}
		return $best;
	}

	/**
	 * The far side of the door, seen from the villager (DoorInfo
	 * indoor position).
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
		if($this->isDay()){
			return false; // Dimension::isDay
		}

		// throttle the door scan (see header deviations)
		if($this->searchDelay > 0){
			$this->searchDelay--;
			return false;
		}
		$this->searchDelay = 20;

		$door = $this->findDoor();
		if($door === null){
			return false;
		}

		// DoorInfo::distanceToInsideSqr(pos) < 2.25
		$inside = $this->getInsidePos($door);
		$dx = $inside->x + 0.5 - $this->mob->x;
		$dy = $inside->y + 0.5 - $this->mob->y;
		$dz = $inside->z + 0.5 - $this->mob->z;
		if($dx * $dx + $dy * $dy + $dz * $dz >= 2.25){
			return false;
		}

		$this->doorInfo = $door;
		$this->insidePos = $inside;
		return true;
	}

	public function canContinueToUse(){
		// addr 0x004d8a48: still night and the door was not removed
		if($this->isDay() or $this->doorInfo === null){
			return false;
		}
		$d = $this->doorInfo;
		return $this->mob->getLevel()->getBlockIdAt((int) $d->x, (int) $d->y, (int) $d->z) === DoorInteractGoal::DOOR_BLOCK;
	}

	public function start(){
		// addr 0x004d684c: stop the villager from (re)opening doors
		$navigation = $this->mob->getNavigation();
		$navigation->setCanOpenDoors(false);
		$navigation->setCanPassDoors(false);

		if($this->insidePos !== null){
			// hold the villager by its home door (see header deviations)
			$this->mob->restrictTo($this->insidePos, 3.0);
		}
	}

	public function tick(){
		// addr 0x004d87e8: doorInfo->incrementDoorOpeningRestrictionCounter()
		$this->doorOpeningRestrictionCounter++;
	}

	public function stop(){
		// addr 0x004d686c: restore the navigation door flags
		$navigation = $this->mob->getNavigation();
		$navigation->setCanOpenDoors(true);
		$navigation->setCanPassDoors(true);
		$this->mob->clearRestriction();
		$this->doorInfo = null;
		$this->insidePos = null;
	}
}
