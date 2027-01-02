<?php

/*
 * MCPE 0.14.3 biome layer - RemoveTooMuchOceanLayer
 * Reconstructed from libminecraftpe.so:
 *   RemoveTooMuchOceanLayer::fillArea - addr 0x0060e730
 *
 * Ocean cells whose four orthogonal neighbours are all ocean have a 1-in-2
 * chance of becoming land, breaking up endless ocean.
 *
 */

namespace pocketmine\level\generator\biome\layer;

class RemoveTooMuchOceanLayer extends Layer{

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
                        $rowIdx = ($row + 1) * $parentW;
                        for($col = 0; $col < $width; ++$col){
                                $idx = $rowIdx + $col + 1;
                                $c = $src[$idx];
                                $dst[$col + $row * $width] = $c;

                                $this->initRandom($x + $col, $z + $row);

                                /* true orthogonal neighbours + centre, all ocean
                                 * (0x0060e730: N = row*pw+col+1, S = (row+2)*pw+col+1,
                                 * E = idx+1, W = idx-1, and the centre is the
                                 * 5th zero-check before the draw) */
                                if($c === 0 and
                                        $src[$idx - $parentW] === 0 and // N
                                        $src[$idx + 1] === 0 and            // E
                                        $src[$idx - 1] === 0 and            // W
                                        $src[$idx + $parentW] === 0 and // S
                                        $this->nextRandom(2) === 0){
                                        $dst[$col + $row * $width] = 1;
                                }
                        }
                }

                $data->swap();
        }
}
