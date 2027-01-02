<?php

/*
 * MCPE 0.14.3 biome layer - FuzzyZoomLayer
 * Reconstructed from libminecraftpe.so:
 *   FuzzyZoomLayer::_modeOrRandom - addr 0x0060fecc
 *   FuzzyZoomLayer::zoom          - addr 0x00611130
 *
 * Identical to ZoomLayer, but the center of each 2x2 output square is a
 * plain random pick of the four corners instead of selectModeOrRandom.
 *
 */

namespace pocketmine\level\generator\biome\layer;

class FuzzyZoomLayer extends ZoomLayer{

	/**
	 * FuzzyZoomLayer::zoom(unsigned int, shared_ptr<Layer>&, int) - addr 0x00611130
	 *
	 * @param int   $seed
	 * @param Layer $parent
	 * @param int   $count
	 *
	 * @return Layer
	 */
	public static function zoom($seed, Layer $parent, $count){
		for($i = 0; $i < $count; ++$i){
			$parent = new FuzzyZoomLayer($seed + $i, $parent);
		}

		return $parent;
	}

	/**
	 * FuzzyZoomLayer::_modeOrRandom - addr 0x0060fecc: plain random of the four.
	 *
	 * @param int $nw
	 * @param int $ne
	 * @param int $sw
	 * @param int $se
	 *
	 * @return int
	 */
	protected function selectCenter($nw, $ne, $sw, $se){
		return $this->pickRandom([$nw, $ne, $sw, $se]);
	}
}
