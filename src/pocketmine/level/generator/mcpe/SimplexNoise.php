<?php

/*
 * SimplexNoise - faithful port of MCPE 0.14.3's SimplexNoise (2D path),
 * reconstructed from libminecraftpe.so:
 *
 *   SimplexNoise::SimplexNoise(Random&)        addr 0x00604ea0
 *   SimplexNoise::_getValue(Vec2 const&)       addr 0x0061bed0
 *   SimplexNoise::_add(float*, float, float, int, int, float, float, float)
 *                                              addr 0x0061c1d4
 *
 * The ctor consumes 259 genrand_int32() draws from the shared Random
 * (3 offsets + 256 shuffle steps, identical counts to ImprovedNoise, so
 * the stream positions of everything built afterwards are unchanged).
 *
 * Note the 0.14.3 floor quirk reproduced here: the skewed cell index is
 * trunc(v) - 1 when v <= 0.0 (Ghidra-decoded `if (v <= 0.0) i--`),
 * which differs from the desktop fastfloor at v == 0.0 exactly.
 */

namespace pocketmine\level\generator\mcpe;

class SimplexNoise{

        const F2 = 0.36602540378443864;   // 0.5 * (sqrt(3) - 1)
        const G2 = 0.21132486540518713;   // (3 - sqrt(3)) / 6

        const F3 = 1.0 / 3.0;             // 3D skew factor
        const G3 = 1.0 / 6.0;             // 3D unskew factor

        /** @var float */
        private $xOffset = 0.0;
        /** @var float */
        private $yOffset = 0.0;
        /** @var float */
        private $zOffset = 0.0;

        /** @var int[] 512 permutation entries */
        private $p = [];

        /** @var float[] GRAD3 flattened, 12 rows x 3 floats */
        private static $grad3 = [
                1.0, 1.0, 0.0,   -1.0, 1.0, 0.0,   1.0, -1.0, 0.0,  -1.0, -1.0, 0.0,
                1.0, 0.0, 1.0,   -1.0, 0.0, 1.0,   1.0, 0.0, -1.0,  -1.0, 0.0, -1.0,
                0.0, 1.0, 1.0,   0.0, -1.0, 1.0,   0.0, 1.0, -1.0,   0.0, -1.0, -1.0,
        ];

        public function __construct(MTRandom $random){
                $u = $random->genrandInt32();
                $this->xOffset = F32::f32(F32::f32((float) $u * 2.3283064365386963e-10) * 256.0);
                $u = $random->genrandInt32();
                $this->yOffset = F32::f32(F32::f32((float) $u * 2.3283064365386963e-10) * 256.0);
                $u = $random->genrandInt32();
                $this->zOffset = F32::f32(F32::f32((float) $u * 2.3283064365386963e-10) * 256.0);

                $p = [];
                for($i = 0; $i < 256; ++$i){
                        $p[$i] = $i;
                }

                for($i = 0; $i < 256; ++$i){
                        $j = $random->genrandInt32() % (256 - $i) + $i;
                        $t = $p[$i];
                        $p[$i] = $p[$j];
                        $p[$j] = $t;
                        $p[$i + 256] = $p[$i];
                }

                $this->p = $p;
        }

