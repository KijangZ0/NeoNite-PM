<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| | | | | | | | |  __/_____| |  | |  __/
 * |_|   \___|\___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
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

namespace pocketmine\inventory;

use pocketmine\block\Block;
use pocketmine\item\Armor;
use pocketmine\item\enchantment\Enchantment;
use pocketmine\item\FilledMap;
use pocketmine\item\Item;
use pocketmine\item\Tool;
use pocketmine\level\Position;
use pocketmine\Player;
use pocketmine\Server;

class AnvilInventory extends TemporaryInventory{

	const TARGET = 0;
	const SACRIFICE = 1;
	const RESULT = 2;

	/** Vanilla 0.14.3 AnvilMenu caps the level cost at 0x27 (39) */
	const MAX_COST = 39;

	/**
	 * @var Item|null the result handed out by the last successful onResult
	 * that the client has not placed into its inventory yet.  The result
	 * itself lives in the player's floating inventory; this record is the
	 * logical key for recognising the client's follow-up placement packets
	 * (whose NBT bytes / window id / slot numbering differ between client
	 * versions) and for the settle-on-close fallback.
	 */
	private $pendingResult = null;


	public function __construct(Position $pos){
		parent::__construct(new FakeBlockMenu($this, $pos), InventoryType::get(InventoryType::ANVIL));
	}

	/**
	 * @return FakeBlockMenu
	 */
	public function getHolder(){
		return $this->holder;
	}

	public function getResultSlotIndex(){
		return self::RESULT;
	}

	/**
	 * @return Item|null
	 */
	public function getPendingResult(){
		return $this->pendingResult;
	}

	public function clearPendingResult(){
		$this->pendingResult = null;
	}

	public function processSlotChange(Transaction $transaction): bool{
		if($transaction->getSlot() === $this->getResultSlotIndex()){
			return false;
		}
		return true;
	}

	public function onSlotChange($index, $before, $send){
		//Do not send anvil slot updates to anyone. This will cause a client crash.
	}

	public function onClose(Player $who){
		$this->settlePendingResult($who);
		parent::onClose($who);

		$this->getHolder()->getLevel()->dropItem($this->getHolder()->add(0.5, 0.5, 0.5), $this->getItem(0));
		$this->getHolder()->getLevel()->dropItem($this->getHolder()->add(0.5, 0.5, 0.5), $this->getItem(1));
		$this->clear(0);
		$this->clear(1);
		$this->clear(2);
	}

	/**
	 * Last-resort delivery of an unclaimed anvil result: if the client never
	 * sent a placement we recognised, the result is still sitting in the
	 * player's floating inventory - move it into the real inventory (or drop
	 * it as an entity when full) exactly once, so it can neither vanish nor
	 * duplicate.
	 *
	 * @param Player $who
	 */
	public function settlePendingResult(Player $who){
		if($this->pendingResult === null){
			return;
		}

		$pending = $this->pendingResult;
		$this->pendingResult = null;

		$floating = $who->getFloatingInventory();
		if($floating === null or !$floating->contains($pending)){
			//already delivered through a placement packet (or dropped)
			return;
		}

		$floating->removeItem($pending);

		$extra = $who->getInventory()->addItem($pending);
		if(count($extra) > 0){
			foreach($extra as $leftOver){
				$who->dropItem($leftOver);
			}
		}
	}

