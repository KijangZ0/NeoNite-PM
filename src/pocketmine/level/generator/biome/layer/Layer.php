<?php

/*
 *
 *  _____   _____   __   _   _   _____  __    __  _____
 * /  ___| | ____| |  \ | | | | /  ___/ \ \  / / /  ___/
 * | |     | |__   |   \| | | | | |___   \ \/ /  | |___
 * | |  _  |  __|  | |\   | | | \___  \   \  /   \___  \
 * | |_| | | |___  | | \  | | |  ___| |   / /     ___| |
 * \_____/ |_____| |_|  \_| |_| /_____/  /_/     /_____/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Faithful PHP port of the MCPE 0.14.3 biome layer system, reconstructed
 * from libminecraftpe.so (Ghidra decompilation):
 *   - Layer::Layer(unsigned int)               addr 0x0060d580
 *   - Layer::init(long long)                   addr 0x005da530  (initWorldGenSeed)
 *   - Layer::initRandom(long long, long long)  addr 0x0060db78  (initChunkSeed)
 *   - Layer::nextRandom(int)                   addr 0x0060ddf8
 *   - Layer::_modeOrRandom(int,int,int,int)    addr 0x0060fee8
 *   - Layer::_isSame(int, int)                 addr 0x0060f16c
 *   - Layer::_isOcean(int)                     addr 0x0060fc90
 *
 * All 64-bit arithmetic uses 32-bit limb splitting, because PHP promotes
 * overflowing integers to float.
 *
 * The 0.14.3 LCG constants (identical to the desktop edition world gen):
 *   K = 0x5851F42D4C957F2D (6364136223846793005)
 *   C = 0x14057B7EF767814F (1442695040888963407)
 *
*/

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;
use pocketmine\utils\PortableLong;

abstract class Layer{

        /** 6364136223846793005 = 0x5851F42D4C957F2D */
        const K_LO = 0x4C957F2D;
        const K_HI = 0x5851F42D;
        /** 1442695040888963407 = 0x14057B7EF767814F */
        const C_LO = 0xF767814F;
        const C_HI = 0x14057B7E;

        /** K as a PortableLong [hi, lo] pair (32-bit PHP path) */
        const K_PAIR = [0x5851F42D, 0x4C957F2D];
        /** C as a PortableLong [hi, lo] pair (32-bit PHP path) */
        const C_PAIR = [0x14057B7E, 0xF767814F];

        /** @var Layer|null */
        private $parent = null;

        /** @var bool use the 32-bit portable math (set at construction) */
        private $portable = false;

        /** @var int|array 64-bit world gen seed (int, or [hi,lo] pair when portable) */
        private $worldGenSeed = 0;
        /** @var int|array 64-bit per-position chunk seed (int, or [hi,lo] pair when portable) */
        private $chunkSeed = 0;
        /** @var int|array 64-bit hash of the constructor seed constant (e.g. 2000) */
        private $layerSeedHash = 0;
        /** @var int the raw constructor seed constant */
        private $layerSeed = 0;

        /** @var LayerData shared scratch buffer, threaded down the chain */
        private static $layerData = null;

        /** @var int[][] last few getArea results (deterministic per query) */
        private $areaCache = [];

        /**
         * Layer constructor - addr 0x0060d580.
         *
         * Original: layerSeedHash = F(F(F(s))) where F(x) = x * (x * K + C) + s
         * with s = the 32-bit seed passed to the constructor.
         *
         * @param int $seed 32-bit layer seed constant (1, 2000, 1000 ...)
         */
        public function __construct($seed){
                $this->portable = PortableLong::usePortable();
                $this->layerSeed = (int) $seed;

                if($this->portable){
                        // zero-extend the 32-bit constructor seed (no & mask:
                        // the mask literal overflows on 32-bit PHP)
                        // worldGenSeed/chunkSeed start as [hi,lo] pairs here
                        // too - the never-init-ed RegionHills river chain keeps
                        // these constructor values (worldGenSeed 0) in vanilla.
                        $this->worldGenSeed = PortableLong::pair(0);
                        $this->chunkSeed = PortableLong::pair(0);
                        $s32 = $seed < 0 ? $seed + 4294967296 : $seed;
                        $s = PortableLong::pair($s32);
                        $h = $s;
                        for($i = 0; $i < 3; ++$i){
                                $h = self::roundPair($h, $s);
                        }
                        $this->layerSeedHash = $h;
                        return;
                }

                $s = $seed & 0xFFFFFFFF; // zero-extended to 64 bits
                $h = $s;
                for($i = 0; $i < 3; ++$i){
                        $h = self::round($h, $s);
                }
                $this->layerSeedHash = $h;
        }

