<?php

/*
 * MCPE 0.14.3 biome layer - ShoreLayer
 * Reconstructed from libminecraftpe.so:
 *   ShoreLayer::fillArea                - addr 0x0061084c
 *   ShoreLayer::_replaceIfNeighborOcean - addr 0x00610704
 *   ShoreLayer::_isMesa                  - addr 0x0061082c
 *   ShoreLayer::_isJungleCompatible     - addr 0x0060f200 (job listing)
 *
 * Beaches! Mushroom islands next to ocean get their shore; extreme hills
 * next to ocean become stone beach; snowy biomes next to ocean become cold
 * beach; generic land next to ocean becomes beach; mesa meets the ocean as
 * mesa (or desert when surrounded by non-mesa land); jungle family next to
 * incompatible biomes becomes jungle, next to compatible coasts becomes
 * jungle edge.
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class ShoreLayer extends Layer{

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
                        $outRow = $row * $width;
                        for($col = 0; $col < $width; ++$col){
                                $idx = $srcRow + $col + 1;
                                $c = $src[$idx];

                                $this->initRandom($x + $col, $z + $row);

                                $n = $src[$idx - $parentW];
                                $e = $src[$idx + 1];
                                $s = $src[$idx + $parentW];
                                $w = $src[$idx - 1];

                                if($c === Biome::MUSHROOM_ISLAND){
                                        if($n === Biome::OCEAN or $e === Biome::OCEAN or $s === Biome::OCEAN or $w === Biome::OCEAN){
                                                $dst[$col + $outRow] = Biome::MUSHROOM_ISLAND_SHORE;
                                        }else{
                                                $dst[$col + $outRow] = $c;
                                        }
                                        continue;
                                }

                                $biome = Biome::getBiomeOrNull($c);
                                if($biome !== null and $biome->getBiomeType() === Biome::TYPE_JUNGLE){
                                        // jungle family
                                        /*
                                         * The decompiled structure is:
                                         *   any incompatible neighbour -> jungle
                                         *   all compatible, some ocean  -> jungle edge (coast)
                                         *   all compatible, no ocean    -> unchanged
                                         */
                                        if(!$this->isJungleCompatible($n) or !$this->isJungleCompatible($e) or
                                                !$this->isJungleCompatible($s) or !$this->isJungleCompatible($w)){
                                                $dst[$col + $outRow] = Biome::JUNGLE;
                                        }elseif($this->isOcean($n) or $this->isOcean($e) or $this->isOcean($s) or $this->isOcean($w)){
                                                $dst[$col + $outRow] = Biome::JUNGLE_EDGE;
                                        }else{
                                                $dst[$col + $outRow] = $c;
                                        }
                                        continue;
                                }

                                if($c === Biome::MOUNTAINS or $c === Biome::EXTREME_HILLS_PLUS or $c === Biome::SMALL_MOUNTAINS){
                                        $this->replaceIfNeighborOcean($src, $dst, $col, $row, $parentW, $c, Biome::STONE_BEACH);
                                        continue;
                                }

                                if($biome !== null and $biome->isSnowCovered()){
                                        $this->replaceIfNeighborOcean($src, $dst, $col, $row, $parentW, $c, Biome::COLD_BEACH);
                                        continue;
                                }

                                /* ShoreLayer.cpp:179-180 compares the cell against the
                                 * mesa (37) and mesaRock (38) biome IDs directly - NOT an
                                 * isSame/family test (39 and 166 fall through to the
                                 * generic beach rule in vanilla). */
                                if($c === Biome::MESA or $c === Biome::MESA_PLATEAU_F){
                                        if($n === Biome::OCEAN or $e === Biome::OCEAN or $s === Biome::OCEAN or $w === Biome::OCEAN or
                                                $n === Biome::DEEP_OCEAN or $e === Biome::DEEP_OCEAN or $s === Biome::DEEP_OCEAN or $w === Biome::DEEP_OCEAN or
                                                $n === Biome::FROZEN_OCEAN or $e === Biome::FROZEN_OCEAN or $s === Biome::FROZEN_OCEAN or $w === Biome::FROZEN_OCEAN){
                                                // mesa runs straight into the ocean
                                                $dst[$col + $outRow] = $c;
                                        }elseif($this->isMesa($n) and $this->isMesa($e) and $this->isMesa($s) and $this->isMesa($w)){
                                                $dst[$col + $outRow] = $c;
                                        }else{
                                                $dst[$col + $outRow] = Biome::DESERT;
                                        }
                                        continue;
                                }

                                if($c === Biome::OCEAN or $c === Biome::DEEP_OCEAN or $c === Biome::RIVER or $c === Biome::SWAMP){
                                        $dst[$col + $outRow] = $c;
                                        continue;
                                }

                                /* unregistered ids fall through to the generic-land
                                 * branch (ShoreLayer.cpp:171/178: a null biome with an
                                 * ocean neighbour still becomes Beach 16) */

                                // generic land: beach when touching ocean
                                if($this->isOcean($n) or $this->isOcean($e) or $this->isOcean($s) or $this->isOcean($w)){
                                        $dst[$col + $outRow] = Biome::BEACH;
                                }else{
                                        $dst[$col + $outRow] = $c;
                                }
                        }
                }

                $data->swap();
        }

        /**
         * ShoreLayer::_replaceIfNeighborOcean - addr 0x00610704
         *
         * @param int[] $src
         * @param int[] $dst
         * @param int $col
         * @param int $row
         * @param int $parentW
         * @param int $c
         * @param int $replace
         */
        private function replaceIfNeighborOcean(array &$src, array &$dst, $col, $row, $parentW, $c, $replace){
                if($this->isOcean($c)){
                        $dst[$col + $row * ($parentW - 2)] = $c;
                        return;
                }

                $idx = ($row + 1) * $parentW + $col + 1;
                $n = $src[$idx - $parentW];
                $e = $src[$idx + 1];
                $s = $src[$idx + $parentW];
                $w = $src[$idx - 1];

                if(!$this->isOcean($n) and !$this->isOcean($e) and !$this->isOcean($s) and !$this->isOcean($w)){
                        $dst[$col + $row * ($parentW - 2)] = $c;
                }else{
                        $dst[$col + $row * ($parentW - 2)] = $replace;
                }
        }

        /**
         * ShoreLayer::_isMesa - addr 0x0061082c: biome type == 8 (MESA).
         *
         * @param int $id
         *
         * @return bool
         */
        private function isMesa($id){
                $biome = Biome::getBiomeOrNull($id);
                return $biome !== null and $biome->getBiomeType() === Biome::TYPE_MESA;
        }

        /**
         * ShoreLayer::_isJungleCompatible - jungle type, the jungle family,
         * forest, taiga, and oceans count as compatible.
         *
         * @param int $id
         *
         * @return bool
         */
        private function isJungleCompatible($id){
                $biome = Biome::getBiomeOrNull($id);
                if($biome !== null and $biome->getBiomeType() === Biome::TYPE_JUNGLE){
                        return true;
                }

                if($id === Biome::JUNGLE_EDGE or $id === Biome::JUNGLE or $id === Biome::JUNGLE_HILLS or
                        $id === Biome::FOREST or $id === Biome::TAIGA or
                        $id === Biome::OCEAN or $id === Biome::DEEP_OCEAN or $id === Biome::FROZEN_OCEAN){
                        return true;
                }

                return false;
        }
}
