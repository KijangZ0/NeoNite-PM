<?php

/*
 * SavannaTreeFeature - faithful port of MCPE 0.14.3's SavannaTreeFeature
 * (libminecraftpe.so) - the acacia tree of the savanna:
 *
 *   SavannaTreeFeature::SavannaTreeFeature(bool)   addr 0x005ef7c4
 *     -> TreeFeature(bool, int, int, bool).  Ghidra dropped the base
 *        ctor args; they are inert here anyway - the acacia writes its
 *        own LOG2 (162) data 0 trunk and LEAVES2 (161) data 0 canopy
 *        (Block.cpp: "leaves2" = 0xa1, "log2" = 0xa2), so 0/0 is passed.
 *   SavannaTreeFeature::_placeLeafAt(...)          addr 0x006075ac
 *   SavannaTreeFeature::place(...)                 addr 0x00609160
 *
 * Draw sequence of place() (one genrand_int32 each, vanilla order):
 *   1. rand%3  ┐ height = 5 + rand%3 + rand%3      (5..9)
 *   2. rand%3  ┘
 *   3. rand&3    drift direction (Direction SOUTH/WEST/NORTH/EAST)
 *   4. rand&3    drift starts at trunk level h-1-(rand&3)
 *   5. rand%3    drift length = 3-rand%3           (1..3)
 *   6. rand&3    second-branch direction (always consumed); only if it
 *   7. rand&1    differs from draw 3: second start = start-(rand&1)-1
 *   8. rand%3    and second length = rand%3+1      (1..3)
 *
 * The trunk loop places h acacia logs from pos upward, drifting in the
 * draw-3 direction from the draw-4 level for draw-5 steps (each log
 * only lands when its cell is _isFree - air/leaves material); the first
 * canopy is a 3x3 + four distance-2 arms at lastLogY+1 over a
 * 7x7-minus-corners disc at lastLogY.  The second branch is a short
 * diagonal log segment (drawn only when the two directions differ)
 * carrying its own 3x3 at segTop+1 and 5x5-minus-corners at segTop.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class SavannaTreeFeature extends TreeFeature{

        /*
         * Direction::STEP_X / STEP::STEP_Z - the MCPE 0.14 four-way
         * compass tables (SOUTH=0, WEST=1, NORTH=2, EAST=3).
         */
        private static $stepX = [0, -1, 0, 1];
        private static $stepZ = [1, 0, -1, 0];

        /**
         * @param bool $manuallyPlaced
         */
        public function __construct($manuallyPlaced = false){
                parent::__construct($manuallyPlaced, 0, 0, false);
        }

        /**
         * SavannaTreeFeature::place - addr 0x00609160.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat  $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         *
         * @return bool
         */
        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                /* draws 1-2 */
                $base = $random->genrandInt32() % 3 + $random->genrandInt32() % 3;
                $h = $base + 5;

                if(!$this->prepareSpawn($level, $x, $y, $z, $h)){
                        return false;
                }
                if($y >= 122 - $base){
                        /* vanilla: pos.y < 0x7a - base */
                        return false;
                }

                /* the dirt under the trunk */
                $this->placeBlock($level, $x, $y - 1, $z, Block::DIRT, 0);

                /* draws 3-5: the drifting trunk branch */
                $dir = $random->genrandInt32() & 3;
                $start = $h - 1 - ($random->genrandInt32() & 3);
                $len = 3 - $random->genrandInt32() % 3;

                $cx = $x;
                $cz = $z;
                $top = 0;
                for($i = 0; $i < $h; ++$i){
                        if($len > 0 and $i >= $start){
                                --$len;
                                $cx += self::$stepX[$dir];
                                $cz += self::$stepZ[$dir];
                        }
                        $by = $y + $i;
                        if($this->isFreeMaterial($level, $cx, $by, $cz)){
                                $this->placeBlock($level, $cx, $by, $cz, Block::LOG2, 0);
                                $top = $by;
                        }
                }

                /* the 3x3 at top+1 */
                for($dx = -1; $dx <= 1; ++$dx){
                        for($dz = -1; $dz <= 1; ++$dz){
                                $this->placeLeafAt($level, $cx + $dx, $top + 1, $cz + $dz);
                        }
                }

                /* the four arms at top+1 */
                $this->placeLeafAt($level, $cx + 2, $top + 1, $cz);
                $this->placeLeafAt($level, $cx - 2, $top + 1, $cz);
                $this->placeLeafAt($level, $cx, $top + 1, $cz + 2);
                $this->placeLeafAt($level, $cx, $top + 1, $cz - 2);

                /* the 7x7-minus-corners disc at top */
                for($dx = -3; $dx <= 3; ++$dx){
                        for($dz = -3; $dz <= 3; ++$dz){
                                if(abs($dx) !== 3 or abs($dz) !== 3){
                                        $this->placeLeafAt($level, $cx + $dx, $top, $cz + $dz);
                                }
                        }
                }

                /* draw 6: the second-branch direction (always consumed) */
                $cx = $x;
                $cz = $z;
                $dir2 = $random->genrandInt32() & 3;
                if($dir2 !== $dir){
                        /* draws 7-8 */
                        $start = $start - ($random->genrandInt32() & 1) - 1;
                        $len = $random->genrandInt32() % 3 + 1;
                        if($start < $h){
                                $top2 = 0;
                                $s = $start;
                                do{
                                        --$len;
                                        if($s > 0){
                                                $cx += self::$stepX[$dir2];
                                                $cz += self::$stepZ[$dir2];
                                                $by = $y + $s;
                                                if($this->isFreeMaterial($level, $cx, $by, $cz)){
                                                        $this->placeBlock($level, $cx, $by, $cz, Block::LOG2, 0);
                                                        $top2 = $by;
                                                }
                                        }
                                        ++$s;
                                        if($s === $h){
                                                break;
                                        }
                                        if($len === 0){
                                                break;
                                        }
                                }while(true);

                                if($top2 > 0){
                                        for($dx = -1; $dx <= 1; ++$dx){
                                                for($dz = -1; $dz <= 1; ++$dz){
                                                        $this->placeLeafAt($level, $cx + $dx, $top2 + 1, $cz + $dz);
                                                }
                                        }
                                        for($dx = -2; $dx <= 2; ++$dx){
                                                for($dz = -2; $dz <= 2; ++$dz){
                                                        if(abs($dx) !== 2 or abs($dz) !== 2){
                                                                $this->placeLeafAt($level, $cx + $dx, $top2, $cz + $dz);
                                                        }
                                                }
                                        }
                                }
                        }
                }

                return true;
        }

        /**
         * TreeFeature::_isFree(Material) - the material variant of the
         * free test: air, or the leaves material (both the old LEAVES 18
         * and the 0.14 LEAVES2 161 carry it).
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         *
         * @return bool
         */
        protected function isFreeMaterial(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                return $id === Block::AIR or $id === Block::LEAVES or $id === Block::LEAVES2;
        }

        /**
         * SavannaTreeFeature::_placeLeafAt - addr 0x006075ac: the acacia
         * leaf (LEAVES2 data 0) into air/leaves-material cells.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         */
        protected function placeLeafAt(ChunkManager $level, $x, $y, $z){
                if($this->isFreeMaterial($level, $x, $y, $z)){
                        $this->placeBlock($level, $x, $y, $z, Block::LEAVES2, 0);
                }
        }
}
