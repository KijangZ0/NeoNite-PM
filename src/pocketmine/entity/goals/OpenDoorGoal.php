<?php

/*
 * OpenDoorGoal - PHP port of the MCPE 0.14.3 OpenDoorGoal (villagers
 * opening and closing wooden doors; Java 1.8 EntityAIOpenDoor).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 021:
 *   OpenDoorGoal::canContinueToUse()  addr 0x004a132c
 *   OpenDoorGoal::start()              addr 0x004c7668
 *   OpenDoorGoal::tick()               addr 0x0049e318
 *   OpenDoorGoal::stop()               addr 0x004c769c
 *   OpenDoorGoal ctor(Mob&, bool)      addr 0x004d5d50
 *   (base DoorInteractGoal::start addr 0x0049e16c / tick 0x0049e1b8)
 *
 * When the goal starts, the door is opened (DoorBlock::setOpen(true),
 * data bit 0x04 on the lower half) and a 20 tick close timer begins.
 * Each tick the "passed through" test runs: the vector from the mob to
 * the door centre, dotted with the direction the mob came from, turns
 * negative once the mob is on the far side.  The goal ends (and the
 * door is closed again when closeDoor is set) when the timer runs out
 * or the mob passed through the doorway.
 *
 * Registration (src/world/Villager.cpp, Villager::init):
 *   priority 4: OpenDoorGoal(villager, true)
 *
 * Deviation: the engine's DoorInteractGoal base walks the mob to the
 * door front side from its tick() (the binary only tags the door on the
 * mob's current path), so the door open/close is hooked into that walk:
 * start() opens the door immediately and actOnDoor() keeps it open
 * while the mob stands next to it.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\level\sound\DoorSound;
use pocketmine\math\Vector3;

class OpenDoorGoal extends DoorInteractGoal{

	/** @var bool close the door again after passing (OpenDoorGoal+0x28) */
	private $closeDoor;
	/** @var int close timer, start() sets 20 (OpenDoorGoal+0x2c) */
	private $closeDoorTimer = 0;
	/** @var bool the mob moved through the doorway (OpenDoorGoal+0x18) */
	private $hasPassedDoor = false;
	/** @var float direction from the mob's start position to the door (DoorInteractGoal+0x1c) */
	private $dirX = 0.0;
	/** @var float (DoorInteractGoal+0x20) */
	private $dirZ = 0.0;

	/**
	 * @param Creature $mob
	 * @param bool     $closeDoor
	 */
	public function __construct(Creature $mob, $closeDoor = true){
		parent::__construct($mob);
		$this->closeDoor = (bool) $closeDoor;
	}

	public function start(){
		parent::start();

		// DoorInteractGoal::start (addr 0x0049e16c): remember the
		// direction the mob came from
		$door = $this->doorPos;
		if($door !== null){
			$this->dirX = ($door->x + 0.5) - $this->mob->x;
			$this->dirZ = ($door->z + 0.5) - $this->mob->z;
		}
		$this->hasPassedDoor = false;

		$this->closeDoorTimer = 20; // 0x14
		$this->setDoorOpen(true);   // DoorBlock::setOpen(region, pos, true, mob)
	}

	public function canContinueToUse(){
		// addr 0x004a132c
		if($this->closeDoor and $this->closeDoorTimer > 0){
			return !$this->hasPassedDoor;
		}
		return false;
	}

	public function tick(){
		parent::tick();

		$this->closeDoorTimer--;

		$door = $this->doorPos;
		if($door !== null){
			// passed-through test: the door centre is on the other
			// side of the mob compared to where it came from
			$dx = ($door->x + 0.5) - $this->mob->x;
			$dz = ($door->z + 0.5) - $this->mob->z;
			if($dx * $this->dirX + $dz * $this->dirZ < 0.0){
				$this->hasPassedDoor = true;
			}
		}
	}

	public function stop(){
		// addr 0x004c769c
		if($this->closeDoor){
			$this->setDoorOpen(false); // DoorBlock::setOpen(false)
		}
	}

	/**
	 * Keeps the door open while the mob stands next to it (the base
	 * class calls this every tick once the door front side is reached).
	 *
	 * @param \pocketmine\level\Level $level
	 * @param int                     $x
	 * @param int                     $y
	 * @param int                     $z
	 */
	protected function actOnDoor($level, $x, $y, $z){
		$this->setDoorOpen(true);
	}

	/**
	 * DoorBlock::setOpen (0x004d5c... region): toggles the 0x04 open
	 * bit on the lower door half and plays the door sound.
	 *
	 * @param bool $open
	 */
	private function setDoorOpen($open){
		$door = $this->doorPos;
		if($door === null){
			return;
		}

		$level = $this->mob->getLevel();
		$x = (int) $door->x;
		$y = (int) $door->y;
		$z = (int) $door->z;

		if($level->getBlockIdAt($x, $y, $z) !== DoorInteractGoal::DOOR_BLOCK){
			return;
		}

		$data = $level->getBlockDataAt($x, $y, $z);
		if(($data & 0x08) === 0x08){
			// upper half of the door - the open bit lives below
			$y--;
			if($level->getBlockIdAt($x, $y, $z) !== DoorInteractGoal::DOOR_BLOCK){
				return;
			}
			$data = $level->getBlockDataAt($x, $y, $z);
		}

		$isOpen = ($data & 0x04) !== 0;
		if($isOpen === (bool) $open){
			return; // already in the wanted state
		}

		$level->setBlock(new Vector3($x, $y, $z), Block::get(DoorInteractGoal::DOOR_BLOCK, $data ^ 0x04), true);
		$level->addSound(new DoorSound(new Vector3($x, $y, $z)));
	}
}