	/**
	 * The vanilla 0.14.3 anvil map combines (AnvilMenu::_createResult
	 * feeds the anvil slots into the recipe list): filled map + compass
	 * = locator map, + empty map = copy, + paper = zoom out.  All three
	 * cost zero XP levels and the material cost is 1 (compass, empty
	 * map) or 8 (paper).
	 *
	 * Pure validation like computeResult(); the only state it may touch
	 * is creating the zoomed map's saved data for "extend" (the result
	 * of that combine IS a new map).
	 *
	 * @param Item $target
	 * @param Item $sacrifice
	 * @param Item $claimed
	 *
	 * @return array|null ["result" => Item, "cost" => int, "materialCost" => int, "deliver" => Item|null]
	 */
	protected function computeMapCombine(Item $target, Item $sacrifice, Item $claimed){
		if(!($target instanceof FilledMap) or $sacrifice->getId() === Item::AIR){
			return null;
		}

		if($claimed->getId() !== Item::FILLED_MAP){
			return null;
		}

		$mapId = $target->getMapId();
		if($mapId === -1){
			return null;
		}

		/*
		 * The claimed item is the client's own computation.  Its map id
		 * must match the target's (the client clones the item NBT), but
		 * a claim that arrives without any NBT is tolerated too - the
		 * server's own item is delivered in that case.
		 */
		$claimedId = $claimed->getMapId();
		if($claimedId !== -1 and $claimedId !== $mapId){
			return null;
		}
		$claimedHasNbt = $claimedId !== -1;

		if($sacrifice->getId() === Item::COMPASS){
			//vanilla MapUpgradingRecipe::matches: data exists, not a
			//locator yet; assemble() returns the map + the display flag
			$data = $target->getMapInfo(Server::getInstance()->getMapManager());
			if($data === null or $target->isLocator()){
				return null;
			}
			if($claimed->getCount() !== 1){
				return null;
			}

			/*
			 * The client writes its OWN display tag into the claim (its
			 * .rodata string, unreadable from the reconstruction), so the
			 * claim's bytes are delivered whenever the client actually
			 * ADDED a tag to the map it cloned - whatever that tag is
			 * called.  A claim that added nothing (or arrived without
			 * NBT) gets the server's copy, which carries both known tag
			 * names.  Never reject on the claim's tag - that rejected
			 * every real client take.
			 */
			$result = clone $target;
			$result->setCount(1);
			$result->setLocator();

			$targetTag = $target->getNamedTag();
			$claimedTag = $claimed->getNamedTag();
			$clientAddedFlag = $claimedTag !== null
				and ($targetTag === null or $claimedTag->getCount() > $targetTag->getCount());

			$deliver = ($claimedHasNbt and $clientAddedFlag) ? null : $result;

			return ["result" => $result, "cost" => 0, "materialCost" => 1, "deliver" => $deliver];
		}

		if($sacrifice->getId() === Item::EMPTY_MAP){
			/*
			 * vanilla MapCloningRecipe::assemble: the source NBT cloned
			 * onto a stack of (empty maps + 1).  The anvil's sacrifice is
			 * a single container slot however large the stack inside it
			 * (AnvilMenu adds it with ONE addItemToFirstEmptySlot call,
			 * and assemble counts SLOTS), so the result count is always 2
			 * there.
			 */
			if($claimed->getCount() !== 2){
				return null;
			}

			$result = clone $target;
			$result->setCount(2);

			$deliver = $claimedHasNbt ? null : $result;

			return ["result" => $result, "cost" => 0, "materialCost" => 1, "deliver" => $deliver];
		}

		if($sacrifice->getId() === Item::PAPER){
			//vanilla MapExtendingRecipe: scale + 1.  The client's own
			//result item still carries the old map id plus the
			//map_scaling marker (its saved data is re-bound afterwards
			//by MapItem::onCraftedBy); the server builds the zoomed map
			//straight away and delivers its own item.
			$manager = Server::getInstance()->getMapManager();
			$data = $target->getMapInfo($manager);
			if($data === null or $data->scale >= 4){
				return null;
			}
			if($claimed->getCount() !== 1){
				return null;
			}

			$newMap = $manager->createMapAt($data->xCenter, $data->zCenter, $data->scale + 1, $data->dimension);

			$deliver = Item::get(Item::FILLED_MAP, $target->getDamage(), 1);
			if($deliver instanceof FilledMap){
				$deliver->setMapId($newMap->mapId);
				if($target->isLocator()){
					$deliver->setLocator(); //the assemble() clone keeps the flag
				}
			}

			return ["result" => $deliver, "cost" => 0, "materialCost" => 8, "deliver" => $deliver];
		}

		return null;
	}

