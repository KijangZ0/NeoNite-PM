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

use pocketmine\entity\Entity;
use pocketmine\level\format\FullChunk;
use pocketmine\level\Level;

/**
 * Paints map pixels from world terrain, following the 0.14.3 client
 * renderer (MapItem::update(Level&, Entity&, MapItemSavedData&)):
 *
 *  - one map pixel covers 2^scale blocks; the renderer samples a few
 *    columns per cell and picks the majority surface color
 *  - the surface of a column is the first non-air block below the
 *    heightmap; water surfaces are looked through and shaded by depth
 *  - each pixel gets one of three brightness steps from the height
 *    difference to its west neighbor, dithered with a checkerboard
 *    (vanilla: shade = 4 * dHeight / (scale + 4) + (checker - 0.5) * 0.4,
 *    thresholds +-0.6)
 *
 * Neonite only paints UNEXPLORED pixels (alpha 0): the map fills in as
 * the carrier explores loaded chunks, exactly like a vanilla client
 * that walks around, while repeated passes stay cheap. Block changes
 * are not re-rendered; plugins can repaint through MapInfo's pixel API.
 */
class MapRenderer{

	/** Vanilla brightness steps for map pixels (dark, normal, bright). */
	const SHADE_DARK = 0.71;
	const SHADE_NORMAL = 1.0;
	const SHADE_BRIGHT = 1.42;

	/**
	 * Base colors per block id, ARGB. Meta variants live in META_COLORS.
	 *
	 * @var int[]
	 */
	private static $colors = [
		1 => 0xff7d7d7d, //stone
		2 => 0xff74b44a, //grass
		3 => 0xff866043, //dirt
		4 => 0xff7a7a7a, //cobblestone
		7 => 0xff575757, //bedrock
		8 => 0xff3f76e4, //water
		9 => 0xff3f76e4,
		10 => 0xffd45a12, //lava
		11 => 0xffd45a12,
		12 => 0xffdbd3a0, //sand
		13 => 0xff857f7e, //gravel
		14 => 0xffa08b53, //gold ore
		15 => 0xffa8a8a8, //iron ore
		16 => 0xff6a6a6a, //coal ore
		19 => 0xff5c8f6e, //sponge
		21 => 0xff4a6d9c, //lapis ore
		23 => 0xff4faa80, //emerald ore (unused in this era, harmless)
		24 => 0xffd8cf9e, //sandstone
		25 => 0xff9c7f4e, //note block
		29 => 0xff6a4c2f, //sticky piston
		33 => 0xff8f8f8f, //piston
		35 => 0xffe9ecec, //wool (white, meta variants below)
		41 => 0xfff9ec4e, //gold block
		42 => 0xffd8d8d8, //iron block
		45 => 0xff97664b, //bricks
		46 => 0xffb25739, //tnt
		47 => 0xff9c7f4e, //bookshelf
		48 => 0xff6c7d5d, //mossy cobblestone
		49 => 0xff1b1029, //obsidian
		56 => 0xff83c0c7, //diamond ore
		57 => 0xff5decf5, //diamond block
		58 => 0xff725d43, //crafting table
		60 => 0xff6b4c2f, //farmland
		61 => 0xff7a7a7a, //furnace
		62 => 0xff7a7a7a,
		73 => 0xff7a5b57, //redstone ore
		74 => 0xff7a5b57,
		79 => 0xff7dadff, //ice
		80 => 0xfff0fafc, //snow block
		81 => 0xff0d782d, //cactus
		82 => 0xff9aa3b2, //clay
		84 => 0xff6f5a3e, //jukebox
		86 => 0xffc07615, //pumpkin
		87 => 0xff6b2428, //netherrack
		88 => 0xff53402f, //soul sand
		89 => 0xffa58435, //glowstone
		91 => 0xffc07615, //jack o lantern
		98 => 0xff7d7d7d, //stone brick
		103 => 0xff79a02d, //melon
		110 => 0xff77584b, //mycelium
		112 => 0xff3c332c, //nether brick
		121 => 0xffdbdf9e, //end stone
		123 => 0xff9c5b4b, //redstone lamp
		124 => 0xff9c5b4b,
		129 => 0xff4faa80, //emerald ore
		133 => 0xff41c3a3, //emerald block
		152 => 0xff9b2727, //redstone block
		153 => 0xff7a5b57, //quartz ore? (0.14 id 153 is quartz ore era)
		155 => 0xffeae5dd, //quartz block
		159 => 0xff985e43, //stained clay
		170 => 0xffc07615, //hay bale? (not this era, harmless)
		172 => 0xff985e43, //hardened clay
		173 => 0xffb3b3b3, //coal block
		174 => 0xff90b8ff, //packed ice
	];

