<?php

/*
 * PerlinSimplexNoise - faithful port of MCPE 0.14.3's PerlinSimplexNoise,
 * reconstructed from libminecraftpe.so:
 *
 *   PerlinSimplexNoise::PerlinSimplexNoise(Random&, int) addr 0x00624c0c
 *   PerlinSimplexNoise::getRegion(float*, Vec2, int, int, Vec2, float, float)
 *                                                       addr 0x0061c270
 *
 * Used by RandomLevelSource::buildSurfaces (the +0x2c noise stack) for
 * the surface depth variation, and it participates in the shared MT
 * stream between the terrain PerlinNoise stacks, so its draw counts
 * matter even where its values do not.
 *
 * Each octave i is sampled with combined amplitude 0.5^i and divided by
 * 0.55 / 0.5^i (the game passes ampScale into the divisor).
 */

namespace pocketmine\level\generator\mcpe;

class PerlinSimplexNoise{

        /** @var int */
        private $octaveCount;

        /** @var SimplexNoise[] */
        private $octaves = [];

        public function __construct(MTRandom $random, $octaveCount){
                $this->octaveCount = (int) $octaveCount;

                for($i = 0; $i < $this->octaveCount; ++$i){
                        $this->octaves[$i] = new SimplexNoise($random);
                }
        }

        /**
         * PerlinSimplexNoise::getValue(float, float) - addr 0x0061c160
         * (single 2D sample, octave amplitudes halving).
         *
         * @param float $x
         * @param float $z
         *
         * @return float
         */
        public function getValue2D($x, $z){
                $sum = 0.0;
                $amp = 1.0;
                for($i = 0; $i < $this->octaveCount; ++$i){
                        $v = $this->octaves[$i]->getValue2D(F32::f32($amp * $x), F32::f32($amp * $z));
                        $sum = F32::f32($sum + F32::f32($v / $amp));
                        $amp = F32::f32($amp * 0.5);
                }

                return $sum;
        }

        /**
         * PerlinSimplexNoise::getValue(Vec3 const&) const - addr 0x0061c768.
         * Same layer scheme as the 2D path (amplitude halving per layer,
         * every layer divided by its own amplitude).
         *
         * @param float $x
         * @param float $y
         * @param float $z
         *
         * @return float
         */
        public function getValue3D($x, $y, $z){
                if($this->octaveCount < 1){
                        return 0.0;
                }
                $sum = 0.0;
                $amp = 1.0;
                for($i = 0; $i < $this->octaveCount; ++$i){
                        $v = $this->octaves[$i]->getValue3D(
                                F32::f32($amp * $x), F32::f32($amp * $y), F32::f32($amp * $z));
                        $sum = F32::f32($sum + F32::f32($v / $amp));
                        $amp = F32::f32($amp * 0.5);
                }
                return $sum;
        }

        /**
         * PerlinSimplexNoise::getRegion(Vec2, x, z, scale, a, b) - addr 0x0061c270.
         *
         * The overworld call uses a = 1.0 and b = 0.5. Dest is laid out
         * z-major: dest[z * xCount + x] (the 16x16 surface buffer is
         * then read as noise[x + z * 16]).
         *
         * @param float[] $dest
         * @param float   $px
         * @param float   $pz
         * @param int     $xCount
         * @param int     $zCount
         * @param float   $sx
         * @param float   $sz
         * @param float   $xScaleStep  a, 1.0 in the overworld
         * @param float   $ampStep     b, 0.5 in the overworld
         */
        public function getRegion2D(array &$dest, $px, $pz, $xCount, $zCount, $sx, $sz, $xScaleStep, $ampStep){
                $n = count($dest);
                for($i = 0; $i < $n; ++$i){
                        $dest[$i] = 0.0;
                }

                $xScale = 1.0;
                $ampScale = 1.0;

                for($i = 0; $i < $this->octaveCount; ++$i){
                        $amp = F32::f32($xScale * $ampScale);
                        $this->octaves[$i]->add2D(
                                $dest, $px, $pz, $xCount, $zCount,
                                F32::f32($amp * $sx),
                                F32::f32($amp * $sz),
                                F32::f32(0.55 / $ampScale)
                        );
                        $xScale = F32::f32($xScale * $xScaleStep);
                        $ampScale = F32::f32($ampScale * $ampStep);
                }
        }
}
