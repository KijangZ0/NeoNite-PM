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

namespace pocketmine\utils;

/**
 * XorShift128Engine Random Number Noise, used for fast seeded values
 * Most of the code in this class was adapted from the XorShift128Engine in the php-random library.
 *
 * On 64-bit PHP the engine runs on native 64-bit ints (original
 * behaviour, bit-identical to stock neonite). On 32-bit PHP the masks
 * (& 0xffffffff) and shifts (<< 17, << 31) would silently truncate, so
 * the exact same arithmetic is re-implemented on PortableLong pairs.
 * Both paths produce identical streams (verified by scripts/smoke_test.php).
 */
class Random{
        const X = 123456789;
        const Y = 362436069;
        const Z = 521288629;
        const W = 88675123;

        /**
         * @var int[]|float[]|int|float XorShift128 state, as a PortableLong
         * [hi, lo] pair when the portable math is active
         */
        private $x;

        /**
         * @var int[]|float[]|int|float
         */
        private $y;

        /**
         * @var int[]|float[]|int|float
         */
        private $z;

        /**
         * @var int[]|float[]|int|float
         */
        private $w;

        protected $seed;

        /** @var bool use the 32-bit portable math */
        private $portable = false;

        /**
         * @param int|float|array $seed Integer to be used as seed (the
         *                               portable path also accepts a
         *                               PortableLong pair, e.g. the result
         *                               of Generator::chunkXorSeed()).
         */
        public function __construct($seed = -1){
                $this->portable = PortableLong::usePortable();

                if($seed === -1){
                        $seed = time();
                }

                $this->setSeed($seed);
        }

        /**
         * @param int|float|array $seed Integer to be used as seed.
         */
        public function setSeed($seed){
                if($this->portable){
                        $px = is_array($seed) ? $seed : PortableLong::pair($seed);
                        $this->seed = $seed;

                        /* exact port of the native expressions below:
                         *   x = X ^ seed
                         *   y = (Y ^ (seed << 17)) | ((seed >> 15) & 0x7fffffff)
                         *   z = (Z ^ (seed << 31)) | ((seed >>  1) & 0x7fffffff)
                         *   w = (W ^ (seed << 18)) | ((seed >> 14) & 0x7fffffff)
                         * (PHP precedence: & > ^ > |)
                         */
                        $this->x = PortableLong::xor64([0, self::X], $px);
                        $this->y = PortableLong::or64(
                                PortableLong::xor64([0, self::Y], PortableLong::shl64($px, 17)),
                                PortableLong::pair(PortableLong::shiftLow31($px, 15)));
                        $this->z = PortableLong::or64(
                                PortableLong::xor64([0, self::Z], PortableLong::shl64($px, 31)),
                                PortableLong::pair(PortableLong::shiftLow31($px, 1)));
                        $this->w = PortableLong::or64(
                                PortableLong::xor64([0, self::W], PortableLong::shl64($px, 18)),
                                PortableLong::pair(PortableLong::shiftLow31($px, 14)));
                        return;
                }

                $this->seed = $seed;
                $this->x = self::X ^ $seed;
                $this->y = self::Y ^ ($seed << 17) | (($seed >> 15) & 0x7fffffff) & 0xffffffff;
                $this->z = self::Z ^ ($seed << 31) | (($seed >>  1) & 0x7fffffff) & 0xffffffff;
                $this->w = self::W ^ ($seed << 18) | (($seed >> 14) & 0x7fffffff) & 0xffffffff;
        }
        public function getSeed(){
                return $this->seed;
        }

        /**
         * Returns an 31-bit integer (not signed)
         *
         * @return int
         */
        public function nextInt(){
                if($this->portable){
                        return (int) fmod($this->nextSignedInt(), 2147483648.0);
                }

                return $this->nextSignedInt() & 0x7fffffff;
        }

        /**
         * Returns a 32-bit integer (signed)
         *
         * On 64-bit PHP (native path) the value is a native int in
         * [0, 2^32); on the portable path it is the numerically identical
         * float.
         *
         * @return int|float
         */
        public function nextSignedInt(){
                if($this->portable){
                        /* t = (x ^ (x << 11)) & 0xffffffff */
                        $t = PortableLong::xor64($this->x, PortableLong::shl64($this->x, 11));
                        $t32 = $t[1];

                        $this->x = $this->y;
                        $this->y = $this->z;
                        $this->z = $this->w;

                        /* w = (w ^ ((w >> 19) & 0x7fffffff) ^ (t ^ ((t >> 8) & 0x7fffffff))) & 0xffffffff */
                        $inner = PortableLong::xor64(
                                PortableLong::pair($t32),
                                PortableLong::pair(PortableLong::shiftLow31(PortableLong::pair($t32), 8)));
                        $w2 = PortableLong::xor64(
                                PortableLong::xor64($this->w, PortableLong::pair(PortableLong::shiftLow31($this->w, 19))),
                                $inner);
                        $this->w = [0, $w2[1]];

                        return $this->w[1];
                }

                $t = ($this->x ^ ($this->x << 11)) & 0xffffffff;

                $this->x = $this->y;
                $this->y = $this->z;
                $this->z = $this->w;
                $this->w = ($this->w ^ (($this->w >> 19) & 0x7fffffff)
                                                         ^ ($t ^ (($t >> 8) & 0x7fffffff))) & 0xffffffff;

                return $this->w;
        }

        /**
         * Returns a float between 0.0 and 1.0 (inclusive)
         *
         * @return float
         */
        public function nextFloat(){
                return $this->nextInt() / 0x7fffffff;
        }

        /**
         * Returns a float between -1.0 and 1.0 (inclusive)
         *
         * @return float
         */
        public function nextSignedFloat(){
                return $this->nextSignedInt() / 0x7fffffff;
        }

        /**
         * Returns a random boolean
         *
         * @return bool
         */
        public function nextBoolean(){
                return fmod($this->nextSignedInt(), 2) == 0;
        }

        /**
         * Returns a random integer between $start and $end
         *
         * @param int $start default 0
         * @param int $end   default 0x7fffffff
         *
         * @return int
         */
        public function nextRange($start = 0, $end = 0x7fffffff){
                return $start + ($this->nextInt() % ($end + 1 - $start));
        }

        public function nextBoundedInt($bound){
                return $this->nextInt() % $bound;
        }

}