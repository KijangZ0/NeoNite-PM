<?php

/*
 * SpringFeature - faithful port of MCPE 0.14.3's SpringFeature
 * (libminecraftpe.so) - addr 0x005dd994:
 *
 *   SpringFeature::place(BlockSource&, BlockPos const&, Random&) const
 *
 * A spring only forms when the position is FULLY enclosed in stone
 * with exactly ONE open side - the water/lava then pours out of the
 * cliff face:
 *
 *   - the block ABOVE is stone
 *   - the block BELOW is stone
 *   - the center itself is air or stone
 *   - exactly 3 of the 4 horizontal neighbours are stone AND exactly
 *     one of them is empty
 *
 * The feature draws NOTHING from the Random.
 *
 * This replaces the old loose "air with non-air above" condition
 * that littered the world with floating water/lava blobs.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class SpringFeature extends Feature{

        /** @var int the liquid BlockID (FLOWING_WATER / FLOWING_LAVA) */
        private $liquid;

        /**
         * @param int $liquid
         */
        public function __construct($liquid){
                $this->liquid = $liquid;
        }

        /**
         * @return bool
         */
        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                /* above must be stone */
                if(self::getBlock($level, $x, $y + 1, $z) !== Block::STONE){
                        return false;
                }
                /* below must be stone */
                if(self::getBlock($level, $x, $y - 1, $z) !== Block::STONE){
                        return false;
                }
                /* the center is air or stone */
                $center = self::getBlock($level, $x, $y, $z);
                if($center !== Block::AIR and $center !== Block::STONE){
                        return false;
                }

                /* exactly 3 stone + 1 empty among the 4 horizontal neighbours */
                $stone = 0;
                $empty = 0;
                $neighbours = [[-1, 0], [1, 0], [0, -1], [0, 1]];
                foreach($neighbours as $n){
                        $nx = $x + $n[0];
                        $nz = $z + $n[1];
                        if(self::getBlock($level, $nx, $y, $nz) === Block::STONE){
                                ++$stone;
                        }
                        if(self::isEmpty($level, $nx, $y, $nz)){
                                ++$empty;
                        }
                }

                if($empty !== 1 or $stone !== 3){
                        return false;
                }

                $this->placeBlock($level, $x, $y, $z, $this->liquid, 0);
                return true;
        }
}
