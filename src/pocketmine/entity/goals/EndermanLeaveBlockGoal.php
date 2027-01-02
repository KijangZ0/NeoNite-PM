<?php

/*
 * EndermanLeaveBlockGoal - PHP port of the MCPE 0.14.3 EndermanLeaveBlockGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   EndermanLeaveBlockGoal::tick()     addr 0x00530010
 *   EndermanLeaveBlockGoal::canUse()   addr 0x0051197c
 *   EndermanLeaveBlockGoal ctor        addr 0x005120a8 (no control flags)
 *
 * EnderMan ctor registers EndermanLeaveBlockGoal(enderman) at
 * priority 10.
 *
 * canUse: EnderMan::getCarryingBlock() != 0 && genrand % 2000 == 0.
 * tick: pick a random position near the enderman
 *   (x = floor(posX - 1 + rand*2), y = floor(posY + rand*2),
 *    z = floor(posZ - 1 + rand*2)); when that block is air, the block
 *   below it is not air and solid (Block::mSolid), the carried block
 *   is placed there (setBlockAndData flag 3) and the enderman's
 *   carrying block is cleared (FullBlock::AIR).
 *
 * Deviation: the carried block state is read from the dynamic public
 * properties $mob->carryingBlockId / $mob->carryingBlockData (0 =
 * empty), written by EndermanTakeBlockGoal.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class EndermanLeaveBlockGoal extends Goal{

	/** @var Creature */
	private $mob;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
	}

	public function canUse(){
		if(!isset($this->mob->carryingBlockId) or $this->mob->carryingBlockId === 0){
			return false;
		}

		$rand = $this->mob->aiRandom;
		if($rand !== null){
			return $rand->nextBoundedInt(2000) === 0;
		}
		return mt_rand(0, 1999) === 0;
	}

	public function tick(){
		$mob = $this->mob;
		$level = $mob->getLevel();
		$rand = $mob->aiRandom;

		if($rand !== null){
			$fx = $mob->x - 1.0 + $rand->nextFloat() * 2.0;
			$fy = $mob->y + $rand->nextFloat() * 2.0;
			$fz = $mob->z - 1.0 + $rand->nextFloat() * 2.0;
		}else{
			$fx = $mob->x - 1.0 + (mt_rand() / mt_getrandmax()) * 2.0;
			$fy = $mob->y + (mt_rand() / mt_getrandmax()) * 2.0;
			$fz = $mob->z - 1.0 + (mt_rand() / mt_getrandmax()) * 2.0;
		}

		$x = (int) floor($fx);
		$y = (int) floor($fy);
		$z = (int) floor($fz);

		if($level->getBlockIdAt($x, $y, $z) !== Block::AIR){
			return;
		}

		$belowId = $level->getBlockIdAt($x, $y - 1, $z);
		if($belowId === Block::AIR){
			return;
		}

		$below = $level->getBlock(new Vector3($x, $y - 1, $z));
		if($below === null or !$below->isSolid()){
			return;
		}

		// place the carried block and clear it
		$carriedId = $this->mob->carryingBlockId;
		$carriedData = isset($this->mob->carryingBlockData) ? $this->mob->carryingBlockData : 0;
		$level->setBlock(new Vector3($x, $y, $z), Block::get($carriedId, $carriedData), true, true);

		$this->mob->carryingBlockId = 0;
		$this->mob->carryingBlockData = 0;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "EndermanLeaveBlock";
	}
}
