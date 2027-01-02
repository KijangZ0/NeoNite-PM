<?php

/*
 * PineFeature - faithful port of MCPE 0.14.3's PineFeature
 * (libminecraftpe.so) - the spire pine (desktop Java's WorldGenTaiga1):
 *
 *   PineFeature::PineFeature(bool manuallyPlaced)
 *                                              addr 0x005ef774
 *     -> TreeFeature(bool, 0 [oak/spruce log data], 1 [spruce leaf
 *        data], false)
 *   PineFeature::place(BlockSource&, BlockPos const&, Random&) const
 *                                              addr 0x005ed454
 *
 * Unlike the other tree features, place() is fully self-contained: it
 * never calls TreeFeature::_prepareSpawn/_placeTrunk - the space scan,
 * the canopy and the trunk are all inline.  The whole generator
 * consumes exactly THREE genrand_int32() draws, all consumed before
 * any block check can abort:
 *
 *   1. h0 = d1 % 5                 -> h = h0 + 7   total height 7..11
 *   2. j  = h - (d2 & 1) - 3        the canopy bottom layer (offset j)
 *      span = h - j + 1            = 4 or 5 (never 0 - the
 *                                     "iStack_50 = 1" branch in the
 *                                     decompile is dead code)
 *   3. l  = 1 + (d3 % span)        the max canopy radius step
 *
 * Then, with no further draws:
 *   - space scan: layers y .. y+h+1; radius 0 while (y'-y) < j else l;
 *     every block must be air or leaves
 *   - ground check: grass or dirt at (x, y-1, z), plus the head-room
 *     check y < 120 - h0 (= 127 - h)
 *   - dirt at (x, y-1, z)
 *   - canopy: rings from y+h down to y+j; the radius grows 0,1,2..l
 *     and drops by one on the layer above the canopy bottom (y+j+1);
 *     leaves (id 18, data 1 = spruce) go into non-solid blocks only
 *     (the Block::mSolid table)
 *   - trunk: h0 + 6 levels, log (id 17, data 1 = spruce), placed only
 *     where the block is air or leaves (blocked levels are skipped,
 *     not aborted)
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class PineFeature extends TreeFeature{

        /**
         * PineFeature::PineFeature(bool) - addr 0x005ef774:
         * TreeFeature(bool, 0, 1, false).
         *
         * @param bool $manuallyPlaced
         */
        public function __construct($manuallyPlaced = false){
                parent::__construct($manuallyPlaced, 0, 1, false);
        }

        /**
         * PineFeature::place - addr 0x005ed454.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         *
         * @return bool
         */
        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                /* the three draws - all before the first block check,
                 * so every vanilla abort path still consumes them */
                $d1 = $random->genrandInt32();
                $h0 = $d1 % 5;                              /* 0..4 */
                $d2 = $random->genrandInt32();
                $h = $h0 + 7;                                /* 7..11 */
                $j = $h - ($d2 & 1) - 3;                     /* canopy bottom layer */
                $span = $h - $j + 1;                         /* 4 or 5 */
                $d3 = $random->genrandInt32();
                $l = ($d3 % $span) + 1;                      /* 1..span */

                if($y <= 0 or 128 <= $y + $h){
                        return false;
                }

                /* the space box: radius 0 below y+j, l above; every
                 * block must be air or leaves (out-of-range reads are
                 * air, like the 0.14.3 BlockSource) */
                for($ly = $y; $ly <= $y + 1 + $h; ++$ly){
                        $r = ($ly - $y < $j) ? 0 : $l;
                        for($lx = $x - $r; $lx <= $x + $r; ++$lx){
                                for($lz = $z - $r; $lz <= $z + $r; ++$lz){
                                        $id = self::getBlock($level, $lx, $ly, $lz);
                                        if($id !== Block::AIR and $id !== Block::LEAVES){
                                                return false;
                                        }
                                }
                        }
                }

                /* ground + head-room: the block below must be grass or
                 * dirt, and y < 120 - h0 (= 127 - h) */
                $below = self::getBlock($level, $x, $y - 1, $z);
                if(!(($below === Block::GRASS or $below === Block::DIRT) and $y < 120 - $h0)){
                        return false;
                }
                $this->placeBlock($level, $x, $y - 1, $z, Block::DIRT, 0);

                /* the canopy: rings from y+h down to y+j */
                $yTop = $y + $h;
                $yEnd = $y + $j - 1;
                $r = 0;
                while($yTop !== $yEnd){
                        for($lx = $x - $r; $lx <= $x + $r; ++$lx){
                                if(abs($lx - $x) === $r){
                                        if($r === 0){
                                                /* the single tip leaf */
                                                if(!self::isSolid($level, $x, $yTop, $z)){
                                                        $this->placeBlock($level, $x, $yTop, $z, Block::LEAVES, 1);
                                                }
                                        }else{
                                                /* edge column minus the corners */
                                                for($lz = $z - $r; $lz <= $z + $r; ++$lz){
                                                        if(abs($lz - $z) !== $r and !self::isSolid($level, $lx, $yTop, $lz)){
                                                                $this->placeBlock($level, $lx, $yTop, $lz, Block::LEAVES, 1);
                                                        }
                                                }
                                        }
                                }else{
                                        /* full row */
                                        for($lz = $z - $r; $lz <= $z + $r; ++$lz){
                                                if(!self::isSolid($level, $lx, $yTop, $lz)){
                                                        $this->placeBlock($level, $lx, $yTop, $lz, Block::LEAVES, 1);
                                                }
                                        }
                                }
                        }

                        /* the radius update: 0 grows up to l, then drops
                         * by one on the layer above the canopy bottom
                         * (yTop == y + j + 1, evaluated before the
                         * yTop--) */
                        if($r === 0){
                                ++$r;
                        }elseif($y + $j + 1 === $yTop){
                                --$r;
                        }elseif($r < $l){
                                ++$r;
                        }
                        --$yTop;
                }

                /* the trunk: h0 + 6 levels of spruce log, only into
                 * air/leaves (blocked levels are skipped, not failed) */
                $trunkTop = $h0 + 6;
                for($lvl = 0; $lvl < $trunkTop; ++$lvl){
                        $id = self::getBlock($level, $x, $y + $lvl, $z);
                        if($id === Block::AIR or $id === Block::LEAVES){
                                $this->placeBlock($level, $x, $y + $lvl, $z, Block::LOG, 1);
                        }
                }

                return true;
        }
}
