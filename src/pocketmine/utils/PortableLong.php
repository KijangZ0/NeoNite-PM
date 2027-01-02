<?php

/*
 * PortableLong - exact 64-bit integer arithmetic for 32-bit PHP.
 *
 * PHP ints are 64-bit wide on 64-bit builds and 32-bit wide on 32-bit
 * builds, and any integer expression that overflows the int range is
 * silently promoted to float (losing low bits). The 0.14.3 world-gen
 * port (the biome layer LCG, the XorShift128 Random, the per-chunk
 * population seeds) does full 64-bit math, so on 32-bit PHP every
 * & 0xFFFFFFFF / >> 32 / << 17 / 0xdeadbeef ^ ... expression would
 * silently corrupt the stream.
 *
 * This class re-implements exactly the needed 64-bit operations on
 * "pairs" [hi, lo] where each half is an unsigned 32-bit value held
 * either as a PHP int (64-bit PHP, always < 2^33 intermediate results)
 * or as an IEEE-754 double. All intermediate products are computed on
 * 16-bit halves (each product < 2^32, column sums < 2^33), so every
 * intermediate stays below 2^53 and is therefore EXACT in a double.
 * The results are bit-identical to the native 64-bit int path on every
 * platform (verified by scripts/smoke_test.php, which forces this path
 * on a 64-bit build and compares against the native path and a bigint
 * reference implementation).
 *
 * Pair layout: value = hi * 2^32 + lo,  0 <= hi, lo < 2^32.
 *
 */

namespace pocketmine\utils;

abstract class PortableLong{

        /** 2^31 */
        const B31 = 2147483648.0;
        /** 2^32 */
        const B32 = 4294967296.0;
        /** 2^64 (exactly representable power of two) */
        const B64 = 18446744073709551616.0;

        /**
         * Test hook: force the portable path even on 64-bit PHP so the
         * bit-identity can be verified on a 64-bit box. Production code
         * never touches this.
         *
         * @var bool
         */
        public static $forcePortable = false;

        /** @var float[] powers of two memoized as floats (pow() is slow in the hot path) */
        private static $POW2 = [];

        /**
         * 2^$n as an exact float, memoized.
         *
         * @param int $n
         *
         * @return float
         */
        private static function pow2($n){
                if(!isset(self::$POW2[$n])){
                        self::$POW2[$n] = pow(2, $n);
                }
                return self::$POW2[$n];
        }

        /**
         * True when the portable math must be used (32-bit PHP, or the
         * test hook above).
         *
         * @return bool
         */
        public static function usePortable(){
                return PHP_INT_SIZE < 8 or self::$forcePortable;
        }

        /**
         * Converts an int or float seed into an unsigned [hi, lo] pair.
         *
         * Accepts:
         *   - a 64-bit PHP int on 64-bit builds (negative = two's complement),
         *   - a 32-bit PHP int on 32-bit builds (negative sign-extended to 64),
         *   - an exact float (|value| < 2^53, e.g. a long read from level.dat
         *     on a 32-bit build; negative values are negated exactly).
         *
         * @param int|float $v
         *
         * @return float[]|int[] [hi, lo]
         */
        public static function pair($v){
                if(is_int($v)){
                        if(PHP_INT_SIZE === 8){
                                return [($v >> 32) & 0xFFFFFFFF, $v & 0xFFFFFFFF];
                        }
                        // 32-bit PHP: negative ints are >= -2^31, sign-extended
                        return $v >= 0 ? [0, $v] : [self::B32 - 1.0, $v + self::B32];
                }

                // float: must be an exact integer, |v| < 2^53
                if($v >= 0){
                        $hi = floor($v / self::B32);
                        return [$hi, $v - $hi * self::B32];
                }

                $m = -$v;
                $hi = floor($m / self::B32);
                $lo = $m - $hi * self::B32;
                if($hi === 0.0 and $lo === 0.0){
                        return [0, 0];
                }
                // two's complement of [hi, lo]
                return [
                        self::B32 - $hi - ($lo > 0 ? 1 : 0),
                        $lo > 0 ? self::B32 - $lo : 0,
                ];
        }

