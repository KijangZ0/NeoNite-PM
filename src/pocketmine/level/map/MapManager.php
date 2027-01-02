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

namespace pocketmine\level\map;

use pocketmine\item\FilledMap;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\ByteArrayTag;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\protocol\ClientboundMapItemDataPacket;
use pocketmine\Player;
use pocketmine\Server;

/**
 * Owns every MapInfo on the server: id allocation, lookup, ticking and
 * persistence.
 *
 * Vanilla keeps maps inside the level save (LevelDB "map_<n>" entries);
 * a Neonite server may run several levels while a map item travels
 * between them in an inventory, so the registry is server-wide and the
 * files live in <data path>/maps/. The file format is the vanilla
 * MapItemSavedData::save() compound (mapId, parentMapId, dimension,
 * xCenter, zCenter, scale, width, height, colors, locked) in
 * little-endian NBT, zlib-compressed, one file per map.
 *
 * Maps tick in the vanilla rhythm: every 5 ticks all carried maps
 * refresh their holder cursors, paint newly-explored terrain around
 * each holder, and broadcast whatever changed (a texture window when
 * pixels changed, otherwise a decoration-only refresh so cursors keep
 * moving).
 */
class MapManager{

	/** Refresh cadence in ticks, vanilla sends cursor updates every 5 ticks. */
	const TICK_PERIOD = 5;

	/** @var MapInfo[] */
	protected $maps = [];

	/** @var string */
	protected $path;

	/** @var bool */
	protected $loaded = false;

	/** @var int next sequential map id */
	protected $nextId = 1;

	/** @var int */
	private $tickCounter = 0;

	public function __construct(){
		$this->path = Server::getInstance()->getDataPath() . "maps/";
	}

	/**
	 * @return string
	 */
	public function getPath(){
		return $this->path;
	}

	/**
	 * Lazy-load the registry from disk.
	 */
	protected function load(){
		if($this->loaded){
			return;
		}
		$this->loaded = true;

		if(!is_dir($this->path)){
			@mkdir($this->path, 0777, true);
		}

		foreach(scandir($this->path) ?: [] as $file){
			if(substr($file, 0, 4) !== "map_" or substr($file, -4) !== ".dat"){
				continue;
			}

			$map = $this->loadMapFile($this->path . $file);
			if($map !== null){
				$this->maps[$map->mapId] = $map;
				if($map->mapId >= $this->nextId){
					$this->nextId = $map->mapId + 1;
				}
			}
		}

		//idcounts.dat keeps the counter ahead of the files even when a
		//map was deleted by hand
		if(is_file($this->path . "idcounts.dat")){
			$raw = @file_get_contents($this->path . "idcounts.dat");
			if($raw !== false){
				try{
					$nbt = new NBT(NBT::LITTLE_ENDIAN);
					$nbt->readCompressed($raw);
					$tag = $nbt->getData();
					if($tag instanceof CompoundTag and isset($tag["map"])){
						$this->nextId = max($this->nextId, (int) $tag["map"] + 1);
					}
				}catch(\Throwable $e){
					//corrupt counter: the file scan above already covered us
				}
			}
		}
	}

