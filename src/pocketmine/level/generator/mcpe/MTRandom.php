<?php

/*
 * MTRandom - faithful port of MCPE 0.14.3's Random class (a Mersenne
 * Twister MT19937), reconstructed from libminecraftpe.so:
 *
 *   Random::genrand_int32()          addr 0x002dfdfc
 *   Random::Random()                 addr 0x00376074
 *   (setSeed / nextInt are inlined in the game; their inlined bodies
 *   appear e.g. in RandomLevelSource::postProcess and loadChunk)
 *
 * Everything in 0.14.3 world generation (noise permutation tables,
 * surface/bedrock rolls, decoration) is driven by this generator, NOT by
 * PHP's mt_rand and not by PocketMine's XorShift128 Random.
 *
 * All arithmetic is 32-bit wraparound like the original ARMv7 build.
 * Requires 64-bit PHP for the portable u32 math (the generator refuses
 * to init on 32-bit PHP - the Layer system stays portable, this engine
 * does not).
 */

namespace pocketmine\level\generator\mcpe;

class MTRandom{

        const N          = 624;
        const M          = 397;
        const MATRIX_A   = 0x9908b0df;   // 2567483615
        const UPPER_MASK = 0x80000000;   // most significant w-r bits
        const LOWER_MASK = 0x7fffffff;   // least significant r bits

        /** @var int[] 624 unsigned 32-bit state words */
        private $mt = [];

        /** @var int */
        private $mti = self::N + 1;

        /** @var int the raw seed (unsigned 32-bit) */
        private $seed = 0;

        public function __construct($seed = 0){
                if(PHP_INT_SIZE < 8){
                        throw new \RuntimeException("MTRandom (0.14.3-exact noise engine) requires 64-bit PHP");
                }
                $this->setSeed($seed);
        }

        /**
         * The game's inlined Random::setSeed(int): mseed = mt[0] = seed,
         * mt[i] = (mt[i-1] ^ (mt[i-1] >> 30)) * 0x6c078965 + i, mti = N
         * (refill on the first draw), gaussian flags cleared.
         *
         * @param int $seed signed or unsigned 32-bit seed
         */
        public function setSeed($seed){
                $seed &= 0xFFFFFFFF;
                $this->seed = $seed;

                $mt = [$seed];
                for($i = 1; $i < self::N; ++$i){
                        $prev = $mt[$i - 1];
                        $mt[$i] = (($prev ^ ($prev >> 30)) * 0x6c078965 + $i) & 0xFFFFFFFF;
                }
                $this->mt = $mt;
                $this->mti = self::N;
        }

        /**
         * @return int
         */
        public function getSeed(){
                return $this->seed;
        }

        /**
         * Random::genrand_int32() - addr 0x002dfdfc.
         *
         * Returns the tempered 32-bit draw as an UNSIGNED value
         * (0 .. 4294967295), exactly like the ARM code's uint.
         *
         * @return int
         */
        public function genrandInt32(){
                $mt = $this->mt;

                if($this->mti >= self::N){
                        /* generate N words at once */
                        $kk = 0;
                        for(; $kk < self::N - self::M; ++$kk){
                                $y = ($mt[$kk] & self::UPPER_MASK) | ($mt[$kk + 1] & self::LOWER_MASK);
                                $mt[$kk] = $mt[$kk + self::M] ^ ($y >> 1) ^ (($y & 1) ? self::MATRIX_A : 0);
                        }
                        for(; $kk < self::N - 1; ++$kk){
                                $y = ($mt[$kk] & self::UPPER_MASK) | ($mt[$kk + 1] & self::LOWER_MASK);
                                $mt[$kk] = $mt[$kk + (self::M - self::N)] ^ ($y >> 1) ^ (($y & 1) ? self::MATRIX_A : 0);
                        }
                        $y = ($mt[self::N - 1] & self::UPPER_MASK) | ($mt[0] & self::LOWER_MASK);
                        $mt[self::N - 1] = $mt[self::M - 1] ^ ($y >> 1) ^ (($y & 1) ? self::MATRIX_A : 0);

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
         * @return int 0..0xFFFFFFFF
         */
        public static function mul32($a, $b){
                return ($a * $b) & 0xFFFFFFFF;
        }

        /**
         * Signed 32-bit view of a u32 value (like an int on ARM).
         *
         * @param int $v 0..0xFFFFFFFF
         *
         * @return int
         */
        public static function toSigned($v){
                return ($v & 0x80000000) ? $v - 4294967296 : $v;
        }

        /**
         * The game's nextDouble(): genrand_int32() * 2^-32, as double.
         *
         * @return float 0 <= v < 1
         */
        public function nextDouble(){
                return (float) $this->genrandInt32() * 2.3283064365386963e-10;
        }

        /**
         * Small helper: nextInt(bound) in the common 0.14.3 inlined shape
         * (unsigned remainder of genrand), for bounds below 2^31.
         *
         * @param int $bound
         *
         * @return int
         */
        public function nextIntBound($bound){
                return $this->genrandInt32() % $bound;
        }

        /**
         * nextLong-ish: two draws combined (unused by the core gen but
         * kept for completeness of the port).
         *
         * @return int unsigned 64-bit-ish value (low 32 bits first)
         */
        public function nextTwo(){
                return ($this->genrandInt32() << 32) | $this->genrandInt32();
        }
}
