<?php

/*
 * MCPE 0.14.3 biome layer - RiverMixerLayer
 * Reconstructed from libminecraftpe.so: RiverMixerLayer::fillArea - addr 0x0061d4c4
 *
 * Mixes the river chain (-1 = no river, RIVER = river) over the biome chain:
 *   ocean/deep ocean                -> unchanged
 *   no river                        -> unchanged
 *   ice plains + river              -> frozen river
 *   mushroom island + river         -> mushroom island shore
 *   mushroom island shore + river   -> mushroom island shore
 *   anything else + river           -> river
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class RiverMixerLayer extends Layer{

        /** @var Layer biome chain (first parent, this+0x30) */
        private $biomeLayer;
        /** @var Layer river chain (second parent, this+0x38) */
        private $riverLayer;

        public function __construct($seed, Layer $biomeParent, Layer $riverParent){
                parent::__construct($seed);
                $this->biomeLayer = $biomeParent;
                $this->riverLayer = $riverParent;
        }

        /**
         * Two-parent layer: seed both the biome chain and the river chain.
         *
         * @param int $seed
         */
        public function init($seed){
                $this->biomeLayer->init($seed);
                $this->riverLayer->init($seed);
                $this->finalizeSeed($seed);
        }

        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $this->biomeLayer->fillArea($data, $x, $z, $width, $height);
                $biomes = [];
                $n = $width * $height;
                for($i = 0; $i < $n; ++$i){
                        $biomes[$i] = $data->front()[$i];
                }

                $this->riverLayer->fillArea($data, $x, $z, $width, $height);
                $rivers = [];
                for($i = 0; $i < $n; ++$i){
                        $rivers[$i] = $data->front()[$i];
                }

                $dst =& $data->back();

                for($i = 0; $i < $n; ++$i){
                        $b = $biomes[$i];

                        if($b === Biome::OCEAN or $b === Biome::DEEP_OCEAN or $rivers[$i] !== Biome::RIVER){
                                $dst[$i] = $b;
                        }elseif($b === Biome::ICE_PLAINS){
                                $dst[$i] = Biome::FROZEN_RIVER;
                        }elseif($b === Biome::MUSHROOM_ISLAND){
                                $dst[$i] = Biome::MUSHROOM_ISLAND_SHORE;
                        }elseif($b === Biome::MUSHROOM_ISLAND_SHORE){
                                $dst[$i] = Biome::MUSHROOM_ISLAND_SHORE;
                        }else{
                                $dst[$i] = $rivers[$i] & 0xFF; // river id (7)
                        }
                }

                $data->swap();
        }
}