	/**
	 * @param string $file
	 *
	 * @return MapInfo|null
	 */
	protected function loadMapFile($file){
		$raw = @file_get_contents($file);
		if($raw === false or $raw === ""){
			return null;
		}

		try{
			$nbt = new NBT(NBT::LITTLE_ENDIAN);
			$nbt->readCompressed($raw);
			$tag = $nbt->getData();
			if(!($tag instanceof CompoundTag) or !isset($tag["mapId"])){
				return null;
			}

			$map = new MapInfo(
				(int) $tag["mapId"],
				isset($tag["scale"]) ? (int) $tag["scale"] : 0,
				isset($tag["dimension"]) ? (int) $tag["dimension"] : 0,
				isset($tag["xCenter"]) ? (int) $tag["xCenter"] : 0,
				isset($tag["zCenter"]) ? (int) $tag["zCenter"] : 0
			);
			$map->parentMapId = isset($tag["parentMapId"]) ? (int) $tag["parentMapId"] : -1;
			$map->locked = isset($tag["locked"]) and (int) $tag["locked"] !== 0;

			if(isset($tag["colors"])){
				$colors = (string) $tag["colors"];
				if(strlen($colors) !== MapInfo::SIZE * MapInfo::SIZE * 4){
					$colors = str_pad($colors, MapInfo::SIZE * MapInfo::SIZE * 4, "\x00");
				}
				$map->setColorsSilent($colors);
			}

			if(isset($tag->{"markers"}) and $tag->{"markers"} instanceof ListTag){
				$markers = [];
				foreach($tag->{"markers"} as $entry){
					if($entry instanceof CompoundTag){
						$key = "m" . (isset($entry->{"key"}) ? (int) $entry->{"key"}->getValue() : count($markers));
						$markers[$key] = new MapDecoration(
							isset($entry->{"img"}) ? (int) $entry->{"img"}->getValue() : MapDecoration::TYPE_RED_MARKER,
							isset($entry->{"rot"}) ? (int) $entry->{"rot"}->getValue() : 0,
							isset($entry->{"x"}) ? ClientboundMapItemDataPacket::signByte((int) $entry->{"x"}->getValue()) : 0,
							isset($entry->{"y"}) ? ClientboundMapItemDataPacket::signByte((int) $entry->{"y"}->getValue()) : 0,
							isset($entry->{"label"}) ? (string) $entry->{"label"}->getValue() : ""
						);
					}
				}
				$map->setMarkersSilent($markers);
			}

			return $map;
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->debug("Failed reading map file $file: " . $e->getMessage());

			return null;
		}
	}

	/**
	 * @param MapInfo $map
	 */
	protected function saveMapFile(MapInfo $map){
		$markers = [];
		foreach($map->getMarkers() as $key => $decoration){
			$markers[] = new CompoundTag("", [
				new LongTag("key", self::markerKeyToLong($key)),
				new ByteTag("img", $decoration->img),
				new ByteTag("rot", $decoration->rot),
				new ByteTag("x", $decoration->x),
				new ByteTag("y", $decoration->y),
				new StringTag("label", $decoration->label)
			]);
		}

		$tag = new CompoundTag("", [
			new LongTag("mapId", $map->mapId),
			new LongTag("parentMapId", $map->parentMapId),
			new ByteTag("dimension", $map->dimension),
			new IntTag("xCenter", $map->xCenter),
			new IntTag("zCenter", $map->zCenter),
			new ByteTag("scale", $map->scale),
			new ShortTag("width", MapInfo::SIZE),
			new ShortTag("height", MapInfo::SIZE),
			new ByteArrayTag("colors", $map->getColors()),
			new ByteTag("locked", $map->locked ? 1 : 0),
			new ListTag("markers", $markers)
		]);

		$nbt = new NBT(NBT::LITTLE_ENDIAN);
		$nbt->setData($tag);

		@file_put_contents($this->path . "map_" . $map->mapId . ".dat", $nbt->writeCompressed());
		$map->setSaveDirty(false);
	}

	/**
	 * Register a map without generating an id.
	 *
	 * @param MapInfo $map
	 */
	public function addMap(MapInfo $map){
		$this->load();
		$this->maps[$map->mapId] = $map;
		if($map->mapId >= $this->nextId){
			$this->nextId = $map->mapId + 1;
		}
	}

	/**
	 * @param int $mapId
	 *
	 * @return bool
	 */
	public function removeMap($mapId){
		$this->load();
		if(isset($this->maps[(int) $mapId])){
			unset($this->maps[(int) $mapId]);
			@unlink($this->path . "map_" . (int) $mapId . ".dat");

			return true;
		}

		return false;
	}

	/**
	 * @param int $mapId
	 *
	 * @return MapInfo|null
	 */
	public function getMap($mapId){
		$this->load();

		return isset($this->maps[(int) $mapId]) ? $this->maps[(int) $mapId] : null;
	}

	/**
	 * @return MapInfo[]
	 */
	public function getMaps(){
		$this->load();

		return $this->maps;
	}

