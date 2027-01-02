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

/**
 * Various Utilities used around the code
 */
namespace pocketmine\utils;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\network\Protocol;
use pocketmine\network\ProtocolInfo;

class Binary{
        const BIG_ENDIAN = 0x00;
        const LITTLE_ENDIAN = 0x01;


        /**
         * Reads a 3-byte big-endian number
         *
         * @param $str
         *
         * @return mixed
         */
        public static function readTriad($str){
                return unpack("N", "\x00" . $str)[1];
        }

        /**
         * Writes a 3-byte big-endian number
         *
         * @param $value
         *
         * @return string
         */
        public static function writeTriad($value){
                return substr(pack("N", $value), 1);
        }

        /**
         * Reads a 3-byte little-endian number
         *
         * @param $str
         *
         * @return mixed
         */
        public static function readLTriad($str){
                return unpack("V", $str . "\x00")[1];
        }

        /**
         * Writes a 3-byte little-endian number
         *
         * @param $value
         *
         * @return string
         */
        public static function writeLTriad($value){
                return substr(pack("V", $value), 0, -1);
        }

        /**
         * Writes a coded metadata string
         *
         * @param array         $data
         * @param Protocol|null $protocol wire protocol the metadata is for;
         *                                 null means the legacy 0.14/0.15 format
         *
         * @return string
         */
        public static function writeMetadata(array $data, Protocol $protocol = null, $context = null){
                if($protocol !== null and $protocol->has(ProtocolInfo::CAP_VARINT_WIRE)){
                        return self::writeMetadata16($data, $context, $protocol);
                }

                /*
                 * The ignited flag (input key 21) and the fuse length
                 * (input key 22) are 0.16+ inventions: 0.14/0.15
                 * render the creeper swell from keys 16/17/18 and the
                 * primed TNT flash on their own. Never write them raw.
                 * Key 39 (scale) is also 0.16+-only - the legacy key
                 * byte masks to 5 bits and 39 & 0x1F collides with
                 * DATA_POTION_COLOR (7).
                 */
                unset($data[21], $data[22], $data[39]);

                /*
                 * 0.14/0.15 per-entity synched keys (libminecraftpe
                 * decompile; the 0.14 engine has no generic flag bits
                 * above INVISIBLE, so state living in DATA_FLAGS bits
                 * 20+ is invisible to these clients and must be folded
                 * into the per-entity keys instead):
                 *
                 *  TamableAnimal (wolf, ocelot):
                 *   key 17 long = owner unique id, != -1 shows the tamed
                 *     texture (TamableAnimal::isTame)
                 *   key 14 byte = tamable flags: bit 0 baby, bit 1
                 *     SITTING, bit 2 ANGRY (wolf), bit 3 INTERESTED
                 *   wolf key 20 byte = collar colour
                 *  Sheep: key 16 byte = colour | (sheared << 4)
                 *  Animal: key 21 byte != 0 = in love (hearts)
                 */
                if($context === 'wolf' or $context === 'ocelot'){
                        $tamable = 0;
                        if(isset($data[14])){
                                $tamable = ((int) $data[14][1]) & 0x0f;
                        }
                        if(isset($data[Entity::DATA_FLAGS])){
                                $flags14 = (int) $data[Entity::DATA_FLAGS][1];
                                if(($flags14 >> 20) & 1){ //DATA_FLAG_SITTING
                                        $tamable |= 1 << 1;
                                }
                                if($context === 'wolf' and ($flags14 >> 21) & 1){ //DATA_FLAG_ANGRY
                                        $tamable |= 1 << 2;
                                }
                        }
                        /*
                         * ALWAYS write key 14 when the flags ride the
                         * update, even when every fold bit comes out
                         * zero: a flags-only partial is how sitting and
                         * angry get CLEARED, and the legacy clients keep
                         * their per-entity state until a key-14 byte
                         * arrives - skipping the all-zero write left
                         * tamed wolves stuck sitting and angry wolves
                         * stuck angry forever on 0.14/0.15.
                         */
                        if(isset($data[14]) or isset($data[Entity::DATA_FLAGS])){
                                $data[14] = [Entity::DATA_TYPE_BYTE, $tamable];
                        }
                        //input key 5 (DATA_OWNER_EID) is the generic wire
                        //key; 0.14/0.15 TamableAnimal reads key 17
                        if(isset($data[Entity::DATA_OWNER_EID])){
                                $data[17] = [Entity::DATA_TYPE_LONG, $data[Entity::DATA_OWNER_EID][1]];
                                unset($data[Entity::DATA_OWNER_EID]);
                        }
                }
                if($context === 'wolf' and isset($data[16])){
                        //collar colour: input key 16 -> wolf key 20
                        $data[20] = [Entity::DATA_TYPE_BYTE, ((int) $data[16][1]) & 0x0f];
                        unset($data[16]);
                }
                if($context === 'sheep' and isset($data[16])){
                        //sheared rides key 16 bit 4, not a flag bit
                        $sheared = 0;
                        if(isset($data[Entity::DATA_FLAGS]) and (((int) $data[Entity::DATA_FLAGS][1]) >> 26) & 1){
                                $sheared = 1;
                        }
                        $data[16] = [Entity::DATA_TYPE_BYTE, (((int) $data[16][1]) & 0x0f) | ($sheared << 4)];
                }
                /*
                 * 0.14 animals read in-love from key 21. The condition
                 * must also catch flags-only partial updates (setInLove
                 * broadcasts just DATA_FLAGS with the INLOVE bit) -
                 * nothing sets INLOVE on non-Ageables, so the flag bit
                 * alone is a safe Ageable marker there.
                 *
                 * NOTE `&&`, not `and`: `=` binds tighter than `and`, so
                 * the `and` version assigned the isset() itself and EVERY
                 * entity that carries flags got key 21 = 1 - 0.14/0.15
                 * clients showed hearts over every wolf.
                 */
                $loveFlag = isset($data[Entity::DATA_FLAGS]) && ((((int) $data[Entity::DATA_FLAGS][1]) >> 7) & 1);
                if(isset($data[14]) or isset($data[Entity::DATA_FLAGS])){
                        /*
                         * The zero write matters as much as the one:
                         * the love timeout (600 ticks) clears INLOVE via
                         * a flags-only partial, and without the key-21
                         * byte the 0.14/0.15 clients never stop the
                         * heart particles.
                         */
                        $data[21] = [Entity::DATA_TYPE_BYTE, $loveFlag ? 1 : 0];
                }

                $m = "";
                foreach($data as $bottom => $d){
                        $m .= chr(($d[0] << 5) | ($bottom & 0x1F));
                        switch($d[0]){
                                case Entity::DATA_TYPE_BYTE:
                                        $m .= self::writeByte($d[1]);
                                        break;
                                case Entity::DATA_TYPE_SHORT:
                                        $m .= self::writeLShort($d[1]);
                                        break;
                                case Entity::DATA_TYPE_INT:
                                        $m .= self::writeLInt($d[1]);
                                        break;
                                case Entity::DATA_TYPE_FLOAT:
                                        $m .= self::writeLFloat($d[1]);
                                        break;
                                case Entity::DATA_TYPE_STRING:
                                        $m .= self::writeLShort(strlen($d[1])) . $d[1];
                                        break;
                                case Entity::DATA_TYPE_SLOT:
                                        $m .= self::writeLShort($d[1][0]);
                                        $m .= self::writeByte($d[1][1]);
                                        $m .= self::writeLShort($d[1][2]);
                                        break;
                                case Entity::DATA_TYPE_POS:
                                        $m .= self::writeLInt($d[1][0]);
                                        $m .= self::writeLInt($d[1][1]);
                                        $m .= self::writeLInt($d[1][2]);
                                        break;
                                case Entity::DATA_TYPE_LONG:
                                        $m .= self::writeLLong($d[1]);
                                        break;
                        }
                }
                $m .= "\x7f";

                return $m;
        }

