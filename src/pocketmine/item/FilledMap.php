<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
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

namespace pocketmine\item;

use pocketmine\level\map\MapDecoration;
use pocketmine\level\map\MapInfo;
use pocketmine\level\map\MapManager;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\Player;

/**
 * Filled map, item id 358 (0.14.3 MapItem, "map_filled").
 *
 * The item links to its map data through NBT on the item itself:
 *
 *  - "map_uuid", a STRING tag holding the 64-bit map id in decimal.
 *    This is the 0.14.3 form: MapItem::getMapId() parses the decimal
 *    string back into the id (symbol MapItem::TAG_MAP_UUID), and
 *    MapItem::setItemInstanceInfo() writes it.
 *  - "map_name_index", an INT tag with the same id. Newer builds of
 *    the client family read this one; carrying both keeps the item
 *    meaningful on every protocol this server speaks.
 *
 * An optional "Decorations" ListTag of compounds, the vanilla
 * tickCarriedBy() marker list, adds static icons drawn from the item
 * itself; each entry is {id: Long, x: Float, yaw: Float, z: Float,
 * type: Byte, label: String} in world coordinates.
 *
 * Filled maps never stack (every copy is its own map).
 */
class FilledMap extends Item{

	/** @var string decimal string form of the map id, 0.14.3 wire/tag form */
	const TAG_MAP_UUID = "map_uuid";

	/** @var string int form of the map id used by later builds */
	const TAG_MAP_NAME_INDEX = "map_name_index";