	/**
	 * Create and register a fresh map, vanilla EmptyMapItem::use():
	 * the origin is the creating player's position (the center pixel is
	 * anchored there), scale starts at 0, the dimension is taken from
	 * the level.
	 *
	 * @param \pocketmine\level\Level $level
	 * @param \pocketmine\math\Vector3 $origin
	 * @param int $scale
	 *
	 * @return MapInfo
	 */
	public function createMap(\pocketmine\level\Level $level, \pocketmine\math\Vector3 $origin, $scale = 0){
		$map = $this->createMapAt((int) floor($origin->x), (int) floor($origin->z), $scale, $level->getDimension());

		return $map;
	}

	/**
	 * Create a map at an explicit center (the vanilla zoom-out keeps the
	 * source map's center and raises the scale).
	 *
	 * @param int $xCenter
	 * @param int $zCenter
	 * @param int $scale
	 * @param int $dimension
	 *
	 * @return MapInfo
	 */
	public function createMapAt($xCenter, $zCenter, $scale = 0, $dimension = 0){
		$this->load();

		$mapId = $this->allocateMapId();

		$map = new MapInfo($mapId, $scale, $dimension, (int) $xCenter, (int) $zCenter);
		$this->maps[$mapId] = $map;

		Server::getInstance()->getLogger()->debug("Created map $mapId centered at {$map->xCenter},{$map->zCenter} scale $scale");

		return $map;
	}

	/**
	 * Vanilla clone: a new map id with the parent's image and markers,
	 * linked through parentMapId (the announce packet carries the chain,
	 * vanilla ClientboundMapItemDataPacket(MapItemSavedData&, Level&)).
	 *
	 * @param MapInfo $parent
	 *
	 * @return MapInfo
	 */
	public function cloneMap(MapInfo $parent){
		$this->load();

		$mapId = $this->allocateMapId();

		$map = new MapInfo($mapId, $parent->scale, $parent->dimension, $parent->xCenter, $parent->zCenter);
		$map->parentMapId = $parent->mapId;
		$map->locked = $parent->locked;
		$map->setColorsSilent($parent->getColors());

		$copies = [];
		foreach($parent->getMarkers() as $key => $decoration){
			$copies[$key] = new MapDecoration($decoration->img, $decoration->rot, $decoration->x, $decoration->y, $decoration->label);
		}
		$map->setMarkers($copies);
		$map->setSaveDirty();

		$this->maps[$mapId] = $map;

		return $map;
	}

	/**
	 * Fresh sequential map id. Vanilla 0.14 draws its ids from
	 * Level::getNewUniqueID(), but small sequential ids keep the wire
	 * varints short on every protocol this server speaks (some client
	 * builds parse the map id as a 32-bit varint) and match the
	 * "map_<n>" file names on disk.
	 *
	 * @return int
	 */
	protected function allocateMapId(){
		$id = $this->nextId++;
		while(isset($this->maps[$id])){
			$id = $this->nextId++;
		}

		return $id;
	}

	/**
	 * Answer a MapInfoRequestPacket: vanilla sends the id announce (the
	 * client creates its local saved-data slot for the id) followed by
	 * the full image.
	 *
	 * @param Player $player
	 * @param int $mapId
	 */
	public function sendMapInfo(Player $player, $mapId){
		$map = $this->getMap($mapId);
		if($map !== null){
			$map->sendFullData($player);
		}
	}

	/**
	 * Server tick entry. Every 5 ticks: refresh cursors + terrain for
	 * every carried map, then broadcast the changes to the holders.
	 *
	 * @param int $tickCounter
	 */
	public function tick($tickCounter){
		$this->load();

		if($tickCounter % self::TICK_PERIOD !== 0){
			return;
		}

		/** @var MapInfo[] $active */
		$active = [];

		foreach(Server::getInstance()->getOnlinePlayers() as $player){
			if(!$player->isAlive() or $player->closed){
				continue;
			}

			$this->scanInventoryForMaps($player, $active);
		}

		foreach($active as $map){
			$holders = $map->getHolders();

			if($map->dimension === 1 and count($map->getDecorations()) > 0){
				$map->spinNetherCursors();
			}

			if(!$map->locked){
				foreach($holders as $holder){
					if($holder->getLevel() !== null and $holder->getLevel()->getDimension() === $map->dimension){
						MapRenderer::renderAround($map, $holder);
					}
				}
			}

			if(count($holders) === 0){
				continue;
			}

			$textureDirty = $map->isTextureDirty();
			$decorationsDirty = $map->areDecorationsDirty();

			$pk = null;
			if($textureDirty){
				$pk = $map->createDirtyWindowPacket();
			}elseif($decorationsDirty){
				$pk = $map->createDecorationUpdatePacket();
			}

			if($pk !== null){
				foreach($holders as $holder){
					$holder->dataPacket($pk);
				}
				$map->clearUpdateFlags();
			}elseif($this->tickCounter % 4 === 0){
				//periodic decoration refresh even when nothing moved,
				//vanilla sends one every 5th tick per tracked carrier
				$refresh = $map->createDecorationUpdatePacket();
				foreach($holders as $holder){
					$holder->dataPacket($refresh);
				}
			}
		}

		++$this->tickCounter;
	}