	/**
	 * Meta-variant colors, "id:meta" => ARGB. Wool colors, planks and
	 * leaves follow the 0.14 palette.
	 *
	 * @var int[]
	 */
	private static $metaColors = [
		"5:0" => 0xff9c7f4e, "5:1" => 0xff6b4f2f, "5:2" => 0xffb0a388, "5:3" => 0xff7a5c33,
		"5:4" => 0xff8a5a30, "5:5" => 0xff4a3118,
		"17:0" => 0xff6b5332, "17:1" => 0xff3b2b17, "17:2" => 0xffc5bfad, "17:3" => 0xff544310,
		"18:0" => 0xff4c7a28, "18:1" => 0xff2e4c18, "18:2" => 0xff66893f, "18:3" => 0xff3f6423,
		"35:0" => 0xffe9ecec, "35:1" => 0xffb03331, "35:2" => 0xff3c44a9, "35:3" => 0xff2b7373,
		"35:4" => 0xffb1a523, "35:5" => 0xff2f7d1f, "35:6" => 0xffba85c3, "35:7" => 0xff7e7e7e,
		"35:8" => 0xff4a4a4a, "35:9" => 0xff8a3661, "35:10" => 0xff2b6d72, "35:11" => 0xff39393b,
		"35:12" => 0xff845f33, "35:13" => 0xff4a3b29, "35:14" => 0xff3749a4, "35:15" => 0xffd4d4d6,
		"24:0" => 0xffd8cf9e, "24:1" => 0xffcfc491, "24:2" => 0xffdfd7ab,
		"98:0" => 0xff7d7d7d, "98:1" => 0xff6e6e6e, "98:2" => 0xff565656, "98:3" => 0xff8c8c8c,
		"159:0" => 0xffd1b2a1, "159:1" => 0xff845f45, "159:2" => 0xff554367, "159:3" => 0xff8b6c60,
		"159:4" => 0xff9a6E4f, "159:5" => 0xff6d5b42, "159:6" => 0xff4d4a63, "159:7" => 0xff776962,
		"159:8" => 0xff5c5146, "159:9" => 0xff6e4a48, "159:10" => 0xff443f53, "159:11" => 0xff605c58,
		"159:12" => 0xff725243, "159:13" => 0xff4f3c32, "159:14" => 0xff413a58, "159:15" => 0xff968b85,
		"12:1" => 0xffd1cb94, //red sand (1.1 era)
	];

	/** @var int[] block ids the renderer sees through, like vanilla's air walk */
	private static $transparent = [0 => true, 20 => true, 102 => true, 160 => true, 95 => true];

	/** @var int[] liquids for the depth-shading path */
	private static $liquids = [8 => true, 9 => true, 10 => true, 11 => true];