        /**
         * Reads a metadata coded string
         *
         * @param               $value
         * @param bool          $types
         * @param Protocol|null $protocol wire protocol the metadata is for;
         *                                 null means the legacy 0.14/0.15 format
         *
         * @return array
         */
        public static function readMetadata($value, $types = false, Protocol $protocol = null){
                if($protocol !== null and $protocol->has(ProtocolInfo::CAP_VARINT_WIRE)){
                        return self::readMetadata16($value, $types, $protocol);
                }

                $offset = 0;
                $m = [];
                $b = ord($value{$offset});
                ++$offset;
                while($b !== 127 and isset($value{$offset})){
                        $bottom = $b & 0x1F;
                        $type = $b >> 5;
                        switch($type){
                                case Entity::DATA_TYPE_BYTE:
                                        $r = self::readByte($value{$offset});
                                        ++$offset;
                                        break;
                                case Entity::DATA_TYPE_SHORT:
                                        $r = self::readLShort(substr($value, $offset, 2));
                                        $offset += 2;
                                        break;
                                case Entity::DATA_TYPE_INT:
                                        $r = self::readLInt(substr($value, $offset, 4));
                                        $offset += 4;
                                        break;
                                case Entity::DATA_TYPE_FLOAT:
                                        $r = self::readLFloat(substr($value, $offset, 4));
                                        $offset += 4;
                                        break;
                                case Entity::DATA_TYPE_STRING:
                                        $len = self::readLShort(substr($value, $offset, 2));
                                        $offset += 2;
                                        $r = substr($value, $offset, $len);
                                        $offset += $len;
                                        break;
                                case Entity::DATA_TYPE_SLOT:
                                        $r = [];
                                        $r[] = self::readLShort(substr($value, $offset, 2));
                                        $offset += 2;
                                        $r[] = ord($value{$offset});
                                        ++$offset;
                                        $r[] = self::readLShort(substr($value, $offset, 2));
                                        $offset += 2;
                                        break;
                                case Entity::DATA_TYPE_POS:
                                        $r = [];
                                        for($i = 0; $i < 3; ++$i){
                                                $r[] = self::readLInt(substr($value, $offset, 4));
                                                $offset += 4;
                                        }
                                        break;
                                case Entity::DATA_TYPE_LONG:
                                        $r = self::readLLong(substr($value, $offset, 4));
                                        $offset += 8;
                                        break;
                                default:
                                        return [];

                        }
                        if($types === true){
                                $m[$bottom] = [$r, $type];
                        }else{
                                $m[$bottom] = $r;
                        }
                        $b = ord($value{$offset});
                        ++$offset;
                }

                return $m;
        }

        /**
         * Reads a byte boolean
         *
         * @param $b
         *
         * @return bool
         */
        public static function readBool($b){
                return self::readByte($b, false) === 0 ? false : true;
        }

        /**
         * Writes a byte boolean
         *
         * @param $b
         *
         * @return bool|string
         */
        public static function writeBool($b){
                return self::writeByte($b === true ? 1 : 0);
        }

        /**
         * Reads an unsigned/signed byte
         *
         * @param string $c
         * @param bool   $signed
         *
         * @return int
         */
        public static function readByte($c, $signed = true){
                $b = ord($c{0});

                if($signed){
                        if(PHP_INT_SIZE === 8){
                                return $b << 56 >> 56;
                        }else{
                                return $b << 24 >> 24;
                        }
                }else{
                        return $b;
                }
        }

