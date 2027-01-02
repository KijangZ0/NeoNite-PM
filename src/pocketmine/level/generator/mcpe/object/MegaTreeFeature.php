<?php

/*
 * MegaTreeFeature - faithful port of MCPE 0.14.3's MegaTreeFeature
 * (libminecraftpe.so) - the base of the 2x2-trunk "mega" trees
 * (desktop Java's WorldGenHugeTrees):
 *
 *   MegaTreeFeature::MegaTreeFeature(bool, int, int, int, int)
 *                                              addr 0x005ef6e4
 *     -> TreeFeature(bool, ?, ?, ?)  (the base call arguments are
 *        hidden by Ghidra; reconstructed here as the trunk/leaf data
 *        pair and a false jungle flag)
 *     +0x18 _getBaseHeight()                    addr 0x005eee2c
 *     +0x1c _getHeightInterval()                addr 0x005eee30
 *     +0x20 _getTrunkType()                     addr 0x005eee34
 *     +0x24 _getLeafType()                      addr 0x005eee38
 *   MegaTreeFeature::place(...)                 addr 0x006082e0
 *   MegaTreeFeature::_checkIsFree(...)          addr 0x00607800
 *   MegaTreeFeature::_prepareTree(...)          addr 0x006078dc
 *   MegaTreeFeature::_makeDirtFloor(...)        addr 0x005eed1c
 *   MegaTreeFeature::_calcTreeHeigth(Random&)   addr 0x005eebb4
 *   MegaTreeFeature::_placeDoubleTrunkLeaves(...) addr 0x00608928
 *   MegaTreeFeature::_placeSingleTrunkLeaves(...) addr 0x00608d6c
 *
 * Draw map: only place() and _calcTreeHeigth touch the random stream:
 *
 *   place():              exactly ONE genrand_int32 (the inlined MT
 *                         block at 0x00618368), then the call to
 *                         TreeFeature::place(source,pos,random,h).
 *                         Ghidra dropped the tempering AND the height
 *                         arithmetic (the same loss as
 *                         OakFeature::place, 0x00590fe4); with a
 *                         single MT step present the height is
 *                         reconstructed as the single-draw form of
 *                         _calcTreeHeigth:
 *                             h = baseHeight + genrand_int32() % 3
 *                         [reconstructed - Ghidra dropped the
 *                          arithmetic]
 *   _calcTreeHeigth():     h = baseHeight + rand % 3, plus
 *                         rand % heightInterval when
 *                         heightInterval > 1 (intact) - 2 draws for
 *                         the mega pine (base 13, interval 15)
 *
 * _checkIsFree, _prepareTree, _makeDirtFloor, both trunk-leaf
 * placers: no draws.
 *
 * Vanilla podzol is dirt id 3 with data 2 (0.14.3 keeps the desktop
 * 1.7/1.8 block ids), so podzol is placed as (DIRT, 2) here - NOT
 * with this fork's modern Block::PODZOL(243) id.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class MegaTreeFeature extends TreeFeature{

        /** @var int the base height (MegaTreeFeature+0x18) */
        protected $baseHeight = 0;
        /** @var int the extra height interval (MegaTreeFeature+0x1c) */
        protected $heightInterval = 0;
        /** @var int the trunk log data (MegaTreeFeature+0x20) */
        protected $trunkType = 0;
        /** @var int the leaf data (MegaTreeFeature+0x24) */
        protected $leafType = 0;

        /**
         * MegaTreeFeature::MegaTreeFeature(bool, int, int, int, int) -
         * addr 0x005ef6e4.
         *
         * @param bool $manuallyPlaced
         * @param int  $baseHeight
         * @param int  $heightInterval
         * @param int  $trunkType
         * @param int  $leafType
         */
        public function __construct($manuallyPlaced = false, $baseHeight = 0, $heightInterval = 0, $trunkType = 0, $leafType = 0){
                parent::__construct($manuallyPlaced, $trunkType, $leafType, false);
                $this->baseHeight = $baseHeight;
                $this->heightInterval = $heightInterval;
                $this->trunkType = $trunkType;
                $this->leafType = $leafType;
        }

        /**
         * MegaTreeFeature::place - addr 0x006082e0: draw the height
         * and delegate to TreeFeature::place(source, pos, random, h).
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
                /* reconstructed - Ghidra dropped the tempering/height
                 * arithmetic of the inlined draw at 0x00618368 (same
                 * loss as OakFeature::place); the single MT step is
                 * consumed here and its value feeds the int argument of
                 * TreeFeature::place(source,pos,random,h).  Taken as
                 * the single-draw variant of _calcTreeHeigth
                 * (0x005eebb4): h = baseHeight + rand%3 */
                $h = $this->baseHeight + $random->genrandInt32() % 3;
                return $this->placeAt($level, $random, $x, $y, $z, $h);
        }

        /**
         * MegaTreeFeature::_getBaseHeight - addr 0x005eee2c.
         *
         * @return int
         */
        protected function getBaseHeight(){
                return $this->baseHeight;
        }

        /**
         * MegaTreeFeature::_getHeightInterval - addr 0x005eee30.
         *
         * @return int
         */
        protected function getHeightInterval(){
                return $this->heightInterval;
        }

        /**
         * MegaTreeFeature::_getTrunkType - addr 0x005eee34.
         *
         * @return int
         */
        protected function getTrunkType(){
                return $this->trunkType;
        }

        /**
         * MegaTreeFeature::_getLeafType - addr 0x005eee38.
         *
         * @return int
         */
        protected function getLeafType(){
                return $this->leafType;
        }

        /**
         * BlockSource::getBlockData with the 0.14.3 out-of-range
         * behaviour (0 = air metadata outside the world).
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         *
         * @return int
         */
        protected static function getBlockData(ChunkManager $level, $x, $y, $z){
                if($y < 0 or $y > 127){
                        return 0;
                }
                return $level->getBlockDataAt($x, $y, $z);
        }

        /**
         * MegaTreeFeature::_checkIsFree - addr 0x00607800: the free-space
         * box scan of the 2x2 trunk.  Layer offsets 0..h+1; a 3x3 box
         * (x/z offsets -1..1) at the base layer, a 5x5 box (-2..2)
         * everywhere else; every block must pass TreeFeature::_isFree
         * (air/leaves material, or grass/dirt).  The magic height -2
         * skips the scan (the mega-jungle fallen-trunk variant).
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param int          $h
         *
         * @return bool
         */
        protected function checkIsFree(ChunkManager $level, $x, $y, $z, $h){
                if($y < 1 or 127 < $y + $h){
                        return false;
                }
                if($h === -2){
                        /* skip-the-scan height */
                        return true;
                }

                $flag = true;
                for($yoff = 0; $yoff <= $h + 1; ++$yoff){
                        if(!$flag){
                                /* vanilla keeps looping with the scan
                                 * skipped once a blocked cell was found
                                 * (no draws here, so this is equivalent
                                 * to an early return of false) */
                                continue;
                        }
                        $min = ($yoff === 0) ? -1 : -2;
                        $max = ($yoff === 0) ? 1 : 2;
                        for($xoff = $min; $xoff <= $max; ++$xoff){
                                for($zoff = $min; $zoff <= $max; ++$zoff){
                                        if(!$this->isFreeBlock($level, $x + $xoff, $y + $yoff, $z + $zoff)){
                                                $flag = false;
                                                break;
                                        }
                                }
                                if(!$flag){
                                        break;
                                }
                        }
                }
                return $flag;
        }

        /**
         * MegaTreeFeature::_prepareTree - addr 0x006078dc: the space
         * check plus the 2x2 dirt floor under the trunk.  The ground
         * block (x, y-1, z) must be grass, dirt or podzol (dirt id 3
         * data 2) and y > 1.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param int          $h
         *
         * @return bool
         */
        protected function prepareTree(ChunkManager $level, $x, $y, $z, $h){
                if(!$this->checkIsFree($level, $x, $y, $z, $h)){
                        return false;
                }
                return $this->makeDirtFloor($level, $x, $y, $z);
        }

        /**
         * MegaTreeFeature::_makeDirtFloor - addr 0x005eed1c: the grass/
         * dirt/podzol ground check at (x, y-1, z) plus the 2x2 dirt
         * floor (identical body to the _prepareTree tail).
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         *
         * @return bool
         */
        protected function makeDirtFloor(ChunkManager $level, $x, $y, $z){
                $below = self::getBlock($level, $x, $y - 1, $z);
                $belowData = self::getBlockData($level, $x, $y - 1, $z);
                $isPodzol = ($below === Block::DIRT and $belowData === 2);
                if(($below === Block::GRASS or $below === Block::DIRT or $isPodzol) and 1 < $y){
                        $this->placeBlock($level, $x, $y - 1, $z, Block::DIRT, 0);
                        $this->placeBlock($level, $x + 1, $y - 1, $z, Block::DIRT, 0);
                        $this->placeBlock($level, $x, $y - 1, $z + 1, Block::DIRT, 0);
                        $this->placeBlock($level, $x + 1, $y - 1, $z + 1, Block::DIRT, 0);
                        return true;
                }
                return false;
        }

        /**
         * MegaTreeFeature::_calcTreeHeigth - addr 0x005eebb4 (the symbol
         * carries the vanilla "Heigth" typo):
         *
         *     h = baseHeight + genrand_int32() % 3
         *     if heightInterval > 1: h += genrand_int32() % heightInterval
         *
         * The tempering and both modulos survived intact - one draw,
         * plus a second when the interval is > 1 (the mega pine: 2).
         *
         * @param MTRandomCompat $random
         *
         * @return int
         */
        protected function calcTreeHeight(MTRandomCompat $random){
                $h = $this->baseHeight + $random->genrandInt32() % 3;
                if(1 < $this->heightInterval){
                        $h += $random->genrandInt32() % $this->heightInterval;
                }
                return $h;
        }

        /**
         * MegaTreeFeature::_placeDoubleTrunkLeaves - addr 0x00608928:
         * a rounded square of leaves around the 2x2 trunk - x/z offsets
         * -r..r+1, a cell is filled when it is within r of ANY of the
         * four trunk-cell corners.  The block is overwritten with
         * (LEAVES, leafType) when it already is (LEAVES, leafType) or
         * when its material passes TreeFeature::_isFree.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param int          $r
         */
        protected function placeDoubleTrunkLeaves(ChunkManager $level, $x, $y, $z, $r){
                $r2 = $r * $r;
                for($xoff = -$r; $xoff <= $r + 1; ++$xoff){
                        for($zoff = -$r; $zoff <= $r + 1; ++$zoff){
                                $z2 = $zoff * $zoff;
                                $x2 = $xoff * $xoff;
                                $zm1 = ($zoff - 1) * ($zoff - 1);
                                $xp1 = ($xoff + 1) * ($xoff + 1);
                                if($z2 + $x2 <= $r2 or $xp1 + $zm1 <= $r2
                                                or $zm1 + $x2 <= $r2 or $z2 + $xp1 <= $r2){
                                        $bx = $x + $xoff;
                                        $bz = $z + $zoff;
                                        $id = self::getBlock($level, $bx, $y, $bz);
                                        $data = self::getBlockData($level, $bx, $y, $bz);
                                        if(!($id === Block::LEAVES and $data === $this->leafType)
                                                        and !$this->isFreeBlock($level, $bx, $y, $bz)){
                                                /* neither our own leaves
                                                 * nor a free material */
                                                continue;
                                        }
                                        $this->placeBlock($level, $bx, $y, $bz, Block::LEAVES, $this->leafType);
                                }
                        }
                }
        }

        /**
         * MegaTreeFeature::_placeSingleTrunkLeaves - addr 0x00608d6c: a
         * leaf disc (x/z offsets -r..r, x^2 + z^2 <= r^2) into free
         * materials only.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param int          $r
         */
        protected function placeSingleTrunkLeaves(ChunkManager $level, $x, $y, $z, $r){
                $r2 = $r * $r;
                for($xoff = -$r; $xoff <= $r; ++$xoff){
                        for($zoff = -$r; $zoff <= $r; ++$zoff){
                                if($xoff * $xoff + $zoff * $zoff <= $r2
                                                and $this->isFreeBlock($level, $x + $xoff, $y, $z + $zoff)){
                                        $this->placeBlock($level, $x + $xoff, $y, $z + $zoff, Block::LEAVES, $this->leafType);
                                }
                        }
                }
        }
}