        /**
         * Layer::init(long long) - addr 0x005da530 (initWorldGenSeed).
         *
         * worldGenSeed = seed; parent->init(seed); then
         * worldGenSeed = H(H(H(seed))) where H(x) = x * (x * K + C) + layerSeedHash.
         *
         * This base walk visits the FIRST parent only - exactly like the
         * binary. RiverMixerLayer (0x005da600) is the ONLY two-parent layer
         * that overrides init to seed both chains; RegionHillsLayer does not
         * (its river parent stays unseeded, worldGenSeed 0, like vanilla).
         *
         * @param int $seed full 64-bit level seed
         */
        public function init($seed){
                if($this->portable){
                        $this->worldGenSeed = PortableLong::pair($seed);
                        if($this->parent !== null){
                                $this->parent->init($seed);
                        }
                        $this->finalizeSeed($seed);
                        return;
                }

                $this->worldGenSeed = $seed;
                if($this->parent !== null){
                        $this->parent->init($seed);
                }
                $this->finalizeSeed($seed);
        }

        /**
         * Computes worldGenSeed = H(H(H(seed))) with this layer's seed hash.
         *
         * @param int $seed full 64-bit level seed
         */
        protected function finalizeSeed($seed){
                if($this->portable){
                        $ws = PortableLong::pair($seed);
                        for($i = 0; $i < 3; ++$i){
                                $ws = self::roundPair($ws, $this->layerSeedHash);
                        }
                        $this->worldGenSeed = $ws;
                        return;
                }

                $ws = $seed;
                for($i = 0; $i < 3; ++$i){
                        $ws = self::round($ws, $this->layerSeedHash);
                }
                $this->worldGenSeed = $ws;
        }

        /**
         * Layer::initRandom(long long, long long) - addr 0x0060db78 (initChunkSeed).
         *
         * The original applies x * (x * K + C) + add four times with the add
         * values x, z, x, z in that order:
         *
         *   a          = ws * (ws * K + C) + x
         *   b          = a  * (a  * K + C) + z
         *   c          = b  * (b  * K + C) + x
         *   chunkSeed  = c  * (c  * K + C) + z
         *
         * @param int $x
         * @param int $z
         */
        public function initRandom($x, $z){
                if($this->portable){
                        $s = $this->worldGenSeed;
                        $px = PortableLong::pair($x);
                        $pz = PortableLong::pair($z);
                        $s = self::roundPair($s, $px);
                        $s = self::roundPair($s, $pz);
                        $s = self::roundPair($s, $px);
                        $s = self::roundPair($s, $pz);
                        $this->chunkSeed = $s;
                        return;
                }

                $s = $this->worldGenSeed;
                $s = self::round($s, $x);
                $s = self::round($s, $z);
                $s = self::round($s, $x);
                $s = self::round($s, $z);
                $this->chunkSeed = $s;
        }

        /**
         * Layer::nextRandom(int) - addr 0x0060ddf8.
         *
         *   result = floorMod(chunkSeed >> 24, bound)
         *   chunkSeed = chunkSeed * (chunkSeed * K + C) + worldGenSeed
         *
         * @param int $bound
         *
         * @return int
         */
        public function nextRandom($bound){
                if($this->portable){
                        $r = fmod(PortableLong::arithShift($this->chunkSeed, 24), $bound);
                        if($r < 0){
                                $r += $bound;
                        }
                        $this->chunkSeed = self::roundPair($this->chunkSeed, $this->worldGenSeed);
                        return (int) $r;
                }

                $r = ($this->chunkSeed >> 24) % $bound;
                if($r < 0){
                        $r += $bound;
                }
                $this->chunkSeed = self::round($this->chunkSeed, $this->worldGenSeed);
                return $r;
        }

