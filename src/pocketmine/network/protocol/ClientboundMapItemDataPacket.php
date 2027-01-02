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

namespace pocketmine\network\protocol;

use pocketmine\network\Protocol;
use pocketmine\network\ProtocolInfo;


/**
 * Map image + marker updates (server to client), every protocol from
 * 0.14 through 1.1.
 *
 * The body shape is stable across the whole family; only the scalar
 * alphabet and the pixel encoding changed:
 *
 *   0.14 / 0.15  (0.14.3 ClientboundMapItemDataPacket::read/write, ids
 *                0xc6 / 0x3b): the map id is the FIRST 8 body bytes and
 *                lands in mapIds[0]; every scalar is a RakNet Read<T>,
 *                which byte-swaps on the little-endian device - i.e.
 *                BIG-endian on the wire, exactly like the entity ids of
 *                those wires. If type & 8 a byte carries the TOTAL map
 *                id count and only ids[1..] follow (the first one
 *                already went out before the type). Decorations: int32
 *                BE count, uint16 BE (img<<4|rot) + byte x + byte y +
 *                RakString label (no color on this wire). Geometry:
 *                four int32 BE. Pixels: a raw memory dump of the
 *                client's saved-data vector, whose uint32 layout is
 *                0xAABBGGRR (MapItem::update stores toARGB() with its
 *                low and high color bytes exchanged), so the wire bytes
 *                per pixel are R, G, B, A - the same channel
 *                arrangement as the varint wire's ABGR uvarints, NOT
 *                the canonical little-endian ARGB the packet keeps
 *                internally.  Sending ARGB bytes swaps red and blue:
 *                grass renders teal and water orange.
 *
 *   0.16 - 1.1   (ids 0x41 / 0x43): the varint alphabet, the map id is
 *                its own field, the eid list is complete behind the
 *                count, decorations carry a trailing LInt color, and
 *                each pixel is an unsigned varint holding an ABGR
 *                color (the 2017-era server sources - 1.0.7 and 1.1.5
 *                - both serialize it that way).
 *
 * Type flags everywhere: 2 = texture update, 4 = decoration update,
 * 8 = the map-id announce (vanilla sends it alone when a map is
 * created, carrying the new id plus its parent chain so the client
 * creates its local saved-data slot).
 */
class ClientboundMapItemDataPacket extends DataPacket{
	const NETWORK_ID = ProtocolInfo::V100_CLIENTBOUND_MAP_ITEM_DATA_PACKET;

	/**
	 * Wire ids on older protocols. 0.14: 0xc6 = client getId() 0x38 -
	 * 0x72 (the 0.14 write() id adjust, verified against the 0.14.3
	 * binary via TextPacket 5 -> 0x93 and UseItemPacket 0x1c -> 0xaa).
	 * 0.15: 0x3b from the 0.15-era id table, 0.16: 0x41.
	 *
	 * @var int[] wire id on older protocols, as [protocol => id]
	 */
	const IDS = [ProtocolInfo::V14 => 0xc6,
		ProtocolInfo::V15 => 0x3b,
		ProtocolInfo::V16 => 0x41];

	/** @var int[] wire protocols this packet exists on */
	const WIRE = [ProtocolInfo::V14, ProtocolInfo::V15, ProtocolInfo::V16, ProtocolInfo::V100, ProtocolInfo::V110];

	const BITFLAG_TEXTURE_UPDATE = 0x02;
	const BITFLAG_DECORATION_UPDATE = 0x04;
	const BITFLAG_ENTITY_UPDATE = 0x08;

	/** @var int */
	public $mapId;

	/** @var int bitmask of the BITFLAG_ constants; 0 auto-computes on encode */
	public $type = 0;

	/** @var int[] map-id announce chain (BITFLAG_ENTITY_UPDATE) */
	public $eids = [];

	/** @var int */
	public $scale = 0;

	/** @var array[] [rot, img, xOffset, yOffset, label, color] per decoration */
	public $decorations = [];

	/** @var int */
	public $width;

	/** @var int */
	public $height;

	public $xOffset = 0;
	public $yOffset = 0;

	/**
	 * Pixel block as a packed string of width*height little-endian
	 * uint32 ARGB pixels in row-major order - the 0.14 wire order, and
	 * the MapInfo canvas order. The varint wires re-pack per pixel.
	 *
	 * @var string
	 */
	public $colors = "";

	/**
	 * Load pixels from the canonical packed form.
	 *
	 * @param string $colors
	 * @param int $width
	 * @param int $height
	 * @param int $xOffset
	 * @param int $yOffset
	 */
	public function setColorsFromString($colors, $width, $height, $xOffset = 0, $yOffset = 0){
		$this->colors = $colors;
		$this->width = (int) $width;
		$this->height = (int) $height;
		$this->xOffset = (int) $xOffset;
		$this->yOffset = (int) $yOffset;
	}

