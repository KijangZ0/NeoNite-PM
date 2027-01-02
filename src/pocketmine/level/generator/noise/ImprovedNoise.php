<?php

/*
 * MCPE 0.14.3 ImprovedNoise (the gradient noise used by the terrain).
 * Reconstructed from libminecraftpe.so:
 *   ImprovedNoise::_init(Random&)     - addr 0x006038c0
 *   ImprovedNoise::_calcValues(float) - addr 0x00603bd0 (quintic fade)
 *   ImprovedNoise::_grad(int, Vec3)  - addr 0x00603b88
 *
 * Faithful port of the desktop NoiseGeneratorImproved (the PE class is a
 * 1:1 port): 3D gradient noise, gradients built from random unit vectors,
 * permutation table shuffled with the world Random.
 *
 */

namespace pocketmine\level\generator\noise;

use pocketmine\utils\Random;

class ImprovedNoise{

	/** @var float[] */
	private $xCoord = 0.0;
	/** @var float */
	private $yCoord = 0.0;
	/** @var float */
	private $zCoord = 0.0;

	/** @var int[] 512-entry permutation table */
	private $perm = [];

	/**
	 * ImprovedNoise::_init - addr 0x006038c0
	 *
	 * @param Random $random
	 */
	public function __construct(Random $random){
		$this->xCoord = $random->nextFloat() * 256.0;
		$this->yCoord = $random->nextFloat() * 256.0;
		$this->zCoord = $random->nextFloat() * 256.0;

		$this->perm = new \SplFixedArray(512);
		for($i = 0; $i < 256; ++$i){
			$this->perm[$i] = $i;
		}

		for($i = 0; $i < 256; ++$i){
			$j = $random->nextBoundedInt(256 - $i) + $i;
			$k = $this->perm[$i];
			$this->perm[$i] = $this->perm[$j];
			$this->perm[$j] = $k;
			$this->perm[$i + 256] = $this->perm[$i];
		}
	}

	/**
	 * ImprovedNoise::_calcValues - addr 0x00603bd0
	 * Returns [floor(x), x - floor(x), quintic fade weight].
	 *
	 * @param float $x
	 *
	 * @return float[]
	 */
	private function calcValues($x){
		$f = floor($x);
		$i = (int) $f;
		$frac = $x - $f;
		$weight = $frac * $frac * $frac * ($frac * ($frac * 6.0 - 15.0) + 10.0);
		return [$i & 255, $frac, $weight];
	}

	/**
	 * ImprovedNoise::_grad - addr 0x00603b88
	 *
	 * @param int   $h
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 *
	 * @return float
	 */
	private function grad($h, $x, $y, $z){
		$h &= 15;
		$u = $h < 8 ? $x : $y;
		if($h >= 12){
			$v = $x;
		}elseif($h < 4){
			$v = $y;
		}else{
			$v = $z;
		}
		return (($h & 1) === 0 ? $u : -$u) + (($h & 2) === 0 ? $v : -$v);
	}

	/**
	 * The 3D noise value at the given point, range about [-1, 1].
	 *
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 *
	 * @return float
	 */
	public function noise3D($x, $y, $z){
		list($xi, $fx, $u) = $this->calcValues($x);
		list($yi, $fy, $v) = $this->calcValues($y);
		list($zi, $fz, $w) = $this->calcValues($z);

		$x = $this->xCoord;
		$y = $this->yCoord;
		$z = $this->zCoord;

		$a = $this->perm[$xi] + $yi;
		$aa = $this->perm[$a] + $zi;
		$ab = $this->perm[$a + 1] + $zi;
		$b = $this->perm[$xi + 1] + $yi;
		$ba = $this->perm[$b] + $zi;
		$bb = $this->perm[$b + 1] + $zi;

		$k0 = $this->grad($this->perm[$aa], $fx, $fy, $fz);
		$k1 = $this->grad($this->perm[$ba], $fx - 1.0, $fy, $fz);
		$k2 = $this->grad($this->perm[$ab], $fx, $fy - 1.0, $fz);
		$k3 = $this->grad($this->perm[$bb], $fx - 1.0, $fy - 1.0, $fz);
		$k4 = $this->grad($this->perm[$aa + 1], $fx, $fy, $fz - 1.0);
		$k5 = $this->grad($this->perm[$ba + 1], $fx - 1.0, $fy, $fz - 1.0);
		$k6 = $this->grad($this->perm[$ab + 1], $fx, $fy - 1.0, $fz - 1.0);
		$k7 = $this->grad($this->perm[$bb + 1], $fx - 1.0, $fy - 1.0, $fz - 1.0);

		$lerp1 = $k0 + $u * ($k1 - $k0);
		$lerp2 = $k2 + $u * ($k3 - $k2);
		$lerp3 = $k4 + $u * ($k5 - $k4);
		$lerp4 = $k6 + $u * ($k7 - $k6);
		$lerp5 = $lerp1 + $v * ($lerp2 - $lerp1);
		$lerp6 = $lerp3 + $v * ($lerp4 - $lerp3);

		return $lerp5 + $w * ($lerp6 - $lerp5);
	}
}
