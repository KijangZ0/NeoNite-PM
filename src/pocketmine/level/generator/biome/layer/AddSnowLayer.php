<?php

/*
 * MCPE 0.14.3 biome layer - AddSnowLayer
 * Reconstructed from libminecraftpe.so: AddSnowLayer::fillArea - addr 0x0060e38c
 *
 * Assigns preliminary temperature values to land:
 *   nextRandom(6): 0 -> 4 (frozen), 1 -> 3 (cold), else 1 (warm land)
 *
 */

namespace pocketmine\level\generator\biome\layer;

class AddSnowLayer extends Layer{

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
			for($col = 0; $col < $width; ++$col){
				$c = $src[$srcRow + $col + 1];

				$this->initRandom($x + $col, $z + $row);

				if($c === 0){
					$dst[$col + $row * $width] = 0;
				}else{
					$r = $this->nextRandom(6);
					if($r === 0){
						$dst[$col + $row * $width] = 4; // frozen
					}elseif($r < 2){
						$dst[$col + $row * $width] = 3; // cold
					}else{
						$dst[$col + $row * $width] = 1; // warm land
					}
				}
			}
		}

		$data->swap();
	}
}
