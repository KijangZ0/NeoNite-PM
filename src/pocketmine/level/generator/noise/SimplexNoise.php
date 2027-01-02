<?php

/*
 * MCPE 0.14.3 SimplexNoise.
 * Reconstructed from libminecraftpe.so:
 *   SimplexNoise::SimplexNoise(Random&)  - addr 0x00604ea0
 *   SimplexNoise::_getValue(Vec2)        - addr 0x0061bed0
 *   SimplexNoise::_getValue(Vec3)        - addr 0x0061c314
 *
 * Standard simplex noise (F2/F3 = 1/3, G2/G3 = 1/6) seeded from the world
 * Random, matching the desktop NoiseGeneratorSimplex the PE class was
 * ported from.
 *
 */

namespace pocketmine\level\generator\noise;

use pocketmine\utils\Random;

class SimplexNoise{

        const GRAD3 = [
                [1, 1, 0], [-1, 1, 0], [1, -1, 0], [-1, -1, 0],
                [1, 0, 1], [-1, 0, 1], [1, 0, -1], [-1, 0, -1],
                [0, 1, 1], [0, -1, 1], [0, 1, -1], [0, -1, -1],
        ];

        const F2 = 0.36602540378443865; // 0.5 * (sqrt(3) - 1)
        const G2 = 0.21132486540518713; // (3 - sqrt(3)) / 6
        const F3 = 1.0 / 3.0;
        const G3 = 1.0 / 6.0;

        /** @var float */
        private $xCoord = 0.0;
        /** @var float */
        private $yCoord = 0.0;
        /** @var float */
        private $zCoord = 0.0;

        /** @var int[] */
        private $perm = [];
        /** @var int[] 12-entry gradient index table (perm mod 12) */
        private $permMod12 = [];

        /**
         * SimplexNoise ctor - addr 0x00604ea0: three nextFloat() offsets * 256
         * and a 256-entry Fisher-Yates permutation.
         *
         * @param Random $random
         */
        public function __construct(Random $random){
                $this->xCoord = $random->nextFloat() * 256.0;
                $this->yCoord = $random->nextFloat() * 256.0;
                $this->zCoord = $random->nextFloat() * 256.0;

                $p = [];
                for($i = 0; $i < 256; ++$i){
                        $p[$i] = $i;
                }

                for($i = 0; $i < 256; ++$i){
                        $j = $random->nextBoundedInt(256 - $i) + $i;
                        $t = $p[$i];
                        $p[$i] = $p[$j];
                        $p[$j] = $t;
                }

                $this->perm = new \SplFixedArray(512);
                $this->permMod12 = new \SplFixedArray(512);
                for($i = 0; $i < 512; ++$i){
                        $this->perm[$i] = $p[$i & 255];
                        $this->permMod12[$i] = $this->perm[$i] % 12;
                }
        }

        /**
         * @param int   $gi
         * @param float $x
         * @param float $y
         *
         * @return float
         */
        private function dot2D($gi, $x, $y){
                $g = self::GRAD3[$gi];
                return $g[0] * $x + $g[1] * $y;
        }

        /**
         * @param int   $gi
         * @param float $x
         * @param float $y
         * @param float $z
         *
         * @return float
         */
        private function dot3D($gi, $x, $y, $z){
                $g = self::GRAD3[$gi];
                return $g[0] * $x + $g[1] * $y + $g[2] * $z;
        }

        /**
         * SimplexNoise::_getValue(Vec2) - addr 0x0061bed0
         *
         * @param float $xin
         * @param float $yin
         *
         * @return float
         */
        public function noise2D($xin, $yin){
                $n0 = 0.0;
                $n1 = 0.0;
                $n2 = 0.0;

                $s = ($xin + $yin) * self::F2;
                $i = (int) floor($xin + $s);
                $j = (int) floor($yin + $s);
                $t = ($i + $j) * self::G2;

                $x0 = $xin - ($i - $t);
                $y0 = $yin - ($j - $t);

                if($x0 > $y0){
                        $i1 = 1;
                        $j1 = 0;
                }else{
                        $i1 = 0;
                        $j1 = 1;
                }

                $x1 = $x0 - $i1 + self::G2;
                $y1 = $y0 - $j1 + self::G2;
                $x2 = $x0 - 1.0 + 2.0 * self::G2;
                $y2 = $y0 - 1.0 + 2.0 * self::G2;

                $ii = $i & 255;
                $jj = $j & 255;

                $t0 = 0.5 - $x0 * $x0 - $y0 * $y0;
                if($t0 >= 0){
                        $gi0 = $this->permMod12[$ii + $this->perm[$jj]];
                        $t0 *= $t0;
                        $n0 = $t0 * $t0 * $this->dot2D($gi0, $x0, $y0);
                }

                $t1 = 0.5 - $x1 * $x1 - $y1 * $y1;
                if($t1 >= 0){
                        $gi1 = $this->permMod12[$ii + $i1 + $this->perm[$jj + $j1]];
                        $t1 *= $t1;
                        $n1 = $t1 * $t1 * $this->dot2D($gi1, $x1, $y1);
                }

                $t2 = 0.5 - $x2 * $x2 - $y2 * $y2;
                if($t2 >= 0){
                        $gi2 = $this->permMod12[$ii + 1 + $this->perm[$jj + 1]];
                        $t2 *= $t2;
                        $n2 = $t2 * $t2 * $this->dot2D($gi2, $x2, $y2);
                }

                return 70.14805770653952 * ($n0 + $n1 + $n2);
        }

