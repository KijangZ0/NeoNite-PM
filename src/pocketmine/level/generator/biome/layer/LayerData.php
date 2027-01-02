<?php

/*
 *
 *  _____   _____   __   _   _   _____  __    __  _____
 * /  ___| | ____| |  \ | | | | /  ___/ \ \  / / /  ___/
 * | |     | |__   |   \| | | | | |___   \ \/ /  | |___
 * | |  _  |  __|  | |\   | | | \___  \   \  /   \___  \
 * | |_| | | |___  | | \  | | |  ___| |   / /     ___| |
 * \_____/ |_____| |_|  \_| |_| /_____/  /_/     /_____/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Port of MCPE 0.14.3 biome layer system (reconstructed from
 * libminecraftpe.so, src/misc/LayerData.cpp - LayerData::swap()).
 *
 * The original biome source works on two ping-pong buffers: every layer
 * reads from the front buffer, writes into the back buffer, then swaps.
 *
*/

namespace pocketmine\level\generator\biome\layer;

class LayerData{

        /** @var int[] */
        public $buf1 = [];
        /** @var int[] */
        public $buf2 = [];

        /**
         * LayerData constructor.
         *
         * @param int $capacity initial buffer capacity in ints
         */
        public function __construct($capacity = 256){
                $this->buf1 = array_fill(0, $capacity, 0);
                $this->buf2 = array_fill(0, $capacity, 0);
        }

        /**
         * Returns the current "read" buffer (result of the previous layer).
         * NOTE: must return by reference - the layers write through it.
         *
         * @return int[]
         */
        public function &front(){
                return $this->buf1;
        }

        /**
         * Returns the buffer the current layer should write into.
         * NOTE: must return by reference - the layers write through it.
         *
         * @return int[]
         */
        public function &back(){
                return $this->buf2;
        }

        /**
         * Ensures both buffers can hold at least $size ints.
         *
         * @param int $size
         */
        public function ensure($size){
                if(count($this->buf1) < $size){
                        for($i = count($this->buf1); $i < $size; ++$i){
                                $this->buf1[$i] = 0;
                                $this->buf2[$i] = 0;
                        }
                }
        }

        /**
         * LayerData::swap() - addr 0x0060d100
         */
        public function swap(){
                $tmp = $this->buf1;
                $this->buf1 = $this->buf2;
                $this->buf2 = $tmp;
        }
}