        /**
         * SimplexNoise::_getValue(Vec2) - addr 0x0061bed0.
         *
         * @param float $x
         * @param float $z
         *
         * @return float
         */
        public function getValue2D($x, $z){
                $f2 = self::F2;
                $g2 = self::G2;

                $skew = F32::f32(($x + $z) * $f2);
                $skewX = F32::f32($skew + $x);
                $skewZ = F32::f32($skew + $z);

                $cellX = (int) $skewX;
                if($skewX <= 0.0){
                        --$cellX;
                }
                $cellZ = (int) $skewZ;
                if($skewZ <= 0.0){
                        --$cellZ;
                }

                $t = F32::f32((float) ($cellX + $cellZ));
                $x0 = F32::f32($x - (F32::f32((float) $cellX) - F32::f32($t * $g2)));
                $z0 = F32::f32($z - (F32::f32((float) $cellZ) - F32::f32($t * $g2)));

                $ii = $cellX & 0xFF;
                $jj = $cellZ & 0xFF;

                if($x0 > $z0){
                        $i1 = 1;
                        $j1 = 0;
                }else{
                        $i1 = 0;
                        $j1 = 1;
                }

                $p = $this->p;
                $g = self::$grad3;

                /* corner 0 */
                $t0 = F32::f32(0.5 - F32::f32($z0 * $z0 + $x0 * $x0));
                if($t0 >= 0.0){
                        $row = ($p[$p[$jj] + $ii] % 12) * 3;
                        $n0 = F32::f32(F32::f32(F32::f32(F32::f32($t0 * $t0) * $t0) * $t0)
                                * F32::f32(F32::f32($x0 * $g[$row]) + F32::f32($z0 * $g[$row + 1])));
                }else{
                        $n0 = 0.0;
                }

                /* corner 1: (i1, j1) */
                $x1 = F32::f32(F32::f32($g2 - $i1) + $x0);
                $z1 = F32::f32(F32::f32($g2 - $j1) + $z0);
                $t1 = F32::f32(0.5 - F32::f32($z1 * $z1 + $x1 * $x1));
                if($t1 >= 0.0){
                        $row = ($p[$p[$jj + $j1] + $ii + $i1] % 12) * 3;
                        $n1 = F32::f32(F32::f32(F32::f32(F32::f32($t1 * $t1) * $t1) * $t1)
                                * F32::f32(F32::f32($x1 * $g[$row]) + F32::f32($z1 * $g[$row + 1])));
                }else{
                        $n1 = 0.0;
                }

                /* corner 2: (1, 1) */
                $off = F32::f32($g2 + $g2 - 1.0);
                $x2 = F32::f32($x0 + $off);
                $z2 = F32::f32($z0 + $off);
                $t2 = F32::f32(0.5 - F32::f32($z2 * $z2 + $x2 * $x2));
                if($t2 >= 0.0){
                        $row = ($p[$p[$jj + 1] + $ii + 1] % 12) * 3;
                        $n2 = F32::f32(F32::f32(F32::f32(F32::f32($t2 * $t2) * $t2) * $t2)
                                * F32::f32(F32::f32($x2 * $g[$row]) + F32::f32($z2 * $g[$row + 1])));
                }else{
                        $n2 = 0.0;
                }

                /* the game sums (n1 + n0) + n2, then multiplies by 70 */
                return F32::f32(F32::f32(F32::f32($n1 + $n0) + $n2) * 70.0);
        }