        /**
         * Reconstructs a native 64-bit PHP int from a pair. Only valid on
         * 64-bit PHP (used by the test suite); on 32-bit PHP there is no
         * native int able to hold the value.
         *
         * @param float[]|int[] $p [hi, lo]
         *
         * @return int
         */
        public static function toInt(array $p){
                return ((int) $p[0] << 32) | (int) $p[1];
        }

        /**
         * Splits a 32-bit limb value into two 16-bit integer halves.
         *
         * @param int|float $v 0 <= v < 2^32
         *
         * @return int[] [hi16, lo16]
         */
        private static function split16($v){
                $h = (int) floor($v / 65536);
                return [$h, (int) ($v - $h * 65536)];
        }

        /**
         * Combines two 16-bit integer halves into a limb value.
         *
         * @param int $h
         * @param int $l
         *
         * @return int|float
         */
        private static function join16($h, $l){
                return $h * 65536 + $l;
        }

        /**
         * ($a * $b) mod 2^64 as a pair, for unsigned 32-bit limb inputs.
         * Mirrors Layer::mul32 (the native 64-bit int implementation).
         *
         * @param int|float $a 0..2^32-1
         * @param int|float $b 0..2^32-1
         *
         * @return float[]|int[] [hi, lo]
         */
        public static function mul32($a, $b){
                list($ah, $al) = self::split16($a);
                list($bh, $bl) = self::split16($b);

                $t0 = $al * $bl;                    // < 2^32
                $t1 = $ah * $bl + $al * $bh;        // < 2^33
                $t2 = $ah * $bh;                    // < 2^32

                $low = $t0 + fmod($t1, 65536) * 65536;  // < 2^33
                $hi = $t2 + floor($t1 / 65536) + ($low >= self::B32 ? 1 : 0); // < 2^33

                return [fmod($hi, self::B32), fmod($low, self::B32)];
        }

        /**
         * Low 32 bits of $a * $b for unsigned 32-bit limb inputs.
         * Mirrors Layer::mul32low.
         *
         * @param int|float $a
         * @param int|float $b
         *
         * @return int|float 0..2^32-1
         */
        public static function mul32Low($a, $b){
                list($ah, $al) = self::split16($a);
                list($bh, $bl) = self::split16($b);
                return fmod($al * $bl + fmod($ah * $bl + $al * $bh, 65536) * 65536, self::B32);
        }

        /**
         * ($x * $y) mod 2^64 as a pair. Mirrors Layer::mul64.
         *
         * @param float[]|int[] $px [hi, lo]
         * @param float[]|int[] $py [hi, lo]
         *
         * @return float[]|int[]
         */
        public static function mul64(array $px, array $py){
                list($xh, $xl) = $px;
                list($yh, $yl) = $py;

                list($llh, $lll) = self::mul32($xl, $yl);
                $cross = fmod(self::mul32Low($xh, $yl) + self::mul32Low($xl, $yh), self::B32);

                return [fmod($llh + $cross, self::B32), $lll];
        }

        /**
         * ($a + $b) mod 2^64 as a pair. Mirrors Layer::add64.
         *
         * @param float[]|int[] $pa
         * @param float[]|int[] $pb
         *
         * @return float[]|int[]
         */
        public static function add64(array $pa, array $pb){
                $s = $pa[1] + $pb[1];                       // < 2^33
                $carry = $s >= self::B32 ? 1 : 0;
                $lo = $s - $carry * self::B32;
                $hi = fmod($pa[0] + $pb[0] + $carry, self::B32); // mod 2^64: bit 64 discarded
                return [$hi, $lo];
        }

        /**
         * Bitwise XOR of two 64-bit values (pair in, pair out).
         *
         * @param float[]|int[] $pa
         * @param float[]|int[] $pb
         *
         * @return float[]|int[]
         */
        public static function xor64(array $pa, array $pb){
                list($a3, $a2) = self::split16($pa[0]);
                list($a1, $a0) = self::split16($pa[1]);
                list($b3, $b2) = self::split16($pb[0]);
                list($b1, $b0) = self::split16($pb[1]);
                return [
                        self::join16($a3 ^ $b3, $a2 ^ $b2),
                        self::join16($a1 ^ $b1, $a0 ^ $b0),
                ];
        }

