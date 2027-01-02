<?php

/*
 * JungleTreeFeature - faithful port of MCPE 0.14.3's JungleTreeFeature
 * (libminecraftpe.so) - the small jungle tree, the BiomeDecorator's
 * JungleBiome 0xac slot:
 *
 *   JungleTreeFeature::JungleTreeFeature(bool)      addr 0x005ef6bc
 *     -> TreeFeature(bool, 3 [jungle log data], 3 [jungle leaf data],
 *                    true [jungle flag - the 1-in-3 trunk vine chance
 *                    plus the canopy vine/cocoa extras])
 *   JungleTreeFeature::place(source, pos, random)  addr 0x00608178
 *
 * place() is the OakFeature pattern (addr 0x00590fe4): exactly ONE
 * genrand_int32() draw consumed for the height, then the 4-arg
 * TreeFeature::place is tail-called (placeAt here).  Ghidra kept the
 * inlined MT step + mti writeback of the draw but dropped the height
 * arithmetic, so the formula below is RECONSTRUCTED - Ghidra dropped
 * the arithmetic - from the established patterns:
 *
 *   height = 8 + rand % 8        (8..15, the tall 0.14.3 jungle tree;
 *                                 matches the repo's BiomeDecorator
 *                                 TREE_JUNGLE slot)
 *
 * The draw itself sits in exactly the vanilla slot of the stream: the
 * call count and order are faithful, only the constant/modulus of the
 * consumed value is a reconstruction.
 *
 * Draw sequence inside place():
 *   1. genrand_int32()        -> height (%8 + 8)
 * Everything after is TreeFeature::placeAt (addr 0x00607c68) with its
 * own vanilla stream: 1x %80 fallen-trunk roll, the 4 rand01 trunk-vine
 * rolls per trunk block (jungle flag => flat 1-in-3 chance), the canopy
 * corner 50% rolls, then the _addJungleFeatures 25%-per-side vine rolls
 * and _addCocoaPlants 1-in-6 cocoa rolls.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class JungleTreeFeature extends TreeFeature{

        /**
         * JungleTreeFeature::JungleTreeFeature(bool) - addr 0x005ef6bc.
         *
         * @param bool $manuallyPlaced
         */
        public function __construct($manuallyPlaced = false){
                parent::__construct($manuallyPlaced, 3, 3, true);
        }

        /**
         * JungleTreeFeature::place - addr 0x00608178: one height draw,
         * then TreeFeature::place(source, pos, random, h).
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
                /* reconstructed - Ghidra dropped the arithmetic */
                $height = 8 + $random->genrandInt32() % 8;
                return $this->placeAt($level, $random, $x, $y, $z, $height);
        }
}