        /**
         * SimplexNoise::_getValue(Vec3) - addr 0x0061c314
         *
         * @param float $xin
         * @param float $yin
         * @param float $zin
         *
         * @return float
         */
        public function noise3D($xin, $yin, $zin){
                $n0 = 0.0;
                $n1 = 0.0;
                $n2 = 0.0;
                $n3 = 0.0;

                $s = ($xin + $yin + $zin) * self::F3;
                $i = (int) floor($xin + $s);
                $j = (int) floor($yin + $s);
                $k = (int) floor($zin + $s);
                $t = ($i + $j + $k) * self::G3;

                $x0 = $xin - ($i - $t);
                $y0 = $yin - ($j - $t);
                $z0 = $zin - ($k - $t);

                if($x0 >= $y0){
                        if($y0 >= $z0){
                                $i1 = 1; $j1 = 0; $k1 = 0; $i2 = 1; $j2 = 1; $k2 = 0;
                        }elseif($x0 >= $z0){
                                $i1 = 1; $j1 = 0; $k1 = 0; $i2 = 1; $j2 = 0; $k2 = 1;
                        }else{
                                $i1 = 0; $j1 = 0; $k1 = 1; $i2 = 1; $j2 = 0; $k2 = 1;
                        }
                }else{
                        if($y0 < $z0){
                                $i1 = 0; $j1 = 0; $k1 = 1; $i2 = 0; $j2 = 1; $k2 = 1;
                        }elseif($x0 < $z0){
                                $i1 = 0; $j1 = 1; $k1 = 0; $i2 = 0; $j2 = 1; $k2 = 1;
                        }else{
                                $i1 = 0; $j1 = 1; $k1 = 0; $i2 = 1; $j2 = 1; $k2 = 0;
                        }
                }

                $x1 = $x0 - $i1 + self::G3;
                $y1 = $y0 - $j1 + self::G3;
                $z1 = $z0 - $k1 + self::G3;
                $x2 = $x0 - $i2 + 2.0 * self::G3;
                $y2 = $y0 - $j2 + 2.0 * self::G3;
                $z2 = $z0 - $k2 + 2.0 * self::G3;
                $x3 = $x0 - 1.0 + 3.0 * self::G3;
                $y3 = $y0 - 1.0 + 3.0 * self::G3;
                $z3 = $z0 - 1.0 + 3.0 * self::G3;

                $ii = $i & 255;
                $jj = $j & 255;
                $kk = $k & 255;

                $t0 = 0.6 - $x0 * $x0 - $y0 * $y0 - $z0 * $z0;
                if($t0 >= 0){
                        $gi0 = $this->permMod12[$ii + $this->perm[$jj + $this->perm[$kk]]];
                        $t0 *= $t0;
                        $n0 = $t0 * $t0 * $this->dot3D($gi0, $x0, $y0, $z0);
                }

                $t1 = 0.6 - $x1 * $x1 - $y1 * $y1 - $z1 * $z1;
                if($t1 >= 0){
                        $gi1 = $this->permMod12[$ii + $i1 + $this->perm[$jj + $j1 + $this->perm[$kk + $k1]]];
                        $t1 *= $t1;
                        $n1 = $t1 * $t1 * $this->dot3D($gi1, $x1, $y1, $z1);
                }

                $t2 = 0.6 - $x2 * $x2 - $y2 * $y2 - $z2 * $z2;
                if($t2 >= 0){
                        $gi2 = $this->permMod12[$ii + $i2 + $this->perm[$jj + $j2 + $this->perm[$kk + $k2]]];
                        $t2 *= $t2;
                        $n2 = $t2 * $t2 * $this->dot3D($gi2, $x2, $y2, $z2);
                }

                $t3 = 0.6 - $x3 * $x3 - $y3 * $y3 - $z3 * $z3;
                if($t3 >= 0){
                        $gi3 = $this->permMod12[$ii + 1 + $this->perm[$jj + 1 + $this->perm[$kk + 1]]];
                        $t3 *= $t3;
                        $n3 = $t3 * $t3 * $this->dot3D($gi3, $x3, $y3, $z3);
                }

                return 32.0 * ($n0 + $n1 + $n2 + $n3);
        }
}
