<?php

/*
 * MCPE 0.14.3 biome layer - SmoothLayer
 * Reconstructed from libminecraftpe.so: SmoothLayer::fillArea - addr 0x0060ffe8
 *
 * If W == E the result takes that value; if N == S it takes that value
 * (checked in that order, so N/S wins when both agree); when both axes
 * agree, nextRandom(2) picks between W (0) and N (otherwise). The centre
 * itself is the fallback. initRandom is only consumed when both axes agree.
 *
 */

namespace pocketmine\level\generator\biome\layer;

class SmoothLayer extends Layer{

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
				$n = $src[$idx - $parentW];
				$s = $src[$idx + $parentW];
				$e = $src[$idx + 1];
				$w = $src[$idx - 1];

				$result = $c;
				if($w === $e){
					$result = $w;
				}
				if($n === $s){
					$result = $n;
				}
				if($n === $s and $w === $e){
					$this->initRandom($x + $col, $z + $row);
					$result = ($this->nextRandom(2) === 0) ? $w : $n;
				}

				$dst[$col + $outRow] = $result;
			}
		}

		$data->swap();
	}
}
