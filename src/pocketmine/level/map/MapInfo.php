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

use pocketmine\network\protocol\ClientboundMapItemDataPacket;
use pocketmine\network\protocol\Info;
use pocketmine\Player;

/**
 * Server-side map image + marker state, vanilla MapItemSavedData.
 *
 * The image is a 128x128 grid stored as a packed binary string, one
 * little-endian uint32 ARGB pixel per cell (the 0.14 wire order - the
 * varint wires re-pack it in the packet class). A zero pixel (alpha 0)
 * means unexplored; the client draws nothing there.
 *
 * Markers come in two sets:
 *  - cursors: entity-driven (players holding the map, item frames),
 *    refreshed every 5 ticks from live entity positions, vanilla style
 *  - markers: static icons from the map item NBT "Decorations" list or
 *    the plugin API, stable until changed
 *
 * Both are delivered through the same decoration section of the map
 * packet; the client replaces its whole decoration list on every
 * decoration-carrying packet, so the packet is always built from the
 * merged set.
 */
class MapInfo{

	/** Vanilla map side length in pixels. */
	const SIZE = 128;

	/** @var int unique 64-bit map id; links the item NBT, the packets and the save file */
	public $mapId;

	/** @var int 0..4, one map pixel covers 2^scale blocks */
	public $scale = 0;

	/** @var int 0 overworld, 1 nether (nether cursors spin, vanilla behavior) */
	public $dimension = 0;

	/** @var int world X the map center pixel (64|64) is anchored to */
	public $xCenter = 0;

	/** @var int world Z the map center pixel is anchored to */
	public $zCenter = 0;

	/** @var bool locked maps never re-render terrain */
	public $locked = false;

	/** @var int parent map id for cloned maps, -1 for none */
	public $parentMapId = -1;

	/** @var string packed pixel data, SIZE*SIZE little-endian uint32 ARGB */
	protected $colors;

	/** @var MapDecoration[] live entity cursors, keyed by unique id */
	protected $cursors = [];

	/** @var MapDecoration[] static markers, keyed by plugin-chosen string */
	protected $markers = [];

	/** @var array|null dirty pixel rectangle, null when clean */
	protected $dirtyRect = null;

	/** @var bool decorations changed since the last broadcast */
	protected $decorationsDirty = true;

	/** @var bool pixel data changed since the last save */
	protected $saveDirty = false;

	/** @var int[] holders that should receive broadcasts: playerId => 1 */
	protected $holders = [];

	/** @var int rotation used for the nether cursor spin, advanced every refresh */
	private $netherSpin = 0;

	/**
	 * @param int $mapId
	 * @param int $scale
	 * @param int $dimension
	 * @param int $xCenter
	 * @param int $zCenter
	 */
	public function __construct($mapId, $scale = 0, $dimension = 0, $xCenter = 0, $zCenter = 0){
		$this->mapId = (int) $mapId;
		$this->scale = max(0, min(4, (int) $scale));
		$this->dimension = (int) $dimension;
		$this->xCenter = (int) $xCenter;
		$this->zCenter = (int) $zCenter;
		$this->colors = str_repeat("\x00\x00\x00\x00", self::SIZE * self::SIZE);
	}

	/**
	 * @return int
	 */
	public function getMapId(){
		return $this->mapId;
	}

	/**
	 * @return int
	 */
	public function getScale(){
		return $this->scale;
	}

	/**
	 * Blocks covered by one map pixel at the current scale.
	 *
	 * @return int
	 */
	public function getBlockScale(){
		return 1 << $this->scale;
	}

	/**
	 * Raw packed pixel buffer in the canonical (LE uint32 ARGB) order.
	 *
	 * @return string
	 */
	public function getColors(){
		return $this->colors;
	}

	/**
	 * Replace the whole pixel buffer (canonical LE uint32 ARGB order).
	 *
	 * @param string $colors
	 */
	public function setColors($colors){
		$this->colors = substr($colors, 0, self::SIZE * self::SIZE * 4);
		$this->markTextureDirty(0, 0, self::SIZE - 1, self::SIZE - 1);
		$this->saveDirty = true;
	}

