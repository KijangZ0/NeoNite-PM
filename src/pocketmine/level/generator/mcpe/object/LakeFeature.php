<?php

/*
 * LakeFeature - faithful port of MCPE 0.14.3's LakeFeature
 * (libminecraftpe.so):
 *
 *   LakeFeature::LakeFeature(BlockID)              addr 0x005ee628
 *     +9 = the liquid, +0xa = AIR (the 1-arg filler)
 *   LakeFeature::place(BlockSource&, BlockPos const&, Random&) const
 *                                                  addr 0x0060c918
 *   LakeFeature::_check(BlockPos const&, bool*)    addr 0x005ee680
 *
 * The vanilla algorithm (WorldGenLakes lineage, but with the 0.14.3
 * quirks):
 *
 *  1. the CENTER column walks DOWN through empty blocks until it
 *     finds ground, then sinks 4 more - a lake is always embedded
 *     in the terrain, never a floating blob.
 *  2. a 16x16x8 bool box gets filled by (rand&3)+4 ellipsoids:
 *        rx = rand01*6+3     ry = rand01*4+2     rz = rand01*6+3
 *        xCenter = rand01 * (15 - rx/2)
 *        yCenter = rand01 * (6  - ry/2)
 *        zCenter = SIGNED rand01 * (15 - rz/2)      (VCVT.F32.S32!)
 *     each ellipsoid consumes SEVEN draws (the 5th is dead - the
 *     vanilla code draws it and never uses it), and marks y=1..6 of
 *     every (x, z) cell inside the shape.
 *  3. a validation pass over every cell ADJACENT to the shape
 *     (_check): below the middle (y<4) the neighbour material must
 *     be solid or the liquid itself; above (y>=4) it must not be a
 *     liquid - otherwise the whole lake is CANCELLED (return 0).
 *  4. the shape cells: liquid for y<4, filler (air) for y>=4 -
 *     the bottom half is the pond, the top half carves the bowl.
 *  5. dirt under a carved cell with sky light becomes grass.
 *  6. LAVA lakes only (Material::isType(6), see Block registration:
 *     water = material 5, lava = material 6): every adjacent solid
 *     boundary cell below y=4 (50% above) turns into stone - the
 *     characteristic lava-lake crust.  Water lakes never get the rim.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class LakeFeature extends Feature{

        /** @var int the liquid BlockID (WATER / LAVA - always the flowing ids) */
        private $liquid;
        /** @var int the filler BlockID of the top half (AIR) */
        private $filler;

        /**
         * @param int $liquid WATER or LAVA (flowing ids; still ids still accepted for old callers)
         * @param int $filler defaults to AIR like the 1-arg ctor
         */
        public function __construct($liquid, $filler = Block::AIR){
                $this->liquid = $liquid;
                $this->filler = $filler;
        }

        /**
         * @return bool true when the lake was placed.
         */
        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                /* 1. walk the center column down through air/liquids,
                 *    then sink 4 - the lake center block */
                $cy = $y;
                while($cy > 0 and self::isEmpty($level, $x, $cy, $z)){
                        --$cy;
                }
                $cy -= 4;

                $bx = $x - 8;
                $bz = $z - 8;

                /* 2. the 16x16x8 shape, (x*16 + z)*8 + y indexed */
                $shape = array_fill(0, 2048, false);

                $iters = ($random->genrandInt32() & 3) + 4;
                for($it = 0; $it < $iters; ++$it){
                        $rx = F32::f32(self::rand01($random) * 6.0 + 3.0);
                        $rxHalf = F32::f32($rx * 0.5);
                        $ry = F32::f32(self::rand01($random) * 4.0 + 2.0);
                        $ryHalf = F32::f32($ry * 0.5);
                        $rz = F32::f32(self::rand01($random) * 6.0 + 3.0);
                        $rzHalf = F32::f32($rz * 0.5);

                        $xOff = self::rand01($random);
                        $random->genrandInt32(); /* the dead 5th draw */
                        $yOff = self::rand01($random);
                        $zOff = self::rand01Signed($random);

                        $xSpan = F32::f32(F32::f32($rxHalf - $rx) + 15.0);
                        $zSpan = F32::f32(F32::f32($rzHalf - $rz) + 15.0);
                        $yCenter = F32::f32(F32::f32(F32::f32($ryHalf - $ry) + 6.0) * $yOff);

                        $invX = F32::f32(1.0 / $rxHalf);
                        $invZ = F32::f32(1.0 / $rzHalf);
                        $invY = F32::f32(1.0 / $ryHalf);

                        /* the y thresholds for y = 1..6 */
                        $ty = [];
                        for($k = 1; $k <= 6; ++$k){
                                $ty[$k] = F32::f32(F32::f32($k - $yCenter) * $invY);
                        }

                        for($ix = 1; $ix < 14; ++$ix){
                                $xN = F32::f32(F32::f32($ix - F32::f32($xSpan * $xOff)) * $invX);
                                $xN2 = F32::f32($xN * $xN);
                                for($iz = 1; $iz < 14; ++$iz){
                                        $zN = F32::f32(F32::f32($iz - F32::f32($zSpan * $zOff)) * $invZ);
                                        $zN2 = F32::f32($zN * $zN);
                                        $xz2 = F32::f32($xN2 + $zN2);
                                        $cell = ($ix * 16 + $iz) * 8;
                                        for($k = 1; $k <= 6; ++$k){
                                                $t = $ty[$k];
                                                if(F32::f32($xz2 + F32::f32($t * $t)) < 1.0){
                                                        $shape[$cell + $k] = true;
                                                }
                                        }
                                }
                        }
                }

                /* 3. validation - every boundary cell */
                for($ix = 0; $ix < 16; ++$ix){
                        for($iz = 0; $iz < 16; ++$iz){
                                for($iy = 0; $iy < 8; ++$iy){
                                        if(!$this->check($shape, $ix, $iy, $iz)){
                                                continue;
                                        }
                                        $wx = $bx + $ix;
                                        $wy = $cy + $iy;
                                        $wz = $bz + $iz;
                                        if($iy < 4){
                                                $idAt = self::getBlock($level, $wx, $wy, $wz);
                                                $sameLiquid = $this->liquid === Block::LAVA or $this->liquid === Block::STILL_LAVA
                                                                ? self::isLava($idAt) : self::isWater($idAt);
                                                if(!self::isSolid($level, $wx, $wy, $wz)
                                                                and !$sameLiquid){
                                                        return false;
                                                }
                                        }else{
                                                if(self::isLiquid($level, $wx, $wy, $wz)){
                                                        return false;
                                                }
                                        }
                                }
                        }
                }

                /* 4. place the shape: liquid below the middle, air above */
                for($ix = 0; $ix < 16; ++$ix){
                        for($iz = 0; $iz < 16; ++$iz){
                                $cell = ($ix * 16 + $iz) * 8;
                                for($iy = 0; $iy < 8; ++$iy){
                                        if($shape[$cell + $iy]){
                                                $block = $iy < 4 ? $this->liquid : $this->filler;
                                                if($block !== Block::AIR){
                                                        $this->placeBlock($level, $bx + $ix, $cy + $iy, $bz + $iz, $block, 0);
                                                }elseif($cy + $iy >= 0 and $cy + $iy <= 127){
                                                        $level->setBlockIdAt($bx + $ix, $cy + $iy, $bz + $iz, Block::AIR);
                                                        $level->setBlockDataAt($bx + $ix, $cy + $iy, $bz + $iz, 0);
                                                }
                                        }
                                }
                        }
                }

                /* 5. dirt with sky light under a carved cell -> grass */
                for($ix = 0; $ix < 16; ++$ix){
                        for($iz = 0; $iz < 16; ++$iz){
                                $cell = ($ix * 16 + $iz) * 8;
                                for($iy = 4; $iy < 8; ++$iy){
                                        if($shape[$cell + $iy]){
                                                $wx = $bx + $ix;
                                                $wy = $cy + $iy - 1;
                                                $wz = $bz + $iz;
                                                if($wy >= 0 and $wy <= 127
                                                                and $level->getBlockIdAt($wx, $wy, $wz) === Block::DIRT){
                                                        $level->setBlockIdAt($wx, $wy, $wz, Block::GRASS);
                                                        $level->setBlockDataAt($wx, $wy, $wz, 0);
                                                }
                                        }
                                }
                        }
                }

                /* 6. the stone crust - LAVA lakes only (material 6),
                 *    and only where the boundary block itself is solid */
                if($this->liquid === Block::LAVA or $this->liquid === Block::STILL_LAVA){
                        for($ix = 0; $ix < 16; ++$ix){
                                for($iz = 0; $iz < 16; ++$iz){
                                        for($iy = 0; $iy < 8; ++$iy){
                                                if(!$this->check($shape, $ix, $iy, $iz)){
                                                        continue;
                                                }
                                                if($iy < 4 or ($random->genrandInt32() & 0x80000000) !== 0){
                                                        $wx = $bx + $ix;
                                                        $wy = $cy + $iy;
                                                        $wz = $bz + $iz;
                                                        if(self::isSolid($level, $wx, $wy, $wz)){
                                                                $this->placeBlock($level, $wx, $wy, $wz, Block::STONE, 0);
                                                        }
                                                }
                                        }
                                }
                        }
                }

                return true;
        }

        /**
         * LakeFeature::_check - true when the cell is NOT part of the
         * shape but at least one of its 6 neighbours is (the shape's
         * boundary), with the vanilla edge clamping.
         *
         * @param bool[] $shape
         * @param int    $x 0..15
         * @param int    $y 0..7
         * @param int    $z 0..15
         *
         * @return bool
         */
        private function check(array $shape, $x, $y, $z){
                $idx = ($x * 16 + $z) * 8 + $y;
                if($shape[$idx]){
                        return false;
                }
                if($x < 15){
                        if($shape[$idx + 128]){
                                return true;
                        }
                        if($x > 0 and $shape[$idx - 128]){
                                return true;
                        }
                }elseif($shape[$idx - 128]){
                        return true;
                }
                if($z < 15){
                        if($shape[$idx + 8]){
                                return true;
                        }
                        if($z === 0){
                                return $this->checkY($shape, $idx, $y);
                        }
                }elseif($shape[$idx - 8]){
                        return true;
                }else{
                        return $this->checkY($shape, $idx, $y);
                }
                if($z > 0 and $shape[$idx - 8]){
                        return true;
                }
                return $this->checkY($shape, $idx, $y);
        }

        /**
         * The y-neighbour tail of _check (y+1 for y<7, then y-1 for y>0).
         *
         * @param bool[] $shape
         * @param int     $idx
         * @param int     $y
         *
         * @return bool
         */
        private function checkY(array $shape, $idx, $y){
                if($y < 7){
                        if($shape[$idx + 1]){
                                return true;
                        }
                        if($y < 1){
                                return false;
                        }
                }
                return $shape[$idx - 1];
        }
}
