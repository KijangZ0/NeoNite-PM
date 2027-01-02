<?php

/*
 * HugeMushroomFeature - faithful port of MCPE 0.14.3's
 * HugeMushroomFeature (libminecraftpe.so):
 *
 *   HugeMushroomFeature::HugeMushroomFeature()    addr 0x005edf0c
 *     +0xc = -1 (the mushroom type is rolled at place time)
 *   HugeMushroomFeature::_canSurvive              addr 0x005edf50
 *   HugeMushroomFeature::place                    addr 0x0060ac94
 *
 * The vanilla stream (2 draws, 3 when the type is random):
 *
 *   1. type = rand & 1                 (only for the -1 ctor)
 *   2. height = 4 + rand % 3
 *   3. 1-in-12: height *= 2             (the giant mushrooms)
 *
 * The shape:
 *  - the space check: layers base..base+height+1, radius 0 for the
 *    first 4 layers and 3 above; every cell must be air/leaves.
 *  - the ground must be dirt/grass/mycelium - with a SWAMP
 *    special case: growing out of up to 2 blocks of still water
 *    (the base sinks, the height grows by the same amount).
 *  - BROWN (type 0): one 7x7 cap layer on top, radius 3.
 *  - RED (type 1): four cap layers, radius 2/2/2/1, the center
 *    column skipped on the lower three (the stem passes through).
 *  - the cap data per cell: corners 1/3/7/9 (WN/EN/WS/ES), edges
 *    4/6 (W/E) and 2/8 (N/S), center 5; block id 99 for brown,
 *    100 for red (the vanilla id = mBrownMushroomBlock + type).
 *  - the stem (id 99+type, data 10) placed last, overwriting the
 *    cap's center column: height blocks up when not solid-blocking.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class HugeMushroomFeature extends Feature{

        /** @var int the forced type (0 brown, 1 red) or -1 = roll it */
        private $type = -1;

        public function __construct($type = -1){
                $this->type = $type;
        }

        /**
         * _canSurvive - dirt/grass/mycelium.
         *
         * @param int $id
         *
         * @return bool
         */
        private function canSurvive($id){
                return $id === Block::DIRT or $id === Block::GRASS or $id === Block::MYCELIUM;
        }

        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                $type = $this->type;
                if($type < 0){
                        $type = $random->genrandInt32() & 1;
                }
                $height = $random->genrandInt32() % 3 + 4;
                if($random->genrandInt32() % 12 === 0){
                        $height *= 2;
                }

                if($y < 1 or $y + $height > 126){
                        return false;
                }

                /* the space check: first 4 layers radius 0, above radius 3 */
                for($ly = $y; $ly <= $y + $height + 1; ++$ly){
                        $rad = ($ly <= $y + 3) ? 0 : 3;
                        for($lx = $x - $rad; $lx <= $x + $rad; ++$lx){
                                for($lz = $z - $rad; $lz <= $z + $rad; ++$lz){
                                        $id = self::getBlock($level, $lx, $ly, $lz);
                                        if($id !== Block::AIR and $id !== Block::LEAVES){
                                                return false;
                                        }
                                }
                        }
                }

                /* the ground: dirt/grass/mycelium, or shallow swamp water */
                $groundId = self::getBlock($level, $x, $y - 1, $z);
                if(!$this->canSurvive($groundId)){
                        /* the swamp special (Biome::getBiomeType == 15):
                         * grow out of up to 2 blocks of water */
                        $sink = 0;
                        $b1 = self::getBlock($level, $x, $y - 2, $z);
                        $b2 = self::getBlock($level, $x, $y - 3, $z);
                        if(!self::isWater($groundId)){
                                return false;
                        }
                        if(!$this->canSurvive($b1)){
                                if(!self::isWater($b1)){
                                        return false;
                                }
                                if(!$this->canSurvive($b2)){
                                        return false;
                                }
                        }
                        $sink = self::isWater($b1) ? 2 : 1;
                        $height += $sink;
                        $y -= $sink;
                }

                $top = $y + $height;

                /* the cap */
                $capBlock = 99 + $type;   /* mBrownMushroomBlock + type */
                if($type === 0){
                        /* brown: one 7x7 layer */
                        $rad = 3;
                        for($lx = $x - $rad; $lx <= $x + $rad; ++$lx){
                                for($lz = $z - $rad; $lz <= $z + $rad; ++$lz){
                                        $data = $this->capData($lx - $x, $lz - $z, $rad);
                                        if(!self::isSolid($level, $lx, $top, $lz)){
                                                $this->placeBlock($level, $lx, $top, $lz, $capBlock, $data);
                                        }
                                }
                        }
                }else{
                        /* red: four layers, radius 2/2/2/1, center
                         * skipped below the top (the stem passes) */
                        for($off = -3; $off <= 0; ++$off){
                                $ly = $top + $off;
                                $rad = ($off === 0) ? 1 : 2;
                                for($lx = $x - $rad; $lx <= $x + $rad; ++$lx){
                                        for($lz = $z - $rad; $lz <= $z + $rad; ++$lz){
                                                if($off !== 0 and $lx === $x and $lz === $z){
                                                        continue;   /* the center column */
                                                }
                                                $data = $this->capData($lx - $x, $lz - $z, $rad);
                                                if(!self::isSolid($level, $lx, $ly, $lz)){
                                                        $this->placeBlock($level, $lx, $ly, $lz, $capBlock, $data);
                                                }
                                        }
                                }
                        }
                }

                /* the stem: data 10, overwriting the cap's center */
                for($i = 0; $i < $height; ++$i){
                        if(!self::isSolid($level, $x, $y + $i, $z)){
                                $this->placeBlock($level, $x, $y + $i, $z, $capBlock, 10);
                        }
                }

                return true;
        }

        /**
         * The cap face data of a cell: corners 1 (WN), 3 (EN),
         * 7 (WS), 9 (ES); edges 4 (W), 6 (E), 2 (N), 8 (S);
         * center 5.
         *
         * @param int $dx
         * @param int $dz
         * @param int $rad
         *
         * @return int
         */
        private function capData($dx, $dz, $rad){
                $ex = ($dx === $rad);
                $wx = ($dx === -$rad);
                $nz = ($dz === -$rad);
                $sz = ($dz === $rad);

                if($wx and $nz) return 1;
                if($ex and $nz) return 3;
                if($wx and $sz) return 7;
                if($ex and $sz) return 9;
                if($wx) return 4;
                if($ex) return 6;
                if($nz) return 2;
                if($sz) return 8;
                return 5;
        }
}