        /**
         * Writes an unsigned/signed byte
         *
         * @param $c
         *
         * @return string
         */
        public static function writeByte($c){
                return chr($c);
        }

        /**
         * Reads a 16-bit unsigned big-endian number
         *
         * @param $str
         *
         * @return int
         */
        public static function readShort($str){
                return unpack("n", $str)[1];
        }

        /**
         * Reads a 16-bit signed big-endian number
         *
         * @param $str
         *
         * @return int
         */
        public static function readSignedShort($str){
                if(PHP_INT_SIZE === 8){
                        return unpack("n", $str)[1] << 48 >> 48;
                }else{
                        return unpack("n", $str)[1] << 16 >> 16;
                }
        }

        /**
         * Writes a 16-bit signed/unsigned big-endian number
         *
         * @param $value
         *
         * @return string
         */
        public static function writeShort($value){
                return pack("n", $value);
        }

        /**
         * Reads a 16-bit unsigned little-endian number
         *
         * @param      $str
         *
         * @return int
         */
        public static function readLShort($str){
                return unpack("v", $str)[1];
        }

        /**
         * Reads a 16-bit signed little-endian number
         *
         * @param      $str
         *
         * @return int
         */
        public static function readSignedLShort($str){
                if(PHP_INT_SIZE === 8){
                        return unpack("v", $str)[1] << 48 >> 48;
                }else{
                        return unpack("v", $str)[1] << 16 >> 16;
                }
        }

        /**
         * Writes a 16-bit signed/unsigned little-endian number
         *
         * @param $value
         *
         * @return string
         */
        public static function writeLShort($value){
                return pack("v", $value);
        }

        public static function readInt($str){
                if(strlen($str) != 4) return 0;
                if(PHP_INT_SIZE === 8){
                        return unpack("N", $str)[1] << 32 >> 32;
                }else{
                        return unpack("N", $str)[1];
                }
        }

        public static function writeInt($value){
                return pack("N", $value);
        }

        public static function readLInt($str){
                if(PHP_INT_SIZE === 8){
                        return unpack("V", $str)[1] << 32 >> 32;
                }else{
                        return unpack("V", $str)[1];
                }
        }

        public static function writeLInt($value){
                return pack("V", $value);
        }

        public static function readFloat($str){
                return ENDIANNESS === self::BIG_ENDIAN ? unpack("f", $str)[1] : unpack("f", strrev($str))[1];
        }

        public static function writeFloat($value){
                return ENDIANNESS === self::BIG_ENDIAN ? pack("f", $value) : strrev(pack("f", $value));
        }

        public static function readLFloat($str){
                return ENDIANNESS === self::BIG_ENDIAN ? unpack("f", strrev($str))[1] : unpack("f", $str)[1];
        }

        public static function writeLFloat($value){
                return ENDIANNESS === self::BIG_ENDIAN ? strrev(pack("f", $value)) : pack("f", $value);
        }

        public static function printFloat($value){
                return preg_replace("/(\\.\\d+?)0+$/", "$1", sprintf("%F", $value));
        }

        public static function readDouble($str){
                return ENDIANNESS === self::BIG_ENDIAN ? unpack("d", $str)[1] : unpack("d", strrev($str))[1];
        }

        public static function writeDouble($value){
                return ENDIANNESS === self::BIG_ENDIAN ? pack("d", $value) : strrev(pack("d", $value));
        }

        public static function readLDouble($str){
                return ENDIANNESS === self::BIG_ENDIAN ? unpack("d", strrev($str))[1] : unpack("d", $str)[1];
        }

        public static function writeLDouble($value){
                return ENDIANNESS === self::BIG_ENDIAN ? strrev(pack("d", $value)) : pack("d", $value);
        }

        public static function readLong($x){
                if(PHP_INT_SIZE === 8){
                        $int = unpack("N*", $x);
                        return ($int[1] << 32) | $int[2];
                }else{
                        $value = "0";
                        for($i = 0; $i < 8; $i += 2){
                                $value = bcmul($value, "65536", 0);
                                $value = bcadd($value, self::readShort(substr($x, $i, 2)), 0);
                        }

                        if(bccomp($value, "9223372036854775807") == 1){
                                $value = bcadd($value, "-18446744073709551616");
                        }

                        return $value;
                }
        }

        public static function writeLong($value){
                if(PHP_INT_SIZE === 8){
                        return pack("NN", $value >> 32, $value & 0xFFFFFFFF);
                }else{
                        $x = "";

                        if(bccomp($value, "0") == -1){
                                $value = bcadd($value, "18446744073709551616");
                        }

                        $x .= self::writeShort(bcmod(bcdiv($value, "281474976710656"), "65536"));
                        $x .= self::writeShort(bcmod(bcdiv($value, "4294967296"), "65536"));
                        $x .= self::writeShort(bcmod(bcdiv($value, "65536"), "65536"));
                        $x .= self::writeShort(bcmod($value, "65536"));

                        return $x;
                }
        }

        public static function readLLong($str){
                return self::readLong(strrev($str));
        }

        public static function writeLLong($value){
                return strrev(self::writeLong($value));
        }

        /*
         * -----------------------------------------------------------------
         * Varints (0.16 wire format)
         *
         * Unsigned varints are the LEB128 base-128 encoding; signed varints
         * are the zigzag variant (sign bit folded into the low bit).
         * -----------------------------------------------------------------
         */

        /**
         * Reads a signed (zigzag) varint32 from a stream.
         *
         * @param BinaryStream $stream
         *
         * @return int
         */
        public static function readVarInt($stream){
                $shift = PHP_INT_SIZE === 8 ? 63 : 31;
                $raw = self::readUnsignedVarInt($stream);
                $temp = ((($raw << $shift) >> $shift) ^ $raw) >> 1;

                return $temp ^ ($raw & (1 << $shift));
        }