	/**
	 * Pure anvil computation: validate the pairing and the client's claimed
	 * result against vanilla rules.  No state is mutated and no XP is charged.
	 *
	 * @param Player $player
	 * @param Item   $target
	 * @param Item   $sacrifice
	 * @param Item   $claimed
	 *
	 * @return array|null ["result" => Item, "cost" => int, "materialCost" => int]
	 */
	public function computeResult(Player $player, Item $target, Item $sacrifice, Item $claimed){
		if($target->getId() === Item::AIR or $claimed->getId() === Item::AIR){
			return null;
		}

		/*
		 * Map combines come first: vanilla runs the whole recipe list
		 * when the left slot holds a filled map and charges nothing,
		 * so the repair/rename logic below never sees them.
		 */
		$mapCombine = $this->computeMapCombine($target, $sacrifice, $claimed);
		if($mapCombine !== null){
			return $mapCombine;
		}

		$cost = $target->getRepairCost();
		$extra = 0;          //rename / repair / enchant charges
		$materialCost = 0;   //units consumed from the sacrifice slot
		$renameOnly = false; //vanilla bVar23: renaming an already-named item is always allowed (cost capped)

		$result = clone $target; //vanilla clones the whole left stack into the result

		if($sacrifice->getId() !== Item::AIR){
			$cost += $sacrifice->getRepairCost();

			if($this->isDamageable($result) and $this->isRepairMaterial($target, $sacrifice)){
				/*
				 * Material repair (Item::isValidRepairItem branch): each
				 * unit of the material restores 25% of the maximum
				 * durability, capped at full repair.
				 */
				$max = $this->getMaxDurability($result);
				$per = ($max << 14) >> 16; //vanilla: (maxDamage << 14) >> 16 == max/4
				$damage = (int) $result->getDamage();
				if($per > 0 and $damage > 0){
					$used = 0;
					while($damage > 0 and $used < $sacrifice->getCount()){
						$damage = max(0, $damage - min($damage, $per));
						++$used;
					}
					if($used > 0){
						$result->setDamage($damage);
						$materialCost = $used;
						$extra += $used;
					}
				}
			}elseif($sacrifice->getId() === Item::ENCHANTED_BOOK){
				//Enchanted book: merge its enchantments onto the result, half weight
				$materialCost = $sacrifice->getCount();
				$extra += $this->combineEnchantments($target, $sacrifice, $result, true);
			}elseif($sacrifice->getId() === $target->getId() and $this->isDamageable($result)){
				/*
				 * Combining two of the same item: the result keeps
				 * (remaining uses of both) - 12% of max durability.
				 */
				$leftMax = $this->getMaxDurability($target);
				$rightMax = $this->getMaxDurability($sacrifice);
				$newDamage = $leftMax - (($rightMax - (int) $sacrifice->getDamage())
					+ intdiv($leftMax * 12, 100)
					+ ($leftMax - (int) $target->getDamage()));
				$newDamage = max(0, $newDamage);
				if($newDamage < (int) $result->getDamage()){
					$result->setDamage($newDamage);
				}
				$materialCost = $sacrifice->getCount();
				$extra += 2;
				//Same-type items also merge their enchantments (vanilla flows this path into combineEnchantedItems too)
				$extra += $this->combineEnchantments($target, $sacrifice, $result, false);
			}else{
				//Incompatible pairing - vanilla nulls the result
				return null;
			}
		}

		/*
		 * Rename.  The typed name is only known from the claimed output:
		 * a name that differs from the target's current (custom) name
		 * costs 1 level, like vanilla.
		 */
		$hadCustomName = $target->hasCustomName();
		$claimedName = $claimed->hasCustomName() ? $claimed->getCustomName() : "";
		if($claimedName !== ($hadCustomName ? $target->getCustomName() : "")){
			if($claimedName === ""){
				$result->clearCustomName();
			}else{
				$result->setCustomName($claimedName);
			}
			$renameOnly = ($hadCustomName and $extra === 0);
			++$extra;
		}

		if($extra < 1){
			//Vanilla nulls the result when the inputs contribute nothing
			return null;
		}

		$cost += $extra;

		if($renameOnly){
			if($cost > self::MAX_COST){
				$cost = self::MAX_COST;
			}
		}elseif($cost > self::MAX_COST and !$player->isCreative()){
			return null;
		}

		//Every operation bumps the result's base repair cost
		$result->setRepairCost(max($target->getRepairCost(), $sacrifice->getId() !== Item::AIR ? $sacrifice->getRepairCost() : 0) * 2 + 1);

		//Validate the claimed result against the server's computation
		if($claimed->getId() !== $result->getId()
			or $claimed->getCount() !== $result->getCount()
			or (int) $claimed->getDamage() !== (int) $result->getDamage()
			or !$this->enchantmentsEqual($claimed, $result)
		){
			return null;
		}

		return ["result" => $result, "cost" => $cost, "materialCost" => $materialCost];
	}

