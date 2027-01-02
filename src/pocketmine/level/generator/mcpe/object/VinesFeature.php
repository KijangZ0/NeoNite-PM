<?php

/*
 * VinesFeature - faithful port of MCPE 0.14.3's VinesFeature
 * (libminecraftpe.so) - addr 0x005e7138:
 *
 *   VinesFeature::place(BlockSource&, BlockPos const&, Random&) const
 *
 * The jungle/swamp "hang vines from the canopy" feature of the
 * decorate passes.  Starting at the position it walks UP the column:
 *
 *  - while the block is NOT empty it stays "inside" the canopy and
 *    jitters the x/z position with FOUR draws per step
 *    (x += rand&3, x -= rand&3, z += rand&3, z -= rand&3) and moves up;
 *  - at an empty position it tries the four horizontal sides in the
 *    NORTH, SOUTH, WEST, EAST order - when a side can support a vine
 *    (a solid neighbour) the vine is placed with the matching
 *    attachment bit, and the walk continues upward.
 *
 * The vine metadata are bit flags (the vanilla expression is
 * 1 << FACING_DIRECTION[OPPOSITE_FACING[facing]]): supporter on the
 * north side -> bit 1 (south), south -> 4 (north), west -> 8 (east),
 * east -> 2 (west).
 *
 * The old inline port of this feature consumed draws but never placed
 * a vine at all.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class VinesFeature extends Feature{

        /** @var array facing id 2..5 -> [step x, step z, vine data bit] */
        private static $facings = [
                2 => [0, -1, 1],        // NORTH supporter -> south bit
                3 => [0, 1, 4],         // SOUTH supporter -> north bit
                4 => [-1, 0, 8],        // WEST supporter  -> east bit
                5 => [1, 0, 2],         // EAST supporter  -> west bit
        ];

        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                if($y >= 128){
                        return true;
                }
                while(true){
                        /* inside something solid: jitter and climb */
                        while(!self::isEmpty($level, $x, $y, $z)){
                                $x += $random->genrandInt32() & 3;
                                $x -= $random->genrandInt32() & 3;
                                $z += $random->genrandInt32() & 3;
                                $z -= $random->genrandInt32() & 3;
                                ++$y;
                                if($y > 127){
                                        return true;
                                }
                        }
                        /* empty position: try to hang a vine off a side */
                        foreach(self::$facings as $f => $s){
                                $nx = $x + $s[0];
                                $nz = $z + $s[1];
                                if(self::isSolid($level, $nx, $y, $nz)){
                                        $this->placeBlock($level, $x, $y, $z, Block::VINES, $s[2]);
                                        break;
                                }
                        }
                        ++$y;
                        if($y >= 128){
                                return true;
                        }
                }
        }
}