	/**
	 * Replace the pixel buffer without marking anything dirty; used when
	 * loading the canonical bytes back from disk or cloning a map.
	 *
	 * @param string $colors
	 */
	public function setColorsSilent($colors){
		$this->colors = substr($colors, 0, self::SIZE * self::SIZE * 4);
	}

	/**
	 * Replace the static marker set wholesale; used when cloning a map.
	 *
	 * @param MapDecoration[] $markers
	 */
	public function setMarkers(array $markers){
		$this->markers = $markers;
		$this->decorationsDirty = true;
	}

	/**
	 * Replace the marker set without flagging a broadcast (loading from
	 * disk; the next holder request carries the full state anyway).
	 *
	 * @param MapDecoration[] $markers
	 */
	public function setMarkersSilent(array $markers){
		$this->markers = $markers;
	}

	/**
	 * One pixel as an ARGB int, 0 for unexplored.
	 *
	 * @param int $x 0..127
	 * @param int $y 0..127
	 *
	 * @return int
	 */
	public function getPixelColor($x, $y){
		if($x < 0 or $y < 0 or $x >= self::SIZE or $y >= self::SIZE){
			return 0;
		}

		$off = ($y * self::SIZE + $x) * 4;

		return unpack("V", substr($this->colors, $off, 4))[1];
	}

	/**
	 * Paint one pixel from an ARGB int (alpha 0xFF for opaque terrain).
	 * Returns false when the pixel already held that color.
	 *
	 * @param int $x
	 * @param int $y
	 * @param int $argb
	 *
	 * @return bool
	 */
	public function setPixelColor($x, $y, $argb){
		if($x < 0 or $y < 0 or $x >= self::SIZE or $y >= self::SIZE){
			return false;
		}

		$off = ($y * self::SIZE + $x) * 4;
		$packed = pack("V", $argb & 0xffffffff);
		if(substr($this->colors, $off, 4) === $packed){
			return false;
		}

		$this->colors = substr_replace($this->colors, $packed, $off, 4);
		$this->markTextureDirty($x, $y, $x, $y);
		$this->saveDirty = true;

		return true;
	}

	/**
	 * Mark a pixel rectangle as changed without painting; used by the
	 * renderer when it copies whole rows.
	 *
	 * @param int $minX
	 * @param int $minY
	 * @param int $maxX
	 * @param int $maxY
	 */
	public function markTextureDirty($minX, $minY, $maxX, $maxY){
		if($this->dirtyRect === null){
			$this->dirtyRect = ["minX" => $minX, "minY" => $minY, "maxX" => $maxX, "maxY" => $maxY];

			return;
		}

		$r = &$this->dirtyRect;
		$r["minX"] = min($r["minX"], $minX);
		$r["minY"] = min($r["minY"], $minY);
		$r["maxX"] = max($r["maxX"], $maxX);
		$r["maxY"] = max($r["maxY"], $maxY);
		unset($r);
	}

	/**
	 * @return bool
	 */
	public function isTextureDirty(){
		return $this->dirtyRect !== null;
	}

	/**
	 * Pixels are painted directly through setPixelColor(); the renderer
	 * calls this after a pass so broadcasts only happen once.
	 *
	 * @return array|null dirty rectangle, or null when clean
	 */
	public function getDirtyRect(){
		return $this->dirtyRect;
	}

	/**
	 * @param bool $dirty
	 */
	public function setDecorationsDirty($dirty = true){
		$this->decorationsDirty = (bool) $dirty;
	}

	/**
	 * @return bool
	 */
	public function areDecorationsDirty(){
		return $this->decorationsDirty;
	}

	/**
	 * @return bool
	 */
	public function isSaveDirty(){
		return $this->saveDirty;
	}

