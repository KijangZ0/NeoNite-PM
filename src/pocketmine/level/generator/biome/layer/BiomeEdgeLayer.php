<?php

/*
 * MCPE 0.14.3 biome layer - BiomeEdgeLayer
 * Reconstructed from libminecraftpe.so:
 *   BiomeEdgeLayer::fillArea                - addr 0x0061e4c4 area (in listing)
 *   BiomeEdgeLayer::checkEdge               - addr 0x0060f060 (approx, from listing)
 *   BiomeEdgeLayer::checkEdgeStrict         - addr 0x0060f1e4
 *   BiomeEdgeLayer::isValidTemperatureEdge  - addr 0x0060f27c
 *
 * Conversions (in exactly this order):
 *   extreme hills        + bad temperature neighbour -> Extreme Hills Edge
 *   mesa plateau F       + non-mesa neighbour        -> Mesa
 *   mesa plateau         + non-mesa neighbour        -> Mesa
 *   mega taiga           + non-taiga neighbour       -> Taiga
 *   desert               + ice plains neighbour      -> Extreme Hills+
 *   swampland (Legacy generator type only):
 *       desert/cold taiga/ice plains neighbour -> Jungle Edge
 *       otherwise, jungle neighbour             -> Jungle
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class BiomeEdgeLayer extends Layer{

        /** @var bool */
        private $legacySwampConversion;

        /**
         * @param int   $seed
         * @param Layer $parent
         * @param bool  $legacySwampConversion ctor arg: (GeneratorType == 1)
         */
        public function __construct($seed, Layer $parent, $legacySwampConversion){
                parent::__construct($seed);
                $this->setParent($parent);
                $this->legacySwampConversion = (bool) $legacySwampConversion;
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

                                /*
                                 * Note: the original initRandom is called for every cell
                                 * before the checks; checkEdge does not consume any more
                                 * randomness (isValidTemperatureEdge has no random use).
                                 */

                                $done = false;

                                // Extreme hills -> extreme hills edge near wrong temperatures
                                $done = $this->checkEdge($src, $dst, $col, $row, $parentW, $c, Biome::MOUNTAINS, Biome::SMALL_MOUNTAINS);
                                if(!$done){
                                        $done = $this->checkEdgeStrict($src, $dst, $col, $row, $parentW, $c, Biome::MESA_PLATEAU_F, Biome::MESA);
                                }
                                if(!$done){
                                        $done = $this->checkEdgeStrict($src, $dst, $col, $row, $parentW, $c, Biome::MESA_PLATEAU, Biome::MESA);
                                }
                                if(!$done){
                                        $done = $this->checkEdgeStrict($src, $dst, $col, $row, $parentW, $c, Biome::MEGA_TAIGA, Biome::TAIGA);
                                }

                                if($done){
                                        continue;
                                }

                                if($c === Biome::DESERT){
                                        if($src[$idx + 1] === Biome::ICE_PLAINS or $src[$idx - 1] === Biome::ICE_PLAINS or
                                                $src[$idx - $parentW] === Biome::ICE_PLAINS or $src[$idx + $parentW] === Biome::ICE_PLAINS){
                                                $dst[$col + $outRow] = Biome::EXTREME_HILLS_PLUS;
                                        }else{
                                                $dst[$col + $outRow] = $c;
                                        }
                                        continue;
                                }

                                if(!$this->legacySwampConversion or $c !== Biome::SWAMP){
                                        $dst[$col + $outRow] = $c;
                                        continue;
                                }

                                $n = $src[$idx - $parentW];
                                $e = $src[$idx + 1];
                                $s = $src[$idx + $parentW];
                                $w = $src[$idx - 1];

                                if($n === Biome::DESERT or $e === Biome::DESERT or $s === Biome::DESERT or $w === Biome::DESERT or
                                        $n === Biome::COLD_TAIGA or $e === Biome::COLD_TAIGA or $s === Biome::COLD_TAIGA or $w === Biome::COLD_TAIGA or
                                        $n === Biome::ICE_PLAINS or $e === Biome::ICE_PLAINS or $s === Biome::ICE_PLAINS or $w === Biome::ICE_PLAINS){
                                        $dst[$col + $outRow] = Biome::JUNGLE_EDGE;
                                }elseif($n !== Biome::JUNGLE and $e !== Biome::JUNGLE and $s !== Biome::JUNGLE and $w !== Biome::JUNGLE){
                                        $dst[$col + $outRow] = Biome::SWAMP;
                                }else{
                                        $dst[$col + $outRow] = Biome::JUNGLE;
                                }
                        }
                }

                $data->swap();
        }

        /**
         * BiomeEdgeLayer::checkEdge - extreme hills temperature edge.
         *
         * @param int[] $src
         * @param int[] $dst
         * @param int $col
         * @param int $row
         * @param int $parentW
         * @param int $c
         * @param int $biomeA
         * @param int $biomeB
         *
         * @return bool true when a value was written
         */
        private function checkEdge(array &$src, array &$dst, $col, $row, $parentW, $c, $biomeA, $biomeB){
                if(!$this->isSame($c, $biomeA)){
                        return false;
                }

                $idx = ($row + 1) * $parentW + $col + 1;
                $outIdx = $col + $row * ($parentW - 2);

                $n = $src[$idx - $parentW];
                $e = $src[$idx + 1];
                $s = $src[$idx + $parentW];
                $w = $src[$idx - 1];

                if(!$this->isValidTemperatureEdge($n, $c) or !$this->isValidTemperatureEdge($e, $c) or
                        !$this->isValidTemperatureEdge($s, $c) or !$this->isValidTemperatureEdge($w, $c)){
                        $dst[$outIdx] = $biomeB;
                }else{
                        $dst[$outIdx] = $c;
                }

                return true;
        }

        /**
         * BiomeEdgeLayer::checkEdgeStrict - surrounded-by-same or convert.
         *
         * @param int[] $src
         * @param int[] $dst
         * @param int $col
         * @param int $row
         * @param int $parentW
         * @param int $c
         * @param int $biomeA
         * @param int $biomeB
         *
         * @return bool
         */
        private function checkEdgeStrict(array &$src, array &$dst, $col, $row, $parentW, $c, $biomeA, $biomeB){
                if($c !== $biomeA){
                        return false;
                }

                $idx = ($row + 1) * $parentW + $col + 1;
                $outIdx = $col + $row * ($parentW - 2);

                $n = $src[$idx - $parentW];
                $e = $src[$idx + 1];
                $s = $src[$idx + $parentW];
                $w = $src[$idx - 1];

                if($this->isSame($n, $c) and $this->isSame($e, $c) and $this->isSame($s, $c) and $this->isSame($w, $c)){
                        $dst[$outIdx] = $c;
                }else{
                        $dst[$outIdx] = $biomeB;
                }

                return true;
        }

        /**
         * BiomeEdgeLayer::isValidTemperatureEdge - addr 0x0060f27c
         *
         * Valid when the neighbour is the same biome, both share the same
         * temperature category, or either side is MEDIUM (category 2 - the
         * wildcard of 0x0060f27c; categories are OCEAN=1 / MEDIUM=2 / WARM=3).
         *
         * @param int $neighbor biome id
         * @param int $ref     the biome being edge-checked
         *
         * @return bool
         */
        private function isValidTemperatureEdge($neighbor, $ref){
                if($this->isSame($neighbor, $ref)){
                        return true;
                }

                $biomeN = Biome::getBiomeOrNull($neighbor);
                $biomeR = Biome::getBiomeOrNull($ref);
                if($biomeN === null or $biomeR === null){
                        return false;
                }

                $catN = $biomeN->getTemperatureCategory();
                $catR = $biomeR->getTemperatureCategory();

                return $catN === $catR or $catN === 2 or $catR === 2; // 2 = Biome::TEMP_MEDIUM (the wildcard)
        }
}