	/**
	 * Handle the client taking the anvil result.  The 0.14-1.1 clients run
	 * the whole anvil logic locally (libminecraftpe AnvilMenu::_createResult)
	 * and tell us the outcome via a CraftingEventPacket on window 255; what
	 * arrives in $claimed is the client's own computed result item.
	 *
	 * The server re-computes the result from its own view of the input
	 * slots (same vanilla rules) and validates the claim against it
	 * (id/count/damage/enchantments must match; the typed name is read
	 * from the claim, the server cannot know it otherwise).  The result
	 * is then handed out as the CLIENT's item through the floating
	 * inventory: the follow-up ContainerSetSlot transactions byte-compare
	 * NBT against the client's own serialization, and a server-rebuilt
	 * clone can differ (ench list key layout, tag order, RepairCost
	 * placement) - the mismatch made the take fail verification, so the
	 * item vanished from the inventory and dropped on the ground later.
	 *
	 * @param Player $player
	 * @param Item   $claimed
	 *
	 * @return bool
	 */
	public function onResult(Player $player, Item $claimed) : bool{
		$target = $this->getItem(self::TARGET);
		$sacrifice = $this->getItem(self::SACRIFICE);

		$computed = $this->computeResult($player, $target, $sacrifice, $claimed);
		if($computed === null){
			return false;
		}
		$cost = $computed["cost"];
		$materialCost = $computed["materialCost"];

		/*
		 * Every failure check happens BEFORE the first mutation, so a
		 * rejected take leaves the anvil and the player exactly as they
		 * were (a full floating inventory or a cancelled XP change must
		 * not eat the inputs).
		 */
		$survival = !$player->getServer()->allowInventoryCheats and !$player->isCreative();
		if($survival and !$player->getFloatingInventory()->canAddItem($claimed)){
			return false;
		}

		//Charge the level cost
		if(!$player->isCreative()){
			if($player->getXpLevel() < $cost){
				return false;
			}
			if(!$player->takeXpLevel($cost)){ //a plugin cancelled the XP change
				return false;
			}
		}

		//Consume the inputs
		$this->clear(self::TARGET);
		if($sacrifice->getId() !== Item::AIR){
			$left = $sacrifice->getCount() - max(1, $materialCost);
			if($left > 0){
				$sac = clone $sacrifice;
				$sac->setCount($left);
				$this->setItem(self::SACRIFICE, $sac, false);
			}else{
				$this->clear(self::SACRIFICE);
			}
		}

		/*
		 * Hand out the result through the floating inventory as the
		 * CLIENT's item (validated above): a follow-up ContainerSetSlot
		 * whose bytes match settles through the normal transaction path.
		 * The pending record covers the clients whose follow-up differs
		 * (NBT byte order, window id or slot numbering): Player::
		 * settlePendingAnvilResult recognises the placement logically,
		 * and AnvilInventory::settlePendingResult is the last-resort
		 * delivery when no placement is recognised at all.
		 *
		 * The map zoom-out ("extend") is the one combine whose real
		 * result is a DIFFERENT item than the client computed (a fresh
		 * map id), so it delivers the server's item through that
		 * last-resort path by design.
		 */
		if($survival){
			//parens matter: `and` binds looser than `?:` in PHP
			$deliver = (isset($computed["deliver"]) and $computed["deliver"] instanceof Item) ? $computed["deliver"] : $claimed;
			$this->pendingResult = clone $deliver;
			$player->getFloatingInventory()->addItem($deliver);
		}

		return true;
	}

	/**
	 * Backwards-compatible alias.
	 *
	 * @param Player $player
	 * @param Item   $resultItem
	 *
	 * @return bool
	 */
	public function onRename(Player $player, Item $resultItem) : bool{
		return $this->onResult($player, $resultItem);
	}

	/**
	 * Port of EnchantUtils::combineEnchantedItems (0.14.3): apply the source
	 * item's enchantments onto the result with the vanilla merge rules
	 * (same level -> +1, otherwise the higher one, capped at the enchant's
	 * max level; incompatible enchantments are skipped) and return the
	 * resulting cost increase (level increases weighted by enchantment
	 * rarity, halved when merging from a book).
	 *
	 * @param Item $target  the item whose enchantments the result started from
	 * @param Item $source  the item/book being merged in
	 * @param Item $result  modified in place
	 * @param bool $book    true when merging from an enchanted book
	 *
	 * @return int cost added
	 */
	private function combineEnchantments(Item $target, Item $source, Item $result, bool $book) : int{
		if(!$source->hasEnchantments()){
			return 0;
		}

		$before = $this->enchantmentValue($target, $book);
		$enchants = $this->getEnchantmentMap($result);
		$isBook = $result->getId() === Item::ENCHANTED_BOOK;

		foreach($this->getEnchantmentMap($source) as $id => $level){
			if(!$isBook and !$this->canApplyTo($result, $id)){
				continue; //vanilla applyEnchant: Enchant::canEnchant gate
			}
			if(isset($enchants[$id])){
				$max = Enchantment::getEnchantMaxLevel($id);
				if($enchants[$id] < $max){
					$enchants[$id] = ($enchants[$id] === $level) ? $enchants[$id] + 1 : max($enchants[$id], $level);
					if($enchants[$id] > $max){
						$enchants[$id] = $max;
					}
				}
			}elseif(!$this->isIncompatibleWithAny($id, array_keys($enchants))){
				$enchants[$id] = $level;
			}
		}

		$this->setEnchantmentMap($result, $enchants);

		return $this->enchantmentValue($result, $book) - $before;
	}

