<?php

/*
 * SilverfishMergeWithStoneGoal - PHP port of the MCPE 0.14.3 SilverfishMergeWithStoneGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SilverfishMergeWithStoneGoal::canUse()             addr 0x00526e44
 *   SilverfishMergeWithStoneGoal::canContinueToUse()   addr 0x00501360
 *   SilverfishMergeWithStoneGoal::start()              addr 0x0053181c
 *   SilverfishMergeWithStoneGoal ctor (Silverfish&)     addr 0x0051251c
 *     -> RandomStrollGoal(mob, 1.0, 10, 7)
 *
 * Silverfish ctor registers SilverfishMergeWithStoneGoal(silverfish)
 * at priority 5.
 *
 * canUse (hides in stone / otherwise wanders):
 *   - attack target must be null, the navigation path done
 *   - genrand % 10 == 0: pick a random neighbour of the entity block
 *     (genrand % 6, BlockPos::neighbor); when that block is a
 *     compatible monster-egg host (MonsterEggBlock::
 *     isCompatibleHostBlock: stone/cobblestone/stone bricks) ->
 *     mergeMode = true
 *   - otherwise mergeMode = false and RandomStrollGoal::canUse()
 * canContinueToUse: !mergeMode && RandomStrollGoal (path not done).
 * start() in merge mode: replace the neighbour block with the
 *   matching monster egg variant (MonsterEggBlock::
 *   getDataForHostBlock), broadcast entity event 0x1b and remove the
 *   silverfish (Mob vtable +0x14); otherwise RandomStrollGoal::start.
 *
 * Deviation: BlockSource::setBlockAndData / broadcastEntityEvent have
 * no direct engine equivalent here - the block is set through
 * Level::setBlock and the 0x1b entity event (client merge particles)
 * is skipped.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class SilverfishMergeWithStoneGoal extends RandomStrollGoal{

	/** @var Creature */
	private $mob;
	/** @var int the chosen neighbour face (genrand % 6) */
	private $direction = 0;
	/** @var bool */
	private $mergeMode = false;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, 1.0, 10, 7);
		$this->mob = $mob;
	}

	public function canUse(){
		if($this->mob->getTarget() !== null){
			return false;
		}

		if(!$this->mob->getNavigation()->isDone()){
			return false;
		}

		$rand = $this->mob->aiRandom;
		if($rand !== null){
			$roll = $rand->nextBoundedInt(10);
		}else{
			$roll = mt_rand(0, 9);
		}

		if($roll === 0){
			if($rand !== null){
				$this->direction = $rand->nextBoundedInt(6);
			}else{
				$this->direction = mt_rand(0, 5);
			}

			$neighbor = $this->neighborPos($this->mob->x, $this->mob->y, $this->mob->z, $this->direction);

			if($this->isCompatibleHostBlock(
				$this->mob->getLevel()->getBlockIdAt($neighbor[0], $neighbor[1], $neighbor[2]),
				$this->mob->getLevel()->getBlockDataAt($neighbor[0], $neighbor[1], $neighbor[2])
			)){
				$this->mergeMode = true;
				return true;
			}
		}

		$this->mergeMode = false;
		return parent::canUse();
	}

	public function canContinueToUse(){
		if($this->mergeMode){
			return false;
		}
		return parent::canContinueToUse();
	}

	public function start(){
		if(!$this->mergeMode){
			parent::start();
			return;
		}

		$neighbor = $this->neighborPos($this->mob->x, $this->mob->y, $this->mob->z, $this->direction);

		$level = $this->mob->getLevel();
		$id = $level->getBlockIdAt($neighbor[0], $neighbor[1], $neighbor[2]);
		$data = $level->getBlockDataAt($neighbor[0], $neighbor[1], $neighbor[2]);

		if(!$this->isCompatibleHostBlock($id, $data)){
			return;
		}

		// become the monster egg, then despawn (entity event 0x1b)
		$level->setBlock(
			new Vector3($neighbor[0], $neighbor[1], $neighbor[2]),
			Block::get(Block::MONSTER_EGG_BLOCK, $this->getDataForHostBlock($id, $data)),
			true,
			true
		);

		$this->mob->close();
	}

	/**
	 * The neighbour block position: floor(posX), floor(posY + 0.5),
	 * floor(posZ) offset by one of the six faces.
	 *
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 * @param int   $face 0..5
	 *
	 * @return array [x, y, z]
	 */
	private function neighborPos($x, $y, $z, $face){
		$bx = (int) floor($x);
		$by = (int) floor($y + 0.5);
		$bz = (int) floor($z);

		$faces = [
			[0, -1, 0], // down
			[0, 1, 0],  // up
			[0, 0, -1], // north
			[0, 0, 1],  // south
			[-1, 0, 0], // west
			[1, 0, 0],  // east
		];

		$offset = $faces[$face % 6];

		return [$bx + $offset[0], $by + $offset[1], $bz + $offset[2]];
	}

	/**
	 * MonsterEggBlock::isCompatibleHostBlock(int, int): stone,
	 * cobblestone and stone bricks are the hosts a silverfish egg can
	 * imitate.
	 *
	 * @param int $id
	 * @param int $data
	 *
	 * @return bool
	 */
	private function isCompatibleHostBlock($id, $data){
		return $id === Block::STONE or $id === Block::COBBLESTONE or $id === Block::STONE_BRICK;
	}

	/**
	 * MonsterEggBlock::getDataForHostBlock(int, int): the egg variant
	 * matching the host block.
	 *
	 * @param int $id
	 * @param int $data
	 *
	 * @return int
	 */
	private function getDataForHostBlock($id, $data){
		if($id === Block::COBBLESTONE){
			return 1;
		}
		if($id === Block::STONE_BRICK){
			return 2;
		}
		return 0; // stone
	}

	public function appendDebugInfo(&$builder){
		$builder .= "SilverfishMergeWithStone";
	}
}
