<?php

/*
 * TreeFeature - faithful port of MCPE 0.14.3's TreeFeature
 * (libminecraftpe.so) - the oak-lineage tree every other tree feature
 * derives from:
 *
 *   TreeFeature::TreeFeature(bool, int, int, bool)   addr 0x005ef5ec
 *     +0xc  trunk log data (0 oak, 2 birch, 3 jungle ...)
 *     +0x10 leaf data
 *     +0x14 the jungle flag (1/3 vine chance vs the 1-in-12 roll)
 *   TreeFeature::place(source, pos, random)          addr 0x00608444
 *   TreeFeature::place(source, pos, random, int h)   addr 0x00607c68
 *   TreeFeature::_prepareSpawn                       addr 0x006078fc
 *   TreeFeature::_placeTrunk                          addr 0x005efac0
 *   TreeFeature::_placeFallenTrunk                   addr 0x005ef888
 *   TreeFeature::_placeLeaf                           addr 0x005ef838
 *   TreeFeature::_addVine                             addr 0x005efe18
 *   TreeFeature::_addJungleFeatures                   addr 0x005efeac
 *   TreeFeature::_addCocoaPlants                      addr 0x005f010c
 *
 * The subclass place() overrides (OakFeature/BirchFeature/SpruceFeature/...)
 * draw their own height and call the 4-arg place - BirchFeature::place
 * (addr 0x00607fe0) shows the pattern: height = rand%3 + 5, plus
 * rand%7 for the tall birch.  The base TreeFeature is the plain oak:
 * height = rand%3 + 4.
 *
 * Canopy (the 4-arg place tail): four layers around pos.y+h-3 .. h,
 * radii 2/2/1/1; corner cells draw a rand EVERY layer (the draw
 * happens before the top-layer check - vanilla consumes it even when
 * the corner is never placed there) and are placed 50% on the lower
 * three layers, never on the top one.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class TreeFeature extends Feature{

        /*
         * Facing::DIRECTION - the MCPE facing table
         * (0 DOWN, 1 UP, 2 NORTH(-z), 3 SOUTH(+z), 4 WEST(-x), 5 EAST(+x))
         */
        private static $facing = [
                2 => [0, 0, -1],        // NORTH
                3 => [0, 0, 1],         // SOUTH
                4 => [-1, 0, 0],        // WEST
                5 => [1, 0, 0],         // EAST
        ];

        /** @var int the trunk log data (TreeFeature+0xc) */
        protected $trunkData = 0;
        /** @var int the leaf data (TreeFeature+0x10) */
        protected $leafData = 0;
        /** @var bool the jungle flag (TreeFeature+0x14) */
        protected $jungleFlag = false;

        /**
         * @param bool $manuallyPlaced
         * @param int  $trunkData
         * @param int  $leafData
         * @param bool $jungleFlag
         */
        public function __construct($manuallyPlaced = false, $trunkData = 0, $leafData = 0, $jungleFlag = false){
                $this->manuallyPlaced = $manuallyPlaced;
                $this->trunkData = $trunkData;
                $this->leafData = $leafData;
                $this->jungleFlag = $jungleFlag;
        }

        /**
         * The virtual 3-arg place - the plain oak height
         * (the BiomeDecorator's default tree slot).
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
                return $this->placeAt($level, $random, $x, $y, $z, 4 + $random->genrandInt32() % 3);
        }

        /**
         * TreeFeature::place(source, pos, random, h) - addr 0x00607c68.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         * @param int            $h the trunk height (drawn by the caller)
         *
         * @return bool
         */
        public function placeAt(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $h){
                if(!$this->prepareSpawn($level, $x, $y, $z, $h)){
                        return false;
                }
                $trunkOk = $this->placeTrunk($level, $random, $x, $y, $z, $h);
                if(!$trunkOk){
                        /* the fallen-trunk variant: _placeTrunk returned
                         * 0 and vanilla returns the _prepareSpawn result
                         * (= true) - the bush IS the tree */
                        return true;
                }

                /* the canopy: 4 layers, radii 2/2/1/1 */
                $top = $y + $h;
                for($ly = $top - 3; $ly <= $top; ++$ly){
                        $iv = $ly - $top;               /* -3..0 */
                        $rad = 1 - intdiv($iv, 2);      /* 2,2,1,1 */
                        if($rad < 0){
                                $rad = 0;
                        }
                        $isTopLayer = ($iv === 0);
                        for($lx = -$rad; $lx <= $rad; ++$lx){
                                for($lz = -$rad; $lz <= $rad; ++$lz){
                                        $corner = (abs($lx) === $rad and abs($lz) === $rad and $rad > 0);
                                        if($corner){
                                                /* the draw happens BEFORE the
                                                 * top-layer check in vanilla */
                                                $bit = ($random->genrandInt32() & 0x80000000) !== 0;
                                                if(!$isTopLayer and $bit){
                                                        $this->placeLeaf($level, $x + $lx, $ly, $z + $lz);
                                                }
                                        }else{
                                                $this->placeLeaf($level, $x + $lx, $ly, $z + $lz);
                                        }
                                }
                        }
                }

                /* the jungle extras: canopy vines + cocoa (jungleFlag) */
                if($this->jungleFlag){
                        for($ly = $top - 3; $ly <= $top; ++$ly){
                                $iv = $ly - $top;
                                $rad = 2 - intdiv($iv, 2);      /* 3,3,2,2 */
                                if($rad < 0){
                                        $rad = 0;
                                }
                                for($lx = -$rad; $lx <= $rad; ++$lx){
                                        for($lz = -$rad; $lz <= $rad; ++$lz){
                                                $this->addJungleFeatures($level, $random, $x + $lx, $ly, $z + $lz);
                                        }
                                }
                        }
                        if(5 < $h and $random->genrandInt32() % 5 === 0){
                                $this->addCocoaPlants($level, $random, $x, $y, $z, $h);
                        }
                }

                /* dirt under the trunk */
                $this->placeBlock($level, $x, $y - 1, $z, Block::DIRT, 0);
                return true;
        }

        /**
         * TreeFeature::_prepareSpawn - addr 0x006078fc: the position
         * sanity + the free-space box scan.
         *
         * @return bool
         */
        protected function prepareSpawn(ChunkManager $level, $x, $y, $z, $h){
                if($y <= 0 or $y + $h >= 128){
                        return false;
                }

                /* "can a sapling survive on the block below" - the
                 * sapling-class vtable check; grass/dirt (and the
                 * sapling itself) pass */
                $below = self::getBlock($level, $x, $y - 1, $z);
                if(!$this->mayTreeGrow($below)){
                        return false;
                }

                /* the space box: radius 0 at the base layer, 1 in the
                 * middle, 2 for the top 3 layers; every block must be
                 * "free" (air/leaves material, or grass/dirt blocks) */
                $topLayer = $y + $h + 1;
                for($ly = $y; $ly <= $topLayer; ++$ly){
                        $rad = 2;
                        if($ly < $y + $h - 1){
                                $rad = ($ly === $y) ? 0 : 1;
                        }
                        for($lx = $x - $rad; $lx <= $x + $rad; ++$lx){
                                for($lz = $z - $rad; $lz <= $z + $rad; ++$lz){
                                        if(!$this->isFreeBlock($level, $lx, $ly, $lz)){
                                                return false;
                                        }
                                }
                        }
                }
                return true;
        }

        /**
         * TreeFeature::_isFree(BlockID) - air/leaves material, or a
         * grass/dirt block.
         *
         * @return bool
         */
        protected function isFreeBlock(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                if($id === Block::AIR){
                        return true;
                }
                /* the leaves material (type 7) */
                if($id === Block::LEAVES){
                        return true;
                }
                return $id === Block::GRASS or $id === Block::DIRT;
        }

        /**
         * The "sapling may grow on this block" check (grass, dirt,
         * farmland-ish and the sapling itself).
         *
         * @param int $id
         *
         * @return bool
         */
        protected function mayTreeGrow($id){
                return $id === Block::GRASS or $id === Block::DIRT
                                or $id === Block::SAPLING or $id === Block::FARMLAND;
        }

        /**
         * TreeFeature::_placeTrunk - addr 0x005efac0.
         *
         * @return bool false for the fallen-trunk variant
         */
        protected function placeTrunk(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $h){
                /* the 1-in-80 fallen "bush" tree (natural trees only) */
                if(!$this->manuallyPlaced and $random->genrandInt32() % 80 === 0){
                        $this->placeFallenTrunk($level, $random, $x, $y, $z, $h);
                        return false;
                }

                /* the vine chance:
                 *  - birch trunks (data 2): never
                 *  - the jungle flag: 1/3 per block
                 *  - otherwise a 1-in-12 roll for the full 1.0 chance */
                if($this->trunkData === 2){
                        $vineChance = 0.0;
                }elseif($this->jungleFlag){
                        $vineChance = 1.0 / 3.0;
                }else{
                        $vineChance = ($random->genrandInt32() % 12 === 0) ? 1.0 : 0.0;
                }

                if($h < 1){
                        return true;
                }

                for($i = 0; $i < $h; ++$i){
                        $by = $y + $i;
                        $id = self::getBlock($level, $x, $by, $z);
                        if($id !== Block::AIR and $id !== Block::LEAVES){
                                return true;
                        }
                        $this->placeBlock($level, $x, $by, $z, Block::LOG, $this->trunkData);

                        /* the 4 vine rolls (skipped entirely when the
                         * chance is 0 - vanilla jumps past the block).
                         * The vine metadata are attachment bits:
                         * east=8, west=2, north=4, south=1 */
                        if($vineChance !== 0.0){
                                $sides = [[-1, 0, 8], [1, 0, 2], [0, -1, 4], [0, 1, 1]];
                                foreach($sides as $s){
                                        $r01 = self::rand01($random);
                                        $sx = $x + $s[0];
                                        $sz = $z + $s[1];
                                        if($r01 < $vineChance and self::isEmpty($level, $sx, $by, $sz)){
                                                $this->placeBlock($level, $sx, $by, $sz, Block::VINES, $s[2]);
                                        }
                                }
                        }
                }
                return true;
        }

        /**
         * TreeFeature::_placeFallenTrunk - addr 0x005ef888: a log lying
         * on the ground pointing in a random horizontal direction,
         * axis metadata set, mushrooms on top 1-in-10.
         */
        protected function placeFallenTrunk(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $h){
                if($h <= 2){
                        return;
                }
                $facing = ($random->genrandInt32() & 3) + 2;       /* NORTH..EAST */
                $offset = ($random->genrandInt32() & 1) + 2;
                $step = self::$facing[$facing];
                $steps = $h - 2;

                $sx = $x + $step[0] * $offset;
                $sz = $z + $step[2] * $offset;
                $sy = self::heightmap($level, $sx, $sz);
                if($sy > $y + 1){
                        return;
                }

                /* the walk: every cell empty, no more than 2
                 * consecutive unsupported steps */
                $px = $sx;
                $py = $sy;
                $pz = $sz;
                $unsupported = 0;
                for($i = 0; $i < $steps; ++$i){
                        if(!self::isEmpty($level, $px, $py, $pz)){
                                return;
                        }
                        if(!self::isSolid($level, $px, $py - 1, $pz)){
                                if(2 < $unsupported){
                                        return;
                                }
                                ++$unsupported;
                        }else{
                                $unsupported = 0;
                        }
                        $px += $step[0];
                        $pz += $step[2];
                }

                /* the log axis bits: WEST/EAST -> 4, NORTH/SOUTH -> 8 */
                $axis = ($facing === 4 or $facing === 5) ? 4 : 8;

                $px = $sx;
                $py = $sy;
                $pz = $sz;
                for($i = 0; $i < $steps; ++$i){
                        $this->placeBlock($level, $px, $py, $pz, Block::LOG, $axis | $this->trunkData);

                        if($random->genrandInt32() % 10 === 0){
                                if(self::isEmpty($level, $px, $py + 1, $pz)){
                                        $brown = self::rand01($random) < 0.5;
                                        $mush = $brown ? Block::BROWN_MUSHROOM : Block::RED_MUSHROOM;
                                        $this->placeBlock($level, $px, $py + 1, $pz, $mush, 0);
                                }
                        }
                        $px += $step[0];
                        $pz += $step[2];
                }
        }

        /**
         * TreeFeature::_placeLeaf - into non-solid blocks only.
         */
        protected function placeLeaf(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                if($id === Block::AIR or $id === Block::TALL_GRASS
                                or $id === Block::SNOW_LAYER or $id === Block::DEAD_BUSH){
                        $this->placeBlock($level, $x, $y, $z, Block::LEAVES, $this->leafData);
                }
        }

        /**
         * TreeFeature::_addVine - the vine plus up to 4 hanging
         * extensions while air below.
         *
         * @param int $data the vine attachment bit (east=8, west=2, north=4, south=1)
         */
        protected function addVine(ChunkManager $level, $x, $y, $z, $data){
                $this->placeBlock($level, $x, $y, $z, Block::VINES, $data);
                $count = 5;
                --$y;
                while(self::getBlock($level, $x, $y, $z) === Block::AIR and --$count !== 0){
                        $this->placeBlock($level, $x, $y, $z, Block::VINES, $data);
                        --$y;
                }
        }
        /**
         * TreeFeature::_addJungleFeatures - addr 0x005efeac: on every
         * LEAVES cell of the jungle canopy, 4 draws with a 25% vine
         * chance per horizontal side (the side must be air).
         */
        protected function addJungleFeatures(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                if(self::getBlock($level, $x, $y, $z) !== Block::LEAVES){
                        return;
                }
                $sides = [[-1, 0, 8], [1, 0, 2], [0, -1, 4], [0, 1, 1]];
                foreach($sides as $s){
                        if(($random->genrandInt32() & 3) === 0
                                        and self::getBlock($level, $x + $s[0], $y, $z + $s[1]) === Block::AIR){
                                $this->addVine($level, $x + $s[0], $y, $z + $s[1], $s[2]);
                        }
                }
        }

        /**
         * TreeFeature::_addCocoaPlants - addr 0x005f010c: 3 trunk
         * levels x 4 sides, 1-in-6 cocoa with a random age (0..2).
         */
        protected function addCocoaPlants(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $h){
                for($lvl = 4; $lvl > 2; --$lvl){
                        for($side = 0; $side < 4; ++$side){
                                if($random->genrandInt32() % 6 === 0){
                                        $age = $random->genrandInt32() % 3;
                                        $opp = [0 => 1, 1 => 0, 2 => 3, 3 => 2][$side];
                                        $step = self::$facing[$opp + 2];
                                        $cx = $x + $step[0];
                                        $cz = $z + $step[2];
                                        $cy = $y + ($h - 1) - $lvl;
                                        $this->placeBlock($level, $cx, $cy, $cz, Block::COCOA_BLOCK, $side | ($age << 2));
                                }
                        }
                }
        }
}
