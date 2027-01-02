<?php

/*
 * MoveIndoorsGoal - PHP port of the MCPE 0.14.3 MoveIndoorsGoal
 * (villager walking home at night; Java 1.8 EntityAIMoveIndoors).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 020:
 *   MoveIndoorsGoal::canUse()             addr 0x004df508
 *   MoveIndoorsGoal::canContinueToUse()   addr 0x004cf588
 *   MoveIndoorsGoal::start()              addr 0x004d8644
 *   MoveIndoorsGoal::stop()               addr 0x004d8628
 *   MoveIndoorsGoal ctor(Villager&, float)  addr 0x004d5aac  (flags 1)
 *
 * At night (or while raining) a villager that is not in love checks
 * every 50th tick whether it is already inside; if not, it picks the
 * best village door (Village::getBestDoorInfo) and either walks
 * straight to the door's indoor position (within 16 blocks) or strolls
 * towards it (RandomPos::getPosTowards(mob, 14, 3, indoorPos)).  When
 * the goal ends the indoor position is remembered so canUse fails
 * while the villager stays home.
 *
 * Villager registration (src/world/Villager.cpp, Villager::init):
 *   priority 2: MoveIndoorsGoal(villager, 0.8)
 *
 * Engine deviations (no Village/DoorInfo registry):
 *   - the village door lookup is a block scan for the nearest door
 *     (block id 64) within 14 blocks; its "indoor" side is the side
 *     facing away from the villager.
 *   - the rain gate (Dimension::getWeather) has no engine equivalent,
 *     so the goal runs at night only.
 *   - on reaching the home position the villager is restricted to it
 *     (PathfinderMob::restrictTo(pos, 3)); the restriction is cleared
 *     again in canUse at sunrise so the villager may leave.  The
 *     binary tracks the position but has no restriction of its own.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class MoveIndoorsGoal extends Goal{

	/** door search radius (Villages::findVillageNear radius 14) */
	const DOOR_RANGE = 14;

	/** @var Creature */
	private $villager;
	/** @var float */
	private $speed;
	/** @var Vector3|null Village::getBestDoorInfo - the door block (MoveIndoorsGoal+0x8) */
	private $doorInfo = null;
	/** @var int last indoor position x (MoveIndoorsGoal+0xc) */
	private $insidePosX = -1;
	/** @var int last indoor position z (MoveIndoorsGoal+0x10) */
	private $insidePosZ = -1;

	public function __construct(Creature $villager, $speed){
		$this->villager = $villager;
		$this->speed = (float) $speed;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE); // ctor addr 0x004d5aac
	}

	/**
	 * @param int $bound
	 *
	 * @return int
	 */
	private function randBoundedInt($bound){
		$random = $this->villager->aiRandom;
		return $random !== null ? $random->nextBoundedInt($bound) : mt_rand(0, $bound - 1);
	}

	/**
	 * @return bool
	 */
	private function isDay(){
		return ($this->villager->getLevel()->getTime() % 24000) < 12000;
	}

	/**
	 * Village::getBestDoorInfo approximation: the nearest door block
	 * within DOOR_RANGE blocks of the villager.
	 *
	 * @return Vector3|null
	 */
	private function findDoor(){
		$level = $this->villager->getLevel();
		$x = (int) floor($this->villager->x);
		$y = (int) floor($this->villager->y);
		$z = (int) floor($this->villager->z);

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
					$dxm = $bx + 0.5 - $this->villager->x;
					$dzm = $bz + 0.5 - $this->villager->z;
					$distSq = $dxm * $dxm + $dzm * $dzm;
					if($distSq < $bestDistSq){
						$bestDistSq = $distSq;
						$best = new Vector3($bx, $by, $bz);
					}
					break; // a door column only needs one hit
				}
			}
		}
		return $best;
	}

	/**
	 * DoorInfo::getIndoorX/Y/Z approximation: the block on the far
	 * side of the door, seen from the villager.
	 *
	 * @param Vector3 $door
	 *
	 * @return Vector3
	 */
	private function getInsidePos(Vector3 $door){
		$dx = $door->x + 0.5 - $this->villager->x;
		$dz = $door->z + 0.5 - $this->villager->z;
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
		$villager = $this->villager;

		// sunrise: drop the night restriction so the villager may
		// leave the house again (see header deviations)
		if($this->isDay() and $villager->hasRestriction()){
			$villager->clearRestriction();
		}

		// villagers in love never go home (EntityClassTree/isInLove gate)
		if($villager->isInLove()){
			return false;
		}

		// Dimension::isDay && !isRaining
		if($this->isDay()){
			return false;
		}

		// rand % 50 == 0
		if($this->randBoundedInt(50) !== 0){
			return false;
		}

		// already inside? (insidePosX/Z set and within 2 blocks)
		if($this->insidePosX !== -1){
			$dx = $this->insidePosX + 0.5 - $villager->x;
			$dz = $this->insidePosZ + 0.5 - $villager->z;
			if($dx * $dx + $dz * $dz < 4.0){
				return false;
			}
		}

		$door = $this->findDoor();
		if($door === null){
			return false;
		}
		$this->doorInfo = $door;
		return true;
	}

	public function canContinueToUse(){
		// addr 0x004cf588: !navigation->noPath()
		return !$this->villager->getNavigation()->isDone();
	}

	public function start(){
		// addr 0x004d8644
		$this->insidePosX = -1;

		$inside = $this->getInsidePos($this->doorInfo);
		$dx = $inside->x + 0.5 - $this->villager->x;
		$dz = $inside->z + 0.5 - $this->villager->z;
		if($dx * $dx + $dz * $dz <= 256.0){
			// close enough: walk straight to the indoor position
			$this->villager->getNavigation()->moveTo($inside->x + 0.5, $inside->y, $inside->z + 0.5, $this->speed);
		}else{
			// far away: stroll towards it (RandomPos::getPosTowards(mob, 14, 3, indoor))
			$pos = RandomPos::getPosTowards($this->villager, 14, 3, new Vector3($inside->x + 0.5, $inside->y, $inside->z + 0.5));
			if($pos !== null){
				$this->villager->getNavigation()->moveTo($pos->x, $pos->y, $pos->z, $this->speed);
			}
		}
	}

	public function stop(){
		// addr 0x004d8628: remember the indoor position, drop the door
		if($this->doorInfo !== null){
			$inside = $this->getInsidePos($this->doorInfo);
			$this->insidePosX = (int) $inside->x;
			$this->insidePosZ = (int) $inside->z;

			// keep the villager around its home at night (deviation,
			// see header)
			$this->villager->restrictTo(new Vector3($inside->x + 0.5, $inside->y, $inside->z + 0.5), 3.0);
			$this->doorInfo = null;
		}
	}
}
