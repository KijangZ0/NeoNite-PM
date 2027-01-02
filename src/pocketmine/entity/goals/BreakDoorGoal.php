<?php

/*
 * BreakDoorGoal - PHP port of the MCPE 0.14.3 BreakDoorGoal (zombies
 * banging down wooden doors; Java 1.8 EntityAIBreakDoor).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 018:
 *   BreakDoorGoal::canUse()             addr 0x004d6bfc
 *   BreakDoorGoal::canContinueToUse()   addr 0x004c758c
 *   BreakDoorGoal::start()              addr 0x0049e1a8
 *   BreakDoorGoal::tick()               addr 0x004c7808
 *   BreakDoorGoal::stop()               addr 0x0049e284 (empty)
 *   BreakDoorGoal ctor(Mob&)            addr 0x004d4ee4  (flags 1)
 *
 * A zombie with an attack target picks a closed wooden door in front of
 * it and bangs on it for 240 ticks (breakTime 0xf0): every tick the
 * breaking progress grows, every ~20 ticks the door-hit event is
 * broadcast and the mob swings.  After the full break time the door is
 * removed (BlockSource::removeBlock, no drops) - but only on hard
 * difficulty (Level::getDifficulty == 3); on easier settings the goal
 * simply ends and starts over, leaving the zombie knocking forever.
 *
 * Zombie registration (src/entity/Zombie.cpp ctor addr 0x00541650):
 *   priority 1: BreakDoorGoal(zombie)
 *
 * Deviations:
 *   - the base DoorInteractGoal::canUse of this port refuses to run
 *     while the mob has an attack target, but the decompiled
 *     BreakDoorGoal::canUse requires one (vtable +0x2a8), so the door
 *     scan is repeated here without the "no target" rule.
 *   - the second virtual gate of the binary (vtable +0x290, likely
 *     Mob::getLastHurtByMob == null) has no sensible engine meaning
 *     here and is dropped.
 *   - both door halves are removed on break (the binary removes only
 *     the tracked block and lets the world update drop the other).
 *   - the raw door-hit broadcast uses LevelEvent 0x3f2 like the binary.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\level\particle\DestroyBlockParticle;
use pocketmine\math\Vector3;

class BreakDoorGoal extends DoorInteractGoal{

	/** @var int ticks needed to break the door (BreakDoorGoal+0x2c, 0xf0) */
	private $breakTime = 240;
	/** @var int breaking progress so far (BreakDoorGoal+0x28) */
	private $progress = 0;
	/** @var int last visual damage stage, -1 = none (BreakDoorGoal+0x30) */
	private $lastProgress = -1;

	public function __construct(Creature $mob){
		parent::__construct($mob);
		$this->setRequiredControlFlags(Goal::FLAG_MOVE); // ctor addr 0x004d4ee4
	}

	/**
	 * @param int $bound
	 *
	 * @return int
	 */
	private function randBoundedInt($bound){
		$random = $this->mob->aiRandom;
		return $random !== null ? $random->nextBoundedInt($bound) : mt_rand(0, $bound - 1);
	}

	/**
	 * @param \pocketmine\level\Level $level
	 * @param int                      $x
	 * @param int                      $y
	 * @param int                      $z
	 *
	 * @return bool
	 */
	private function isDoorOpen($level, $x, $y, $z){
		$data = $level->getBlockDataAt($x, $y, $z);
		if(($data & 0x08) === 0x08){
			// upper half of the door - the open bit lives below
			if($level->getBlockIdAt($x, $y - 1, $z) !== self::DOOR_BLOCK){
				return false;
			}
			$data = $level->getBlockDataAt($x, $y - 1, $z);
		}
		return ($data & 0x04) !== 0;
	}

	public function canUse(){
		$this->hasDoor = false;

		// BreakDoorGoal::canUse (addr 0x004d6bfc): the base door scan
		// plus a live attack target - see header deviations for why
		// the parent canUse is not used here
		if($this->mob->getTarget() === null){
			return false;
		}

		$level = $this->mob->getLevel();
		$x = (int) floor($this->mob->x);
		$y = (int) floor($this->mob->y);
		$z = (int) floor($this->mob->z);
		for($dx = -5; $dx <= 5; $dx++){
			for($dy = -2; $dy <= 2; $dy++){
				for($dz = -5; $dz <= 5; $dz++){
					if(!$this->isDoor($level, $x + $dx, $y + $dy, $z + $dz)){
						continue;
					}
					if($this->isDoorOpen($level, $x + $dx, $y + $dy, $z + $dz)){
						continue; // DoorBlock::isOpen -> can't use
					}
					$this->doorPos = new Vector3($x + $dx, $y + $dy, $z + $dz);
					return true;
				}
			}
		}
		return false;
	}

	public function canContinueToUse(){
		// addr 0x004c758c: target alive, progress within the break
		// time, door still closed, within 2 blocks of it
		if($this->mob->getTarget() === null or $this->progress > $this->breakTime){
			return false;
		}
		if(!parent::canContinueToUse()){
			return false;
		}
		$p = $this->doorPos;
		if($p === null){
			return false;
		}
		if($this->isDoorOpen($this->mob->getLevel(), (int) $p->x, (int) $p->y, (int) $p->z)){
			return false; // somebody opened the door - stop banging
		}
		return $this->mob->distanceSquared($p) < 4.0;
	}

	public function start(){
		parent::start();
		$this->progress = 0; // addr 0x0049e1a8
	}

	public function tick(){
		parent::tick(); // walks to the door + swings next to it

		$this->progress++;

		// door-hit feedback roughly every 20 ticks (rand % 20 == 0)
		if($this->randBoundedInt(20) === 0){
			$p = $this->doorPos;
			if($p !== null){
				$this->mob->getLevel()->broadcastLevelEvent(
					new Vector3($p->x + 0.5, $p->y + 0.5, $p->z + 0.5),
					0x3f2,
					$this->lastProgress
				);
			}
		}

		// track the visual damage stage (progress / breakTime * 10)
		$stage = (int) (($this->progress / $this->breakTime) * 10.0);
		if($this->lastProgress !== $stage){
			$this->lastProgress = $stage;
		}

		if($this->progress === $this->breakTime){
			$level = $this->mob->getLevel();
			if($level->getServer()->getDifficulty() === 3){
				// hard difficulty: BlockSource::removeBlock, no drops
				$p = $this->doorPos;
				if($p !== null and $level->getBlockIdAt((int) $p->x, (int) $p->y, (int) $p->z) === self::DOOR_BLOCK){
					$data = $level->getBlockDataAt((int) $p->x, (int) $p->y, (int) $p->z);
					$level->setBlock(new Vector3($p->x, $p->y, $p->z), Block::get(0, 0), true);
					// drop the other half of the door as well
					$otherY = ($data & 0x08) === 0x08 ? $p->y - 1 : $p->y + 1;
					if($level->getBlockIdAt((int) $p->x, (int) $otherY, (int) $p->z) === self::DOOR_BLOCK){
						$level->setBlock(new Vector3($p->x, $otherY, $p->z), Block::get(0, 0), true);
					}
					$level->addParticle(new DestroyBlockParticle(new Vector3($p->x + 0.5, $p->y + 0.5, $p->z + 0.5), Block::get(self::DOOR_BLOCK, $data)));
				}
			}
			// progress > breakTime makes canContinueToUse fail and
			// the goal stops right after
		}
	}

	/**
	 * Standing next to the door: bang on it (the base class calls this
	 * every tick once the door front side is reached).
	 *
	 * @param \pocketmine\level\Level $level
	 * @param int                     $x
	 * @param int                     $y
	 * @param int                     $z
	 */
	protected function actOnDoor($level, $x, $y, $z){
		$this->mob->swing(); // the head-banging arm swing
	}
}
