<?php

/*
 * HarvestFarmBlockGoal - PHP port of the MCPE 0.14.3
 * HarvestFarmBlockGoal (farmer villager harvesting wheat; Java 1.8
 * EntityAIHarvestFarmland).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 019:
 *   HarvestFarmBlockGoal::canUse()                    addr 0x004d549c
 *   HarvestFarmBlockGoal::canContinueToUse()         addr 0x004c7658
 *   HarvestFarmBlockGoal::start()                    addr 0x004cf65c
 *   HarvestFarmBlockGoal::tick()                     addr 0x004d54f8
 *   HarvestFarmBlockGoal::stop()                      addr 0x0049e2a8 (empty)
 *   HarvestFarmBlockGoal::isValidTarget(...)          addr 0x004a3978
 *   HarvestFarmBlockGoal::findInventorySlotForFarmSeeds()  addr 0x004d5418
 *   ctor(Villager*, float) -> MoveToBlockGoal(mob, speed, 16)
 *                                                addr 0x004d5bd0
 *
 * Every 0-99 ticks (runDelay = rand % 100) the farmer scans a 16 block
 * radius for farmland with a fully grown crop (age 7) on top, walks to
 * it (speed from the ctor) and destroys the crop
 * (Level::destroyBlock with drops) before replanting.  Afterwards the
 * goal rests 10 ticks.
 *
 * Villager registration (src/world/Villager.cpp):
 *   Villager::finalizeMobSpawn (addr 0x00513140) priority 6:
 *     HarvestFarmBlockGoal(villager, 0.6)
 *
 * Engine deviations:
 *   - the binary only plants a new crop when the villager carries
 *     seeds (findInventorySlotForFarmSeeds); engine villagers have no
 *     inventory, so the crop is always harvested AND replanted.
 *   - the binary only harvests while Villager::wantsMoreFood is set;
 *     without an inventory this gate is dropped (the classic farmer
 *     behaviour of tending the field continuously).
 *   - wheat (59), carrots (141) and potatoes (142) at age 7 count as
 *     ripe, exactly the data == 7 test of isValidTarget.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class HarvestFarmBlockGoal extends MoveToBlockGoal{

	const FARMLAND_BLOCK = 60;
	const WHEAT_BLOCK = 59;
	const CARROTS_BLOCK = 141;
	const POTATOES_BLOCK = 142;
	const RIPE_AGE = 7;

	/** @var int -1 none, 0 harvest the ripe crop, 1 plant (HarvestFarmBlockGoal+0x3c) */
	private $targetMode = -1;

	public function __construct(Creature $villager, $speed){
		parent::__construct($villager, $speed, 16); // range 16 (MoveToBlockGoal ctor)
	}

	/**
	 * @return bool
	 */
	private function isCropBlockId($id){
		return $id === self::WHEAT_BLOCK or $id === self::CARROTS_BLOCK or $id === self::POTATOES_BLOCK;
	}

	/**
	 * HarvestFarmBlockGoal::isValidTarget (addr 0x004a3978): farmland
	 * with a fully grown crop on top.
	 *
	 * @param \pocketmine\level\Level $level
	 * @param int                     $x
	 * @param int                     $y
	 * @param int                     $z
	 *
	 * @return bool
	 */
	protected function isTargetBlock($level, $x, $y, $z){
		if($level->getBlockIdAt($x, $y, $z) !== self::FARMLAND_BLOCK){
			return false;
		}
		if(!$this->isCropBlockId($level->getBlockIdAt($x, $y + 1, $z))){
			return false;
		}
		return $level->getBlockDataAt($x, $y + 1, $z) === self::RIPE_AGE;
	}

	public function canUse(){
		// runDelay gate: addr 0x004d549c
		if($this->searchDelay > 0){
			$this->searchDelay--;
			return false;
		}

		$this->targetMode = -1;
		$random = $this->mob->aiRandom;
		$this->searchDelay = $random !== null ? $random->nextBoundedInt(100) : mt_rand(0, 99);

		$found = $this->findNearestBlock();
		if($found !== null){
			$this->targetBlock = $found;
			$this->targetMode = 0;
			return true;
		}
		return false;
	}

	public function canContinueToUse(){
		if($this->targetBlock === null or $this->targetMode < 0){
			return false;
		}
		return parent::canContinueToUse();
	}

	public function start(){
		parent::start(); // paths to the farmland
	}

	/**
	 * Standing close enough to the farmland to work the field (the crop
	 * block is one above the farmland).
	 *
	 * @return bool
	 */
	public function isReachedTarget(){
		if($this->targetBlock === null){
			return false;
		}
		$b = $this->targetBlock;
		$dx = $this->mob->x - ($b->x + 0.5);
		$dy = $this->mob->y - ($b->y + 1);
		$dz = $this->mob->z - ($b->z + 0.5);
		return ($dx * $dx + $dz * $dz) < 2.25 and abs($dy) < 1.5;
	}

	public function tick(){
		parent::tick(); // MoveToBlockGoal::tick - walks to the target

		if($this->targetBlock === null){
			return;
		}

		$b = $this->targetBlock;
		$this->mob->getLookControl()->setLookAt($b->x + 0.5, $b->y + 1.0, $b->z + 0.5, 10.0, 40.0);

		if(!$this->isReachedTarget()){
			return;
		}

		$level = $this->mob->getLevel();
		$cropX = (int) $b->x;
		$cropY = (int) $b->y + 1;
		$cropZ = (int) $b->z;
		$cropId = $level->getBlockIdAt($cropX, $cropY, $cropZ);

		if($this->isCropBlockId($cropId) and $level->getBlockDataAt($cropX, $cropY, $cropZ) === self::RIPE_AGE){
			// Level::destroyBlock(level, pos, drops = true)
			$level->useBreakOn(new Vector3($cropX, $cropY, $cropZ));

			// replant (BlockSource::setBlockAndData with the matching
			// seed crop, age 0)
			$level->setBlock(new Vector3($cropX, $cropY, $cropZ), Block::get(self::WHEAT_BLOCK, 0), true);
		}

		// end of work: targetMode = -1, runDelay = 10
		$this->targetMode = -1;
		$this->searchDelay = 10;
	}

	public function stop(){
		parent::stop();
		$this->targetMode = -1;
	}
}