        /**
         * Reads an unsigned varint32 from a stream.
         *
         * @param BinaryStream $stream
         *
         * @return int
         */
        public static function readUnsignedVarInt($stream){
                $value = 0;
                $i = 0;
                do{
                        if($i > 63){
                                throw new \UnexpectedValueException("Varint did not terminate after 10 bytes!");
                        }
                        $value |= (($b = $stream->getByte()) & 0x7f) << $i;
                        $i += 7;
                }while($b & 0x80);

                return $value;
        }

        /**
         * Writes a signed (zigzag) varint32.
         *
         * @param int $v
         *
         * @return string
         */
        public static function writeVarInt($v){
                return self::writeUnsignedVarInt(($v << 1) ^ ($v >> (PHP_INT_SIZE === 8 ? 63 : 31)));
        }

        /**
         * Writes an unsigned varint32.
         *
         * @param int $v
         *
         * @return string
         */
        public static function writeUnsignedVarInt($v){
                $buf = "";
                $loops = 0;
                do{
                        if($loops > 9){
                                throw new \UnexpectedValueException("Varint cannot be longer than 10 bytes!"); //for safety reasons
                        }
                        $w = $v & 0x7f;
                        if(($v >> 7) !== 0){
                                $w = $v | 0x80;
                        }
                        $buf .= self::writeByte($w);
                        $v = (($v >> 7) & (PHP_INT_MAX >> 6)); //PHP really needs a logical right-shift operator
                        ++$loops;
                }while($v);

                return $buf;
        }

        /*
         * -----------------------------------------------------------------
         * 1.1 varlongs
         *
         * 1.1 widened a few scalar fields (AnimatePacket's entity id) from
         * varint32 to varint64. Server-side values are small, so the wire
         * forms coincide; the helpers exist for parity with the spec.
         * -----------------------------------------------------------------
         */

        /**
         * Writes a signed (zigzag) varint64.
         *
         * @param int $v
         *
         * @return string
         */
        public static function writeVarLong($v){
                return self::writeUnsignedVarLong(($v << 1) ^ ($v >> 63));
        }

        /**
         * Writes an unsigned varint64.
         *
         * @param int $v
         *
         * @return string
         */
        public static function writeUnsignedVarLong($v){
                $buf = "";
                $loops = 0;
                do{
                        if($loops > 9){
                                throw new \UnexpectedValueException("Varlong cannot be longer than 10 bytes!");
                        }
                        $w = $v & 0x7f;
                        if(($v >> 7) !== 0){
                                $w = $v | 0x80;
                        }
                        $buf .= self::writeByte($w);
                        $v = (($v >> 7) & (PHP_INT_MAX >> 6));
                        ++$loops;
                }while($v);

                return $buf;
        }

        /**
         * Reads a signed (zigzag) varint64 from a stream.
         *
         * @param BinaryStream $stream
         *
         * @return int
         */
        public static function readVarLong($stream){
                $raw = self::readUnsignedVarLong($stream);

                return (($raw << 63) >> 63) ^ ($raw >> 1);
        }

        /**
         * Reads an unsigned varint64 from a stream.
         *
         * @param BinaryStream $stream
         *
         * @return int
         */
        public static function readUnsignedVarLong($stream){
                $value = 0;
                $i = 0;
                do{
                        if($i > 63){
                                throw new \UnexpectedValueException("Varlong did not terminate after 10 bytes!");
                        }
                        $value |= (($b = $stream->getByte()) & 0x7f) << $i;
                        $i += 7;
                }while($b & 0x80);

                return $value;
        }

        /*
         * -----------------------------------------------------------------
         * 0.16 metadata (protocol 91)
         *
         * The record layout changed (uvarint count/key/type) AND the key
         * numbers moved: nametag went 2 -> 4, air 1 -> 7, potion color 7 -> 8,
         * potion ambient 8 -> 9, lead holder 23 -> 38, and the booleans
         * (show nametag, silent, no-ai, leashed) folded into the DATA_FLAGS
         * long as bits 14, 17, 16 and 25.
         * -----------------------------------------------------------------
         */

        /**
         * 0.15 metadata key -> 0.16 metadata key for keys that survived.
         *
         * @var int[]
         */
        private static $metaKeys16 = [
                Entity::DATA_AIR => 7,             //short
                Entity::DATA_NAMETAG => 4,         //string
                Entity::DATA_POTION_COLOR => 8,    //int
                Entity::DATA_POTION_AMBIENT => 9   //byte
        ];

        /**
         * 0.15 metadata keys that became flag bits inside DATA_FLAGS.
         *
         * @var int[] 0.15 key => 0.16 flag bit
         */
        private static $metaFlagBits16 = [
                Entity::DATA_SHOW_NAMETAG => 14,
                Entity::DATA_SILENT => 17,
                Entity::DATA_NO_AI => 16,
                Entity::DATA_LEAD => 25
        ];

        /**
         * Entity-class-specific 0.15 keys that moved AGAIN on the 1.0 wire
         * (CAP_ENTITY_ATTRIBUTES). 0.16 kept the 0.14-style per-entity key,
         * so these are only applied when the receiving protocol is 1.0+.
         *
         * Sheep wool color: 0.14-0.16 key 16 -> 1.0+ DATA_COLOUR key 3.
         * Without the remap every 1.0/1.1 viewer renders white sheep
         * (the unmapped 16 falls on a minecart display key there).
         *
         * NOTE the wolf collar is NOT here: key 3 on the 1.0/1.1-era
         * client tints the WHOLE wolf body, not the collar (verified on
         * a real 1.0 client) - the hardcoded WolfRenderer still reads
         * its collar colour from the TamableAnimal-era key 20, which is
         * what the 0.16 table below sends.
         *
         * @var array<string, int[]> context => [0.15 key => 1.0+ key]
         */
        private static $metaKeys100Context = [
                'sheep' => [
                        16 => 3 //DATA_COLOR_INFO -> DATA_COLOUR
                ]
        ];

