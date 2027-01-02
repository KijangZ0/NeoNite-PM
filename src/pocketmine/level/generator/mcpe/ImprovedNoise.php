<?php

/*
 * ImprovedNoise - faithful port of MCPE 0.14.3's ImprovedNoise class,
 * reconstructed from libminecraftpe.so:
 *
 *   ImprovedNoise::_init(Random&)            addr 0x006038c0
 *   ImprovedNoise::_calcValues(float,int&,float&) addr 0x00603bd0
 *   ImprovedNoise::_grad(int, Vec3 const&)   addr 0x00603b88
 *   ImprovedNoise::_grad2(int, float, float) addr 0x00603b30
 *   ImprovedNoise::_lerp(float, float, float) addr 0x00603b14
 *   ImprovedNoise::_blendCubeCorners(...)   addr 0x00603c54
 *   ImprovedNoise::_getValue(Vec3 const&)    addr 0x00603e64
 *   ImprovedNoise::_readArea(...)           addr 0x00603e68
 *
 * The whole class computes in float32 (the game is a 32-bit ARM build);
 * every arithmetic step is rounded through F32::f32() so the results are
 * bit-identical to the original. Layout of the C++ object:
 *   [0] xo  [1] yo  [2] zo  [3..514] perm (256 values duplicated to 512)
 */

namespace pocketmine\level\generator\mcpe;

class ImprovedNoise{

        /** @var float */
        private $xOffset = 0.0;
        /** @var float */
        private $yOffset = 0.0;
        /** @var float */
        private $zOffset = 0.0;

        /** @var int[] 512 permutation entries */
        private $p = [];

        /**
         * ImprovedNoise::_init(Random&) - addr 0x006038c0
         *
         * Three draws for the cell offsets (genrand * 2^-32 * 256, in
         * float32), then a Fisher-Yates shuffle consuming one draw per
         * step: j = genrand() % (256 - i) + i.
         *
         * @param MTRandom $random
         */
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
         * ImprovedNoise::_calcValues - addr 0x00603bd0.
         *
         * @param float $v
         * @param int   $cell  out: floor(v) & 0xFF
         * @param float $fade  out: quintic smoothstep of the fraction
         *
         * @return float the raw fraction (v - floor(v))
         */
        private function calcValues($v, &$cell, &$fade){
                $t = (int) $v;                    // trunc, like ARM vcvt
                $tF = F32::f32((float) $t);
                if($v < $tF){
                        --$t;
                        $tF = F32::f32((float) $t);
                }
                $cell = $t & 0xFF;

                $frac = F32::f32($v - $tF);

                $f2 = F32::f32($frac * $frac);
                $f3 = F32::f32($f2 * $frac);
                $a = F32::f32($frac * 6.0);
                $a = F32::f32($a - 15.0);
                $a = F32::f32($a * $frac);
                $a = F32::f32($a + 10.0);
                $fade = F32::f32($f3 * $a);

                return $frac;
        }

        /**
         * ImprovedNoise::_grad(int, Vec3) - addr 0x00603b88
         */
        private function grad($h, $x, $y, $z){
                $b = $h & 0xF;
                if($b < 8){
                        $u = $x;
                        if($b < 4){
                                $v = $y;
                                goto end;
                        }
                }else{
                        $u = $y;
                }
                if(($h & 0xD) === 0xC){
                        $v = $x;
                }else{
                        $v = $z;
                }
                end:
                if(($h & 1) !== 0){
                        $u = -$u;
                }
                if(($h & 2) !== 0){
                        $v = -$v;
                }
                return F32::f32($u + $v);
        }

        /**
         * ImprovedNoise::_grad2(int, float, float) - addr 0x00603b30
         */
        private function grad2($h, $x, $z){
                $u = F32::f32((float) (1 - (($h >> 3) & 1)) * $x);

                $v = 0.0;
                if(($h & 0xF) < 4){
                        $v = 0.0;
                }elseif(($h & 0xD) === 0xC){
                        $v = $x;
                }

                if(($h & 1) !== 0){
                        $u = -$u;
                }
                if(($h & 2) !== 0){
                        $v = -$v;
                }
                return F32::f32($v + $u);
        }

        /**
         * ImprovedNoise::_lerp - addr 0x00603b14
         */
        private static function lerp($t, $a, $b){
                return F32::f32($a + F32::f32(($b - $a) * $t));
        }

        /**
         * ImprovedNoise::_blendCubeCorners - addr 0x00603c54.
         *
         * The four x-lerped corner values of the unit cube (Perlin's
         * reference implementation ordering).
         *
         * @param float   $fx
         * @param float   $fy
         * @param float   $fz
         * @param int     $cellX
         * @param int     $cellY
         * @param int     $cellZ
         * @param float   $fadeX
         * @param float[] $out  out[0..3]
         */
        private function blendCubeCorners($fx, $fy, $fz, $cellX, $cellY, $cellZ, $fadeX, array &$out){
                $p = $this->p;

                $x1 = F32::f32($fx - 1.0);
                $y1 = F32::f32($fy - 1.0);
                $z1 = F32::f32($fz - 1.0);

                $A = $p[$cellX] + $cellY;
                $B = $p[$cellX + 1] + $cellY;
                $AA = $p[$A] + $cellZ;
                $AB = $p[$A + 1] + $cellZ;
                $BA = $p[$B] + $cellZ;
                $BB = $p[$B + 1] + $cellZ;

                $out[0] = self::lerp(
                        $fadeX,
                        $this->grad($p[$AA], $fx, $fy, $fz),
                        $this->grad($p[$BA], $x1, $fy, $fz)
                );
                $out[1] = self::lerp(
                        $fadeX,
                        $this->grad($p[$AB], $fx, $y1, $fz),
                        $this->grad($p[$BB], $x1, $y1, $fz)
                );
                $out[2] = self::lerp(
                        $fadeX,
                        $this->grad($p[$AA + 1], $fx, $fy, $z1),
                        $this->grad($p[$BA + 1], $x1, $fy, $z1)
                );
                $out[3] = self::lerp(
                        $fadeX,
                        $this->grad($p[$AB + 1], $fx, $y1, $z1),
                        $this->grad($p[$BB + 1], $x1, $y1, $z1)
                );
        }

