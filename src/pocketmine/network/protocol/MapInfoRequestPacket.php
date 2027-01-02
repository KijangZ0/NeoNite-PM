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

use pocketmine\network\ProtocolInfo;


/**
 * Client asking for map data (client to server), every protocol from
 * 0.14 through 1.1.
 *
 * A client ticks the filled map it holds (or the one sitting in an item
 * frame, MapItem::blockTick); when its local saved-data slot for the
 * item's map id does not exist yet it sends this request, and the
 * server answers with the id announce followed by the full image.
 *
 * Body: just the map id. The 0.14/0.15 form is a BIG-endian long -
 * the 0.14.3 client reads it through RakNet Read<uint64>, which byte
 * swaps on the little-endian device, the same convention as the entity
 * ids of those wires; 0.16+ carries a zigzag varint.
 */
class MapInfoRequestPacket extends DataPacket{
	const NETWORK_ID = ProtocolInfo::V100_MAP_INFO_REQUEST_PACKET;

	/**
	 * Wire ids on older protocols: 0.14 = 0xc7 (client getId() 0x39 -
	 * 0x72), 0.15 = 0x3c, 0.16 = 0x42.
	 *
	 * @var int[] wire id on older protocols, as [protocol => id]
	 */
	const IDS = [ProtocolInfo::V14 => 0xc7,
		ProtocolInfo::V15 => 0x3c,
		ProtocolInfo::V16 => 0x42];

	/** @var int[] wire protocols this packet exists on */
	const WIRE = [ProtocolInfo::V14, ProtocolInfo::V15, ProtocolInfo::V16, ProtocolInfo::V100, ProtocolInfo::V110];

	/** @var int */
	public $mapId;

	public function decode(){
		if($this->getProtocol()->has(ProtocolInfo::CAP_VARINT_WIRE)){
			$this->mapId = $this->getVarInt(); //zigzag varint on the 0.16+ wires
		}else{
			$this->mapId = $this->getLong(); //big-endian long on 0.14/0.15
		}
	}

	public function encode(){
		$this->reset();
		if($this->getProtocol()->has(ProtocolInfo::CAP_VARINT_WIRE)){
			$this->putVarInt($this->mapId);
		}else{
			$this->putLong($this->mapId);
		}
	}
}
