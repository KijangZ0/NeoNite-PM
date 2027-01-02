<?php

/*
 * MCPE 0.14.3 PerlinSimplexNoise (octave noise wrapper).
 * Reconstructed from libminecraftpe.so:
 *   PerlinSimplexNoise::_init(Random&)   - addr 0x00624b60
 *   PerlinSimplexNoise::getValue(Vec3)   - addr 0x0061c768
 *   PerlinSimplexNoise::getValue(f, f)   - addr 0x0061c160
 *
 * $levels octaves of SimplexNoise; each octave doubles the frequency and
 * halves the amplitude, and the value is normalised by dividing by the
 * amplitude again (sum = sum_i noise(x/2^i) / (1/2^i) ... as in the
 * decompilation: value += simplex.getValue(pos * amp) / amp; amp *= 0.5).
 *
 */

namespace pocketmine\level\generator\noise;

use pocketmine\utils\Random;

class PerlinSimplexNoise{

	/** @var SimplexNoise[] */
	private $levels = [];
	/** @var int */
	private $highestOctave = 0;

	/**
	 * PerlinSimplexNoise(Random&, int levels) - addr 0x00624c0c
	 *
	 * @param Random $random
	 * @param int    $levels
	 */
	public function __construct(Random $random, $levels){
		$this->highestOctave = $levels;

		for($i = 0; $i < $levels; ++$i){
			$this->levels[] = new SimplexNoise($random);
		}
	}

	/**
	 * @param float $x
	 * @param float $z
	 *
	 * @return float
	 */
	public function noise2D($x, $z){
		return $this->sample2D($x, 0.0, $z, false);
	}

	/**
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 *
	 * @return float
	 */
	public function noise3D($x, $y, $z){
		return $this->sample3D($x, $y, $z);
	}

	/**
	 * PerlinSimplexNoise::getValue(float, float) - addr 0x0061c160
	 *
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 * @param bool  $threeD
	 *
	 * @return float
	 */
	private function sample2D($x, $y, $z, $threeD){
		$total = 0.0;
		$gap = 1.0;

		for($i = 0; $i < $this->highestOctave; ++$i){
			if($threeD){
				$total += $this->levels[$i]->noise3D($x * $gap, $y * $gap, $z * $gap) / $gap;
			}else{
				$total += $this->levels[$i]->noise2D($x * $gap, $y * $gap, $z * $gap) / $gap;
			}
			$gap *= 0.5;
		}

		return $total;
	}

	/**
	 * PerlinSimplexNoise::getValue(Vec3) - addr 0x0061c768
	 *
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 *
	 * @return float
	 */
	private function sample3D($x, $y, $z){
		$total = 0.0;
		$gap = 1.0;

		for($i = 0; $i < $this->highestOctave; ++$i){
			$total += $this->levels[$i]->noise3D($x * $gap, $y * $gap, $z * $gap) / $gap;
			$gap *= 0.5;
		}

		return $total;
	}
}