        /**
         * 0.15 metadata keys whose meaning is entity-class specific. Keys not
         * listed here that collide across classes (for example key 16 is
         * player flags, sheep colour, villager profession and bat resting)
         * stay unchanged outside the classes listed below, matching src16.
         *
         * @var array<string, int[]> context => [0.15 key => 0.16 key]
         */
        private static $metaKeys16Context = [
                'human' => [
                        16 => 27, //DATA_PLAYER_FLAGS
                        17 => 29  //DATA_PLAYER_BED_POSITION
                ],
                'creeper' => [
                        16 => 21, //DATA_SWELL_DIRECTION
                        17 => 19, //DATA_SWELL
                        18 => 20  //DATA_SWELL_OLD
                ],
                'boat' => [
                        20 => 2   //DATA_WOOD_ID -> DATA_VARIANT
                ],
                'wolf' => [
                        /*
                         * Collar colour: the input vocabulary keeps it on
                         * 16 (the 0.14-0.16 "synched data 0x10" family),
                         * but the wolf's own slot there is the Tamable
                         * key 20 (TamableAnimal-era Wolf::getCollarColor
                         * reads getInt8(0x14)); the 0.16 client never
                         * renumbered it and key 3 (DATA_COLOUR) is a
                         * whole-body tint on these clients.
                         */
                        16 => 20 //DATA_COLLAR_COLOR
                ]
        ];

        /**
         * Entity-class-specific 0.15 keys that became bits in DATA_FLAGS.
         *
         * @var array<string, int[]> context => [0.15 key => 0.16 flag bit]
         */
        private static $metaFlagBits16Context = [
                'bat' => [
                        16 => 19 //DATA_IS_RESTING -> DATA_FLAG_RESTING
                ],
                'blaze' => [
                        /*
                         * Blaze synched key 0x10 bit 0 (the burning aura,
                         * Blaze::setCharged) became DATA_FLAG_CHARGED
                         * (bit 23 on 0.16/1.0, +3 to 26 on 1.1 via $flagBit).
                         */
                        16 => 23
                ],
                'creeper' => [
                        19 => 9, //DATA_POWERED -> DATA_FLAG_POWERED
                        /*
                         * Input key 21: DATA_FLAG_IGNITED (bit 10 on
                         * 0.16/1.0/1.1) - set while a creeper's fuse
                         * burns; 1.0+ clients play the swelling from
                         * this flag plus the fuse length (key 56).
                         */
                        21 => 10
                ],
                'enderman' => [
                        /*
                         * Input key 18 (EnderMan synched data 0x12,
                         * _setCreepy - the screaming state):
                         * DATA_FLAG_ANGRY - bit 21 on 0.16/1.0, shifted
                         * to 24 on 1.1 by $flagBit.
                         */
                        18 => 21
                ],
                'tnt' => [
                        21 => 10
                ]
        ];

