<?php

/*
 * EndermanTakeBlockGoal - PHP port of the MCPE 0.14.3 EndermanTakeBlockGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   EndermanTakeBlockGoal::tick()     addr 0x0052f680
 *   EndermanTakeBlockGoal::canUse()   addr 0x00511b04
 *   EndermanTakeBlockGoal ctor        addr 0x005120c8 (no control flags)
 *
 * EnderMan ctor registers EndermanTakeBlockGoal(enderman) at
 * priority 11.
 *
 * canUse: EnderMan::getCarryingBlock() == 0 && genrand % 20 == 0.
 * tick: pick a random block near the enderman
 *   (x = floor(posX - 2 + rand*4), y = floor(posY + rand*3),
 *    z = floor(posZ - 2 + rand*4)); when its id is in
 *   EnderMan::mMayTake (grass, dirt, sand, gravel, yellow flower,
 *   red flower, brown/red mushroom, TNT, cactus, clay, pumpkin,
 *   melon, mycelium), EnderMan::setCarryingBlock(id, data) is called
 *   and the block is replaced with air (setBlock flag 3).
 *
 * Deviation: the carried block lives in the enderman's synched entity
 * data, which this fork's Enderman entity does not carry - it is
 * kept in the dynamic public properties $mob->carryingBlockId /
 * $mob->carryingBlockData (0 = empty), shared with
 * EndermanLeaveBlockGoal.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class EndermanTakeBlockGoal extends Goal{

	/** @var Creature */
	private $mob;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
	}

	public function canUse(){
		if(isset($this->mob->carryingBlockId) and $this->mob->carryingBlockId !== 0){
			return false;
		}

		$rand = $this->mob->aiRandom;
		if($rand !== null){
			return $rand->nextBoundedInt(20) === 0;
		}
		return mt_rand(0, 19) === 0;
	}

	public function tick(){
		$mob = $this->mob;
		$rand = $mob->aiRandom;

		if($rand !== null){
			$fx = $mob->x - 2.0 + $rand->nextFloat() * 4.0;
			$fy = $mob->y + $rand->nextFloat() * 3.0;
			$fz = $mob->z - 2.0 + $rand->nextFloat() * 4.0;
		}else{
			$fx = $mob->x - 2.0 + (mt_rand() / mt_getrandmax()) * 4.0;
			$fy = $mob->y + (mt_rand() / mt_getrandmax()) * 3.0;
			$fz = $mob->z - 2.0 + (mt_rand() / mt_getrandmax()) * 4.0;
		}

		$x = (int) floor($fx);
		$y = (int) floor($fy);
		$z = (int) floor($fz);

		$level = $mob->getLevel();
		$id = $level->getBlockIdAt($x, $y, $z);

		if(!$this->isCarriable($id)){
			return;
		}

		// EnderMan::setCarryingBlock(id, data) + setBlock(pos, AIR, 3)
		$mob->carryingBlockId = $id;
		$mob->carryingBlockData = $level->getBlockDataAt($x, $y, $z);
		$level->setBlock(new Vector3($x, $y, $z), Block::get(Block::AIR), true, true);
	}

	/**
	 * EnderMan::mMayTake - the blocks an enderman can pick up
	 * (EnderMan ctor addr 0x005120c8 region, mMayTakeIsSetup).
	 *
	 * @param int $id
	 *
	 * @return bool
	 */
	private function isCarriable($id){
		return $id === Block::GRASS
			or $id === Block::DIRT
			or $id === Block::SAND
			or $id === Block::GRAVEL
			or $id === Block::DANDELION
			or $id === Block::RED_FLOWER
			or $id === Block::BROWN_MUSHROOM
			or $id === Block::RED_MUSHROOM
			or $id === Block::TNT
			or $id === Block::CACTUS
			or $id === Block::CLAY_BLOCK
			or $id === Block::PUMPKIN
			or $id === Block::MELON_BLOCK
			or $id === Block::MYCELIUM;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "EndermanTakeBlock";
	}
}