	/**
	 * Which enchantments an item accepts (same mapping as the enchanting
	 * table's EnchantmentLevelTable, mirroring vanilla Enchant::canEnchant).
	 *
	 * @param Item $item
	 * @param int  $id
	 *
	 * @return bool
	 */
	private function canApplyTo(Item $item, int $id) : bool{
		if($item->isArmor()){
			$allowed = [Enchantment::TYPE_ARMOR_PROTECTION, Enchantment::TYPE_ARMOR_FIRE_PROTECTION,
				Enchantment::TYPE_ARMOR_EXPLOSION_PROTECTION, Enchantment::TYPE_ARMOR_PROJECTILE_PROTECTION,
				Enchantment::TYPE_ARMOR_THORNS, Enchantment::TYPE_MINING_DURABILITY];
			if($item->isBoots()){
				$allowed[] = Enchantment::TYPE_ARMOR_FALL_PROTECTION;
			}
			if($item->isHelmet()){
				$allowed[] = Enchantment::TYPE_WATER_BREATHING;
				$allowed[] = Enchantment::TYPE_WATER_AFFINITY;
			}

			return in_array($id, $allowed, true);
		}

		if($item->isSword()){
			return in_array($id, [Enchantment::TYPE_WEAPON_SHARPNESS, Enchantment::TYPE_WEAPON_SMITE,
				Enchantment::TYPE_WEAPON_ARTHROPODS, Enchantment::TYPE_WEAPON_KNOCKBACK,
				Enchantment::TYPE_WEAPON_FIRE_ASPECT, Enchantment::TYPE_WEAPON_LOOTING,
				Enchantment::TYPE_MINING_DURABILITY], true);
		}

		if($item->getId() === Item::BOW){
			return in_array($id, [Enchantment::TYPE_BOW_POWER, Enchantment::TYPE_BOW_KNOCKBACK,
				Enchantment::TYPE_BOW_FLAME, Enchantment::TYPE_BOW_INFINITY], true);
		}

		if($item->getId() === Item::FISHING_ROD){
			return in_array($id, [Enchantment::TYPE_FISHING_FORTUNE, Enchantment::TYPE_FISHING_LURE], true);
		}

		if($item->isTool()){ //pickaxe, axe, shovel, hoe, shears, flint&steel
			return in_array($id, [Enchantment::TYPE_MINING_EFFICIENCY, Enchantment::TYPE_MINING_SILK_TOUCH,
				Enchantment::TYPE_MINING_FORTUNE, Enchantment::TYPE_MINING_DURABILITY], true);
		}

		return false;
	}

	/**
	 * @param int   $id
	 * @param int[] $others enchantment ids
	 *
	 * @return bool
	 */
	private function isIncompatibleWithAny(int $id, array $others) : bool{
		foreach($others as $other){
			if($this->enchantmentsConflict($id, $other)){
				return true;
			}
		}

		return false;
	}

	/**
	 * Vanilla incompatibility rules (same families as the enchanting table):
	 * the protection family, the damage family, and Silk Touch vs Fortune.
	 *
	 * @param int $a
	 * @param int $b
	 *
	 * @return bool
	 */
	private function enchantmentsConflict(int $a, int $b) : bool{
		if($a === $b){
			return false;
		}

		$protection = [Enchantment::TYPE_ARMOR_PROTECTION, Enchantment::TYPE_ARMOR_FIRE_PROTECTION,
			Enchantment::TYPE_ARMOR_FALL_PROTECTION, Enchantment::TYPE_ARMOR_EXPLOSION_PROTECTION,
			Enchantment::TYPE_ARMOR_PROJECTILE_PROTECTION];
		if(in_array($a, $protection, true) and in_array($b, $protection, true)){
			return true;
		}

		$damage = [Enchantment::TYPE_WEAPON_SHARPNESS, Enchantment::TYPE_WEAPON_SMITE, Enchantment::TYPE_WEAPON_ARTHROPODS];
		if(in_array($a, $damage, true) and in_array($b, $damage, true)){
			return true;
		}

		if(($a === Enchantment::TYPE_MINING_SILK_TOUCH and $b === Enchantment::TYPE_MINING_FORTUNE)
			or ($a === Enchantment::TYPE_MINING_FORTUNE and $b === Enchantment::TYPE_MINING_SILK_TOUCH)
		){
			return true;
		}

		return false;
	}

