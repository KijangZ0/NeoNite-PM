<?php

/*
 * MCPE 0.14.3 biome layer - AddDeepOceanLayer
 * Reconstructed from libminecraftpe.so:
 *   AddDeepOceanLayer::fillArea - addr 0x0060d10c
 *
 * Ocean surrounded by ocean on all 4 sides becomes deep ocean.
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class AddDeepOceanLayer extends Layer{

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

                                $count = ($c === 0) ? 1 : 0;
                                if($src[$idx + 1] === 0) ++$count;               // E
                                if($src[$idx - 1] === 0) ++$count;               // W
                                if($src[$idx - $parentW] === 0) ++$count;    // N
                                if($src[$idx + $parentW] === 0) ++$count;    // S

                                if($count > 4){
                                        // center plus all four neighbours are ocean
                                        $dst[$col + $row * $width] = Biome::DEEP_OCEAN;
                                }else{
                                        $dst[$col + $row * $width] = $c;
                                }
                        }
                }

                $data->swap();
        }
}
