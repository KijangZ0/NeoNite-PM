<?php

/*
 * PerlinNoise - faithful port of MCPE 0.14.3's PerlinNoise octave stack,
 * reconstructed from libminecraftpe.so:
 *
 *   PerlinNoise::PerlinNoise(Random&, int, int)  addr 0x00604704
 *   PerlinNoise::_init(Random&)                 addr 0x006041b4
 *   PerlinNoise::getRegion(float*, Vec3, ...)    addr 0x006047c4
 *   PerlinNoise::getRegion(float*, Vec2, ...)    addr 0x00604888 (wrapper)
 *
 * One octave consumes exactly 259 genrand_int32() draws
 * (3 offsets + 256 shuffle steps) from the shared Random, so the stream
 * positions of everything built afterwards depend on these counts.
 *
 * Octave amplitude halves every level; the Vec2 wrapper samples a y=10
 * slice with y scale 1.0 (a fixed in-cell position, never crossing a
 * cell border).
 */

namespace pocketmine\level\generator\mcpe;

class PerlinNoise{

        /** @var int number of octave levels */
        private $levels;

        /** @var int starting level (amplitude = 0.5^startLevel) */
        private $startLevel;

        /** @var ImprovedNoise[] */
        private $octaves = [];

        /**
         * @param MTRandom $random    shared stream, consumed sequentially
         * @param int      $levels     number of octaves
         * @param int      $startLevel starting octave (0 for the overworld stacks)
         */
        public function __construct(MTRandom $random, $levels, $startLevel){
                $this->levels = (int) $levels;
                $this->startLevel = (int) $startLevel;

                for($i = 0; $i < $this->levels; ++$i){
                        $this->octaves[$i] = new ImprovedNoise($random);
                }
        }

        /**
         * PerlinNoise::getRegion(Vec3) - addr 0x006047c4.
         *
         * Accumulates sum(octave / amplitude) into dest, laid out
         * x-major over z with y fastest:
         * dest[(x * zCount + z) * yCount + y].
         *
         * @param float[] $dest   buffer, zeroed by the caller
         * @param float   $px
         * @param float   $py
         * @param float   $pz
         * @param int     $xCount
         * @param int     $yCount
         * @param int     $zCount
         * @param float   $sx
         * @param float   $sy
         * @param float   $sz
         */
        public function getRegion3D(array &$dest, $px, $py, $pz, $xCount, $yCount, $zCount, $sx, $sy, $sz){
                $amp = 1.0;
                for($i = 0; $i < $this->startLevel; ++$i){
                        $amp = F32::f32($amp * 0.5);
                }

                for($i = $this->startLevel; $i < $this->levels; ++$i){
                        $this->octaves[$i]->readArea(
                                $dest, $px, $py, $pz, $xCount, $yCount, $zCount,
                                F32::f32($amp * $sx),
                                F32::f32($amp * $sy),
                                F32::f32($amp * $sz),
                                $amp
                        );
                        $amp = F32::f32($amp * 0.5);
                }
        }

        /**
         * PerlinNoise::getRegion(Vec2) wrapper - addr 0x00604888:
         * a y=10, yCount=1, yScale=1.0 slice.
         *
         * @param float[] $dest
         * @param float   $px
         * @param float   $pz
         * @param int     $xCount
         * @param int     $zCount
         * @param float   $sx
         * @param float   $sz
         */
        public function getRegion2D(array &$dest, $px, $pz, $xCount, $zCount, $sx, $sz){
                $this->getRegion3D($dest, $px, 10.0, $pz, $xCount, 1, $zCount, $sx, 1.0, $sz);
        }

        /**
         * PerlinNoise::getValue(Vec3) - addr 0x0060471c (single sample)
         *
         * @param float $x
         * @param float $y
         * @param float $z
         *
         * @return float
         */
        public function getValue($x, $y, $z){
                $amp = 1.0;
                for($i = 0; $i < $this->startLevel; ++$i){
                        $amp = F32::f32($amp * 0.5);
                }

                $sum = 0.0;
                for($i = $this->startLevel; $i < $this->levels; ++$i){
                        $v = $this->octaves[$i]->getValue(
                                F32::f32($amp * $x),
                                F32::f32($amp * $y),
                                F32::f32($amp * $z)
                        );
                        $sum = F32::f32($sum + F32::f32($v / $amp));
                        $amp = F32::f32($amp * 0.5);
                }

                return $sum;
        }
}