	/** @var string ListTag of static decoration compounds on the item */
	const TAG_DECORATIONS = "Decorations";

	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::FILLED_MAP, $meta, $count, "Map");
	}

	public function getMaxStackSize() : int{
		//0.14.3 maps stack: MapCloningRecipe::assemble() builds its
		//copies as ONE ItemInstance of count (empty maps + 1)
		return 64;
	}

	/**
	 * The map id this item points at, or -1 when it carries none
	 * (vanilla MapItem::getMapId returns -1,-1 for that case).
	 *
	 * @return int
	 */
	public function getMapId(){
		$tag = $this->getNamedTag();
		if($tag === null){
			return -1;
		}

		if(isset($tag->{self::TAG_MAP_UUID}) and $tag->{self::TAG_MAP_UUID} instanceof StringTag){
			$id = (int) $tag->{self::TAG_MAP_UUID}->getValue();
			if($id !== 0){
				return $id;
			}
		}

		if(isset($tag->{self::TAG_MAP_NAME_INDEX}) and $tag->{self::TAG_MAP_NAME_INDEX} instanceof \pocketmine\nbt\tag\IntTag){
			return (int) $tag->{self::TAG_MAP_NAME_INDEX}->getValue();
		}

		return -1;
	}

	/**
	 * The item's NBT, private to this instance.  A cloned item SHARES
	 * the cached CompoundTag object with its source (PHP clones are
	 * shallow), so every mutator must work on its own copy or a
	 * setLocator() on a clone would flip the original too.
	 *
	 * @return CompoundTag
	 */
	protected function mutableTag(){
		$tag = $this->getNamedTag();
		if($tag === null){
			return new CompoundTag("", []);
		}

		return clone $tag; //shallow is enough: mutators add/remove top-level tags
	}

	/**
	 * Bind this item to a map id, vanilla MapItem::setItemInstanceInfo()
	 * (plus the newer int form).
	 *
	 * @param int $mapId
	 *
	 * @return $this
	 */
	public function setMapId($mapId){
		$tag = $this->mutableTag();
		$tag->{self::TAG_MAP_UUID} = new StringTag(self::TAG_MAP_UUID, (string) $mapId);
		$tag->{self::TAG_MAP_NAME_INDEX} = new \pocketmine\nbt\tag\IntTag(self::TAG_MAP_NAME_INDEX, (int) $mapId);
		$this->setNamedTag($tag);

		return $this;
	}

	/**
	 * Resolve the bound map through the manager, null when the id is
	 * missing or unknown.
	 *
	 * @param MapManager $manager
	 *
	 * @return MapInfo|null
	 */
	public function getMapInfo(MapManager $manager){
		$mapId = $this->getMapId();
		if($mapId === -1){
			return null;
		}

		return $manager->getMap($mapId);
	}

	/**
	 * Vanilla MapItemSavedData::tickCarriedBy(): a carried map re-reads
	 * its item NBT decoration list every refresh and merges the markers
	 * into the map's static decoration set. The entries carry world
	 * coordinates plus a facing; the conversion to map-space happens
	 * through MapInfo's cursor math.
	 *
	 * @param MapInfo $map
	 * @param Player $holder
	 */
	public function syncDecorations(MapInfo $map, Player $holder){
		$tag = $this->getNamedTag();
		if($tag === null or !isset($tag->{self::TAG_DECORATIONS}) or !($tag->{self::TAG_DECORATIONS} instanceof ListTag)){
			$map->clearNbtMarkers($this);
			return;
		}

		/** @var ListTag $list */
		$list = $tag->{self::TAG_DECORATIONS};

		$index = 0;
		foreach($list as $entry){
			if(!($entry instanceof CompoundTag)){
				continue;
			}

			$id = isset($entry->{"id"}) ? $entry->{"id"}->getValue() : $index;
			$type = isset($entry->{"type"}) ? (int) $entry->{"type"}->getValue() : MapDecoration::TYPE_RED_MARKER;
			$x = isset($entry->{"x"}) ? (float) $entry->{"x"}->getValue() : $map->xCenter;
			$z = isset($entry->{"z"}) ? (float) $entry->{"z"}->getValue() : $map->zCenter;
			$yaw = isset($entry->{"yaw"}) ? (float) $entry->{"yaw"}->getValue() : 0.0;
			$label = isset($entry->{"label"}) ? (string) $entry->{"label"}->getValue() : "";

			$map->updateNbtMarker($this, "nbt" . $id, $x, $z, $yaw, $type, $label);
			++$index;
		}
	}

	/**
	 * The locator flag, vanilla MapItem::TAG_MAP_PLAYER_DISPLAY: when
	 * set, the client draws the player markers on this map (the 0.14.3
	 * ItemInHandRenderer passes doesDisplayPlayerMarkers() into
	 * MapRenderer::render, which gates the marker meshes). Written by
	 * the vanilla anvil "upgrade" combine - filled map + compass.
	 *
	 * The client's own tag string lives in .rodata and cannot be read
	 * from the reconstruction; the 0.14.3 symbol suffixes match their
	 * wire strings (TAG_MAP_UUID -> "map_uuid", verified by the client
	 * parsing our items), so TAG_MAP_PLAYER_DISPLAY is
	 * "map_player_display" - while later builds renamed it to
	 * "map_display_players" (the modern documented name). Both are
	 * written and either is read; unknown tags are ignored by these
	 * clients, so carrying both is safe.
	 */
	const TAG_MAP_PLAYER_DISPLAY = "map_player_display";
	const TAG_MAP_DISPLAY_PLAYERS = "map_display_players";

	/**
	 * Turn this copy into (or out of) a locator map.
	 *
	 * @param bool $locator
	 *
	 * @return $this
	 */
	public function setLocator($locator = true){
		if(!$locator and !$this->hasCompoundTag()){
			return $this;
		}

		$tag = $this->mutableTag();
		if($locator){
			$tag->{self::TAG_MAP_PLAYER_DISPLAY} = new ByteTag(self::TAG_MAP_PLAYER_DISPLAY, 1);
			$tag->{self::TAG_MAP_DISPLAY_PLAYERS} = new ByteTag(self::TAG_MAP_DISPLAY_PLAYERS, 1);
			$this->setNamedTag($tag);
		}else{
			$changed = false;
			foreach([self::TAG_MAP_PLAYER_DISPLAY, self::TAG_MAP_DISPLAY_PLAYERS] as $name){
				if(isset($tag->{$name})){
					unset($tag->{$name});
					$changed = true;
				}
			}
			if($changed){
				$this->setNamedTag($tag);
			}
		}

		return $this;
	}

	/**
	 * @return bool
	 */
	public function isLocator(){
		$tag = $this->getNamedTag();
		if($tag === null){
			return false;
		}

		foreach([self::TAG_MAP_PLAYER_DISPLAY, self::TAG_MAP_DISPLAY_PLAYERS] as $name){
			if(isset($tag->{$name}) and (int) $tag->{$name}->getValue() !== 0){
				return true;
			}
		}

		return false;
	}

	/**
	 * Vanilla map craft matcher, shared by the anvil combine and the
	 * 0.14/0.15 crafting grid: exactly one filled map plus one of the
	 * three map ingredients, nothing else (Recipes::_addMapRecipes ->
	 * MapUpgradingRecipe / MapCloningRecipe / MapExtendingRecipe
	 * matches()).
	 *
	 * "upgrade": + one compass, map data must exist, map not already a
	 *            locator. Result: same map, locator flag on.
	 * "clone":   + one or more empty maps. Result: same map id, count
	 *            (empty maps + 1).
	 * "extend":  + eight paper, map data must exist, scale < 4.
	 *            Result: a new map at scale + 1 (built by the caller).
	 *
	 * @param Item[] $items the consumed ingredient list (client input)
	 *
	 * @return array|null ["kind" => string, "map" => FilledMap, "extras" => int]
	 */
	public static function matchCraftRecipe(array $items){
		/** @var FilledMap|null $map */
		$map = null;
		$compass = 0;
		$emptyMaps = 0;
		$paper = 0;

		foreach($items as $item){
			if(!($item instanceof Item) or $item->getId() === Item::AIR or $item->getCount() < 1){
				continue;
			}

			/*
			 * Every entry is one crafting-grid slot, and the vanilla
			 * recipes count SLOTS, not stack sizes (MapCloningRecipe::
			 * assemble adds one copy per empty-map SLOT; extending needs
			 * eight paper slots around the map).
			 */
			if($item instanceof FilledMap){
				if($map !== null){
					return null; //two source maps: no vanilla recipe
				}
				$map = $item;
			}elseif($item->getId() === Item::COMPASS){
				++$compass;
			}elseif($item->getId() === Item::EMPTY_MAP){
				++$emptyMaps;
			}elseif($item->getId() === Item::PAPER){
				++$paper;
			}else{
				return null; //unrelated item: no vanilla recipe
			}
		}

		if($map === null){
			return null;
		}

		if($compass === 1 and $emptyMaps === 0 and $paper === 0){
			//vanilla MapUpgradingRecipe::matches: the map data must
			//exist and the map must not already display markers
			$manager = \pocketmine\Server::getInstance()->getMapManager();
			$data = $map->getMapInfo($manager);
			if($data === null or $map->isLocator()){
				return null;
			}

			return ["kind" => "upgrade", "map" => $map, "extras" => 1];
		}

		if($emptyMaps >= 1 and $compass === 0 and $paper === 0){
			return ["kind" => "clone", "map" => $map, "extras" => $emptyMaps];
		}

		if($paper === 8 and $compass === 0 and $emptyMaps === 0){
			//vanilla MapExtendingRecipe::matches: scale < 4, data exists
			$manager = \pocketmine\Server::getInstance()->getMapManager();
			$data = $map->getMapInfo($manager);
			if($data === null or $data->scale >= 4){
				return null;
			}

			return ["kind" => "extend", "map" => $map, "extras" => 8];
		}

		return null;
	}

	/**
	 * Write a decoration list onto the item NBT (plugin API).
	 *
	 * @param array[] $decorations [{id, type, x, z, yaw, label}]
	 *
	 * @return $this
	 */
	public function setDecorations(array $decorations){
		$tag = $this->mutableTag();
		$entries = [];
		foreach($decorations as $d){
			$entries[] = new CompoundTag("", [
				new LongTag("id", isset($d["id"]) ? (int) $d["id"] : 0),
				new FloatTag("x", isset($d["x"]) ? (float) $d["x"] : 0.0),
				new FloatTag("yaw", isset($d["yaw"]) ? (float) $d["yaw"] : 0.0),
				new FloatTag("z", isset($d["z"]) ? (float) $d["z"] : 0.0),
				new ByteTag("type", isset($d["type"]) ? (int) $d["type"] : MapDecoration::TYPE_RED_MARKER),
				new StringTag("label", isset($d["label"]) ? (string) $d["label"] : "")
			]);
		}

		$tag->{self::TAG_DECORATIONS} = new ListTag(self::TAG_DECORATIONS, $entries);
		$this->setNamedTag($tag);

		return $this;
	}
}
