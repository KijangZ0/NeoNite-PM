<?php

/*
 * MCPE 0.14.3 biome layer - IslandLayer
 * Reconstructed from libminecraftpe.so: IslandLayer::fillArea - addr 0x0060e4c8
 *
 * The very start of the biome chain. Every cell has a 1-in-10 chance of
 * becoming land (1), otherwise ocean (0). The cell containing the world
 * origin area is always land (the spawn island guarantee).
 *
 */

namespace pocketmine\level\generator\biome\layer;

class IslandLayer extends Layer{

        /**
         * @param LayerData $data
         * @param int $x
         * @param int $z
         * @param int $width
         * @param int $height
         */
        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $dst =& $data->back();

                if($height > 0){
                        for($z2 = 0; $z2 < $height; ++$z2){
                                for($x2 = 0; $x2 < $width; ++$x2){
                                        $this->initRandom($x + $x2, $z + $z2);
                                        $v = $this->nextRandom(10);
                                        $dst[$x2 + $z2 * $width] = ($v === 0) ? 1 : 0;
                                }
                        }
                }

                if($x > -$width and $x < 1 and $z > -$height and $z < 1){
                        $dst[$width * (-$z) - $x] = 1;
                }

                $data->swap();
        }
}
