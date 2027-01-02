<?php

/*
 * TemptGoal - PHP port of the MCPE 0.14.3 TemptGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   TemptGoal::canUse()             addr 0x004d08a8
 *   TemptGoal::canContinueToUse()   addr 0x004c98b0
 *   TemptGoal::tick()               addr 0x004d4400
 *   TemptGoal::start()               addr 0x004d6780
 *   TemptGoal::stop()                addr 0x004d66f8
 *   TemptGoal::isRunning()           addr 0x004d61bc
 *   ctor(PathfinderMob&, float, std::vector<short>, bool) addr 0x004d60f8
 *
 * Mob registrations (decompiled ctors):
 *   Cow:        TemptGoal(mob, 1.25f, [wheat], false)            at priority 4
 *   Sheep:      TemptGoal(mob, 1.2f,  [wheat], false)            at priority 4
 *   Pig:        TemptGoal(mob, 1.2f,  [carrot, potato, beetroot], false) at 4
 *   Chicken:    TemptGoal(mob, 1.0f,  [wheat/melon/pumpkin/beetroot seeds], false) at 4
 *   Ocelot:     TemptGoal(mob, 0.6f,  [raw cod, raw salmon], true) at 3
 *   Rabbit:     TemptGoal(mob, 1.0f,  [carrot, golden carrot, dandelion], false) at 3
 *
 * The mob follows the nearest player within 10 blocks holding one of the
 * tempting item ids. While farther than 2.5 blocks (6.25 squared) the path
 * is recomputed every 8-11 ticks, closer than that the navigation stops
 * and the mob only looks at the player. When scaredByPlayerMovement is
 * set (ocelots) the goal also breaks off when the player moves more than
 * 0.1 blocks or rotates more than 5 degrees from the snapshot taken in
 * start(). Deviation: the Level entity-unique-id temporary pointers of
 * the binary are direct Player references here.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class TemptGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $speed;
	/** @var int[] tempting item ids */
	private $items;
	/** @var bool */
	private $scaredByMovement;
	/** @var Player|null */
	private $tempter = null;
	/** @var bool */
	private $isRunning = false;
	/** @var int ticks that must pass before tempting again after stop() */
	private $cooldown = 0;
	/** @var int */
	private $delayCounter = 0;
	/** @var float */
	private $targetX = 0.0;
	/** @var float */
	private $targetY = 0.0;
	/** @var float */
	private $targetZ = 0.0;
	/** @var float */
	private $targetPitch = 0.0;
	/** @var float */
	private $targetYaw = 0.0;
	/** @var bool */
	private $avoidWaterSaved = false;

	/**
	 * @param Creature $mob
	 * @param float    $speed
	 * @param int[]    $items array of tempting item ids
	 * @param bool     $scaredByMovement
	 */
	public function __construct(Creature $mob, $speed, array $items, $scaredByMovement = false){
		$this->mob = $mob;
		$this->speed = (float) $speed;
		$this->items = [];
		foreach($items as $id){
			$this->items[] = (int) $id;
		}
		$this->scaredByMovement = (bool) $scaredByMovement;
		$this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
	}

	public function canUse(){
		if($this->cooldown > 0){
			$this->cooldown--;
			return false;
		}

		$this->tempter = $this->findNearestPlayer();

		if($this->tempter !== null){
			$item = $this->tempter->getInventory()->getItemInHand();
			if($item !== null and in_array((int) $item->getId(), $this->items, true)){
				$this->mob->setPersistent();
				return true;
			}
		}
		return false;
	}

	/**
	 * Level::getNearestPlayer(mob, 10.0) equivalent.
	 *
	 * @return Player|null
	 */
	private function findNearestPlayer(){
		$best = null;
		$bestDistSq = 100.0; // 10.0 blocks squared
		foreach($this->mob->getLevel()->getPlayers() as $player){
			if(!$player->isOnline() or !$player->isAlive()){
				continue;
			}
			$distSq = $player->distanceSquared($this->mob);
			if($distSq < $bestDistSq){
				$bestDistSq = $distSq;
				$best = $player;
			}
		}
		return $best;
	}

	public function canContinueToUse(){
		if($this->scaredByMovement){
			if($this->tempter === null or $this->tempter->closed or !$this->tempter->isAlive()){
				return false;
			}

			$distSq = $this->tempter->distanceSquared($this->mob);

			if($distSq < 36.0){ // within 6 blocks - the player must stay calm
				$movedSq = ($this->tempter->x - $this->targetX) ** 2 + ($this->tempter->y - $this->targetY) ** 2 + ($this->tempter->z - $this->targetZ) ** 2;
				if($movedSq > 0.01){
					return false;
				}
				if(abs($this->tempter->pitch - $this->targetPitch) > 5.0){
					return false;
				}
				if(abs($this->tempter->yaw - $this->targetYaw) > 5.0){
					return false;
				}
			}else{
				$this->targetX = $this->tempter->x;
				$this->targetY = $this->tempter->y;
				$this->targetZ = $this->tempter->z;
			}

			$this->targetPitch = $this->tempter->pitch;
			$this->targetYaw = $this->tempter->yaw;
		}

		return $this->canUse();
	}

	public function start(){
		if($this->tempter !== null){
			$this->targetX = $this->tempter->x;
			$this->targetY = $this->tempter->y;
			$this->targetZ = $this->tempter->z;
			$this->targetPitch = $this->tempter->pitch;
			$this->targetYaw = $this->tempter->yaw;
		}

		$this->isRunning = true;

		$nav = $this->mob->getNavigation();
		$this->avoidWaterSaved = $nav->getAvoidWater();
		$nav->setAvoidWater(false);

		// PathfinderMob::setTempted - the SynchedEntityData flag flipped in the listing
		$this->mob->setTempted(true);
	}

	public function stop(){
		$this->tempter = null;
		$this->isRunning = false;
		$this->cooldown = 100;

		$nav = $this->mob->getNavigation();
		$nav->stop();
		$nav->setAvoidWater($this->avoidWaterSaved);

		$this->mob->setTempted(false);
	}

	public function tick(){
		$this->delayCounter--;

		if($this->tempter === null or $this->tempter->closed or !$this->tempter->isAlive()){
			return;
		}

		$this->mob->getLookControl()->setLookAtEntity($this->tempter, 30.0, 10.0);

		$dx = $this->tempter->x - $this->mob->x;
		$dy = $this->tempter->y - $this->mob->y;
		$dz = $this->tempter->z - $this->mob->z;
		$distSq = $dx * $dx + $dy * $dy + $dz * $dz;

		if($distSq >= 6.25){ // farther than 2.5 blocks - walk to the player
			if($this->delayCounter > 0){
				return;
			}
			$this->mob->getNavigation()->moveTo($this->tempter->x, $this->tempter->y, $this->tempter->z, $this->speed);
			$this->delayCounter = mt_rand(0, 3) + 8;
		}else{
			// close enough - just stand there and look interested
			$this->mob->getNavigation()->stop();
		}
	}

	/**
	 * @return bool
	 */
	public function isRunning(){
		return $this->isRunning;
	}

	public function appendDebugInfo(&$builder){
		$builder .= "tempt";
	}
}