	/**
	 * Find carried filled maps, refresh their holder cursors and NBT
	 * decorations. Vanilla ticks every filled map in the inventory
	 * (Item::inventoryTick); only the selected one receives updates, but
	 * the cursor of every carrier moves.
	 *
	 * @param Player $player
	 * @param MapInfo[] $active
	 */
	protected function scanInventoryForMaps(Player $player, array &$active){
		$inventory = $player->getInventory();

		foreach($inventory->getContents() as $slot => $item){
			if($item instanceof FilledMap){
				$map = $item->getMapInfo($this);
				if($map === null){
					//vanilla MapItem::inventoryTick(): a filled map that
					//carries no id (given by a plugin, spawned by hand)
					//gets a fresh map bound to it on its first tick,
					//centered on the carrier
					if($item->getMapId() !== -1 or $player->getLevel() === null){
						continue;
					}

					$map = $this->createMap($player->getLevel(), $player, 0);
					$item->setMapId($map->mapId);
					$inventory->setItem($slot, $item);

					$player->dataPacket($map->createAnnouncePacket());
				}

				$active[$map->mapId] = $map;
				$map->addHolder($player);

				//vanilla tickCarriedBy: a carrier in another dimension is
				//untracked - its cursor leaves the map instead of drawing
				//an overworld marker from the nether
				if($player->getLevel() !== null and $player->getLevel()->getDimension() === $map->dimension){
					$map->updateCursor($player->getId(), $player->x, $player->z, $player->yaw, $player->getDisplayName());
				}else{
					$map->removeCursor($player->getId());
				}
				$item->syncDecorations($map, $player);

				if($inventory->getHeldItemIndex() !== $slot){
					//a carried but not selected map still ticks, but its
					//updates are only useful to whoever holds it selected;
					//vanilla sends them to the carrier only when selected
					$map->removeHolder($player);
				}
			}
		}
	}

	/**
	 * Persist every changed map (autosave + shutdown), plus the id
	 * counter in the vanilla-named idcounts.dat.
	 */
	public function save(){
		$this->load();

		foreach($this->maps as $map){
			if($map->isSaveDirty()){
				$this->saveMapFile($map);
			}
		}

		$this->saveIdCounts();
	}

	/**
	 * The vanilla world carries a map id counter in idcounts.dat
	 * ("map" int); mirroring it keeps file names and future ids stable
	 * across restarts even if a map file was deleted by hand.
	 */
	protected function saveIdCounts(){
		$tag = new CompoundTag("", [
			new IntTag("map", $this->nextId - 1)
		]);
		$nbt = new NBT(NBT::LITTLE_ENDIAN);
		$nbt->setData($tag);
		@file_put_contents($this->path . "idcounts.dat", $nbt->writeCompressed());
	}

	/**
	 * Persist everything, changed or not.
	 */
	public function saveAll(){
		$this->load();

		foreach($this->maps as $map){
			$this->saveMapFile($map);
		}
	}

	/**
	 * Marker keys are arbitrary plugin strings; the file stores them as
	 * a stable hash (the marker itself carries the identity that
	 * matters on the wire).
	 *
	 * @param string $key
	 *
	 * @return int
	 */
	protected static function markerKeyToLong($key){
		$hash = crc32((string) $key);

		return $hash | 0x80000000;
	}
}