	/**
	 * ItemEnchants::getTotalValue: sum of level * rarity weight, weights
	 * halved (minimum 1) when merging from a book.
	 *
	 * @param Item $item
	 * @param bool $book
	 *
	 * @return int
	 */
	private function enchantmentValue(Item $item, bool $book) : int{
		$value = 0;
		foreach($this->getEnchantmentMap($item) as $id => $level){
			$weight = Enchantment::getEnchantWeight($id);
			if($book){
				$weight = max(1, intdiv($weight, 2));
			}
			$value += $level * $weight;
		}

		return $value;
	}

	/**
	 * @param Item $item
	 *
	 * @return int[] enchantment id => level
	 */
	private function getEnchantmentMap(Item $item) : array{
		$map = [];
		if($item->hasEnchantments()){
			foreach($item->getEnchantments() as $enchantment){
				$map[$enchantment->getId()] = $enchantment->getLevel();
			}
		}

		return $map;
	}

	/**
	 * @param Item  $item
	 * @param int[] $map enchantment id => level
	 */
	private function setEnchantmentMap(Item $item, array $map){
		$tag = $item->hasCompoundTag() ? $item->getNamedTag() : null;
		if($tag !== null and isset($tag->ench)){
			unset($tag->ench);
			$item->setNamedTag($tag);
		}

		foreach($map as $id => $level){
			$enchantment = Enchantment::getEnchantment($id);
			$enchantment->setLevel($level);
			$item->addEnchantment($enchantment);
		}
	}

	/**
	 * @param Item $a
	 * @param Item $b
	 *
	 * @return bool
	 */
	private function enchantmentsEqual(Item $a, Item $b) : bool{
		return $this->getEnchantmentMap($a) == $this->getEnchantmentMap($b);
	}

	/**
	 * @param Item $item
	 *
	 * @return bool
	 */
	private function isDamageable(Item $item) : bool{
		return ($item instanceof Tool or $item instanceof Armor) and $this->getMaxDurability($item) > 0;
	}

	/**
	 * @param Item $item
	 *
	 * @return int
	 */
	private function getMaxDurability(Item $item) : int{
		$max = $item->getMaxDurability();

		return is_int($max) ? $max : 0;
	}

	/**
	 * Vanilla Item::isValidRepairItem: the item that repairs this tool/armor
	 * piece.  Bows, shears and flint&steel have no material and can only be
	 * repaired by combining two of them.
	 *
	 * @param Item $target
	 * @param Item $material
	 *
	 * @return bool
	 */
	private function isRepairMaterial(Item $target, Item $material) : bool{
		if($target instanceof Armor){
			switch($target->getArmorTier()){
				case Armor::TIER_LEATHER:
					return $material->getId() === Item::LEATHER;
				case Armor::TIER_CHAIN:
				case Armor::TIER_IRON:
					return $material->getId() === Item::IRON_INGOT;
				case Armor::TIER_GOLD:
					return $material->getId() === Item::GOLD_INGOT;
				case Armor::TIER_DIAMOND:
					return $material->getId() === Item::DIAMOND;
			}

			return false;
		}

		if($target instanceof Tool){
			$tier = $target->isSword();
			if($tier === false){
				$tier = $target->isPickaxe();
			}
			if($tier === false){
				$tier = $target->isAxe();
			}
			if($tier === false){
				$tier = $target->isShovel();
			}
			if($tier === false){
				$tier = $target->isHoe();
			}

			if($tier !== false){
				switch($tier){
					case Tool::TIER_WOODEN:
						return $material->getId() === Block::PLANKS;
					case Tool::TIER_STONE:
						return $material->getId() === Block::COBBLESTONE;
					case Tool::TIER_IRON:
						return $material->getId() === Item::IRON_INGOT;
					case Tool::TIER_GOLD:
						return $material->getId() === Item::GOLD_INGOT;
					case Tool::TIER_DIAMOND:
						return $material->getId() === Item::DIAMOND;
				}
			}
		}

		return false;
	}

}
