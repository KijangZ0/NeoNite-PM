<?php

/*
 * EatBlockGoal - PHP port of the MCPE 0.14.3 EatBlockGoal (EntityAIEatGrass).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   EatBlockGoal::canUse()              addr 0x004c7be0
 *   EatBlockGoal::canContinueToUse()    addr 0x0049e210
 *   EatBlockGoal::tick()                addr 0x004c7ce4
 *   EatBlockGoal::start()               addr 0x004cf1c0
 *   EatBlockGoal::stop()                addr 0x0049e208
 *   EatBlockGoal::getEatAnimationTick() addr 0x004d4b70
 *   ctor(Mob&)                          addr 0x004d4f14  (flags MOVE|LOOK|JUMP)
 *
 * Mob registration (decompiled Sheep ctor): EatBlockGoal(mob) at priority
 * 6 (the goal is also stored at Mob+0xd24 for the sheep eat animation
 * counter in Sheep::newServerAiStep).
 *
 * A sheep starts eating with a 1/1000 chance per tick (1/50 for lambs):
 * the block at its feet must be a tall grass (id 31, data 1) or the block
 * below a grass block. The 40 tick animation (EntityEvent 10) runs and
 * on tick 4 the grass is destroyed (air) or the grass block is turned to
 * dirt, with block break particles (LevelEvent 2001), then the mob gets
 * its eat-grass bonus. Deviation: Sheep::eatGrassBonus is invoked through
 * a method_exists guard (this engine's sheep regrow wool through drops,
 * so the fallback is a no-op).
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\level\particle\DestroyBlockParticle;
use pocketmine\math\Vector3;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\Server;

class EatBlockGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var int remaining eat animation ticks */
	private $eatTimer = 0;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		$this->mob = $mob;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK | Goal::FLAG_JUMP);
	}

	public function canUse(){
		// isBaby (vtable +0xa4) divides the random chance by 20
		$isChild = $this->mob->getAge() < 0;
		$divisor = $isChild ? 50 : 1000;

		if(mt_rand(0, $divisor - 1) !== 0){
			return false;
		}

		$x = (int) floor($this->mob->x);
		$y = (int) floor($this->mob->y);
		$z = (int) floor($this->mob->z);
		$level = $this->mob->getLevel();

		if($level->getBlockIdAt($x, $y, $z) === Block::TALL_GRASS and $level->getBlockDataAt($x, $y, $z) === 1){
			return true;
		}

		return $level->getBlockIdAt($x, $y - 1, $z) === Block::GRASS;
	}

	public function canContinueToUse(){
		return $this->eatTimer > 0;
	}

	public function start(){
		$this->eatTimer = 40;

		// Level::broadcastEntityEvent(mob, 10) - sheep eat grass animation
		$pk = new EntityEventPacket();
		$pk->eid = $this->mob->getId();
		$pk->event = EntityEventPacket::EAT_GRASS_ANIMATION;
		Server::broadcastPacket($this->mob->getViewers(), $pk);

		$this->mob->getNavigation()->stop();
	}

	public function stop(){
		$this->eatTimer = 0;
	}

	public function tick(){
		$this->eatTimer = $this->eatTimer - 1;

		if($this->eatTimer < 1){
			$this->eatTimer = 0;
			return;
		}

		if($this->eatTimer !== 4){
			return;
		}

		$x = (int) floor($this->mob->x);
		$y = (int) floor($this->mob->y);
		$z = (int) floor($this->mob->z);
		$level = $this->mob->getLevel();

		if($level->getBlockIdAt($x, $y, $z) === Block::TALL_GRASS and $level->getBlockDataAt($x, $y, $z) === 1){
			$pos = new Vector3($x + 0.5, $y + 0.5, $z + 0.5);
			// event data = blockId | (blockData << 12), matching the listing
			$level->broadcastLevelEvent($pos, 2001, Block::TALL_GRASS | (1 << 12));
			$level->setBlock(new Vector3($x, $y, $z), Block::get(Block::AIR), true, false);
			$this->eatGrassBonus();
			return;
		}

		if($level->getBlockIdAt($x, $y - 1, $z) === Block::GRASS){
			$pos = new Vector3($x + 0.5, $y - 1 + 0.5, $z + 0.5);
			$level->broadcastLevelEvent($pos, 2001, Block::GRASS);
			$level->setBlock(new Vector3($x, $y - 1, $z), Block::get(Block::DIRT), true, false);
			$this->eatGrassBonus();
		}
	}

	/**
	 * Sheep::eatGrassBonus (mob vtable +0x288) - regrow the wool.
	 */
	private function eatGrassBonus(){
		if(method_exists($this->mob, "eatGrassBonus")){
			$this->mob->eatGrassBonus();
		}
	}

	/**
	 * EatBlockGoal::getEatAnimationTick() - read by Sheep::newServerAiStep.
	 *
	 * @return int
	 */
	public function getEatAnimationTick(){
		return $this->eatTimer;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "eat_block";
	}
}
