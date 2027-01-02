<?php

/*
 * MCPE 0.14.3 biome layer - RiverLayer
 * Reconstructed from libminecraftpe.so:
 *   RiverLayer::fillArea    - addr 0x006104d8
 *   RiverLayer::riverFilter - addr 0x006104c8
 *
 * riverFilter(v): v > 1 -> (v & 1) + 2, else v.
 * A cell whose filtered value differs from its neighbours' is a river;
 * otherwise the output is -1 (no river here), which RiverMixerLayer
 * replaces with the underlying biome.
 *
 */

namespace pocketmine\level\generator\biome\layer;

use pocketmine\level\generator\biome\Biome;

class RiverLayer extends Layer{

	public function __construct($seed, Layer $parent){
		parent::__construct($seed);
		$this->setParent($parent);
	}

	/**
	 * RiverLayer::riverFilter - addr 0x006104c8
	 *
	 * @param int $v
	 *
	 * @return int
	 */
	private function riverFilter($v){
		if($v > 1){
			return ($v & 1) + 2;
		}

		return $v;
	}

	protected function fillArea(LayerData $data, $x, $z, $width, $height){
		$this->getParent()->fillArea($data, $x - 1, $z - 1, $width + 2, $height + 2);

		$src =& $data->front();
		$dst =& $data->back();
		$parentW = $width + 2;

		for($row = 0; $row < $height; ++$row){
			$srcRow = ($row + 1) * $parentW;
			for($col = 0; $col < $width; ++$col){
				$idx = $srcRow + $col + 1;

				$c = $this->riverFilter($src[$idx]);
				$e = $this->riverFilter($src[$idx + 1]);
				$w = $this->riverFilter($src[$idx - 1]);
				$n = $this->riverFilter($src[$idx - $parentW]);
				$s = $this->riverFilter($src[$idx + $parentW]);

				if($c === $n and $c === $e and $c === $s and $c === $w){
					$dst[$col + $row * $width] = -1; // no river
				}else{
					$dst[$col + $row * $width] = Biome::RIVER;
				}
			}
		}

		$data->swap();
	}
}