        /**
         * Writes metadata in the 0.16 wire format.
         *
         * @param array            $data    0.15-style properties, [key => [type, value]]
         * @param string|null      $context Entity-specific metadata mapping
         * @param Protocol|null    $protocol wire protocol the metadata is for;
         *                                 1.0 widened the POS type to varints
         *
         * @return string
         */
        private static function writeMetadata16(array $data, $context = null, Protocol $protocol = null){
                $flags = 0;
                $hasFlags = false;

                /*
                 * 1.1 renumbered the DATA_FLAGS bits from RESTING (19) up: three
                 * new flags were inserted at 19-21, so every bit between 19 and
                 * 32 moved +3 and IDLING moved 36 -> 39. The mapping below takes
                 * a 0.16/1.0 bit and returns the bit the target wire expects.
                 */
                $meta110 = $protocol !== null && $protocol->has(ProtocolInfo::CAP_META_FLAGS_33);
                $flagBit = function($bit) use ($meta110){
                        if(!$meta110){
                                return $bit;
                        }
                        if($bit >= 19 and $bit <= 32){
                                return $bit + 3;
                        }
                        if($bit === 36){
                                return 39; //IDLING
                        }
                        return $bit;
                };

                /*
                 * DATA_SCALE (key 39 on 0.16/1.0/1.1, float): the era client
                 * positions the model from its synched scale, and an absent
                 * entry reads as 0 - collapsing the model's size/eye offset so
                 * every mob renders about one block above the ground. All
                 * reference servers (src16/src107/src115) send scale 1 on
                 * every entity. The 0.14 legacy writer must NOT get this key:
                 * 39 & 0x1F collides with DATA_POTION_COLOR there.
                 */
                if(!isset($data[39])){
                        /*
                         * The 1.0+ clients size the BODY of an entity from
                         * DATA_SCALE, not from the baby flag alone: vanilla's
                         * baby events set scale 0.5 alongside the flag, and
                         * scale 1.0 on a flagged baby renders the baby model
                         * at full size - an adult body under a baby head.
                         * The 0.14-0.16 clients scale babies from the
                         * AGEABLE key themselves, so they keep scale 1.
                         */
                        /*
                         * NOT `and`: `=` binds tighter than `and`, so
                         * `$baby = isset($data[14]) and ...` assigned the
                         * isset() itself - EVERY Ageable (adult cows and
                         * wolves included) came out a "baby" and 1.0+
                         * rendered every animal at scale 0.5. Use &&.
                         */
                        $baby = isset($data[14]) && ((((int) $data[14][1]) & 1) !== 0); //AGEABLE baby bit
                        $scale = ($baby and $protocol !== null and $protocol->has(ProtocolInfo::CAP_ENTITY_ATTRIBUTES)) ? 0.5 : 1.0;
                        /*
                         * Same story for the cave spider: on 1.0+ its model
                         * is the SPIDER geometry scaled 0.7 (the vanilla
                         * client entity definition runs geometry.spider
                         * with script scale 0.7), so a plain scale 1 renders
                         * a full-size spider. 0.14-0.16 clients hardcode the
                         * small cave spider model and ignore the scale.
                         */
                        if($context === 'cavespider' and $protocol !== null and $protocol->has(ProtocolInfo::CAP_ENTITY_ATTRIBUTES)){
                                $scale = ($scale === 1.0 ? 0.7 : $scale * 0.7);
                        }
                        $data[39] = [Entity::DATA_TYPE_FLOAT, $scale]; //DATA_SCALE
                }

                if(isset($data[Entity::DATA_AIR])){
                        $air = (int) $data[Entity::DATA_AIR][1];
                        if($air > 400){
                                $air = 400;
                        }
                        //the 0.14 engine's full tank is 300; the 0.16/1.0/1.1
                        //clients expect 400 (anything below shows drowning
                        //bubbles on land mobs)
                        if($air >= 300){
                                $air = 400;
                        }else{
                                $air = (int) floor($air * 400 / 300);
                        }
                        $data[Entity::DATA_AIR] = [Entity::DATA_TYPE_SHORT, $air];
                        if($air >= 400){
                                //DATA_FLAG_BREATHING: bit 30 on 0.16/1.0, bit 33 on 1.1.
                                //Writing the 1.0 bit on the 1.1 wire marks the entity
                                //as GLIDING - 1.1 players have no elytra to glide with.
                                $flags |= 1 << $flagBit(30);
                        }
                        $hasFlags = true;
                        //DATA_MAX_AIR: key 44 on 0.16 and 1.0, key 43 on 1.1
                        //(1.0's key 43 is DATA_URL_TAG - a short there is a
                        //corrupted string tag). Writing the wrong key puts a
                        //bogus entry on every entity and the client draws the
                        //villager trade emerald over its head in answer.
                        if($protocol !== null and $protocol->has(ProtocolInfo::CAP_MAXAIR_43)){
                                $data[43] = [Entity::DATA_TYPE_SHORT, 400]; //DATA_MAX_AIR on 1.1
                        }else{
                                $data[44] = [Entity::DATA_TYPE_SHORT, 400]; //DATA_MAX_AIR on 0.16/1.0
                        }
                }

                if($meta110 and $context === 'human'){
                        //1.1 players need CAN_CLIMB (bit 19) to climb ladders;
                        //the reference implementation sets it at login.
                        $flags |= 1 << 19;
                        $hasFlags = true;
                }

                $ctxFlagBits = ($context !== null and isset(self::$metaFlagBits16Context[$context])) ? self::$metaFlagBits16Context[$context] : [];
                $folded = [];

                // First pass: collect every flag that now lives in DATA_FLAGS.
                //Context-specific flag bits win over the generic table - the
                //entity-class-specific meaning of a key (enderman key 24 =
                //ANGRY) must not fall through to the generic one (key 24 =
                //leashed).
                foreach($data as $key => $d){
                        if($key === Entity::DATA_FLAGS){
                                /*
                                 * The input flag bits 0-32 mean the same on the
                                 * 0.16/1.0 wire (Genisys-era constants - INLOVE
                                 * 7, SITTING 20, ANGRY 21, TAMED 24, SHEARED
                                 * 26, ...), so the whole range folds straight
                                 * through. The old 0x3f mask dropped every
                                 * state bit above INVISIBLE - tamed pets never
                                 * sat, sheep never showed sheared, and love
                                 * hearts never rendered on 0.16+.
                                 *
                                 * Bits set DIRECTLY on DATA_FLAGS must cross the
                                 * same 1.1 shift the folded keys get ($flagBit):
                                 * 1.1 moved bits 19-32 up by three, so writing
                                 * the raw value put a TAMED wolf (24) on 1.1's
                                 * ANGRY (21 base) bit.
                                 */
                                $direct = ((int) $d[1]) & 0x1FFFFFFFF; //bits 0-32
                                if($meta110){
                                        $shifted = 0;
                                        for($bit = 0; $bit <= 32; ++$bit){
                                                if(($direct >> $bit) & 1){
                                                        $shifted |= 1 << $flagBit($bit);
                                                }
                                        }
                                        $direct = $shifted;
                                }
                                $flags |= $direct;
                                $hasFlags = true;
                        }elseif($key === 14){
                                //Ageable DATA_AGEABLE_FLAGS (bit 0) is DATA_FLAG_BABY (bit 11)
                                if(((int) $d[1] & 1) !== 0){
                                        $flags |= 1 << 11;
                                }
                                $hasFlags = true;
                                $folded[$key] = true;
                        }elseif(isset($ctxFlagBits[$key])){
                                if((int) $d[1] !== 0){
                                        $flags |= 1 << $flagBit($ctxFlagBits[$key]);
                                }
                                $hasFlags = true;
                                $folded[$key] = true;
                        }elseif(isset(self::$metaFlagBits16[$key])){
                                if((int) $d[1] !== 0){
                                        $flags |= 1 << $flagBit(self::$metaFlagBits16[$key]);
                                        if($key === Entity::DATA_SHOW_NAMETAG and $context === 'human'){
                                                //0.16 players/NPCs need CAN_SHOW_NAMETAG (14) and
                                                //ALWAYS_SHOW_NAMETAG (15), matching src16 Player::spawnTo.
                                                $flags |= 1 << 15;
                                        }
                                }
                                $hasFlags = true;
                                $folded[$key] = true;
                        }
                }

                $ctxKeys = ($context !== null and isset(self::$metaKeys16Context[$context])) ? self::$metaKeys16Context[$context] : [];
                if($context !== null and isset(self::$metaKeys100Context[$context])
                                and $protocol !== null and $protocol->has(ProtocolInfo::CAP_ENTITY_ATTRIBUTES)){
                        /*
                         * 1.0+ moved these keys again - they win over the
                         * 0.16 table. The union operator, NOT array_merge:
                         * these tables are keyed by 0.15 metadata key, and
                         * array_merge renumbers integer keys (16 => 3
                         * became 0 => 3, silently dropping the remap).
                         */
                        $ctxKeys = self::$metaKeys100Context[$context] + $ctxKeys;
                }
                $entries = [];

                /*
                 * 1.0+ (CAP_ENTITY_ATTRIBUTES) renumbered the metadata
                 * keys again: the creeper swell state moved out of the
                 * 0.16 keys (19/20/21) into DATA_FLAG_IGNITED (already
                 * folded above from input key 21) plus the new
                 * DATA_FUSE_LENGTH (key 56, fed from input key 22).
                 *
                 * NOTE: `=` binds tighter than `and` - the whole check
                 * must be parenthesized or $fuseKey becomes just the
                 * null comparison (always true on this path).
                 */
                $fuseKey = ($protocol !== null and $protocol->has(ProtocolInfo::CAP_ENTITY_ATTRIBUTES));

                // Second pass: remap keys and fold the flag records away.
                foreach($data as $key => $d){
                        if(isset($folded[$key])){
                                continue;
                        }
                        if($key === Entity::DATA_FLAGS){
                                $entries[Entity::DATA_FLAGS] = [Entity::DATA_TYPE_LONG, $flags];
                                continue;
                        }

                        if($key === 22){
                                //input key 22: fuse length for creepers/primed TNT
                                if($fuseKey and ($context === 'creeper' or $context === 'tnt')){
                                        $entries[56] = [Entity::DATA_TYPE_INT, (int) $d[1]]; //DATA_FUSE_LENGTH
                                }
                                continue; //0.16 renders swell from its own keys
                        }
                        if($fuseKey and $context === 'creeper' and ($key === 16 or $key === 17 or $key === 18)){
                                //the 0.16 swell keys do not exist on 1.0+
                                continue;
                        }

                        $wireKey = $key;
                        if(isset($ctxKeys[$key])){
                                $wireKey = $ctxKeys[$key];
                                if($context === 'boat' and $key === 20){
                                        //0.16 DATA_VARIANT is an int, not a byte
                                        $d = [Entity::DATA_TYPE_INT, (int) $d[1]];
                                }
                        }elseif(isset(self::$metaKeys16[$key])){
                                $wireKey = self::$metaKeys16[$key];
                        }elseif($key === Entity::DATA_LEAD_HOLDER){
                                $wireKey = 38;
                        }
                        $entries[$wireKey] = $d;
                }

                if($hasFlags and !isset($entries[Entity::DATA_FLAGS])){
                        $entries[Entity::DATA_FLAGS] = [Entity::DATA_TYPE_LONG, $flags];
                }

                $stream = new BinaryStream();
                $stream->putUnsignedVarInt(count($entries));

                foreach($entries as $wireKey => $d){
                        $stream->putUnsignedVarInt($wireKey);
                        $stream->putUnsignedVarInt($d[0]);
                        switch($d[0]){
                                case Entity::DATA_TYPE_BYTE:
                                        $stream->putByte($d[1]);
                                        break;
                                case Entity::DATA_TYPE_SHORT:
                                        $stream->putLShort($d[1]); //signed!
                                        break;
                                case Entity::DATA_TYPE_INT:
                                        $stream->putVarInt($d[1]);
                                        break;
                                case Entity::DATA_TYPE_FLOAT:
                                        $stream->putLFloat($d[1]);
                                        break;
                                case Entity::DATA_TYPE_STRING:
                                        $stream->putUnsignedVarInt(strlen($d[1]));
                                        $stream->put($d[1]);
                                        break;
                                case Entity::DATA_TYPE_SLOT:
                                        self::putSlot16($stream, Item::get($d[1][0], $d[1][2], $d[1][1])); //id, damage, count
                                        break;
                                case Entity::DATA_TYPE_POS:
                                        if($protocol !== null and $protocol->has(ProtocolInfo::CAP_POS_VARINT)){
                                                // 1.0: three signed varints
                                                $stream->putVarInt((int) $d[1][0]);
                                                $stream->putVarInt((int) $d[1][1]);
                                                $stream->putVarInt((int) $d[1][2]);
                                        }else{
                                                // 0.16: varint x, byte y, varint z
                                                $stream->putBlockCoords((int) $d[1][0], (int) $d[1][1], (int) $d[1][2]);
                                        }
                                        break;
                                case Entity::DATA_TYPE_LONG:
                                        $stream->putVarInt($d[1]); //server entity ids fit comfortably
                                        break;
                                default:
                                        $stream->putByte(0);
                        }
                }

                return $stream->getBuffer();
        }

