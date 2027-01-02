<?php

/*
 * SilverfishWakeUpFriendsGoal - PHP port of the MCPE 0.14.3 SilverfishWakeUpFriendsGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   SilverfishWakeUpFriendsGoal::notifyHurt()   addr 0x00512510
 *   SilverfishWakeUpFriendsGoal::tick()         addr 0x00530af8
 *   SilverfishWakeUpFriendsGoal::canUse()      addr 0x004fe344
 *   SilverfishWakeUpFriendsGoal ctor            addr 0x005124ec
 *     (Silverfish&, no control flags)
 *
 * Silverfish ctor registers SilverfishWakeUpFriendsGoal(silverfish)
 * at priority 3 and stores the goal pointer on the entity
 * (Silverfish + 0xd08); Silverfish::hurt calls notifyHurt().
 *
 * notifyHurt: if the counter is 0, set it to 20 (0x14).
 * canUse: counter > 0.
 * tick: --counter; when it drops below 1, the silverfish wakes up
 *   nearby friends: scan the offsets around the entity block
 *   (zigzag order 0,1,-1,2,-2...; dy +/-5, dx +/-10, dz +/-10) and
 *   for every monster egg block (Block::mMonsterStoneEgg) found,
 *   Level::destroyBlock(pos, true) is called - which releases the
 *   silverfish hiding inside - and each destroyed egg has a ~50%
 *   chance (genrand bit) to end the scan early.
 *
 * Deviations: the engine destroys the egg with a full
 * Level::destroyBlock that releases the hidden silverfish by itself;
 * this port removes the block and spawns the Silverfish entity
 * directly (Entity::createEntity).  notifyHurt() is public so entity
 * code (or a plugin) can call it when the silverfish takes damage.
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;

class SilverfishWakeUpFriendsGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var int > 0 while waking up */
	private $counter = 0;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
	}

	/**
	 * Silverfish::hurt -> notifyHurt(): arm the wake-up counter.
	 */
	public function notifyHurt(){
		if($this->counter === 0){
			$this->counter = 20;
		}
	}

	public function canUse(){
		return $this->counter > 0;
	}

	public function tick(){
		$this->counter--;

		if($this->counter >= 1){
			return;
		}

		$this->counter = 0;

		$mob = $this->mob;
		$level = $mob->getLevel();
		$rand = $mob->aiRandom;

		$bx = (int) floor($mob->x);
		$by = (int) floor($mob->y);
		$bz = (int) floor($mob->z);

		// zigzag offsets: dy +/-5 (outer), dx +/-10, dz +/-10
		for($dy = 0; abs($dy) <= 5; $dy = $dy <= 0 ? 1 - $dy : -$dy){
			for($dx = 0; abs($dx) <= 10; $dx = $dx <= 0 ? 1 - $dx : -$dx){
				for($dz = 0; abs($dz) <= 10; $dz = $dz <= 0 ? 1 - $dz : -$dz){
					$x = $bx + $dx;
					$y = $by + $dy;
					$z = $bz + $dz;

					if($level->getBlockIdAt($x, $y, $z) !== Block::MONSTER_EGG_BLOCK){
						continue;
					}

					// Level::destroyBlock(pos, true): remove the egg
					// and release the silverfish hiding inside
					$level->setBlock(new Vector3($x, $y, $z), Block::get(Block::AIR), true, true);
					$this->spawnSilverfish($x, $y, $z);

					// ~50% chance to stop after each destroyed egg
					if($rand !== null){
						if($rand->nextBoundedInt(2) === 0){
							return;
						}
					}elseif(mt_rand(0, 1) === 0){
						return;
					}
				}
			}
		}
	}

	/**
	 * Releases the silverfish that was hiding in the destroyed egg.
	 *
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 */
	private function spawnSilverfish($x, $y, $z){
		$level = $this->mob->getLevel();
		$chunk = $level->getChunk($x >> 4, $z >> 4, true);
		if($chunk === null){
			return;
		}

		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $x + 0.5),
				new DoubleTag("", $y),
				new DoubleTag("", $z + 0.5)
			]),
			"Motion" => new ListTag("Motion", [
				new DoubleTag("", 0),
				new DoubleTag("", 0),
				new DoubleTag("", 0)
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", 0),
				new FloatTag("", 0)
			]),
		]);

		$silverfish = Entity::createEntity("Silverfish", $chunk, $nbt);
		if($silverfish !== null){
			$silverfish->spawnToAll();
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "SilverfishWakeUpFriends";
	}
}
