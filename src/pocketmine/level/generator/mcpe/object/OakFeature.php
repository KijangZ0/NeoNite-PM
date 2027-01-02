<?php

/*
 * OakFeature - faithful port of MCPE 0.14.3's OakFeature
 * (libminecraftpe.so):
 *
 *   OakFeature::OakFeature()                   (the sapling oak)
 *   OakFeature::place(BlockSource&, BlockPos const&, Random&) const
 *                                              addr 0x00590fe4
 *
 * place() draws one genrand and calls TreeFeature::place(..., h).
 * (Ghidra dropped the height arithmetic of this function, but the
 * pattern is established by BirchFeature::place - addr 0x00607fe0 -
 * which survived intact: height = rand%3 + 5.  The oak height is
 * the WorldGenTrees rand%3 + 4.)
 *
 * Note the BiomeDecorator does NOT use this class - its "oak" is the
 * plain TreeFeature(0,0,0,0) slot (0x6c) with the same height
 * formula; OakFeature is the sapling-grown oak (manually placed).
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class OakFeature extends TreeFeature{

        public function __construct(){
                parent::__construct(true, 0, 0, false);
        }

        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                return $this->placeAt($level, $random, $x, $y, $z, 4 + $random->genrandInt32() % 3);
        }
}