        /**
         * Writes an item the way the 0.16 wire writes slots: varint id,
         * varint aux (damage<<8|count), LShort-tagged NBT. A 1.1 Protocol
         * appends the canPlaceOn / canDestroy entry counts behind the NBT.
         *
         * @param BinaryStream $stream
         * @param Item         $item
         * @param Protocol|null $protocol
         */
        public static function putSlot16(BinaryStream $stream, Item $item, Protocol $protocol = null){
                if($item->getId() === 0){
                        $stream->putVarInt(0);

                        return;
                }

                $stream->putVarInt($item->getId());
                $auxValue = (($item->getDamage() === null ? -1 : $item->getDamage()) << 8) | $item->getCount();
                $stream->putVarInt($auxValue);
                $nbt = $item->getCompoundTag();
                $stream->putLShort(strlen($nbt));
                $stream->put($nbt);

                if($protocol !== null and $protocol->has(ProtocolInfo::CAP_SLOT_FILTERS)){
                        // 1.1: every non-empty slot ends with the two filter counts.
                        $stream->putUnsignedVarInt(0); //canPlaceOn entries
                        $stream->putUnsignedVarInt(0); //canDestroy entries
                }
        }

        /**
         * Reads an item the way the 0.16 wire writes slots. A 1.1 Protocol
         * expects the canPlaceOn / canDestroy entry counts behind the NBT.
         *
         * @param BinaryStream $stream
         * @param Protocol|null $protocol
         *
         * @return Item
         */
        public static function getSlot16(BinaryStream $stream, Protocol $protocol = null){
                $id = $stream->getVarInt();

                if($id <= 0){
                        return Item::get(0, 0, 0);
                }

                $auxValue = $stream->getVarInt();
                $data = $auxValue >> 8;
                $cnt = $auxValue & 0xff;

                $nbtLen = $stream->getLShort();
                $nbt = "";

                if($nbtLen > 0){
                        $nbt = $stream->get($nbtLen);
                }

                if($protocol !== null and $protocol->has(ProtocolInfo::CAP_SLOT_FILTERS)){
                        $stream->getUnsignedVarInt(); //canPlaceOn entries
                        $stream->getUnsignedVarInt(); //canDestroy entries
                }

                return Item::get($id, $data, $cnt, $nbt);
        }

