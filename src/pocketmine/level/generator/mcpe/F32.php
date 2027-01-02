<?php

/*
 * F32 - IEEE 754 single-precision helpers.
 *
 * libminecraftpe.so (MCPE 0.14.3) is a 32-bit ARM build whose world
 * generation pipeline computes in `float` (float32), not double. PHP only
 * has doubles, so every intermediate result of the vanilla float pipeline
 * must be rounded back to float32 to stay bit-identical to the game.
 *
 * pack/unpack round-trip is the only reliable way to do that in PHP 7.
 * Machine byte order ('f') is fine on every supported platform (x86/x64
 * and little-endian ARM, i.e. every device this server runs on).
 */

namespace pocketmine\level\generator\mcpe;

final class F32{

        private function __construct(){
        }

        /**
         * Round a PHP float (double) to the nearest float32 value.
         *
         * @param float|int $v
         *
         * @return float
         */
        public static function f32($v){
                return unpack('f', pack('f', (float) $v))[1];
        }

        /**
         * Float32 value from raw bits (e.g. 0x442B1A5E).
         *
         * @param int $bits unsigned 32-bit pattern
         *
         * @return float
         */
        public static function fromBits($bits){
                return unpack('f', pack('V', $bits))[1];
        }

        /**
         * (float)(int) like the game's VectorSignedToFloat.
         *
         * @param int $v
         *
         * @return float
         */
        public static function i2f($v){
                return unpack('f', pack('f', (float) $v))[1];
        }
}
