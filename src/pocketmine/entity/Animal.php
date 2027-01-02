<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___/     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\level\particle\HappyVillagerParticle;
use pocketmine\math\Vector3;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\Player;
use pocketmine\Server;

abstract class Animal extends Creature implements Ageable{

	public function initEntity(){
		parent::initEntity();
		if($this->getDataProperty(self::DATA_AGEABLE_FLAGS) === null){
			$this->setDataProperty(self::DATA_AGEABLE_FLAGS, self::DATA_TYPE_BYTE, 0);
		}

		/*
		 * AgableMob::mAge persists in the Age tag; a saved baby (age < 0)
		 * must come back as a baby, and the synched AGEABLE_FLAGS bit is
		 * the only client-side baby marker, so re-set it on load.
		 */
		if(isset($this->namedtag->Age)){
			$this->setAge((int) $this->namedtag["Age"]);
		}
		if($this->growingAge < 0){
			$this->setDataFlag(self::DATA_AGEABLE_FLAGS, self::DATA_FLAG_BABY, true);
		}
	}

	public function saveNBT(){
		parent::saveNBT();
		if($this->growingAge !== 0){
			$this->namedtag->Age = new \pocketmine\nbt\tag\IntTag("Age", $this->growingAge);
		}else{
			unset($this->namedtag->Age);
		}
	}

	public function isBaby(){
		return $this->growingAge < 0 or $this->getDataFlag(self::DATA_AGEABLE_FLAGS, self::DATA_FLAG_BABY);
	}

	/**
	 * The item ids this animal falls in love with (Animal::isFoodItem /
	 * the food TemptGoal is registered with). Override for species that
	 * eat something else; null = not breedable.
	 *
	 * @return int[]|null
	 */
	public function getBreedingFood(){
		return null;
	}

	/**
	 * Feeding the animal its breeding food: adults fall in love
	 * (AgableMob::setInLove), babies grow 10% of the remaining age
	 * (AgableMob::addGrowth) like vanilla.
	 *
	 * @param Player $player feeder, used for the creative-mode check
	 *
	 * @return bool true when the item was eaten
	 */
	public function feed(Player $player){
		if($this->getAge() < 0){
			//vanilla AgableMob::addGrowth: age += 24000 * 0.1
			$this->setAge(min(0, $this->getAge() + 2400));
			$this->spawnFedParticles();
			return true;
		}

		if($this->getAge() !== 0 or $this->isInLove()){
			//breed cooldown still running, or already in love
			return false;
		}

		$this->setInLove(true);
		$this->inLoveTicks = 0;
		$this->spawnFedParticles();
		return true;
	}

	/**
	 * The happy-villager (green sparkle) burst vanilla plays while an
	 * animal eats / a baby is fed.
	 */
	protected function spawnFedParticles(){
		for($i = 0; $i < 7; ++$i){
			$this->getLevel()->addParticle(new HappyVillagerParticle(new Vector3(
				$this->x + (mt_rand(0, 1000) / 1000 - 0.5) * 0.6,
				$this->y + 0.5 + mt_rand(0, 1000) / 1000,
				$this->z + (mt_rand(0, 1000) / 1000 - 0.5) * 0.6
			)));
		}
	}

	/**
	 * Consumes one piece of the held breeding item - creative players
	 * keep their items, like vanilla.
	 *
	 * @param Player $player
	 */
	protected function consumeHeldItem(Player $player){
		if($player->isCreative()){
			return;
		}

		$inv = $player->getInventory();
		$item = $inv->getItemInHand();
		$item->setCount($item->getCount() - 1);
		if($item->getCount() <= 0){
			$item = ItemItem::get(ItemItem::AIR, 0, 1);
		}
		$inv->setItemInHand($item);
	}

	public function onRightClick(Player $player, \pocketmine\item\Item $item){
		$food = $this->getBreedingFood();
		if($food !== null and in_array($item->getId(), $food, true) and $this->feed($player)){
			$this->consumeHeldItem($player);

			// the mob eats: the eat-particle EntityEvent (10) like sheep
			$pk = new EntityEventPacket();
			$pk->eid = $this->getId();
			$pk->event = EntityEventPacket::EAT_GRASS_ANIMATION;
			Server::broadcastPacket($this->hasSpawned, $pk);
			return true;
		}

		return false;
	}
}