        /**
         * One round: x * (x * K + C) + $add, wrapped mod 2^64.
         *
         * Implemented directly on 32-bit limbs (same arithmetic as the
         * mul64/add64 helpers below, just without their call and reassembly
         * overhead, because this is the hot path of the layer system).
         *
         * @param int $x
         * @param int $add
         *
         * @return int
         */
        private static function round($x, $add){
                $xl = $x & 0xFFFFFFFF;
                $xh = ($x >> 32) & 0xFFFFFFFF;

                // mix = x * K + C   (mod 2^64, on limbs)
                $lo = self::mul32low($xl, self::K_LO);
                $hi = self::mul32hi($xl, self::K_LO) +
                        (($xh * self::K_LO) & 0xFFFFFFFF) +
                        self::mul32low($xl, self::K_HI);

                $loSum = $lo + self::C_LO;
                $lo = $loSum & 0xFFFFFFFF;
                $hi = ($hi + self::C_HI + ($loSum >= 0x100000000 ? 1 : 0)) & 0xFFFFFFFF;

                // x * mix + add   (mod 2^64)
                $pl = $xl * $lo;                      // for mul32 of the low limbs
                $pah = ($xl >> 16) * ($lo & 0xFFFF) + ($xl & 0xFFFF) * ($lo >> 16); // mid term
                $ahi = (($xl >> 16) * ($lo >> 16)) + ($pah >> 16);                  // high 32 of xl*lo
                $alow = ($xl & 0xFFFF) * ($lo & 0xFFFF) + (($pah & 0xFFFF) << 16);
                $carry = ($alow >= 0x100000000) ? 1 : 0;
                $prodLo = $alow & 0xFFFFFFFF;
                $prodHi = $ahi + $carry +
                        self::mul32low($xh, $lo) + self::mul32low($xl, $hi);

                // + add (add is a full 64-bit value)
                $addLo = $add & 0xFFFFFFFF;
                $rLoSum = $prodLo + $addLo;
                $rLo = $rLoSum & 0xFFFFFFFF;
                $rHi = ($prodHi + (($add >> 32) & 0xFFFFFFFF) + ($rLoSum >= 0x100000000 ? 1 : 0)) & 0xFFFFFFFF;

                return self::sh32($rHi) + $rLo;
        }

        /**
         * Portable (32-bit PHP) version of round():
         * x * (x * K + C) + $add wrapped mod 2^64, on [hi, lo] pairs with
         * exact double math. Produces bit-identical results to round()
         * above (verified by scripts/smoke_test.php).
         *
         * @param int[]|float[] $px   [hi, lo]
         * @param int[]|float[] $padd [hi, lo]
         *
         * @return int[]|float[] [hi, lo]
         */
        private static function roundPair(array $px, array $padd){
                $mix = PortableLong::add64(PortableLong::mul64($px, self::K_PAIR), self::C_PAIR);
                return PortableLong::add64(PortableLong::mul64($px, $mix), $padd);
        }

        /**
         * Layer::_modeOrRandom(int, int, int, int) - addr 0x0060fee8
         * (selectModeOrRandom in the desktop edition). Condition tree is a
         * literal port of the decompiled control flow.
         *
         * @param int $a
         * @param int $b
         * @param int $c
         * @param int $d
         *
         * @return int
         */
        protected function modeOrRandom($a, $b, $c, $d){
                if($b === $c and $c === $d){
                        return $b;
                }
                $aNotB = ($a !== $b);
                $aNotC = ($a !== $c);
                $result = $a;
                if(((($aNotB or $aNotC) and ($a !== $d or ($aNotB and $aNotC))) and ($c === $d or $aNotB)) and
                        (($b === $d or ($aNotC and ($b === $c or $a !== $d))))){
                        if($a !== $d and $b === $c){
                                return $b;
                        }
                        if($a !== $c and $b === $d){
                                return $b;
                        }
                        $result = $c;
                        if($a === $b or $c !== $d){
                                $result = $this->pickRandom([$a, $b, $c, $d]);
                        }
                }
                return $result;
        }

