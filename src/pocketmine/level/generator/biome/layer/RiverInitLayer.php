<?php

/*
 * MCPE 0.14.3 biome layer - RiverInitLayer
 * Reconstructed from libminecraftpe.so:
 *   RiverInitLayer::fillArea - addr 0x0060f4f8 (job listing)
 *
 * Land cells receive nextRandom(299999) + 2, ocean cells 0. The river layer
 * later turns parity boundaries of those values into rivers.
 *
 * (The bound 299999 is the only constant Ghidra recovered near the lost
 * nextRandom argument; the desktop edition uses 299. The value is kept
 * exactly as reconstructed.)
 *
 */

namespace pocketmine\level\generator\biome\layer;

class RiverInitLayer extends Layer{

	public function __construct($seed, Layer $parent){
		parent::__construct($seed);
		$this->setParent($parent);
	}

	protected function fillArea(LayerData $data, $x, $z, $width, $height){
		$this->getParent()->fillArea($data, $x, $z, $width, $height);

		$src =& $data->front();
		$dst =& $data->back();

		for($row = 0; $row < $height; ++$row){
			$rowIdx = $row * $width;
			for($col = 0; $col < $width; ++$col){
				$this->initRandom($x + $col, $z + $row);
				$v = $src[$rowIdx + $col];
				$dst[$rowIdx + $col] = $v > 0 ? $this->nextRandom(299999) + 2 : 0;
			}
		}

		$data->swap();
	}
}
