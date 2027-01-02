<?php

/*
 * MCPE 0.14.3 biome layer - AddIslandLayer
 * Reconstructed from libminecraftpe.so: AddIslandLayer::fillArea - addr 0x0060df9c
 *
 * Randomly grows islands into ocean around existing land, and can erode
 * land surrounded by ocean. Random-consumption order is ported exactly.
 *
 */

namespace pocketmine\level\generator\biome\layer;

class AddIslandLayer extends Layer{

        /**
         * @param int   $seed
         * @param Layer $parent
         */
        public function __construct($seed, Layer $parent){
                parent::__construct($seed);
                $this->setParent($parent);
        }

        /**
         * @param LayerData $data
         * @param int $x
         * @param int $z
         * @param int $width
         * @param int $height
         */
        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $this->getParent()->fillArea($data, $x - 1, $z - 1, $width + 2, $height + 2);

                $src =& $data->front();
                $dst =& $data->back();
                $parentW = $width + 2;

                for($row = 0; $row < $height; ++$row){
                        $srcRow = ($row + 1) * $parentW;
                        for($col = 0; $col < $width; ++$col){
                                $idx = $srcRow + $col + 1;

                                $nw = $src[$idx - $parentW - 1];
                                $ne = $src[$idx - $parentW + 1];
                                $sw = $src[$idx + $parentW - 1];
                                $se = $src[$idx + $parentW + 1];
                                $c = $src[$idx];

                                $this->initRandom($x + $col, $z + $row);

                                if($c === 0){
                                        if($nw === 0 and $ne === 0 and $sw === 0 and $se === 0){
                                                // fully surrounded by ocean: stay ocean
                                                $dst[$col + $row * $width] = $c;
                                                continue;
                                        }

                                        /* land is nearby: pick a candidate, consuming the random
                                         * stream in exactly the original order. */
                                        $found = 1;
                                        if($nw !== 0){
                                                $r = $this->nextRandom(1); // consumed even though always 0
                                                $found = 2;
                                                $chosen = ($r !== 0) ? 1 : $nw;
                                        }else{
                                                $chosen = 1;
                                        }

                                        if($ne !== 0){
                                                $r = $this->nextRandom($found);
                                                ++$found;
                                                if($r === 0){
                                                        $chosen = $ne;
                                                }
                                        }

                                        if($sw !== 0){
                                                $r = $this->nextRandom($found);
                                                ++$found;
                                                if($r === 0){
                                                        $chosen = $sw;
                                                }
                                        }

                                        if($se !== 0){
                                                $r = $this->nextRandom($found);
                                                if($r === 0){
                                                        $chosen = $se;
                                                }
                                        }

                                        $r = $this->nextRandom(3);
                                        if($r === 0){
                                                $dst[$col + $row * $width] = $chosen;
                                        }elseif($chosen === 4){
                                                $dst[$col + $row * $width] = 4;
                                        }else{
                                                $dst[$col + $row * $width] = 0;
                                        }
                                /* AddIslandLayer.cpp:100 - keep the centre without RNG
                                 * when the centre is negative OR all four diagonals
                                 * are non-zero. */
                                }elseif($c < 1 or ($nw !== 0 and $ne !== 0 and $sw !== 0 and $se !== 0)){
                                        // land surrounded by land: keep
                                        $dst[$col + $row * $width] = $c;
                                }else{
                                        // land with some ocean around
                                        $r = $this->nextRandom(5);
                                        if($r === 0){
                                                $dst[$col + $row * $width] = ($c === 4) ? 4 : 0;
                                        }else{
                                                $dst[$col + $row * $width] = $c;
                                        }
                                }
                        }
                }

                $data->swap();
        }
}