        /**
         * Layer::_random(int*, int) - addr 0x0060febc
         *
         * @param int[] $values
         *
         * @return int
         */
        protected function pickRandom(array $values){
                return $values[$this->nextRandom(count($values))];
        }

        /**
         * Layer::_isSame(int, int) - addr 0x0060f16c.
         *
         * Mesa plateau variants compare equal to each other; registered mutated
         * biomes (ID + 128) compare equal to their base biome via Biome::isSame().
         *
         * @param int $a biome id
         * @param int $b biome id
         *
         * @return bool
         */
        protected function isSame($a, $b){
                if($a === $b){
                        return true;
                }
                $mesaRock = Biome::MESA_PLATEAU_F;
                $mesaClearRock = Biome::MESA_PLATEAU;
                if($a === $mesaRock){
                        return $b === $mesaClearRock;
                }
                if($a === $mesaClearRock){
                        return $b === $mesaRock or $b === $mesaClearRock;
                }
                $biomeA = Biome::getBiomeOrNull($a);
                $biomeB = Biome::getBiomeOrNull($b);
                if($biomeA === null or $biomeB === null){
                        return false;
                }
                return $biomeA->isSame($biomeB);
        }

        /**
         * Layer::_isOcean(int) - addr 0x0060fc90.
         *
         * @param int $id biome id
         *
         * @return bool
         */
        protected function isOcean($id){
                return $id === Biome::OCEAN or $id === Biome::DEEP_OCEAN or $id === Biome::FROZEN_OCEAN;
        }

        /**
         * Fills the area [$x, $z, $width, $height] into the shared buffer and
         * returns the result values (row-major).
         *
         * Areas are deterministic per (x, z, width, height), so the last few
         * results are cached per layer instance. This keeps the generated
         * world bit-identical while making sequential (neighbouring) chunk
         * generation much cheaper, because the upper chain areas overlap.
         *
         * @param int $x
         * @param int $z
         * @param int $width
         * @param int $height
         *
         * @return int[]
         */
        public function getArea($x, $z, $width, $height){
                $key = "$x:$z:$width:$height";
                if(isset($this->areaCache[$key])){
                        return $this->areaCache[$key];
                }

                if(self::$layerData === null){
                        self::$layerData = new LayerData(1024);
                }
                $data = self::$layerData;
                $data->ensure(($width + 6) * ($height + 6) + 16);
                $this->fillArea($data, $x, $z, $width, $height);
                $front = $data->front();
                $result = [];
                $n = $width * $height;
                for($i = 0; $i < $n; ++$i){
                        $result[$i] = $front[$i];
                }

                if(count($this->areaCache) >= 64){
                        array_shift($this->areaCache); // FIFO evict
                }
                $this->areaCache[$key] = $result;

                return $result;
        }

        /**
         * @param Layer $parent
         */
        protected function setParent(Layer $parent){
                $this->parent = $parent;
        }

        /**
         * @return Layer|null
         */
        public function getParent(){
                return $this->parent;
        }

        /**
         * Implementations must read from $data->front() and write their result
         * into $data->back() (the caller swaps afterwards). Exactly like the
         * original fillArea(LayerData&, ...).
         *
         * @param LayerData $data
         * @param int       $x
         * @param int       $z
         * @param int       $width
         * @param int       $height
         *
         * @return void
         */
        abstract protected function fillArea(LayerData $data, $x, $z, $width, $height);

        /* ---------------------------------------------------------------------
         * 64-bit helpers. PHP promotes overflowing integers to float, so all
         * 64-bit multiplies/adds are done on 32-bit limbs.
         * -------------------------------------------------------------------*/

