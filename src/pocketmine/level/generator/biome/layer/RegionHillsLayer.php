<?php

/*
 * MCPE 0.14.3 biome layer - RegionHillsLayer
 * Reconstructed from libminecraftpe.so: RegionHillsLayer::fillArea - addr 0x0060f760
 * (GenLayerHills in the desktop edition, ported 1:1)
 *
 * Two parents: the biome chain and the river chain.
 *
 *  u = (riverValue - 2) mod 29
 *
 *  u == 1  : mutation spot -> biome becomes biomeId + 128 (mutated biome),
 *            if a mutated version is registered.
 *  otherwise (normal path, consumes nextRandom(3) for every cell):
 *      hill spot (u == 0) or nextRandom(3) == 0 -> apply the hill conversion:
 *          desert          -> desert hills
 *          forest          -> forest hills
 *          birch forest    -> birch forest hills
 *          roofed forest   -> plains
 *          taiga           -> taiga hills
 *          mega taiga      -> mega taiga hills
 *          cold taiga      -> cold taiga hills
 *          plains          -> 1-in-3 forest hills, else forest
 *          ice plains      -> ice mountains
 *          jungle          -> jungle hills
 *          ocean           -> deep ocean
 *          extreme hills   -> extreme hills+ (with trees)
 *          savanna         -> savanna plateau
 *          mesa plateau F / mesa plateau -> mesa
 *          deep ocean      -> 1-in-3, then 1-in-2: plains or forest
 *                             (the rare deep-ocean islands)
 *      if the hill spot (u == 0) picked something different from the source
 *      biome, it is additionally mutated (+128) when a mutated version
 *      exists.
 *      The converted value only wins when at least 3 of the 4 orthogonal
 *      neighbours are the same biome as the cell.
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class RegionHillsLayer extends Layer{

        /** @var Layer river chain (second parent, this+0x30) */
        private $riverLayer;

        public function __construct($seed, Layer $biomeParent, Layer $riverParent){
                parent::__construct($seed);
                $this->setParent($biomeParent);
                $this->riverLayer = $riverParent;
        }

        /*
         * NOTE: RegionHillsLayer does NOT override init() in the binary
         * (no RegionHillsLayer::init exists in the reconstruction, while
         * RiverMixerLayer::init IS reconstructed at 0x005da600). The base
         * Layer::init walks the FIRST parent only, so the river-zoom chain
         * (second parent) keeps the worldGenSeed 0 it got from the base
         * constructor - and its initRandom/nextRandom streams differ from a
         * seeded chain exactly like vanilla. Do not add an init() override
         * here; that was the bug that shifted every hill/mutation spot.
         */

        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                $this->getParent()->fillArea($data, $x - 1, $z - 1, $width + 2, $height + 2);
                $biomes = $data->front();

                // fill the river values into the back buffer first, then take a copy
                $this->riverLayer->fillArea($data, $x - 1, $z - 1, $width + 2, $height + 2);
                $parentW = $width + 2;
                $river = [];
                $n = $parentW * ($height + 2);
                for($i = 0; $i < $n; ++$i){
                        $river[$i] = $data->front()[$i];
                }

                // now biome chain fills back buffer again
                $this->getParent()->fillArea($data, $x - 1, $z - 1, $width + 2, $height + 2);
                $src =& $data->front();
                $dst =& $data->back();

                for($row = 0; $row < $height; ++$row){
                        $srcRow = ($row + 1) * $parentW;
                        $outRow = $row * $width;
                        for($col = 0; $col < $width; ++$col){
                                $idx = $srcRow + $col + 1;
                                $c = $src[$idx];
                                $rv = $river[$idx];

                                $this->initRandom($x + $col, $z + $row);

                                $u = ($rv - 2) % 29;
                                if($u < 0){
                                        $u += 29;
                                }
                                $isHillSpot = ($u === 0);

                                if($c === 0 or $rv === 1 or $c > 0x7F or $u !== 1){
                                        // normal path
                                        if($this->nextRandom(3) !== 0 and !$isHillSpot){
                                                $dst[$col + $outRow] = $c;
                                                continue;
                                        }

                                        $hill = $this->hillVariant($c);

                                        if($hill !== $c and $isHillSpot){
                                                $mutated = Biome::getBiomeOrNull($hill + 128);
                                                if($mutated === null){
                                                        $dst[$col + $outRow] = $c;
                                                        continue;
                                                }
                                                $hill += 128;
                                        }

                                        if($hill !== $c){
                                                $count = 0;
                                                if($this->isSame($src[$idx - $parentW], $c)) ++$count;    // N (orthogonal!)
                                                if($this->isSame($src[$idx + 1], $c)) ++$count;          // E
                                                if($this->isSame($src[$idx - 1], $c)) ++$count;          // W
                                                if($this->isSame($src[$idx + $parentW], $c)) ++$count;  // S (orthogonal!)

                                                $dst[$col + $outRow] = ($count >= 3) ? $hill : $c;
                                        }else{
                                                $dst[$col + $outRow] = $c;
                                        }
                                }else{
                                        // mutation spot (u == 1)
                                        $mutated = Biome::getBiomeOrNull($c + 128);
                                        $dst[$col + $outRow] = ($mutated === null) ? $c : $c + 128;
                                }
                        }
                }

                $data->swap();
        }

        /**
         * The hill conversion table (order preserved from the decompilation).
         *
         * @param int $c
         *
         * @return int
         */
        private function hillVariant($c){
                switch($c){
                        case Biome::DESERT:          return Biome::DESERT_HILLS;
                        case Biome::FOREST:          return Biome::FOREST_HILLS;
                        case Biome::BIRCH_FOREST:    return Biome::BIRCH_FOREST_HILLS;
                        case Biome::ROOFED_FOREST:   return Biome::PLAINS;
                        case Biome::TAIGA:           return Biome::TAIGA_HILLS;
                        case Biome::MEGA_TAIGA:      return Biome::MEGA_TAIGA_HILLS;
                        case Biome::COLD_TAIGA:      return Biome::COLD_TAIGA_HILLS;
                        case Biome::PLAINS:
                                return $this->nextRandom(3) === 0 ? Biome::FOREST_HILLS : Biome::FOREST;
                        case Biome::ICE_PLAINS:      return Biome::ICE_MOUNTAINS;
                        case Biome::JUNGLE:          return Biome::JUNGLE_HILLS;
                        case Biome::OCEAN:           return Biome::DEEP_OCEAN;
                        case Biome::MOUNTAINS:       return Biome::EXTREME_HILLS_PLUS;
                        case Biome::SAVANNA:         return Biome::SAVANNA_PLATEAU;
                }

                if($this->isSame($c, Biome::MESA_PLATEAU_F)){
                        return Biome::MESA;
                }

                if($c === Biome::DEEP_OCEAN and $this->nextRandom(3) === 0){
                        return $this->nextRandom(2) === 0 ? Biome::PLAINS : Biome::FOREST;
                }

                return $c;
        }
}