        /**
         * Bitwise OR of two 64-bit values (pair in, pair out).
         *
         * @param float[]|int[] $pa
         * @param float[]|int[] $pb
         *
         * @return float[]|int[]
         */
        public static function or64(array $pa, array $pb){
                list($a3, $a2) = self::split16($pa[0]);
                list($a1, $a0) = self::split16($pa[1]);
                list($b3, $b2) = self::split16($pb[0]);
                list($b1, $b0) = self::split16($pb[1]);
                return [
                        self::join16($a3 | $b3, $a2 | $b2),
                        self::join16($a1 | $b1, $a0 | $b0),
                ];
        }

        /**
         * ($v << $n) mod 2^64 as a pair, 0 <= $n <= 63.
         *
         * @param float[]|int[] $pv
         * @param int           $n
         *
         * @return float[]|int[]
         */
        public static function shl64(array $pv, $n){
                $n = (int) $n;
                if($n >= 32){
                        // lo moves into the high limb, everything below is zero
                        $factor = self::pow2(64 - $n); // 2^(64-n), n < 64
                        return [fmod($pv[1], $factor) * self::pow2($n - 32), 0];
                }
                if($n === 0){
                        return [$pv[0], $pv[1]];
                }

                $keep = self::pow2(32 - $n);   // 2^(32-n) exact power of two
                $newLo = fmod($pv[1], $keep) * self::pow2($n);
                $carry = floor($pv[1] / $keep);         // < 2^n
                $newHi = fmod(fmod($pv[0], $keep) * self::pow2($n) + $carry, self::B32);
                return [$newHi, $newLo];
        }

        /**
         * ((V >> $n) & 0x7FFFFFFF) as a float in [0, 2^31), 1 <= $n <= 31.
         * This replicates the native "(($v >> $n) & 0x7fffffff)" expression
         * (two's-complement AND keeps the mathematical v mod 2^31).
         *
         * @param float[]|int[] $pv
         * @param int           $n
         *
         * @return float
         */
        public static function shiftLow31(array $pv, $n){
                $n = (int) $n;
                $shifted = floor($pv[1] / self::pow2($n)) + fmod($pv[0], self::pow2($n)) * self::pow2(32 - $n); // < 2^33
                $r = fmod($shifted, self::B31);
                return $r;
        }

        /**
         * Signed (arithmetic) right shift V >> $n, returned as a float.
         * Exact for $n >= 12 (|result| < 2^53); the layer chain uses n = 24.
         *
         * @param float[]|int[] $pv
         * @param int           $n
         *
         * @return float
         */
        public static function arithShift(array $pv, $n){
                $n = (int) $n;
                $mag = $pv[0] * self::pow2(32 - $n) + floor($pv[1] / self::pow2($n));
                if($pv[0] < self::B31){
                        return $mag;
                }
                // negative two's-complement value: subtract the sign extension
                return $mag - self::pow2(64 - $n);
        }

        /**
         * ($v << $n) for a small int inside 64-bit space, no wraparound:
         * chunk coordinates (|x| < 2^27) shifted by 8 stay < 2^35, so the
         * result is exact in a double.
         *
         * @param int|float $v
         * @param int       $n
         *
         * @return float|int
         */
        public static function shlSmall($v, $n){
                return $v * pow(2, $n);
        }

        /**
         * Mask a non-negative float with 0x7FFFFFFF (& 0x7FFFFFFF).
         *
         * @param int|float $v
         *
         * @return float
         */
        public static function mask31($v){
                $r = fmod($v, self::B31);
                return $r < 0 ? $r + self::B31 : $r;
        }

        /**
         * Mask a signed float with 0xFFFFFFFF (& 0xFFFFFFFF), keeping the
         * mathematical value mod 2^32.
         *
         * @param int|float $v
         *
         * @return float
         */
        public static function mask32($v){
                $r = fmod($v, self::B32);
                return $r < 0 ? $r + self::B32 : $r;
        }
}