        /**
         * ImprovedNoise::_getValue(Vec3) - addr 0x00603e64 (single sample).
         *
         * @param float $x
         * @param float $y
         * @param float $z
         *
         * @return float
         */
        public function getValue($x, $y, $z){
                $fx = $this->calcValues(F32::f32($this->xOffset + $x), $cellX, $fadeX);
                $fy = $this->calcValues(F32::f32($this->yOffset + $y), $cellY, $fadeY);
                $fz = $this->calcValues(F32::f32($this->zOffset + $z), $cellZ, $fadeZ);

                $out = [0.0, 0.0, 0.0, 0.0];
                $this->blendCubeCorners($fx, $fy, $fz, $cellX, $cellY, $cellZ, $fadeX, $out);

                $v0 = self::lerp($fadeY, $out[0], $out[1]);
                $v1 = self::lerp($fadeY, $out[2], $out[3]);

                return self::lerp($fadeZ, $v0, $v1);
        }

        /**
         * ImprovedNoise::_readArea - addr 0x00603e68.
         *
         * Accumulates noise * (1/amplitude) into $dest. Areas are laid
         * out x-major over z, y fastest: dest[(x * zCount + z) * yCount + y]
         * (the 2D path with yCount == 1 is the fast branch of the original).
         *
         * @param float[] $dest      zeroed by the caller
         * @param float   $px
         * @param float   $py
         * @param float   $pz
         * @param int     $xCount
         * @param int     $yCount
         * @param int     $zCount
         * @param float   $sx
         * @param float   $sy
         * @param float   $sz
         * @param float   $amplitude
         */
        public function readArea(array &$dest, $px, $py, $pz, $xCount, $yCount, $zCount, $sx, $sy, $sz, $amplitude){
                $inv = 1.0 / $amplitude;

                if($yCount === 1){
                        /* 2D fast path - addr 0x00603e68, param_5 == 1 branch */
                        $base = 0;
                        for($x = 0; $x < $xCount; ++$x){
                                $fx = $this->calcValues(F32::f32($this->xOffset + F32::f32((float) $x + $px) * $sx), $cellX, $fadeX);
                                for($z = 0; $z < $zCount; ++$z){
                                        $fz = $this->calcValues(F32::f32($this->zOffset + F32::f32((float) $z + $pz) * $sz), $cellZ, $fadeZ);

                                        $hA = $this->p[$cellZ + $this->p[$cellX]];
                                        $hB = $this->p[$cellZ + $this->p[$cellX + 1]];

                                        $nw = $this->grad2($hA, $fx, $fz);
                                        $ne = $this->grad($hB, F32::f32($fx - 1.0), 0.0, $fz);
                                        $top = self::lerp($fadeX, $nw, $ne);

                                        $hC = $this->p[$cellZ + 1 + $this->p[$cellX]];
                                        $hD = $this->p[$cellZ + 1 + $this->p[$cellX + 1]];
                                        $sw = $this->grad($hC, $fx, 0.0, F32::f32($fz - 1.0));
                                        $se = $this->grad($hD, F32::f32($fx - 1.0), 0.0, F32::f32($fz - 1.0));
                                        $bottom = self::lerp($fadeX, $sw, $se);

                                        $v = self::lerp($fadeZ, $top, $bottom);
                                        $dest[$base + $z] = F32::f32($dest[$base + $z] + $v * $inv);
                                }
                                $base += $zCount;
                        }
                        return;
                }

                /* 3D path with the cellY blend cache */
                $base = 0;
                $lastCellY = -1;
                $out = [0.0, 0.0, 0.0, 0.0];
                for($x = 0; $x < $xCount; ++$x){
                        $fx = $this->calcValues(F32::f32($this->xOffset + F32::f32((float) $x + $px) * $sx), $cellX, $fadeX);
                        for($z = 0; $z < $zCount; ++$z){
                                $fz = $this->calcValues(F32::f32($this->zOffset + F32::f32((float) $z + $pz) * $sz), $cellZ, $fadeZ);
                                for($y = 0; $y < $yCount; ++$y){
                                        $fy = $this->calcValues(F32::f32($this->yOffset + F32::f32((float) $y + $py) * $sy), $cellY, $fadeY);

                                        if($y === 0 or $cellY !== $lastCellY){
                                                $this->blendCubeCorners($fx, $fy, $fz, $cellX, $cellY, $cellZ, $fadeX, $out);
                                                $lastCellY = $cellY;
                                        }

                                        $v0 = self::lerp($fadeY, $out[0], $out[1]);
                                        $v1 = self::lerp($fadeY, $out[2], $out[3]);
                                        $v = self::lerp($fadeZ, $v0, $v1);

                                        $dest[$base + $y] = F32::f32($dest[$base + $y] + $v * $inv);
                                }
                                $base += $yCount;
                        }
                }
        }
}
