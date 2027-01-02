<?php

/*
 * MTRandomCompat - MCPE 0.14.3 MT19937 dressed up as PocketMine's
 * pocketmine\utils\Random, so the decoration code written against the
 * XorShift API (and the Cave populator's type hint) is driven by the
 * vanilla 0.14.3 per-chunk decorator stream.
 *
 * Every public method of the parent is overridden with MT19937
 * semantics (the parent's XorShift128 internals are never reached).
 * The per-chunk decorator seed itself is the vanilla one
 * (RandomLevelSource::postProcess - addr 0x00644528), so a full
 * BiomeDecorator port will plug straight into the right stream.
 */

namespace pocketmine\level\generator\mcpe;

use pocketmine\utils\Random;

class MTRandomCompat extends Random{

        /** @var int[] 624 unsigned 32-bit state words */
        private $mt;

        /** @var int */
        private $mti = 625;

        /** @var int current seed (unsigned 32-bit view) */
        private $mcSeed = 0;

        public function __construct($seed = -1){
                if(PHP_INT_SIZE < 8){
                        throw new \RuntimeException("MTRandomCompat (0.14.3-exact noise engine) requires 64-bit PHP");
                }
                $this->setSeed($seed === -1 ? (int) (time() & 0xFFFFFFFF) : $seed);
        }

        /**
         * The game's inlined Random::setSeed(int) (MT19937 init).
         *
         * @param int $seed
         */
        public function setSeed($seed){
                $seed &= 0xFFFFFFFF;
                $this->mcSeed = $seed;

                $mt = [$seed];
                for($i = 1; $i < 624; ++$i){
                        $prev = $mt[$i - 1];
                        $mt[$i] = (($prev ^ ($prev >> 30)) * 0x6c078965 + $i) & 0xFFFFFFFF;
                }
                $this->mt = $mt;
                $this->mti = 624;
        }

        public function getSeed(){
                return $this->mcSeed;
        }

        /**
         * Raw genrand_int32() - addr 0x002dfdfc, unsigned result.
         *
         * @return int
         */
        public function genrandInt32(){
                $mt = $this->mt;

                if($this->mti >= 624){
                        for($kk = 0; $kk < 227; ++$kk){
                                $y = ($mt[$kk] & 0x80000000) | ($mt[$kk + 1] & 0x7fffffff);
                                $mt[$kk] = $mt[$kk + 397] ^ ($y >> 1) ^ (($y & 1) ? 0x9908b0df : 0);
                        }
                        for(; $kk < 623; ++$kk){
                                $y = ($mt[$kk] & 0x80000000) | ($mt[$kk + 1] & 0x7fffffff);
                                $mt[$kk] = $mt[$kk - 227] ^ ($y >> 1) ^ (($y & 1) ? 0x9908b0df : 0);
                        }
                        $y = ($mt[623] & 0x80000000) | ($mt[0] & 0x7fffffff);
                        $mt[623] = $mt[396] ^ ($y >> 1) ^ (($y & 1) ? 0x9908b0df : 0);

                        $this->mt = $mt;
                        $this->mti = 0;
                }

                $y = $mt[$this->mti++];
                $y ^= $y >> 11;
                $y ^= ($y << 7) & 0x9d2c5680;
                $y ^= ($y << 15) & 0xefc60000;
                $y ^= $y >> 18;

                $this->mt = $mt;

                return $y & 0xFFFFFFFF;
        }

        /**
         * Unsigned (u32 * u32) mod 2^32.
         *
         * @param int $a 0..0xFFFFFFFF
         * @param int $b 0..0xFFFFFFFF
         *
         * @return int
         */
        public static function mul32($a, $b){
                return ($a * $b) & 0xFFFFFFFF;
        }

        public function nextInt(){
                return $this->genrandInt32() & 0x7FFFFFFF;
        }

        public function nextSignedInt(){
                $v = $this->genrandInt32();
                return ($v & 0x80000000) ? $v - 4294967296 : $v;
        }

        public function nextFloat(){
                return (float) $this->genrandInt32() / 4294967296.0;
        }

        public function nextSignedFloat(){
                return $this->nextSignedInt() / 2147483647.0;
        }

        public function nextBoolean(){
                return ($this->genrandInt32() & 1) === 0;
        }

        public function nextRange($start = 0, $end = 0x7FFFFFFF){
                $span = $end + 1 - $start;
                if($span <= 0){
                        return $start;
                }
                return $start + $this->genrandInt32() % $span;
        }

        public function nextBoundedInt($bound){
                if($bound <= 0){
                        return 0;
                }
                return $this->genrandInt32() % $bound;
        }
}
