<?php

/*
 * MCPE 0.14.3 biome layer - AddEdgeLayer
 * Reconstructed from libminecraftpe.so:
 *   AddEdgeLayer::fillArea          - addr 0x0060df70 (mode dispatch)
 *   AddEdgeLayer::fillCoolWarm      - addr 0x0060dc68 (mode 0)
 *   AddEdgeLayer::fillHeatIce        - addr 0x0060d218 (mode 1)
 *   AddEdgeLayer::fillIntroduceSpecial - addr 0x0060de78 (mode 2)
 *
 * Values inside the chain at this point:
 *   0 = ocean, 1 = warm land, 3 = cold land, 4 = frozen land
 *
 * COOL_WARM (0): a warm cell touching cold/frozen neighbours becomes 2
 *                (the "temperate" transition zone).
 * HEAT_ICE (1):  a frozen cell touching warm (1) or temperate (2)
 *                neighbours becomes 3 (cold).
 * SPECIAL (2):   land cells have a 1-in-13 chance to receive a random
 *                "special" climate tag in bits 8..11 (BiomeInitLayer then
 *                places jungle/mesa/mega-taiga there).
 *
 */

namespace pocketmine\level\generator\biome\layer;

class AddEdgeLayer extends Layer{

        const COOL_WARM = 0;
        const HEAT_ICE = 1;
        const SPECIAL = 2;

        /** @var int */
        private $mode;

        /**
         * @param int   $seed
         * @param Layer $parent
         * @param int   $mode AddEdgeLayer::COOL_WARM|HEAT_ICE|SPECIAL
         */
        public function __construct($seed, Layer $parent, $mode){
                parent::__construct($seed);
                $this->setParent($parent);
                $this->mode = $mode;
        }

        protected function fillArea(LayerData $data, $x, $z, $width, $height){
                switch($this->mode){
                        case self::HEAT_ICE:
                                $this->fillHeatIce($data, $x, $z, $width, $height);
                                return;
                        case self::SPECIAL:
                                $this->fillIntroduceSpecial($data, $x, $z, $width, $height);
                                return;
                        default:
                                $this->fillCoolWarm($data, $x, $z, $width, $height);
                                return;
                }
        }

        /**
         * AddEdgeLayer::fillCoolWarm - addr 0x0060dc68
         */
        private function fillCoolWarm(LayerData $data, $x, $z, $width, $height){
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

                                if($c === 1){
                                        $e = $src[$idx + 1];
                                        $n = $src[$idx - $parentW];
                                        $s = $src[$idx + $parentW];
                                        $w = $src[$idx - 1];

                                        if($e === 4 or $n === 4 or $s === 4 or $w === 4 or
                                                $e === 3 or $n === 3 or $s === 3 or $w === 3){
                                                $dst[$col + $row * $width] = 2; // temperate transition
                                        }else{
                                                $dst[$col + $row * $width] = 1;
                                        }
                                }else{
                                        $dst[$col + $row * $width] = $c;
                                }
                        }
                }

                $data->swap();
        }

        /**
         * AddEdgeLayer::fillHeatIce - addr 0x0060d218
         */
        private function fillHeatIce(LayerData $data, $x, $z, $width, $height){
                $this->getParent()->fillArea($data, $x - 1, $z - 1, $width + 2, $height + 2);

                $src =& $data->front();
                $dst =& $data->back();
                $parentW = $width + 2;

                for($row = 0; $row < $height; ++$row){
                        $srcRow = ($row + 1) * $parentW;
                        for($col = 0; $col < $width; ++$col){
                                $idx = $srcRow + $col + 1;
                                $c = $src[$idx];

                                if($c !== 4){
                                        $dst[$col + $row * $width] = $c;
                                        continue;
                                }

                                // frozen cell: demote to cold if warm/temperate neighbours exist
                                $e = $src[$idx + 1];
                                $n = $src[$idx - $parentW];
                                $s = $src[$idx + $parentW];
                                $w = $src[$idx - 1];

                                $anyWarm = ($e === 1 or $n === 1 or $s === 1 or $w === 1);
                                $anyTemperate = ($e === 2 or $n === 2 or $s === 2 or $w === 2);

                                $dst[$col + $row * $width] = ($anyWarm or $anyTemperate) ? 3 : 4;
                        }
                }

                $data->swap();
        }

        /**
         * AddEdgeLayer::fillIntroduceSpecial - addr 0x0060de78
         */
        private function fillIntroduceSpecial(LayerData $data, $x, $z, $width, $height){
                $this->getParent()->fillArea($data, $x, $z, $width, $height);

                $src =& $data->front();
                $dst =& $data->back();

                for($row = 0; $row < $height; ++$row){
                        $rowIdx = $row * $width;
                        for($col = 0; $col < $width; ++$col){
                                $this->initRandom($x + $col, $z + $row);
                                $v = $src[$rowIdx + $col];
                                if($v !== 0 and $this->nextRandom(13) === 0){
                                        /* climate tag = nextRandom(15) + 1, OR-ed into bits
                                         * 8..11 (AddEdgeLayer.cpp:220 is a plain OR -
                                         * the tag bits of $v are NOT cleared first;
                                         * values here are 0..4 so the bits are always
                                         * zero, this just keeps the port literal). */
                                        $v = $v | ((($this->nextRandom(15) + 1) & 0xF) << 8);
                                }
                                $dst[$rowIdx + $col] = $v;
                        }
                }

                $data->swap();
        }
}
