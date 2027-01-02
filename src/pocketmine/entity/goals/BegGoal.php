<?php

/*
 * BegGoal - PHP port of the MCPE 0.14.3 BegGoal (EntityAIBeg).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   BegGoal::canUse()                  addr 0x004d496c
 *   BegGoal::canContinueToUse()        addr 0x004d48cc
 *   BegGoal::tick()                    addr 0x004d4578
 *   BegGoal::start()                   addr 0x004b2190
 *   BegGoal::stop()                    addr 0x004a4328
 *   BegGoal::_playerHoldingInteresting addr 0x004d488c
 *   ctor(Wolf*)                        addr 0x004d4dec  (search range 8.0, no flags)
 *
 * Mob registration (decompiled Wolf ctor): BegGoal(wolf) at priority 9;
 * the 8.0 block range is hardcoded in the ctor and also passed by the
 * Wolf port.
 *
 * A wolf faces the nearest player within 8 blocks that holds a bone
 * (untamed wolves) or breeding food (Wolf::isBreedingItem, vtable
 * +0x384), tilting its head for 40 + rand(40) ticks while they keep
 * holding it. Deviations: Wolf::setInterested (the head-tilt data flag)
 * and Wolf::isBreedingItem are called through method_exists guards with
 * a raw/cooked meat fallback list; the binary ctor sets no required
 * control flags (kept).
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\item\Item;
use pocketmine\Player;

class BegGoal extends Goal{

	/** @var Creature */
	private $mob;
	/** @var float */
	private $range;
	/** @var Player|null */
	private $player = null;
	/** @var int */
	private $lookTime = 0;

	/**
	 * @param Creature $mob
	 * @param float    $range
	 */
	public function __construct(Creature $mob, $range = 8.0){
		$this->mob = $mob;
		$this->range = (float) $range;
		// NOTE: the decompiled ctor sets no required control flags.
	}

	public function canUse(){
		$player = $this->findNearestPlayer();
		if($player === null){
			return false;
		}

		if(!$this->playerHoldingInteresting($player)){
			return false;
		}

		$this->player = $player;
		return true;
	}

	public function canContinueToUse(){
		$player = $this->player;

		if($player === null or $player->closed or !$player->isAlive()){
			return false;
		}

		if($this->mob->distanceSquared($player) > $this->range * $this->range){
			return false;
		}

		if($this->lookTime <= 0){
			return false;
		}

		return $this->playerHoldingInteresting($player);
	}

	public function start(){
		if(method_exists($this->mob, "setInterested")){
			$this->mob->setInterested(true); // Wolf::setInterested(1)
		}

		$this->lookTime = mt_rand(0, 39) + 40;
	}

	public function stop(){
		if(method_exists($this->mob, "setInterested")){
			$this->mob->setInterested(false); // Wolf::setInterested(0)
		}

		$this->player = null;
	}

	public function tick(){
		$player = $this->player;
		if($player === null or $player->closed or !$player->isAlive()){
			return;
		}

		// look at the player's head
		$this->mob->getLookControl()->setLookAt(
			$player->x,
			$player->y + $player->getEyeHeight(),
			$player->z,
			10.0,
			10.0
		);

		$this->lookTime = $this->lookTime - 1;
	}

	/**
	 * @return Player|null
	 */
	private function findNearestPlayer(){
		$best = null;
		$bestDistSq = $this->range * $this->range;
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

	/**
	 * BegGoal::_playerHoldingInteresting(Player*) - a bone tempts an
	 * untamed wolf, breeding food tempts everyone else.
	 *
	 * @param Player $player
	 *
	 * @return bool
	 */
	private function playerHoldingInteresting(Player $player){
		$item = $player->getInventory()->getItemInHand();

		if($item === null or (int) $item->getId() === 0){
			return false;
		}

		$tamed = method_exists($this->mob, "isTamed") && $this->mob->isTamed();
		if(!$tamed and (int) $item->getId() === Item::BONE){
			return true;
		}

		if(method_exists($this->mob, "isBreedingItem")){
			return (bool) $this->mob->isBreedingItem($item);
		}

		// Wolf::isBreedingItem fallback - wolf's favorite meats (raw/cooked)
		return in_array((int) $item->getId(), [
			Item::RAW_PORKCHOP,
			Item::COOKED_PORKCHOP,
			Item::RAW_BEEF,
			Item::RAW_CHICKEN,
			Item::COOKED_CHICKEN,
			Item::RAW_RABBIT,
			Item::COOKED_RABBIT
		], true);
	}

	public function appendDebugInfo(&$builder){
		$builder .= "beg";
	}
}
