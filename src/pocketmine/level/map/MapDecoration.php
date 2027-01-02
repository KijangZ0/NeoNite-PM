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

/**
 * One marker drawn on top of a map image, vanilla MapDecoration.
 *
 * Wire format (packed by ClientboundMapItemDataPacket):
 *   img  - icon type, vanilla MapDecoration::Type. 0 is the player
 *          cursor, 6 "player off-map", 2/3 red/blue marker, 4 target X...
 *   rot  - 0..15, sixteenths of a full circle, clockwise from north.
 *          For entity cursors: yaw / 22.5 degrees, rounded.
 *   x, y - position relative to the map CENTER in half-pixel steps,
 *          byte range -128..127. Vanilla: (int)(2 * pixelOffset + 0.5).
 *   label- optional text label (empty for plain cursors).
 */
class MapDecoration{

	/** Player cursor (white arrow). */
	const TYPE_PLAYER = 0;
	/** Item-frame marker (green). */
	const TYPE_FRAME = 1;
	/** Red marker. */
	const TYPE_RED_MARKER = 2;
	/** Blue marker. */
	const TYPE_BLUE_MARKER = 3;
	/** White target X. */
	const TYPE_TARGET_X = 4;
	/** White target point. */
	const TYPE_TARGET_POINT = 5;
	/** Player cursor for a player outside the map area. */
	const TYPE_PLAYER_OFF_MAP = 6;
	/** Player cursor for a player too far away to be meaningful. */
	const TYPE_PLAYER_OFF_LIMITS = 7;

	/** @var int icon type, one of the TYPE_ constants */
	public $img;

	/** @var int 0..15 rotation in sixteenths of a circle */
	public $rot;

	/** @var int -128..127 half-pixels east of the map center */
	public $x;

	/** @var int -128..127 half-pixels south of the map center */
	public $y;

	/** @var string decoration label, may be empty */
	public $label;

	/**
	 * @param int $img
	 * @param int $rot
	 * @param int $x
	 * @param int $y
	 * @param string $label
	 */
	public function __construct($img = self::TYPE_PLAYER, $rot = 0, $x = 0, $y = 0, $label = ""){
		$this->img = (int) $img;
		$this->rot = ((int) $rot) & 0x0f;
		$this->x = (int) $x;
		$this->y = (int) $y;
		$this->label = (string) $label;
	}

	/**
	 * Rotation index for an entity facing. Vanilla converts the yaw to
	 * sixteenths of a circle with rounding: (yaw + 8) / 22.5.
	 *
	 * @param float $yaw degrees
	 *
	 * @return int 0..15
	 */
	public static function rotationFromYaw($yaw){
		$yaw = fmod(fmod($yaw, 360.0) + 360.0, 360.0);

		return ((int) (($yaw + 8.0) / 22.5)) & 0x0f;
	}

	/**
	 * Vanilla decoration coordinates for a world position on a map:
	 * doubled pixel offset from the center, rounded, clamped to a byte.
	 *
	 * @param float $worldOffset blocks east/south of the map center
	 * @param int $scale map scale (one pixel covers 2^scale blocks)
	 * @param int $negativeLimit vanilla drops decorations beyond this
	 *
	 * @return int
	 */
	public static function axisToByte($worldOffset, $scale, $negativeLimit = -320){
		$pixel = $worldOffset / (1 << $scale);
		if($pixel < $negativeLimit or $pixel >= -$negativeLimit){
			return PHP_INT_MAX; //caller treats this as "off the map"
		}

		$v = (int) ($pixel * 2.0 + ($pixel >= 0 ? 0.5 : -0.5));

		return max(-128, min(127, $v));
	}
}
