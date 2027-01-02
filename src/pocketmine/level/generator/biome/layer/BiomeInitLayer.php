<?php

/*
 * MCPE 0.14.3 biome layer - BiomeInitLayer
 * Reconstructed from libminecraftpe.so:
 *   BiomeInitLayer::fillArea - addr 0x0060fcd4
 *   BiomeInitLayer ctor       - addr 0x00636de8
 *
 * Turns the climate chain output into actual biome ids:
 *   value low byte: 0 ocean, 1 warm, 2 temperate, 3 cold, 4 frozen
 *   bits 8..11:     "special" tag from AddEdgeLayer::SPECIAL
 *
 * Warm biome set (ctor +0x30): desert, desert, desert, savanna, savanna, plains
 * Medium biome set (ctor +0x48 vector):
 *   forest, [roofedForest only for GeneratorType 1], extremeHills,
 *   plains, plains, plains, birchForest, swampland
 * Cold biome set (ctor +0x54): forest, extremeHills, taiga, plains
 * Ice biome set (ctor +0x64):  iceFlats, iceFlats, iceFlats, taigaCold
 *
 * Special climates (from AddEdgeLayer::SPECIAL, 1-in-13 of land):
 *   warm + special -> 1-in-3 Mesa Plateau F, else Mesa Plateau
 *                     (GOT-relative globals Ghidra could not name; the
 *                     assignment follows the vanilla mesa distribution)
 *   medium + special -> jungle
 *   cold + special   -> mega taiga (redwoodTaiga)
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class BiomeInitLayer extends Layer{

        /** @var int[] */
        private $warmBiomes;
        /** @var int[] */
        private $mediumBiomes;
        /** @var int[] */
        private $coldBiomes;
        /** @var int[] */
        private $iceBiomes;

        /**
         * @param int $seed
         * @param Layer $parent
         * @param int $generatorType 0 = default infinite world, 1 = legacy type
         */
        public function __construct($seed, Layer $parent, $generatorType){
                parent::__construct($seed);
                $this->setParent($parent);

                $this->warmBiomes = [
                        Biome::DESERT,
                        Biome::DESERT,
                        Biome::DESERT,
                        Biome::SAVANNA,
                        Biome::SAVANNA,
                        Biome::PLAINS,
                ];

                $this->mediumBiomes = [
                        Biome::FOREST,
                ];
                if($generatorType === 1){
                        $this->mediumBiomes[] = Biome::ROOFED_FOREST;
                }
                $this->mediumBiomes[] = Biome::MOUNTAINS;
                $this->mediumBiomes[] = Biome::PLAINS;
                $this->mediumBiomes[] = Biome::PLAINS;
                $this->mediumBiomes[] = Biome::PLAINS;
                $this->mediumBiomes[] = Biome::BIRCH_FOREST;
                $this->mediumBiomes[] = Biome::SWAMP;

                $this->coldBiomes = [
                        Biome::FOREST,
                        Biome::MOUNTAINS,
                        Biome::TAIGA,
                        Biome::PLAINS,
                ];

                $this->iceBiomes = [
                        Biome::ICE_PLAINS,
                        Biome::ICE_PLAINS,
                        Biome::ICE_PLAINS,
                        Biome::COLD_TAIGA,
                ];
        }

        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $this->getParent()->fillArea($data, $x, $z, $width, $height);

                $src =& $data->front();
                $dst =& $data->back();

                for($row = 0; $row < $height; ++$row){
                        $rowIdx = $row * $width;
                        for($col = 0; $col < $width; ++$col){
                                $this->initRandom($x + $col, $z + $row);

                                $val = $src[$rowIdx + $col];
                                // ($val & 0xFFFFF0FF) / (($val & 0xFFF) >> 8)
                                // rewritten as shifts/subtraction so they also work
                                // on 32-bit PHP (identical for $val >= 0).
                                $base = $val - (($val >> 8) & 0xF) * 256;
                                $special = ($val >> 8) & 0xF;

                                // original: if (!_isOcean(base) && base != mushroomIsland)
                                if(!$this->isOcean($base) and $base !== Biome::MUSHROOM_ISLAND){
                                        switch($base){
                                                case 1: // warm
                                                        if($special === 0){
                                                                $dst[$rowIdx + $col] = $this->warmBiomes[$this->nextRandom(6)];
                                                        }else{
                                                                $dst[$rowIdx + $col] = ($this->nextRandom(3) === 0) ?
                                                                        Biome::MESA_PLATEAU_F : Biome::MESA_PLATEAU;
                                                        }
                                                        break;
                                                case 2: // temperate
                                                        if($special !== 0){
                                                                $dst[$rowIdx + $col] = Biome::JUNGLE;
                                                        }else{
                                                                $dst[$rowIdx + $col] = $this->mediumBiomes[$this->nextRandom(count($this->mediumBiomes))];
                                                        }
                                                        break;
                                                case 3: // cold
                                                        if($special !== 0){
                                                                $dst[$rowIdx + $col] = Biome::MEGA_TAIGA;
                                                        }else{
                                                                $dst[$rowIdx + $col] = $this->coldBiomes[$this->nextRandom(4)];
                                                        }
                                                        break;
                                                case 4: // frozen
                                                        $dst[$rowIdx + $col] = $this->iceBiomes[$this->nextRandom(4)];
                                                        break;
                                                default:
                                                        $dst[$rowIdx + $col] = Biome::MUSHROOM_ISLAND;
                                                        break;
                                        }
                                }else{
                                        $dst[$rowIdx + $col] = $base;
                                }
                        }
                }

                $data->swap();
        }
}
