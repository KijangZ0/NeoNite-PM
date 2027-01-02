<?php

/*
 * RaidGardenGoal - PHP port of the MCPE 0.14.3 RaidGardenGoal
 * (EntityAIRaidGarden).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RaidGardenGoal::canUse()          addr 0x0050dc04
 *   RaidGardenGoal::canContinueToUse() addr 0x0050dc2c
 *   RaidGardenGoal::tick()            addr 0x005365d0
 *   RaidGardenGoal::isValidTarget()   addr 0x00526170
 *   MoveToBlockGoal base ctor args recovered from the Rabbit ctor:
 *     MoveToBlockGoal(mob, 0.7f speed, 16 range, 0.8f reach)
 *
 * Registration (decompiled Rabbit ctor): at priority 5 (base goal of
 * size 0x3c with the rabbit pointer stored at +0x34).
 *
 * A rabbit that still "wants more food" (fewer than 6 carrots eaten)
 * searches for a farmland block with a grown crop (carrot, potato or
 * beetroot) every 200-399 ticks, walks to it, looks at the crop, eats
 * it down one growth step at a time (destroying the final stage) and
 * finally calls Rabbit::eatCarrot (carrotTicks 40, carrotsEaten++).
 * Deviation: PocketMine's Rabbit class has no wantsMoreFood/readyToEat/
 * eatCarrot API, so the goal keeps the same counters locally when the
 * mob does not provide them (identical behavior for one goal instance).
 */

namespace pocketmine\entity\goals;

use pocketmine\block\Block;
use pocketmine\entity\Creature;
use pocketmine\level\particle\DestroyBlockParticle;
use pocketmine\math\Vector3;

class RaidGardenGoal extends MoveToBlockGoal{

	/** @var Creature */
	private $rabbit;
	/** @var bool the wantToRaidGarden flag stored at goal+0x38 */
	private $wantsToRaidGarden = false;
	/** @var int local fallback for Rabbit's carrotTicks (+0xd30) */
	private $carrotTicks = 0;
	/** @var int local fallback for Rabbit's carrotsEaten counter (+0xd34) */
	private $carrotsEaten = 0;

	/**
	 * @param Creature $mob
	 */
	public function __construct(Creature $mob){
		parent::__construct($mob, 0.7, 16);
		$this->rabbit = $mob;
	}

	public function canUse(){
		if($this->searchDelay < 1){
			$this->wantsToRaidGarden = $this->wantsMoreFood();
		}

		if($this->searchDelay < 1){
			$this->searchDelay = mt_rand(0, 199) + 200;

			$found = $this->findNearestBlock();
			if($found !== null){
				$this->targetBlock = $found;
				return true;
			}
			return false;
		}

		$this->searchDelay = $this->searchDelay - 1;
		return false;
	}

	public function canContinueToUse(){
		if(!$this->wantsMoreFood()){
			return false;
		}

		if($this->targetBlock === null){
			return false;
		}

		return $this->isTargetBlock($this->rabbit->getLevel(), $this->targetBlock->x, $this->targetBlock->y, $this->targetBlock->z);
	}

	public function tick(){
		parent::tick();

		if($this->targetBlock === null){
			return;
		}

		// look at the crop on top of the target block
		$this->rabbit->getLookControl()->setLookAt(
			$this->targetBlock->x + 0.5,
			$this->targetBlock->y + 1.0,
			$this->targetBlock->z + 0.5,
			10.0,
			10.0
		);

		if(!$this->isReachedTarget()){
			return;
		}

		if($this->readyToEat() and $this->wantsMoreFood()){
			$x = (int) $this->targetBlock->x;
			$y = (int) $this->targetBlock->y;
			$z = (int) $this->targetBlock->z;
			$level = $this->rabbit->getLevel();

			// re-validate the farmland + crop like isValidTarget does
			if($this->isTargetBlock($level, $x, $y, $z)){
				$cropId = $level->getBlockIdAt($x, $y + 1, $z);
				$cropAge = $level->getBlockDataAt($x, $y + 1, $z);

				if($cropAge === 0){
					// last stage eaten - destroy the crop
					$level->setBlock(new Vector3($x, $y + 1, $z), Block::get(Block::AIR), true, false);
				}else{
					$level->setBlock(new Vector3($x, $y + 1, $z), Block::get($cropId, $cropAge - 1), true, false);
				}

				$pos = new Vector3($x + 0.5, $y + 1.0, $z + 0.5);
				$block = Block::get($cropId, $cropAge);
				for($i = 0; $i < 40; $i++){
					$this->rabbit->getLevel()->addParticle(new DestroyBlockParticle($pos, $block));
				}

				$this->eatCarrot();
				return;
			}
		}

		$this->searchDelay = 10;
	}

	/**
	 * MoveToBlockGoal::isValidTarget - farmland below with a carrot,
	 * potato or beetroot crop in a grown stage (data != 0) on top.
	 *
	 * @param \pocketmine\level\Level $level
	 * @param int                     $x
	 * @param int                     $y
	 * @param int                     $z
	 *
	 * @return bool
	 */
	protected function isTargetBlock($level, $x, $y, $z){
		if($level->getBlockIdAt($x, $y, $z) !== Block::FARMLAND){
			return false;
		}

		$cropId = $level->getBlockIdAt($x, $y + 1, $z);
		if($cropId !== Block::CARROT_BLOCK and $cropId !== Block::POTATO_BLOCK and $cropId !== Block::BEETROOT_BLOCK){
			return false;
		}

		return $level->getBlockDataAt($x, $y + 1, $z) !== 0;
	}

	/**
	 * Rabbit::wantsMoreFood (fewer than 6 carrots eaten).
	 *
	 * @return bool
	 */
	private function wantsMoreFood(){
		if(method_exists($this->rabbit, "wantsMoreFood")){
			return (bool) $this->rabbit->wantsMoreFood();
		}
		return $this->carrotsEaten < 6;
	}

	/**
	 * Rabbit::readyToEat (carrotTicks <= 1).
	 *
	 * @return bool
	 */
	private function readyToEat(){
		if(method_exists($this->rabbit, "readyToEat")){
			return (bool) $this->rabbit->readyToEat();
		}
		if($this->carrotTicks > 0){
			$this->carrotTicks = $this->carrotTicks - 1; // Rabbit::newServerAiStep decrements it
		}
		return $this->carrotTicks <= 1;
	}

	/**
	 * Rabbit::eatCarrot - carrotTicks = 40, carrotsEaten++.
	 */
	private function eatCarrot(){
		if(method_exists($this->rabbit, "eatCarrot")){
			$this->rabbit->eatCarrot();
		}else{
			$this->carrotTicks = 40;
			$this->carrotsEaten = $this->carrotsEaten + 1;
		}
	}

	public function appendDebugInfo(&$builder){
		$builder .= "raid_garden";
	}
}
