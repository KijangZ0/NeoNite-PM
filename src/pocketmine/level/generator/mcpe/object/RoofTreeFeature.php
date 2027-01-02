<?php

/*
 * RoofTreeFeature - faithful port of MCPE 0.14.3's RoofTreeFeature
 * (libminecraftpe.so) - the 2x2 dark-oak "roof" tree of the roofed
 * forest (Java's WorldGenCanopyTree):
 *
 *   RoofTreeFeature::RoofTreeFeature(bool)     addr 0x005ef79c
 *     -> TreeFeature(bool, int, int, bool).  Ghidra dropped the args;
 *        reconstructed from what the feature writes: the trunk logs
 *        are LOG2 (162) with the inherited trunk data (_getTrunkType),
 *        the branch logs LOG2 data 1 and the leaves LEAVES2 (161)
 *        data 1 - dark oak all through, so (bool, 1, 1, false).
 *   RoofTreeFeature::_placeVine(...)           addr 0x005ef020
 *   RoofTreeFeature::_placeLeafs(...)          addr 0x00609a84
 *   RoofTreeFeature::_placeVines(...)          addr 0x006074d8
 *   RoofTreeFeature::_placeLeafAt(...)         addr 0x00609a30
 *   RoofTreeFeature::place(...)                 addr 0x00609f0c
 *
 * Draw sequence (one genrand_int32 each, vanilla order):
 *   1. rand%3  ┐ height = rand%3 + rand&1 + 6     (6..10)
 *   2. rand&1  ┘
 *   3. rand&3    canopy drift direction
 *   4. rand&3    drift starts at trunk level h-1-(rand&3)
 *   5. rand%3    drift length = 2-rand%3          (0..2)
 *   6. rand%6==0 the whole-tree vine flag (1-in-6)
 *   then 8 draws per placed trunk level when the vine flag is set
 *   (2 per 2x2 column, each a 6-in-7 roll),
 *   then in _placeLeafs: 1 draw (bit 27) for the 2x2 cap at top+2,
 *   then per gated ring cell: 1 draw (1-in-3 branch), and 1 draw
 *   (branch length rand%3+2) per branch that fires.
 *
 * The 2x2 trunk is straight up from the ORIGINAL x..x+1 / z..z+1 (only
 * the free-space gate reads the drifted cursor); the canopy follows the
 * drift: the 6x6 layers at top-1 / top+1 (the top+1 one cut at the
 * north-west corner groups), the 8x8-minus-far-corners disc at top, a
 * 2x2 cap at top+2, and the branch logs hanging down from orig+ring
 * with 3x3 leaf pads at cursor+ring (vanilla's exact asymmetry).
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class RoofTreeFeature extends TreeFeature{

        /*
         * VineBlock::VINE_EAST/WEST/SOUTH/NORTH - the established vine
         * data mapping (support east -> 1, west -> 3, south -> 2,
         * north -> 4).
         */
        const VINE_EAST = 1;
        const VINE_WEST = 3;
        const VINE_SOUTH = 2;
        const VINE_NORTH = 4;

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
                parent::__construct($manuallyPlaced, 1, 1, false);
        }

        /**
         * RoofTreeFeature::place - addr 0x00609f0c.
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
                $base = $random->genrandInt32() % 3 + ($random->genrandInt32() & 1);
                $h = $base + 6;

                if(!$this->prepareSpawn($level, $x, $y, $z, $h)){
                        return false;
                }
                if($y >= 121 - $base){
                        /* vanilla: pos.y < 0x79 - base */
                        return false;
                }

                /* the 2x2 dirt under the 2x2 trunk */
                $this->placeBlock($level, $x, $y - 1, $z, Block::DIRT, 0);
                $this->placeBlock($level, $x + 1, $y - 1, $z, Block::DIRT, 0);
                $this->placeBlock($level, $x + 1, $y - 1, $z + 1, Block::DIRT, 0);
                $this->placeBlock($level, $x, $y - 1, $z + 1, Block::DIRT, 0);

                /* draws 3-6: the canopy drift + the vine flag */
                $dir = $random->genrandInt32() & 3;
                $start = $h - 1 - ($random->genrandInt32() & 3);
                $len = 2 - $random->genrandInt32() % 3;
                $vines = $random->genrandInt32() % 6 === 0;

                $cx = $x;
                $cz = $z;
                $top = 0;
                for($i = 0; $i < $h; ++$i){
                        $by = $y + $i;
                        if($len > 0 and $i >= $start){
                                --$len;
                                $cx += self::$stepX[$dir];
                                $cz += self::$stepZ[$dir];
                        }
                        if(!$this->isFreeMaterial($level, $cx, $by, $cz)){
                                /* the level is skipped - no logs, no vine draws */
                                continue;
                        }
                        $this->placeVines($level, $random, $x, $by, $z, $vines, self::VINE_EAST, self::VINE_SOUTH);
                        $this->placeVines($level, $random, $x + 1, $by, $z, $vines, self::VINE_WEST, self::VINE_SOUTH);
                        $this->placeVines($level, $random, $x + 1, $by, $z + 1, $vines, self::VINE_WEST, self::VINE_NORTH);
                        $this->placeVines($level, $random, $x, $by, $z + 1, $vines, self::VINE_EAST, self::VINE_NORTH);
                        $top = $by;
                }

                $this->placeLeafs($level, $random, $cx, $top, $cz, $x, $z);
                return true;
        }

        /**
         * RoofTreeFeature::_placeVines - addr 0x006074d8: one 2x2 trunk
         * column + its two vine rolls (when the flag is set).
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         * @param bool           $vines the whole-tree vine flag
         * @param int            $d1    the x-side vine data (EAST/WEST)
         * @param int            $d2    the z-side vine data (SOUTH/NORTH)
         */
        protected function placeVines(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $vines, $d1, $d2){
                if(!$this->isFreeMaterial($level, $x, $y, $z)){
                        return;
                }
                $this->placeBlock($level, $x, $y, $z, Block::LOG2, $this->trunkData);
                if($vines){
                        $vx = ($d1 === self::VINE_EAST) ? $x - 1 : $x + 1;
                        $this->placeVine($level, $random, $vx, $y, $z, $d1);
                        $vz = ($d2 === self::VINE_NORTH) ? $z + 1 : $z - 1;
                        $this->placeVine($level, $random, $x, $y, $vz, $d2);
                }
        }

        /**
         * RoofTreeFeature::_placeVine - addr 0x005ef020: one genrand draw,
         * the vine lands when the roll misses 7 and the cell is empty.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         * @param int            $data the vine facing data
         */
        protected function placeVine(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $data){
                if($random->genrandInt32() % 7 !== 0 and self::isEmpty($level, $x, $y, $z)){
                        $this->placeBlock($level, $x, $y, $z, Block::VINES, $data);
                }
        }

        /**
         * RoofTreeFeature::_placeLeafs - addr 0x00609a84: the canopy disc
         * around the drifted top plus the hanging branch segments.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $cx the drifted canopy x
         * @param int            $top the y of the last trunk level
         * @param int            $cz the drifted canopy z
         * @param int            $ox the original trunk x
         * @param int            $oz the original trunk z
         */
        protected function placeLeafs(ChunkManager $level, MTRandomCompat $random, $cx, $top, $cz, $ox, $oz){
                /* the 6x6 at top-1, interleaved with the partial 6x6 at
                 * top+1 (skipped for the (-2,-2), (-2,-1) and (-1,-2)
                 * corner groups) */
                for($dx = -2; $dx <= 0; ++$dx){
                        $mx = 1 - $dx;
                        for($dz = -2; $dz <= 0; ++$dz){
                                $mz = 1 - $dz;
                                $this->placeLeafAt($level, $cx + $dx, $top - 1, $cz + $dz);
                                $this->placeLeafAt($level, $cx + $mx, $top - 1, $cz + $dz);
                                $this->placeLeafAt($level, $cx + $dx, $top - 1, $cz + $mz);
                                $this->placeLeafAt($level, $cx + $mx, $top - 1, $cz + $mz);
                                if(!($dx === -2 and $dz < 0) and !($dx === -1 and $dz === -2)){
                                        $this->placeLeafAt($level, $cx + $dx, $top + 1, $cz + $dz);
                                        $this->placeLeafAt($level, $cx + $mx, $top + 1, $cz + $dz);
                                        $this->placeLeafAt($level, $cx + $dx, $top + 1, $cz + $mz);
                                        $this->placeLeafAt($level, $cx + $mx, $top + 1, $cz + $mz);
                                }
                        }
                }

                /* the 2x2 cap at top+2 - 50%, bit 27 of the draw */
                if(($random->genrandInt32() << 4) & 0x80000000){
                        $this->placeLeafAt($level, $cx, $top + 2, $cz);
                        $this->placeLeafAt($level, $cx + 1, $top + 2, $cz);
                        $this->placeLeafAt($level, $cx + 1, $top + 2, $cz + 1);
                        $this->placeLeafAt($level, $cx, $top + 2, $cz + 1);
                }

                /* the 8x8 disc at top (x-3..x+4 minus the far corners) */
                for($dx = -3; $dx <= 4; ++$dx){
                        for($dz = -3; $dz <= 4; ++$dz){
                                if(abs($dx) < 3 or abs($dz) < 3){
                                        $this->placeLeafAt($level, $cx + $dx, $top, $cz + $dz);
                                }
                        }
                }

                /* the hanging branch trunks around the 2x2 + their 3x3
                 * leaf pads.  Vanilla's ring gate (a mangled port of the
                 * full 4x4 ring): the west-middle cells never roll */
                for($bx = -1; $bx <= 2; ++$bx){
                        for($bz = -1; $bz <= 2; ++$bz){
                                if($bz < 0 or $bx > 1 or $bz === 2){
                                        if($random->genrandInt32() % 3 === 0){
                                                $count = $random->genrandInt32() % 3 + 2;
                                                for($k = 0; $k < $count; ++$k){
                                                        $this->placeBlock($level, $ox + $bx, $top - 1 - $k, $oz + $bz, Block::LOG2, 1);
                                                }
                                                for($lx = -1; $lx <= 1; ++$lx){
                                                        for($lz = -1; $lz <= 1; ++$lz){
                                                                $this->placeLeafAt($level, $cx + $bx + $lx, $top, $cz + $bz + $lz);
                                                        }
                                                }
                                        }
                                }
                        }
                }
        }

        /**
         * RoofTreeFeature::_placeLeafAt - addr 0x00609a30: the dark-oak
         * leaf (LEAVES2 data 1) into air- or gourd-material cells (the
         * pumpkin / jack-o-lantern / melon material, type 0x18).
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         */
        protected function placeLeafAt(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                if($id === Block::AIR or $id === Block::PUMPKIN
                                or $id === Block::JACK_O_LANTERN or $id === Block::MELON_BLOCK){
                        $this->placeBlock($level, $x, $y, $z, Block::LEAVES2, 1);
                }
        }

        /**
         * TreeFeature::_isFree(Material) - the material variant (air or
         * the leaves material: LEAVES 18 / LEAVES2 161).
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
}