        /**
         * $v * 2^32 mod 2^64 as a signed PHP int.
         *
         * @param int $v unsigned value, 0 <= $v < 2^33
         *
         * @return int
         */
        public static function sh32($v){
                return (($v & 0x7FFFFFFF) << 32) + (($v & 0x80000000) ? PHP_INT_MIN : 0);
        }

        /**
         * High 32 bits of $a * $b for unsigned 32-bit $a, $b.
         *
         * @param int $a 0..2^32-1
         * @param int $b 0..2^32-1
         *
         * @return int 0..2^32-1
         */
        private static function mul32hi($a, $b){
                $ah = $a >> 16;
                $al = $a & 0xFFFF;
                $bh = $b >> 16;
                $bl = $b & 0xFFFF;
                $mid = $ah * $bl + $al * $bh;       // < 2^33
                $hi = $ah * $bh + ($mid >> 16);
                $low = $al * $bl + (($mid & 0xFFFF) << 16);
                return ($hi + ($low >= 0x100000000 ? 1 : 0)) & 0xFFFFFFFF;
        }

/**
         * Low 32 bits of $a * $b for unsigned 32-bit $a, $b.
         *
         * @param int $a 0..2^32-1
         * @param int $b 0..2^32-1
         *
         * @return int 0..2^32-1
         */
        private static function mul32low($a, $b){
                $ah = $a >> 16;
                $al = $a & 0xFFFF;
                $bh = $b >> 16;
                $bl = $b & 0xFFFF;
                return ($al * $bl + ((($ah * $bl + $al * $bh) & 0xFFFF) << 16)) & 0xFFFFFFFF;
        }

        /**
         * ($a * $b) mod 2^64 as a signed PHP int, for unsigned 32-bit $a, $b.
         *
         * @param int $a 0..2^32-1
         * @param int $b 0..2^32-1
         *
         * @return int
         */
        private static function mul32($a, $b){
                $ah = $a >> 16;
                $al = $a & 0xFFFF;
                $bh = $b >> 16;
                $bl = $b & 0xFFFF;
                $t0 = $al * $bl;                     // < 2^32
                $t1 = $ah * $bl + $al * $bh;         // < 2^33
                $t2 = $ah * $bh;                     // < 2^32
                $low = $t0 + (($t1 & 0xFFFF) << 16); // < 2^33
                $high = $t2 + ($t1 >> 16) + ($low >> 32); // < 2^33
                return self::sh32($high & 0xFFFFFFFF) + ($low & 0xFFFFFFFF);
        }

        /**
         * ($x * $y) mod 2^64 as a signed PHP int. Works for any signed inputs.
         *
         * @param int $x
         * @param int $y
         *
         * @return int
         */
        public static function mul64($x, $y){
                $xl = $x & 0xFFFFFFFF;
                $xh = ($x >> 32) & 0xFFFFFFFF;
                $yl = $y & 0xFFFFFFFF;
                $yh = ($y >> 32) & 0xFFFFFFFF;

                $lowProd = self::mul32($xl, $yl); // full low product, mod 2^64
                $cross = (self::mul32low($xh, $yl) + self::mul32low($xl, $yh)) & 0xFFFFFFFF;

                $lo = $lowProd & 0xFFFFFFFF;
                $hi = ((($lowProd >> 32) & 0xFFFFFFFF) + $cross) & 0xFFFFFFFF; // carry beyond bit 63 is discarded

                return self::sh32($hi) + $lo;
        }

        /**
         * ($a + $b) mod 2^64 as a signed PHP int, guaranteed no overflow.
         *
         * @param int $a
         * @param int $b
         *
         * @return int
         */
        public static function add64($a, $b){
                $al = $a & 0xFFFFFFFF;
                $ah = ($a >> 32) & 0xFFFFFFFF;
                $bl = $b & 0xFFFFFFFF;
                $bh = ($b >> 32) & 0xFFFFFFFF;

                $lo = ($al + $bl) & 0xFFFFFFFF; // carry discarded: mod 2^64
                $hi = ($ah + $bh + (($al + $bl) >= 0x100000000 ? 1 : 0)) & 0xFFFFFFFF;

                return self::sh32($hi) + $lo;
        }
}
