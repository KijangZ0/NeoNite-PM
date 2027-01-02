<?php

/*
 * MCPE 0.14.3 biome layer - RareBiomeSpotLayer
 * Reconstructed from libminecraftpe.so:
 *   RareBiomeSpotLayer::fillArea - addr 0x0060e5f0
 *
 * Plains cells have a 1-in-57 chance to become Sunflower Plains (plains+128).
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class RareBiomeSpotLayer extends Layer{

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
				$c = $src[$srcRow + $col + 1];

				$this->initRandom($x + $col, $z + $row);

				if($this->nextRandom(0x39) === 0 and $c === Biome::PLAINS){
					$dst[$col + $outRow] = $c + 0x80; // Sunflower Plains
				}else{
					$dst[$col + $outRow] = $c;
				}
			}
		}

		$data->swap();
	}
}
