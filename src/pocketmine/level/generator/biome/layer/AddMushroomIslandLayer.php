<?php

/*
 * MCPE 0.14.3 biome layer - AddMushroomIslandLayer
 * Reconstructed from libminecraftpe.so:
 *   AddMushroomIslandLayer::fillArea - addr 0x0060e1f0
 *
 * An isolated patch of ocean (all 4 corners ocean) has a 1-in-100 chance of
 * becoming a mushroom island.
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class AddMushroomIslandLayer extends Layer{

        public function __construct($seed, Layer $parent){
                parent::__construct($seed);
                $this->setParent($parent);
        }

        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $this->getParent()->fillArea($data, $x - 1, $z - 1, $width + 2, $height + 2);

                $src =& $data->front();
                $dst =& $data->back();
                $parentW = $width + 2;

                for($row = 0; $row < $height; ++$row){
                        $srcRow = ($row + 1) * $parentW;
                        for($col = 0; $col < $width; ++$col){
                                $idx = $srcRow + $col + 1;
                                $c = $src[$idx];

                                $this->initRandom($x + $col, $z + $row);

                                if($c === 0 and
                                        $src[$idx - 1 - $parentW] === 0 and $src[$idx + 1 - $parentW] === 0 and
                                        $src[$idx - 1 + $parentW] === 0 and $src[$idx + 1 + $parentW] === 0 and
                                        $this->nextRandom(100) === 0){
                                        // ocean cell whose 3x3 corners are all ocean: rare mushroom island
                                        $dst[$col + $row * $width] = Biome::MUSHROOM_ISLAND;
                                }else{
                                        $dst[$col + $row * $width] = $c;
                                }
                        }
                }

                $data->swap();
        }
}