        /**
         * Reads metadata in the 0.16 wire format back into 0.15-style properties.
         *
         * @param string         $value
         * @param bool           $types
         * @param Protocol|null  $protocol
         *
         * @return array
         */
        private static function readMetadata16($value, $types, Protocol $protocol = null){
                $stream = new BinaryStream();
                $stream->setBuffer($value);
                $count = $stream->getUnsignedVarInt();
                $data = [];

                $flags = null;
                for($i = 0; $i < $count; ++$i){
                        $wireKey = $stream->getUnsignedVarInt();
                        $type = $stream->getUnsignedVarInt();
                        $v = null;
                        switch($type){
                                case Entity::DATA_TYPE_BYTE:
                                        $v = $stream->getByte();
                                        break;
                                case Entity::DATA_TYPE_SHORT:
                                        $v = $stream->getLShort(true); //signed
                                        break;
                                case Entity::DATA_TYPE_INT:
                                        $v = $stream->getVarInt();
                                        break;
                                case Entity::DATA_TYPE_FLOAT:
                                        $v = $stream->getLFloat();
                                        break;
                                case Entity::DATA_TYPE_STRING:
                                        $len = $stream->getUnsignedVarInt();
                                        $v = $stream->get($len);
                                        break;
                                case Entity::DATA_TYPE_SLOT:
                                        $item = self::getSlot16($stream);
                                        $v = [$item->getId(), $item->getCount(), $item->getDamage()];
                                        break;
                                case Entity::DATA_TYPE_POS:
                                        $v = [0, 0, 0];
                                        if($protocol !== null and $protocol->has(ProtocolInfo::CAP_POS_VARINT)){
                                                $v[0] = $stream->getVarInt();
                                                $v[1] = $stream->getVarInt();
                                                $v[2] = $stream->getVarInt();
                                        }else{
                                                $stream->getBlockCoords($v[0], $v[1], $v[2]);
                                        }
                                        break;
                                case Entity::DATA_TYPE_LONG:
                                        $v = $stream->getVarInt();
                                        break;
                                case Entity::DATA_TYPE_VECTOR3F:
                                        $v = [0.0, 0.0, 0.0];
                                        $stream->getVector3f($v[0], $v[1], $v[2]);
                                        break;
                                default:
                                        $v = [];
                        }

                        if($wireKey === 0){
                                $flags = $v;
                                continue; //expanded below
                        }

                        $key = $wireKey;
                        if($wireKey === 4){
                                $key = Entity::DATA_NAMETAG;
                        }elseif($wireKey === 7){
                                $key = Entity::DATA_AIR;
                        }elseif($wireKey === 8){
                                $key = Entity::DATA_POTION_COLOR;
                        }elseif($wireKey === 9){
                                $key = Entity::DATA_POTION_AMBIENT;
                        }elseif($wireKey === 38){
                                $key = Entity::DATA_LEAD_HOLDER;
                        }

                        if($types === true){
                                $data[$key] = [$v, $type];
                        }else{
                                $data[$key] = $v;
                        }
                }

                if($flags !== null){
                        //unfold the 0.16 flag bits back into 0.15 properties
                        $bits = (int) $flags;
                        $data[Entity::DATA_FLAGS] = $types === true ? [$bits & 0x3f, Entity::DATA_TYPE_BYTE] : $bits & 0x3f;
                        foreach(self::$metaFlagBits16 as $src => $bit){
                                $v = (($bits >> $bit) & 1) === 1 ? 1 : 0;
                                $data[$src] = $types === true ? [$v, Entity::DATA_TYPE_BYTE] : $v;
                        }
                }

                return $data;
        }

}