	/**
	 * @param bool $dirty
	 */
	public function setSaveDirty($dirty = true){
		$this->saveDirty = (bool) $dirty;
	}

	/*
	 * -----------------------------------------------------------------
	 * Decorations
	 * -----------------------------------------------------------------
	 */

	/**
	 * Update (or add) a live entity cursor. Vanilla _addDecoration: the
	 * position comes from the entity's world position and yaw, cursors
	 * outside the map become TYPE_PLAYER_OFF_MAP, and in the nether the
	 * cursor direction spins.
	 *
	 * @param int $uniqueId entity unique id
	 * @param float $entityX
	 * @param float $entityZ
	 * @param float $yaw
	 * @param string $label
	 * @param int $type
	 *
	 * @return bool true when the cursor set or state changed
	 */
	public function updateCursor($uniqueId, $entityX, $entityZ, $yaw, $label = "", $type = MapDecoration::TYPE_PLAYER){
		$uniqueId = (int) $uniqueId;

		$px = MapDecoration::axisToByte($entityX - $this->xCenter, $this->scale);
		$py = MapDecoration::axisToByte($entityZ - $this->zCenter, $this->scale);

		if($px === PHP_INT_MAX or $py === PHP_INT_MAX){
			$removed = isset($this->cursors[$uniqueId]);
			unset($this->cursors[$uniqueId]);
			if($removed){
				$this->decorationsDirty = true;
			}

			return $removed;
		}

		if($this->dimension === 1){
			//vanilla: nether cursors do not track direction, they spin
			$rot = $this->netherSpin & 0x0f;
		}else{
			$rot = MapDecoration::rotationFromYaw($yaw);
		}

		$type = $px <= -128 or $px >= 127 or $py <= -128 or $py >= 127 ? MapDecoration::TYPE_PLAYER_OFF_MAP : $type;

		$decoration = new MapDecoration($type, $rot, $px, $py, $label);
		if(isset($this->cursors[$uniqueId])){
			$old = $this->cursors[$uniqueId];
			if($old->img === $decoration->img and $old->rot === $decoration->rot
					and $old->x === $decoration->x and $old->y === $decoration->y and $old->label === $decoration->label){
				return false;
			}
		}

		$this->cursors[$uniqueId] = $decoration;
		$this->decorationsDirty = true;

		return true;
	}

	/**
	 * Drop a cursor when its entity stops holding the map.
	 *
	 * @param int $uniqueId
	 *
	 * @return bool
	 */
	public function removeCursor($uniqueId){
		if(isset($this->cursors[(int) $uniqueId])){
			unset($this->cursors[(int) $uniqueId]);
			$this->decorationsDirty = true;

			return true;
		}

		return false;
	}

	/**
	 * Cursors are re-computed every refresh, stale ones (the holder left,
	 * switched item, died) are dropped by comparing against this set.
	 *
	 * @return int[]
	 */
	public function getCursorIds(){
		return array_keys($this->cursors);
	}

	/**
	 * Add or replace a static marker (map pin). Marker keys are chosen by
	 * the caller and stable between updates.
	 *
	 * @param string $key
	 * @param MapDecoration $decoration
	 */
	public function setMarker($key, MapDecoration $decoration){
		$old = isset($this->markers[$key]) ? $this->markers[$key] : null;
		$this->markers[$key] = $decoration;
		if($old === null or $old->img !== $decoration->img or $old->rot !== $decoration->rot
				or $old->x !== $decoration->x or $old->y !== $decoration->y or $old->label !== $decoration->label){
			$this->decorationsDirty = true;
		}
	}

