<?php

/*
 * MegaPineTreeFeature - faithful port of MCPE 0.14.3's
 * MegaPineTreeFeature (libminecraftpe.so) - the 2x2 mega spruce
 * (desktop Java's WorldGenMegaPineTree):
 *
 *   MegaPineTreeFeature::MegaPineTreeFeature(bool, bool)
 *                                              addr 0x005ef744
 *     -> MegaTreeFeature(bool, 13, 15, 1, 1)   (0xd, 0xf, 1, 1:
 *        baseHeight 13, heightInterval 15, spruce log data 1,
 *        spruce leaf data 1)
 *     +0x28 the "tall" crown flag (the desktop "useBaseHeight")
 *   MegaPineTreeFeature::place(...)             addr 0x00608b4c
 *   MegaPineTreeFeature::createCrown(...)       addr 0x00608a70
 *   MegaPineTreeFeature::postPlaceTree(...)     addr 0x005ee9c8
 *   MegaPineTreeFeature::_placePodzolAt(...)    addr 0x005ee874
 *   MegaPineTreeFeature::_placePodzolCircle(...) addr 0x005ee934
 *
 * The genrand_int32() draw sequence of place() (vanilla order):
 *
 *   1. _calcTreeHeigth: h = 13 + rand % 3
 *   2. _calcTreeHeigth: h += rand % 15   (heightInterval 15 > 1)
 *      - _prepareTree (the _checkIsFree box scan + the 2x2 dirt
 *        floor) - no draws
 *   3. createCrown: the crown base - i = (tall ? 13 : 3) + rand % 5
 *      (drawn BEFORE the tall flag is read); the crown itself, the
 *      trunk and the podzol floor of place() draw nothing
 *      in total: 3 draws per place() call
 *
 * postPlaceTree (0x005ee9c8) consumes 5 more draws: the four corner
 * podzol circles, then 5 attempts at a random 7x7-edge podzol circle
 * (dx = draw & 7, dz = (draw >> 3) & 7, placed only when dx or dz is
 * 0 or 7).  NOTE: the decompiled place() does NOT call postPlaceTree -
 * the 0.14.3 BiomeDecorator presumably invokes it after a successful
 * place (it is public here for exactly that).
 *
 * Vanilla podzol is dirt id 3 with data 2 (the 0.14.3 block ids match
 * desktop 1.7/1.8), so podzol is placed as (DIRT, 2).
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class MegaPineTreeFeature extends MegaTreeFeature{

        /** @var bool the tall-crown flag (MegaPineTreeFeature+0x28) */
        private $tall = false;

        /**
         * MegaPineTreeFeature::MegaPineTreeFeature(bool, bool) -
         * addr 0x005ef744: MegaTreeFeature(bool, 13, 15, 1, 1).
         *
         * @param bool $manuallyPlaced
         * @param bool $tall
         */
        public function __construct($manuallyPlaced = false, $tall = false){
                parent::__construct($manuallyPlaced, 13, 15, 1, 1);
                $this->tall = $tall;
        }

        /**
         * MegaPineTreeFeature::place - addr 0x00608b4c: height, space
         * check + dirt floor, crown, then the 2x2 trunk.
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
                /* draws 1-2: _calcTreeHeigth - h = 13 + rand%3 + rand%15 */
                $h = $this->calcTreeHeight($random);

                if(!$this->prepareTree($level, $x, $y, $z, $h)){
                        return false;
                }

                /* draw 3 + the crown (createCrown draws its own base
                 * roll; the position is the trunk top) */
                $this->createCrown($level, $x, $y + $h, $z, 0, $random);

                /* the 2x2 trunk of spruce logs; the +1 columns are only
                 * placed below the top level (the top level is 1x1) */
                if($h !== 0){
                        for($lvl = 0; $lvl < $h; ++$lvl){
                                $ty = $y + $lvl;
                                if($this->isFreeBlock($level, $x, $ty, $z)){
                                        $this->placeBlock($level, $x, $ty, $z, Block::LOG, $this->getTrunkType());
                                }
                                if($lvl < $h - 1){
                                        if($this->isFreeBlock($level, $x + 1, $ty, $z)){
                                                $this->placeBlock($level, $x + 1, $ty, $z, Block::LOG, $this->getTrunkType());
                                        }
                                        if($this->isFreeBlock($level, $x + 1, $ty, $z + 1)){
                                                $this->placeBlock($level, $x + 1, $ty, $z + 1, Block::LOG, $this->getTrunkType());
                                        }
                                        if($this->isFreeBlock($level, $x, $ty, $z + 1)){
                                                $this->placeBlock($level, $x, $ty, $z + 1, Block::LOG, $this->getTrunkType());
                                        }
                                }
                        }
                }

                return true;
        }

        /**
         * MegaPineTreeFeature::createCrown - addr 0x00608a70: the cone
         * over the 2x2 trunk, from the trunk top down.  One draw:
         *
         *     i = (tall ? _getBaseHeight() : 3) + draw % 5
         *
         * then, per layer from y-i up to y (float32 math):
         *
         *     radius = r0 + floorf((3.5 / i) * (y - yBottom))
         *
         * plus the alternating-parity bump (1 - (yBottom & 1)) whenever
         * the radius did not change and y - yBottom >= 1.
         *
         * @param ChunkManager   $level
         * @param int            $x
         * @param int            $y
         * @param int            $z
         * @param int            $r0
         * @param MTRandomCompat $random
         */
        protected function createCrown(ChunkManager $level, $x, $y, $z, $r0, MTRandomCompat $random){
                $d = $random->genrandInt32();                       /* draw 3 */

                $base = 3;
                if($this->tall){
                        $base = $this->getBaseHeight();             /* 13 */
                }

                $i = $base + ($d % 5);
                $inv = F32::f32(3.5 / $i);                          /* (float)3.5 / (float)i */

                $yBottom = $y - $i;
                $prevR = 0;
                while(true){
                        $rel = $y - $yBottom;
                        $radius = $r0 + (int) floor(F32::f32($inv * (float) $rel));

                        $bump = ($yBottom & 1) ^ 1;
                        if($radius !== $prevR or $rel < 1){
                                $bump = 0;
                        }

                        $this->placeDoubleTrunkLeaves($level, $x, $yBottom, $z, $bump + $radius);

                        $done = ($yBottom === $y);
                        ++$yBottom;
                        if($done){
                                break;
                        }
                        $prevR = $radius;
                }
        }

        /**
         * MegaPineTreeFeature::postPlaceTree - addr 0x005ee9c8: the
         * podzol patches of the mega pine floor.  Four fixed 5x5
         * circles centred on the trunk corners, then five random
         * attempts at a circle on the edge of the 7x7 area around the
         * trunk (dx = draw & 7, dz = (draw >> 3) & 7; placed only when
         * dx or dz hits 0 or 7 - every attempt draws regardless).
         * Five draws.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         */
        public function postPlaceTree(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                /* the four corner circles */
                $this->placePodzolCircle($level, $x - 1, $y, $z - 1);
                $this->placePodzolCircle($level, $x + 2, $y, $z - 1);
                $this->placePodzolCircle($level, $x - 1, $y, $z + 2);
                $this->placePodzolCircle($level, $x + 2, $y, $z + 2);

                /* the five random edge attempts */
                for($i = 5; $i > 0; --$i){
                        $d = $random->genrandInt32();
                        $dx = $d & 7;
                        $dz = ($d & 0x3f) >> 3;
                        if($dx === 7 or $dx === 0 or $dz === 7 or $dz === 0){
                                $this->placePodzolCircle($level, $x + $dx - 3, $y, $z + $dz - 3);
                        }
                }
        }

        /**
         * MegaPineTreeFeature::_placePodzolAt - addr 0x005ee874: walk
         * offsets 2 down to -3 around the given position; the first
         * grass/dirt/podzol block found becomes podzol (dirt id 3,
         * data 2).  Aborts without placing when air is hit while
         * already below the start level.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         */
        protected function placePodzolAt(ChunkManager $level, $x, $y, $z){
                for($off = 2; $off >= -3; --$off){
                        $id = self::getBlock($level, $x, $y + $off, $z);
                        if($id === Block::GRASS or $id === Block::DIRT){
                                /* grass, dirt or podzol (dirt 3:2 - the
                                 * dirt test covers the podzol variant) */
                                $this->placeBlock($level, $x, $y + $off, $z, Block::DIRT, 2);
                                return;
                        }
                        if($id === Block::AIR and $off < 0){
                                return;
                        }
                }
        }

        /**
         * MegaPineTreeFeature::_placePodzolCircle - addr 0x005ee934: a
         * 5x5 circle of _placePodzolAt calls (x/z offsets -2..2) with
         * the four corners skipped.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         */
        protected function placePodzolCircle(ChunkManager $level, $x, $y, $z){
                for($xoff = -2; $xoff <= 2; ++$xoff){
                        for($zoff = -2; $zoff <= 2; ++$zoff){
                                if(abs($xoff) === 2 and abs($zoff) === 2){
                                        /* the corners are skipped */
                                        continue;
                                }
                                $this->placePodzolAt($level, $x + $xoff, $y, $z + $zoff);
                        }
                }
        }
}
