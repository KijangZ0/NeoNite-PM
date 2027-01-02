<?php

/*
 * BirchFeature - faithful port of MCPE 0.14.3's BirchFeature
 * (libminecraftpe.so):
 *
 *   BirchFeature::BirchFeature(bool, bool)     addr 0x005ef614
 *     -> TreeFeature(bool, 2 [birch log], 2 [birch leaves], false)
 *     +0x54 = the "tall" flag (the tall birch of the mutated birch
 *             forest, the BiomeDecorator's 0xc0 slot)
 *   BirchFeature::place(...)                    addr 0x00607fe0
 *
 * The intact decompile of this place() established the subclass
 * pattern every other tree feature follows:
 *
 *     height = rand % 3 + 5
 *     if (tall) height += rand % 7
 *     TreeFeature::place(source, pos, random, height)
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class BirchFeature extends TreeFeature{

        /** @var bool the tall-birch flag (BirchFeature+0x54) */
        private $tall = false;

        /**
         * @param bool $manuallyPlaced
         * @param bool $tall
         */
        public function __construct($manuallyPlaced = false, $tall = false){
                parent::__construct($manuallyPlaced, 2, 2, false);
                $this->tall = $tall;
        }

        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                $height = $random->genrandInt32() % 3 + 5;
                if($this->tall){
                        $height += $random->genrandInt32() % 7;
                }
                return $this->placeAt($level, $random, $x, $y, $z, $height);
        }
}