	/**
	 * Marker from a filled-map item's NBT "Decorations" list (vanilla
	 * tickCarriedBy re-reads the list every refresh). The entry carries
	 * world coordinates and a facing, exactly like the cursor path, and
	 * keys under "nbt<id>" so a changed or cleared list replaces cleanly.
	 *
	 * @param \pocketmine\item\FilledMap $item
	 * @param string $key
	 * @param float $x
	 * @param float $z
	 * @param float $yaw
	 * @param int $type
	 * @param string $label
	 */
	public function updateNbtMarker(\pocketmine\item\FilledMap $item, $key, $x, $z, $yaw, $type, $label){
		$px = MapDecoration::axisToByte($x - $this->xCenter, $this->scale);
		$py = MapDecoration::axisToByte($z - $this->zCenter, $this->scale);

		if($px === PHP_INT_MAX or $py === PHP_INT_MAX){
			$this->removeMarker($key);

			return;
		}

		if($px <= -128 or $px >= 127 or $py <= -128 or $py >= 127){
			$type = MapDecoration::TYPE_PLAYER_OFF_MAP;
		}

		$this->setMarker($key, new MapDecoration($type, MapDecoration::rotationFromYaw($yaw), $px, $py, $label));
	}

	/**
	 * Drop every marker that came from the item NBT list (the list went
	 * away or the item changed).
	 *
	 * @param \pocketmine\item\FilledMap $item
	 */
	public function clearNbtMarkers(\pocketmine\item\FilledMap $item){
		$removed = false;
		foreach(array_keys($this->markers) as $key){
			if(strpos($key, "nbt") === 0){
				unset($this->markers[$key]);
				$removed = true;
			}
		}
		if($removed){
			$this->decorationsDirty = true;
		}
	}

	/**
	 * @param string $key
	 *
	 * @return bool
	 */
	public function removeMarker($key){
		if(isset($this->markers[$key])){
			unset($this->markers[$key]);
			$this->decorationsDirty = true;

			return true;
		}

		return false;
	}

	/**
	 * @return MapDecoration[]
	 */
	public function getMarkers(){
		return $this->markers;
	}

	/**
	 * All decorations in a stable order: cursors first (vanilla order),
	 * then static markers.
	 *
	 * @return MapDecoration[]
	 */
	public function getDecorations(){
		return array_merge(array_values($this->cursors), array_values($this->markers));
	}

	/**
	 * Advance the nether cursor spin. Vanilla derives it from the level
	 * time; a per-refresh counter is indistinguishable on the wire.
	 */
	public function spinNetherCursors(){
		$this->netherSpin = ($this->netherSpin + 1) & 0x0f;
	}

	/*
	 * -----------------------------------------------------------------
	 * Holders and packets
	 * -----------------------------------------------------------------
	 */

	/**
	 * Register a player as a broadcast target for this map.
	 *
	 * @param Player $player
	 */
	public function addHolder(Player $player){
		$this->holders[$player->getId()] = 1;
	}

	/**
	 * @param Player $player
	 *
	 * @return bool
	 */
	public function removeHolder(Player $player){
		if(isset($this->holders[$player->getId()])){
			unset($this->holders[$player->getId()]);

			return true;
		}

		return false;
	}

	/**
	 * @return Player[] players currently registered as holders
	 */
	public function getHolders(){
		$out = [];
		if(count($this->holders) > 0){
			foreach(\pocketmine\Server::getInstance()->getOnlinePlayers() as $player){
				if(isset($this->holders[$player->getId()])){
					$out[] = $player;
				}
			}
		}

		return $out;
	}

	/**
	 * Vanilla "map created" announce: type 8 carrying the map id (and the
	 * parent chain for clones). The client creates its local saved-data
	 * slot for the id, which stops MapInfoRequest spam and links clones.
	 *
	 * @return ClientboundMapItemDataPacket
	 */
	public function createAnnouncePacket(){
		$pk = new ClientboundMapItemDataPacket();
		$pk->mapId = $this->mapId;
		$pk->eids = [$this->mapId];
		if($this->parentMapId !== -1 and $this->parentMapId !== $this->mapId){
			$pk->eids[] = $this->parentMapId;
		}
		$pk->type = ClientboundMapItemDataPacket::BITFLAG_ENTITY_UPDATE;
		$pk->scale = $this->scale;

		return $pk;
	}