	/**
	 * @return string packed pixels, same form as setColorsFromString()
	 */
	public function getColorsAsString(){
		return $this->colors;
	}

	/**
	 * @param int $x
	 * @param int $y
	 *
	 * @return int ARGB pixel
	 */
	public function getPixelColor($x, $y){
		$off = ($y * $this->width + $x) * 4;

		return unpack("V", substr($this->colors, $off, 4))[1];
	}

	/**
	 * @param int $x
	 * @param int $y
	 * @param int $argb
	 */
	public function setPixelColor($x, $y, $argb){
		$off = ($y * $this->width + $x) * 4;
		$this->colors = substr_replace($this->colors, pack("V", $argb & 0xffffffff), $off, 4);
	}

	public function decode(){
		if(!$this->getProtocol()->has(ProtocolInfo::CAP_VARINT_WIRE)){
			//0.14 / 0.15 wire: BE scalars, the map id ahead of the type
			$this->mapId = $this->getLong();
			$this->type = $this->getInt();
			if(($this->type & self::BITFLAG_ENTITY_UPDATE) !== 0){
				$count = $this->getByte(); //TOTAL ids, the first already read
				$this->eids = [];
				if($count > 0){
					$this->eids[] = $this->mapId;
					for($i = 1; $i < $count; ++$i){
						$this->eids[] = $this->getLong();
					}
				}
			}
			if(($this->type & (self::BITFLAG_DECORATION_UPDATE | self::BITFLAG_TEXTURE_UPDATE)) !== 0){
				$this->scale = $this->getByte();
			}
			if(($this->type & self::BITFLAG_DECORATION_UPDATE) !== 0){
				$count = $this->getInt();
				for($i = 0; $i < $count; ++$i){
					$packed = $this->getShort();
					$this->decorations[$i] = [
						"img" => ($packed >> 4) & 0x0f,
						"rot" => $packed & 0x0f,
						"xOffset" => self::signByte($this->getByte()),
						"yOffset" => self::signByte($this->getByte()),
						"label" => $this->getString(),
						"color" => 0xff000000 //not on this wire
					];
				}
			}
			if(($this->type & self::BITFLAG_TEXTURE_UPDATE) !== 0){
				$this->width = $this->getInt();
				$this->height = $this->getInt();
				$this->xOffset = $this->getInt();
				$this->yOffset = $this->getInt();
				//wire bytes are R,G,B,A per pixel; canonical is B,G,R,A
				$this->colors = self::swapPixelChannels($this->get($this->width * $this->height * 4));
			}

			return;
		}

		//0.16 / 1.0 / 1.1 wire
		$this->mapId = $this->getVarInt();
		$this->type = $this->getUnsignedVarInt();
		if(($this->type & self::BITFLAG_ENTITY_UPDATE) !== 0){
			$count = $this->getUnsignedVarInt();
			for($i = 0; $i < $count; ++$i){
				$this->eids[] = $this->getVarInt();
			}
		}
		if(($this->type & (self::BITFLAG_DECORATION_UPDATE | self::BITFLAG_TEXTURE_UPDATE)) !== 0){
			$this->scale = $this->getByte();
		}
		if(($this->type & self::BITFLAG_DECORATION_UPDATE) !== 0){
			$count = $this->getUnsignedVarInt();
			for($i = 0; $i < $count; ++$i){
				$weird = $this->getVarInt();
				$this->decorations[$i] = [
					"rot" => $weird & 0x0f,
					"img" => $weird >> 4,
					"xOffset" => self::signByte($this->getByte()),
					"yOffset" => self::signByte($this->getByte()),
					"label" => $this->getString(),
					"color" => $this->getLInt()
				];
			}
		}
		if(($this->type & self::BITFLAG_TEXTURE_UPDATE) !== 0){
			$this->width = $this->getVarInt();
			$this->height = $this->getVarInt();
			$this->xOffset = $this->getVarInt();
			$this->yOffset = $this->getVarInt();
			for($y = 0; $y < $this->height; ++$y){
				for($x = 0; $x < $this->width; ++$x){
					$abgr = $this->getUnsignedVarInt();
					$this->setPixelColor($x, $y, self::abgrToArgb($abgr));
				}
			}
		}
	}

	/**
	 * Decoration coordinates travel as signed chars on every wire; the
	 * byte getters are unsigned, so values above 127 wrap negative.
	 *
	 * @param int $b
	 *
	 * @return int
	 */
	public static function signByte($b){
		return $b > 127 ? $b - 256 : $b;
	}