	/**
	 * Vanilla window: pixels within (128 >> scale) / 2 of the carrier get
	 * rendered each pass.
	 *
	 * @param MapInfo $map
	 * @param Entity $carrier
	 */
	public static function renderAround(MapInfo $map, Entity $carrier){
		$level = $carrier->getLevel();
		if($level === null or $level->getDimension() !== $map->dimension){
			return;
		}

		$blockScale = $map->getBlockScale();
		$radius = (MapInfo::SIZE >> $map->scale) >> 1;

		$centerCol = (int) floor(($carrier->x - $map->xCenter) / $blockScale) + (MapInfo::SIZE >> 1);
		$centerRow = (int) floor(($carrier->z - $map->zCenter) / $blockScale) + (MapInfo::SIZE >> 1);

		$minCol = max(0, $centerCol - $radius);
		$maxCol = min(MapInfo::SIZE - 1, $centerCol + $radius);
		$minRow = max(0, $centerRow - $radius);
		$maxRow = min(MapInfo::SIZE - 1, $centerRow + $radius);

		if($minCol > $maxCol or $minRow > $maxRow){
			return;
		}

		//per-cell sampling stride: at most 4 samples per axis, vanilla
		//reads every block of the cell but a PHP pass cannot afford that
		$step = max(1, $blockScale >> 2);
		$samples = [];
		for($i = 0; $i < $blockScale; $i += $step){
			$samples[] = min($i, $blockScale - 1);
		}

		$heights = [];

		for($col = $minCol; $col <= $maxCol; ++$col){
			for($row = $minRow; $row <= $maxRow; ++$row){
				if(($map->getPixelColor($col, $row) & 0xff000000) !== 0){
					continue; //already explored
				}

				$worldX = $map->xCenter + ($col - (MapInfo::SIZE >> 1)) * $blockScale;
				$worldZ = $map->zCenter + ($row - (MapInfo::SIZE >> 1)) * $blockScale;

				$result = self::sampleCell($level, $worldX, $worldZ, $blockScale, $samples);
				if($result === null){
					continue; //chunk not loaded: stays unexplored
				}

				$heights[$row][$col] = $result["height"];

				$shade = self::SHADE_NORMAL;
				if(!$result["liquid"]){
					//height difference against the west neighbor
					$west = isset($heights[$row][$col - 1]) ? $heights[$row][$col - 1] : $result["height"];
					$d = 4.0 * ($result["height"] - $west) / ($blockScale + 4)
							+ ((($col + $row) & 1) === 1 ? -0.2 : 0.2);
					if($d > 0.6){
						$shade = self::SHADE_BRIGHT;
					}elseif($d < -0.6){
						$shade = self::SHADE_DARK;
					}
				}elseif($result["depth"] >= 4){
					$shade = self::SHADE_DARK; //deep water
				}

				$map->setPixelColor($col, $row, self::shade($result["color"], $shade));
			}
		}
	}

	/**
	 * Sample the surface of one map cell (blockScale x blockScale columns).
	 *
	 * @param Level $level
	 * @param int $worldX cell origin
	 * @param int $worldZ
	 * @param int $blockScale
	 * @param int[] $samples offsets to sample within the cell
	 *
	 * @return array|null {color: int, height: int, liquid: bool, depth: int}
	 */
	protected static function sampleCell(Level $level, $worldX, $worldZ, $blockScale, array $samples){
		$tally = [];
		$best = null;
		$bestColumn = null;

		foreach($samples as $dx){
			foreach($samples as $dz){
				$x = $worldX + $dx;
				$z = $worldZ + $dz;

				$chunk = $level->getChunk($x >> 4, $z >> 4);
				if(!($chunk instanceof FullChunk)){
					continue;
				}

				$column = self::sampleColumn($chunk, $x & 15, $z & 15);
				if($column === null){
					continue;
				}

				$key = $column["color"] . ":" . ($column["liquid"] ? 1 : 0);
				if(!isset($tally[$key])){
					$tally[$key] = 0;
				}
				++$tally[$key];

				if($best === null or $tally[$key] > $tally[$best]){
					$best = $key;
					$bestColumn = $column;
				}
			}
		}

		return $bestColumn;
	}