	/**
	 * Full image + decoration download, the answer to MapInfoRequest and
	 * the initial state for a fresh map.
	 *
	 * @return ClientboundMapItemDataPacket
	 */
	public function createFullDataPacket(){
		$pk = new ClientboundMapItemDataPacket();
		$pk->mapId = $this->mapId;
		$pk->type = ClientboundMapItemDataPacket::BITFLAG_DECORATION_UPDATE | ClientboundMapItemDataPacket::BITFLAG_TEXTURE_UPDATE;
		$pk->scale = $this->scale;
		$pk->eids = [];
		$this->fillDecorations($pk);
		$pk->setColorsFromString($this->colors, self::SIZE, self::SIZE);

		return $pk;
	}

	/**
	 * Partial update for the dirty rectangle only (vanilla window packet).
	 *
	 * @return ClientboundMapItemDataPacket|null
	 */
	public function createDirtyWindowPacket(){
		if($this->dirtyRect === null){
			return null;
		}

		$minX = max(0, $this->dirtyRect["minX"]);
		$minY = max(0, $this->dirtyRect["minY"]);
		$maxX = min(self::SIZE - 1, $this->dirtyRect["maxX"]);
		$maxY = min(self::SIZE - 1, $this->dirtyRect["maxY"]);

		$width = $maxX - $minX + 1;
		$height = $maxY - $minY + 1;

		$pk = new ClientboundMapItemDataPacket();
		$pk->mapId = $this->mapId;
		$pk->type = ClientboundMapItemDataPacket::BITFLAG_DECORATION_UPDATE | ClientboundMapItemDataPacket::BITFLAG_TEXTURE_UPDATE;
		$pk->scale = $this->scale;
		$pk->eids = [];
		$this->fillDecorations($pk);
		$pk->setColorsFromString($this->extractWindow($minX, $minY, $width, $height), $width, $height, $minX, $minY);

		return $pk;
	}

	/**
	 * Decoration-only refresh (vanilla sends one every 5 ticks while the
	 * map is held so player cursors keep moving).
	 *
	 * @return ClientboundMapItemDataPacket
	 */
	public function createDecorationUpdatePacket(){
		$pk = new ClientboundMapItemDataPacket();
		$pk->mapId = $this->mapId;
		$pk->type = ClientboundMapItemDataPacket::BITFLAG_DECORATION_UPDATE;
		$pk->scale = $this->scale;
		$pk->eids = [];
		$this->fillDecorations($pk);

		return $pk;
	}

	/**
	 * Vanilla request answer: announce, then the full image.
	 *
	 * @param Player $player
	 */
	public function sendFullData(Player $player){
		$player->dataPacket($this->createAnnouncePacket());
		$player->dataPacket($this->createFullDataPacket());
	}

	/**
	 * Copy a width*height pixel window out of the canvas.
	 *
	 * @param int $minX
	 * @param int $minY
	 * @param int $width
	 * @param int $height
	 *
	 * @return string
	 */
	protected function extractWindow($minX, $minY, $width, $height){
		$out = "";
		for($y = 0; $y < $height; ++$y){
			$off = (($minY + $y) * self::SIZE + $minX) * 4;
			$out .= substr($this->colors, $off, $width * 4);
		}

		return $out;
	}

	/**
	 * @param ClientboundMapItemDataPacket $pk
	 */
	protected function fillDecorations(ClientboundMapItemDataPacket $pk){
		foreach($this->getDecorations() as $decoration){
			$pk->decorations[] = [
				"rot" => $decoration->rot,
				"img" => $decoration->img,
				"xOffset" => $decoration->x,
				"yOffset" => $decoration->y,
				"label" => $decoration->label,
				"color" => 0xff000000
			];
		}
	}

	/**
	 * Clear the broadcast dirty flags after all holders were served.
	 */
	public function clearUpdateFlags(){
		$this->dirtyRect = null;
		$this->decorationsDirty = false;
	}
}