	/**
	 * Exchange the red and blue bytes of every 4-byte pixel: the packet's
	 * canonical buffer is little-endian ARGB (bytes B,G,R,A) while the
	 * 0.14/0.15 wire dumps the client's saved-data layout (bytes R,G,B,A,
	 * the uint32 0xAABBGGRR).  Its own inverse.
	 *
	 * @param string $colors
	 *
	 * @return string
	 */
	public static function swapPixelChannels($colors){
		$len = strlen($colors) & ~3;
		if($len === 0){
			return $colors;
		}

		$out = "";
		for($i = 0; $i < $len; $i += 4){
			$out .= $colors{$i + 2} . $colors{$i + 1} . $colors{$i} . $colors{$i + 3};
		}

		return $out . substr($colors, $len);
	}

	public function encode(){
		$this->reset();

		$type = $this->type;
		if($type === 0){
			$type = 0;
			if(count($this->eids) > 0){
				$type |= self::BITFLAG_ENTITY_UPDATE;
			}
			if(count($this->decorations) > 0){
				$type |= self::BITFLAG_DECORATION_UPDATE;
			}
			if($this->width > 0 and $this->height > 0){
				$type |= self::BITFLAG_TEXTURE_UPDATE;
			}
		}

		if(!$this->getProtocol()->has(ProtocolInfo::CAP_VARINT_WIRE)){
			//0.14 / 0.15 wire: BE scalars, the map id ahead of the type
			$this->putLong($this->mapId);
			$this->putInt($type);
			if(($type & self::BITFLAG_ENTITY_UPDATE) !== 0){
				//vanilla write(): the count byte is the TOTAL id count
				//(the first id is already on the wire), then ids[1..]
				$total = max(1, count($this->eids));
				$this->putByte(min(0xff, $total));
				for($i = 1, $n = count($this->eids); $i < $n and $i < 0xff; ++$i){
					$this->putLong($this->eids[$i]);
				}
			}
			if(($type & (self::BITFLAG_DECORATION_UPDATE | self::BITFLAG_TEXTURE_UPDATE)) !== 0){
				$this->putByte($this->scale);
			}
			if(($type & self::BITFLAG_DECORATION_UPDATE) !== 0){
				$this->putInt(count($this->decorations));
				foreach($this->decorations as $d){
					$this->putShort(((($d["img"] & 0x0f) << 4) | ($d["rot"] & 0x0f)));
					$this->putByte($d["xOffset"]);
					$this->putByte($d["yOffset"]);
					$this->putString($d["label"]);
				}
			}
			if(($type & self::BITFLAG_TEXTURE_UPDATE) !== 0){
				$this->putInt($this->width);
				$this->putInt($this->height);
				$this->putInt($this->xOffset);
				$this->putInt($this->yOffset);
				//raw dump in the client's saved-data order: R,G,B,A bytes
				$this->put(self::swapPixelChannels($this->colors));
			}

			return;
		}

		//0.16 / 1.0 / 1.1 wire
		$this->putVarInt($this->mapId);
		$this->putUnsignedVarInt($type);
		if(($type & self::BITFLAG_ENTITY_UPDATE) !== 0){
			$this->putUnsignedVarInt(count($this->eids));
			foreach($this->eids as $eid){
				$this->putVarInt($eid);
			}
		}
		if(($type & (self::BITFLAG_DECORATION_UPDATE | self::BITFLAG_TEXTURE_UPDATE)) !== 0){
			$this->putByte($this->scale);
		}
		if(($type & self::BITFLAG_DECORATION_UPDATE) !== 0){
			$this->putUnsignedVarInt(count($this->decorations));
			foreach($this->decorations as $d){
				$this->putVarInt(($d["rot"] & 0x0f) | ($d["img"] << 4));
				$this->putByte($d["xOffset"]);
				$this->putByte($d["yOffset"]);
				$this->putString($d["label"]);
				$this->putLInt($d["color"]);
			}
		}
		if(($type & self::BITFLAG_TEXTURE_UPDATE) !== 0){
			$this->putVarInt($this->width);
			$this->putVarInt($this->height);
			$this->putVarInt($this->xOffset);
			$this->putVarInt($this->yOffset);
			for($y = 0; $y < $this->height; ++$y){
				for($x = 0; $x < $this->width; ++$x){
					$this->putUnsignedVarInt(self::argbToAbgr($this->getPixelColor($x, $y)));
				}
			}
		}
	}

	/**
	 * ARGB (0xAARRGGBB) to ABGR, the varint-wire pixel layout.
	 *
	 * @param int $argb
	 *
	 * @return int
	 */
	public static function argbToAbgr($argb){
		return (($argb & 0xff00ff00)) | (($argb & 0x00ff0000) >> 16) | (($argb & 0x000000ff) << 16);
	}

	/**
	 * @param int $abgr
	 *
	 * @return int
	 */
	public static function abgrToArgb($abgr){
		return self::argbToAbgr($abgr); //the byte swap is its own inverse
	}
}