        /**
         * SimplexNoise::_getValue(Vec3) - addr 0x0061c314.
         *
         * The classic 3D simplex kernel with the 0.6 radius and the final
         * *32.0 scale (FoliageColor::GRASS_NOISE samples this).
         *
         * @param float $x
         * @param float $y
         * @param float $z
         *
         * @return float
         */
        public function getValue3D($x, $y, $z){
                $p = $this->p;
                $g = self::$grad3;

                $s = F32::f32(F32::f32($x + $y) + $z);
                $skew = F32::f32($s * self::F3);

                $cellX = (int) F32::f32($x + $skew);
                if(F32::f32($x + $skew) <= 0.0){
                        --$cellX;
                }
                $cellY = (int) F32::f32($y + $skew);
                if(F32::f32($y + $skew) <= 0.0){
                        --$cellY;
                }
                $cellZ = (int) F32::f32($z + $skew);
                if(F32::f32($z + $skew) <= 0.0){
                        --$cellZ;
                }

                $t0 = F32::f32((float) ($cellX + $cellY + $cellZ)) * self::G3;
                $x0 = F32::f32(F32::i2f($cellX) - $t0);
                $y0 = F32::f32(F32::i2f($cellY) - $t0);
                $z0 = F32::f32(F32::i2f($cellZ) - $t0);

                $ii = $cellX & 0xFF;
                $jj = $cellY & 0xFF;
                $kk = $cellZ & 0xFF;

                /* simplex corner order for 3D */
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

                $x1 = F32::f32($x0 + F32::i2f($i1) - self::G3);
                $y1 = F32::f32($y0 + F32::i2f($j1) - self::G3);
                $z1 = F32::f32($z0 + F32::i2f($k1) - self::G3);
                $x2 = F32::f32($x0 + F32::i2f($i2) - F32::f32(2.0 * self::G3));
                $y2 = F32::f32($y0 + F32::i2f($j2) - F32::f32(2.0 * self::G3));
                $z2 = F32::f32($z0 + F32::i2f($k2) - F32::f32(2.0 * self::G3));
                $x3 = F32::f32($x0 - F32::f32(1.0 - 3.0 * self::G3));
                $y3 = F32::f32($y0 - F32::f32(1.0 - 3.0 * self::G3));
                $z3 = F32::f32($z0 - F32::f32(1.0 - 3.0 * self::G3));

                $n = 0.0;

                $t = F32::f32(F32::f32(0.6 - F32::f32($x0 * $x0)) - F32::f32(F32::f32($y0 * $y0) + $z0 * $z0));
                if($t >= 0.0){
                        $t4 = F32::f32(F32::f32($t * $t) * $t) * $t;
                        $row = ($p[$p[$p[$kk] + $jj] + $ii] % 12) * 3;
                        $n = F32::f32($t4 * F32::f32(F32::f32($x0 * $g[$row]) + F32::f32($y0 * $g[$row + 1])) + $z0 * $g[$row + 2]);
                }

                $t = F32::f32(F32::f32(0.6 - F32::f32($x1 * $x1)) - F32::f32(F32::f32($y1 * $y1) + $z1 * $z1));
                if($t >= 0.0){
                        $t4 = F32::f32(F32::f32($t * $t) * $t) * $t;
                        $row = ($p[$p[$p[$kk + $k1] + $jj + $j1] + $ii + $i1] % 12) * 3;
                        $n1 = F32::f32($t4 * F32::f32(F32::f32($x1 * $g[$row]) + F32::f32($y1 * $g[$row + 1])) + $z1 * $g[$row + 2]);
                        $n = F32::f32($n + $n1);
                }

                $t = F32::f32(F32::f32(0.6 - F32::f32($x2 * $x2)) - F32::f32(F32::f32($y2 * $y2) + $z2 * $z2));
                if($t >= 0.0){
                        $t4 = F32::f32(F32::f32($t * $t) * $t) * $t;
                        $row = ($p[$p[$p[$kk + $k2] + $jj + $j2] + $ii + $i2] % 12) * 3;
                        $n2 = F32::f32($t4 * F32::f32(F32::f32($x2 * $g[$row]) + F32::f32($y2 * $g[$row + 1])) + $z2 * $g[$row + 2]);
                        $n = F32::f32($n + $n2);
                }

                $t = F32::f32(F32::f32(0.6 - F32::f32($x3 * $x3)) - F32::f32(F32::f32($y3 * $y3) + $z3 * $z3));
                if($t >= 0.0){
                        $t4 = F32::f32(F32::f32($t * $t) * $t) * $t;
                        $row = ($p[$p[$p[$kk + 1] + $jj + 1] + $ii + 1] % 12) * 3;
                        $n3 = F32::f32($t4 * F32::f32(F32::f32($x3 * $g[$row]) + F32::f32($y3 * $g[$row + 1])) + $z3 * $g[$row + 2]);
                        $n = F32::f32($n + $n3);
                }

                return F32::f32($n * 32.0);
        }

        /**
         * SimplexNoise::_add (2D) - addr 0x0061c1d4.
         *
         * dest is laid out z-major: dest[z * xCount + x].
         *
         * @param float[] $dest
         * @param float   $px
         * @param float   $pz
         * @param int     $xCount
         * @param int     $zCount
         * @param float   $sx
         * @param float   $sz
         * @param float   $amp
         */
        public function add2D(array &$dest, $px, $pz, $xCount, $zCount, $sx, $sz, $amp){
                $base = 0;
                for($z = 0; $z < $zCount; ++$z){
                        $pz1 = F32::f32($this->yOffset + F32::f32((float) $z + $pz) * $sz);
                        for($x = 0; $x < $xCount; ++$x){
                                $px1 = F32::f32($this->xOffset + F32::f32((float) $x + $px) * $sx);
                                $v = $this->getValue2D($px1, $pz1);
                                $dest[$base + $x] = F32::f32($dest[$base + $x] + $v * $amp);
                        }
                        $base += $xCount;
                }
        }
}