	/**
	 * One block column: first non-transparent block under the heightmap,
	 * vanilla-style water look-through. Works on the raw column strings
	 * (one byte per y level) the same way BaseFullChunk::recalculateHeightMap
	 * does - per-block getters are far too slow for a whole map pass.
	 *
	 * @param FullChunk $chunk
	 * @param int $x 0..15
	 * @param int $z 0..15
	 *
	 * @return array|null
	 */
	protected static function sampleColumn(FullChunk $chunk, $x, $z){
		$ids = $chunk->getBlockIdColumn($x, $z);
		if($ids === null or $ids === ""){
			return null;
		}

		/*
		 * The heightmap is only a hint: chunks restored from region
		 * files often carry a stale one (0 on this engine's saved flat
		 * chunks), so after walking down to the first solid block the
		 * scan also climbs while solid blocks continue above - the
		 * vanilla client can rely on its own maintained heightmap, a
		 * PHP server cannot.
		 */
		$top = min($chunk->getHeightMap($x, $z), 127); //the 0.14 world height

		$y = $top;
		while($y > 0 and isset(self::$transparent[ord($ids{$y})])){
			--$y;
		}
		while($y < 127 and !isset(self::$transparent[ord($ids{$y + 1})])){
			++$y;
		}

		if(isset(self::$transparent[ord($ids{$y})])){
			return null; //empty column
		}

		$depth = 0;
		$liquid = false;

		for(; $y >= 0; --$y){
			$id = ord($ids{$y});
			if(isset(self::$transparent[$id])){
				continue;
			}

			$color = self::blockColor($chunk, $x, $y, $z, $id);
			if($color === null){
				continue;
			}

			if(isset(self::$liquids[$id])){
				$liquid = true;
				//look through the surface: vanilla descends two extra
				//blocks and counts the depth for shading
				for($probe = $y - 1; $probe >= 0 and $depth < 12; --$probe){
					$below = ord($ids{$probe});
					if(isset(self::$liquids[$below])){
						++$depth;
					}else{
						break;
					}
				}
			}

			return ["color" => $color, "height" => $y, "liquid" => $liquid, "depth" => $depth];
		}

		return null;
	}

	/**
	 * @param FullChunk $chunk
	 * @param int $x
	 * @param int $y
	 * @param int $z
	 * @param int $id
	 *
	 * @return int|null ARGB or null when the block should be skipped
	 */
	protected static function blockColor(FullChunk $chunk, $x, $y, $z, $id){
		if($id === 2){ //grass; a covered surface renders as dirt (cliff sides)
			$ids = $chunk->getBlockIdColumn($x, $z);
			$above = $y < 127 ? ord($ids{$y + 1}) : 0;
			if($above !== 0 and !isset(self::$transparent[$above]) and $above !== 78 and $above !== 31){
				return self::$colors[3]; //dirt
			}

			return self::$colors[2];
		}

		$meta = $chunk->getBlockData($x, $y, $z);
		$key = $id . ":" . $meta;
		if(isset(self::$metaColors[$key])){
			return self::$metaColors[$key];
		}

		if(isset(self::$colors[$id])){
			return self::$colors[$id];
		}

		//small decorative blocks render like vanilla plant specks
		if($id === 6 or $id === 31 or $id === 32 or $id === 37 or $id === 38 or $id === 39 or $id === 40
				or $id === 83 or $id === 106 or $id === 111 or $id === 175){
			return 0xff4c7a28;
		}
		if($id === 78){ //snow layer
			return 0xfff0fafc;
		}
		if($id === 59 or $id === 141 or $id === 142){ //crops
			return 0xff8a9f48;
		}

		return 0xff9a9a9a; //unknown: neutral gray like vanilla's fallback
	}

	/**
	 * Apply one brightness step to a color, vanilla packet math:
	 * channel = channel * shade / 255 in each of r, g, b.
	 *
	 * @param int $argb
	 * @param float $shade
	 *
	 * @return int
	 */
	protected static function shade($argb, $shade){
		$a = ($argb >> 24) & 0xff;
		$r = (int) ((($argb >> 16) & 0xff) * $shade);
		$g = (int) ((($argb >> 8) & 0xff) * $shade);
		$b = (int) (($argb & 0xff) * $shade);

		return ($a << 24) | (min(255, $r) << 16) | (min(255, $g) << 8) | min(255, $b);
	}
}
