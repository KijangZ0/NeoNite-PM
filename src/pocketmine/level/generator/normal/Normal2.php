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
 * Normal2 - a faithful PHP port of the MCPE 0.14.3 overworld generator.
 *
 * Everything below follows the Ghidra reconstruction of
 * libminecraftpe.so wherever the code was available:
 *
 *   biome layout:  BiomeSource + the 20 layers (this chain replaces the
 *                 old temperature/rainfall noise with the real 0.14.3
 *                 biome map - see generator/biome/layer/*)
 *   biome data:   Biome registry (initBiomes), including all mutated
 *                 variants used by RegionHillsLayer
 *   surface:      Biome::buildSurfaceAtDefault - addr 0x005979e8
 *                 (grass/sand/filler, gravel below deep floors, the
 *                 sand->sandstone thickening rule, underwater clay/gravel
 *                 by temperature, PE bedrock)
 *   decoration:   BiomeDecorator::decorateOres - addr 0x0059bef0 (exact
 *                 vein counts and depth spans) plus per-biome decorate()
 *                 structure
 *   noise:        ImprovedNoise / SimplexNoise / PerlinSimplexNoise ports
 *                 (the RandomLevelSource chunk shaper itself was not
 *                 recovered, so the terrain shaping is rebuilt on top of
 *                 the reconstructed noise classes and the biome depth
 *                 and scale values of the 0.14.3 registry)
 *
 * Options (world generator preset):
 *   "generatorType": 0 = "Overworld" (default), 1 = "Legacy" - the
 *   GeneratorType value Dimension::_createGenerator passes down to the
 *   biome layers (bigger biomes + roofed forest + swamp conversions).
 *
*/

namespace pocketmine\level\generator\normal;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\biome\Biome;
use pocketmine\level\generator\biome\layer\BiomeSource;
use pocketmine\level\generator\Generator;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\ImprovedNoise;
use pocketmine\level\generator\mcpe\MTRandom;
use pocketmine\level\generator\mcpe\PerlinNoise;
use pocketmine\level\generator\mcpe\PerlinSimplexNoise as McpePerlinSimplexNoise;
use pocketmine\level\generator\mcpe\BiomeDecorator as McpeBiomeDecorator;
use pocketmine\level\generator\mcpe\MTRandomCompat;
use pocketmine\level\generator\mcpe\object\LakeFeature;
use pocketmine\level\generator\mcpe\object\LargeCaveFeature;
use pocketmine\math\Vector3;
use pocketmine\utils\Random;

class Normal2 extends Generator{

        const NAME = "normal2";

        /** water surface at y = 62 (players stand on shore at 63), like 0.14.3 */
        const SEA_LEVEL = 63;
        const WATER_TOP = 62;

        /** @var ChunkManager */
        private $level;
        /** @var Random */
        private $random;
        /**
         * GeneratorType for the biome layer chain. DEFAULT 1 - the chain
         * with zoomCount 4 (bigger biomes), roofed forest in the medium
         * vector and the swamp conversions in BiomeEdgeLayer.
         *
         * Dimension::_createGenerator (0x00632da4) INVERTS the level.dat
         * generator value: an INFINITE world (LevelData::getGenerator()==0,
         * the default) passes bool 1 to RandomLevelSource, which passes it
         * on as the BiomeSource chain type. Only the finite "old" worlds
         * (getGenerator()==1) run the zoomCount-2 chain. Verified against
         * vanilla: seed 999 spawns at (60, 8) on Plains exactly like the
         * real 0.14.3 with type 1.
         *
         * @var int
         */
        private $generatorType = 1;

        /** @var BiomeSource */
        private $biomeSource;

        /*
         * The seven noise stacks of RandomLevelSource (ctor addr
         * 0x00624c24), all fed by ONE MT19937 seeded with the 32-bit
         * level seed, in construction order:
         *
         *   +0x20  PerlinNoise(16, 0)     main noise A
         *   +0x24  PerlinNoise(16, 0)     main noise B
         *   +0x28  PerlinNoise(8, 0)      detail blend factor
         *   +0x2c  PerlinSimplexNoise(4)  surface noise
         *   +0x30  PerlinNoise(10, 0)
         *   +0x34  PerlinNoise(16, 0)     surface scale noise
         *   +0x38  PerlinNoise(8, 0)
         *
         * Each octave consumes 259 genrand_int32() draws, so the stream
         * position of every stack depends on all the previous ones.
         */
        /** @var \pocketmine\level\generator\mcpe\PerlinNoise */
        private $noiseMin;
        /** @var \pocketmine\level\generator\mcpe\PerlinNoise */
        private $noiseExtra;
        /** @var \pocketmine\level\generator\mcpe\PerlinNoise */
        private $noiseDetail;
        /** @var McpePerlinSimplexNoise */
        private $noiseSurface;
        /** @var \pocketmine\level\generator\mcpe\PerlinNoise */
        private $noise10;
        /** @var \pocketmine\level\generator\mcpe\PerlinNoise */
        private $noiseSurfaceScale;
        /** @var \pocketmine\level\generator\mcpe\PerlinNoise */
        private $noise8;

        /**
         * The 5x5 biome weight kernel stored by the ctor at 0x3c..0x9c
         * (byte offsets), as float32 bit patterns. getHeights reads the
         * central 3x3 of this symmetric kernel.
         */
        private static $kernelBits = [
                0x405f7f69, 0x408c544c, 0x409c24de, 0x408c544c, 0x405f7f69,  // row 0
                0x408c544c, 0x40d7be73, 0x41120f31, 0x40d7be73, 0x408c544c,  // row 1
                0x409c24de, 0x41120f31, 0x41b2e2ac, 0x41120f31, 0x409c24de,  // row 2
                0x408c544c, 0x40d7be73, 0x41120f31, 0x40d7be73, 0x408c544c,  // row 3
                0x405f7f69, 0x408c544c, 0x409c24de, 0x408c544c, 0x405f7f69,  // row 4
        ];

        /** @var float[] kernel row 1 (the z-1 row weights, k = 0..2) */
        private static $rowA = null;
        /** @var float[] kernel row 2 (the z row weights) */
        private static $rowB = null;
        /** @var float[] kernel row 3 (the z+1 row weights) */
        private static $rowC = null;

        /** @var int[] ore definition table (see populateChunk) */
        private static $ores = null;

        /**
         * @param array $options ["generatorType" => 0|1] overrides the
         *                        chain type (default 1 = vanilla infinite
         *                        worlds; 0 = the zoomCount-2 chain used by
         *                        0.14.3 finite "old" worlds)
         */
        public function __construct(array $options = []){
                if(isset($options["generatorType"])){
                        $this->generatorType = (int) $options["generatorType"];
                }
        }

        public function getName() : string{
                return self::NAME;
        }

        public function getWaterHeight() : int{
                return self::WATER_TOP;
        }

        public function getSettings(){
                return ["generatorType" => $this->generatorType];
        }

        /**
         * RandomLevelSource::RandomLevelSource(Level*, Dimension*, uint, bool)
         * - addr 0x00624c24: builds the biome source chain and the seven
         * noise stacks from the 32-bit level seed.
         *
         * @param ChunkManager $level
         * @param Random       $random
         */
        public function init(ChunkManager $level, Random $random){
                $this->level = $level;
                $this->random = $random;

                $seed32 = (int) ($level->getSeed() & 0xFFFFFFFF);
                Biome::init();
                $this->biomeSource = new BiomeSource($seed32, $this->generatorType);

                $random = new MTRandom($seed32);
                $this->noiseMin           = new PerlinNoise($random, 16, 0);
                $this->noiseExtra         = new PerlinNoise($random, 16, 0);
                $this->noiseDetail        = new PerlinNoise($random, 8, 0);
                $this->noiseSurface       = new McpePerlinSimplexNoise($random, 4);
                $this->noise10            = new PerlinNoise($random, 10, 0);
                $this->noiseSurfaceScale  = new PerlinNoise($random, 16, 0);
                $this->noise8             = new PerlinNoise($random, 8, 0);

                if(self::$rowA === null){
                        self::$rowA = [F32::fromBits(self::$kernelBits[6]), F32::fromBits(self::$kernelBits[7]), F32::fromBits(self::$kernelBits[8])];
                        self::$rowB = [F32::fromBits(self::$kernelBits[11]), F32::fromBits(self::$kernelBits[12]), F32::fromBits(self::$kernelBits[13])];
                        self::$rowC = [F32::fromBits(self::$kernelBits[16]), F32::fromBits(self::$kernelBits[17]), F32::fromBits(self::$kernelBits[18])];
                }
        }

        /**
         * BiomeSource::fillBiomeData - the 16x16 block biome array from the
         * 1:1 (VoronoiZoom) layer, written with the reconstructed 0.14.3
         * biome colours (the old generator computed the colours from
         * temperature/rainfall; 0.14.3 sends fixed per-biome colours).
         *
         * @param int $chunkX
         * @param int $chunkZ
         *
         * @return int[] 256 biome ids
         */
        public function getChunkBiomes($chunkX, $chunkZ){
                return $this->biomeSource->getChunkBiomes($chunkX, $chunkZ);
        }

        /**
         * RandomLevelSource::loadChunk(LevelChunk&) - addr 0x00636c5c:
         *   fillBiomeData -> prepareHeights -> buildSurfaces.
         *
         * No per-chunk RNG happens in the first two stages (the noise is
         * purely position-seeded); buildSurfaces seeds an MT19937 with
         *   chunkX * 0x14609048 + chunkZ * 0x7ebe2d5   (32-bit wrap)
         * exactly like the original loadChunk.
         *
         * @param int $chunkX
         * @param int $chunkZ
         */
        public function generateChunk($chunkX, $chunkZ){
                $chunk = $this->level->getChunk($chunkX, $chunkZ);

                /* BiomeSource::fillBiomeData(chunk, minBlockX, minBlockZ) - addr 0x0059765c */
                $biomeIds = $this->biomeSource->getChunkBiomes($chunkX, $chunkZ);
                for($z = 0; $z < 16; ++$z){
                        for($x = 0; $x < 16; ++$x){
                                $id = $biomeIds[$z * 16 + $x];
                                $chunk->setBiomeId($x, $z, $id);
                                $color = Biome::getBiome($id)->getColor();
                                $chunk->setBiomeColor($x, $z, ($color >> 16) & 0xff, ($color >> 8) & 0xff, $color & 0xff);
                        }
                }

                /*
                 * BiomeSource::fillRawBiomeData(Biome**, x*4-2, z*4-2) -
                 * addr 0x00597724: the 10x10 1:4-scale biome grid the
                 * height shaping reads its 3x3 neighbourhoods from
                 * (row-major [z*10 + x]).
                 */
                $rawBiomes = $this->biomeSource->getRawBiomes(($chunkX << 4) - 8, ($chunkZ << 4) - 8);

                /* RandomLevelSource::getHeights + prepareHeights */
                $heights = array_fill(0, 425, 0.0);
                $this->fillHeights($heights, $rawBiomes, $chunkX * 4, $chunkZ * 4);
                $this->prepareHeights($chunk, $heights);

                /* RandomLevelSource::buildSurfaces (also places bedrock) */
                $this->buildSurfaces($chunk, $chunkX, $chunkZ);

                /*
                 * RandomLevelSource::loadChunk tail: LargeFeature::apply
                 * (ThreadData+0x220c = LargeCaveFeature, vtable
                 * 0x729100) when the ctor flag == 0 - the INFINITE
                 * worlds (level.dat Generator 1).  The cave feature
                 * seeds itself from the level seed (the BiomeSource
                 * +0x30 seed) with the A/B scramble and re-seeds a
                 * local random PER REGION CELL (17x17 chunk cells
                 * around this chunk), so it never touches - and never
                 * desyncs - the terrain or decorate streams.
                 */
                if($this->generatorType !== 0){
                        $cave = new LargeCaveFeature($this->level->getSeed());
                        $caveRandom = new MTRandomCompat(0);
                        $cave->applyToChunk($this->level, $caveRandom, $chunkX, $chunkZ);
                }
        }

        /**
         * RandomLevelSource::getHeights - addr 0x00606940.
         *
         * Produces the 5 x 5 x 17 density map (x-major [x*85 + z*17 + y])
         * from four noise regions and the 3x3 biome neighbourhood:
         *
         *   +0x34 PerlinNoise(16)  sampled (x, z) 5x5      scale (200, 200)
         *   +0x28 PerlinNoise(8)   sampled (x, 0, z) 5x17x5 scale (8.55515, 4.277575, 8.55515)
         *   +0x20 PerlinNoise(16)  sampled (x, 0, z) 5x17x5 scale (684.412, 855.515, 684.412)
         *   +0x24 PerlinNoise(16)  sampled (x, 0, z) 5x17x5 scale (S, S, S), S = 0x442B1A5E
         *
         * Then per (x, z) node:
         *   - 3x3 biome cells centred on the node's own cell, weights
         *     kernel/(height + 2) with the >own-height rows halved,
         *     accumulated into heightAvg and variationAvg
         *   - surface scale S from the 2D noise (clamped, folded),
         *   - shaped(y) = 12 / (0.9*variationAvg + 0.1) *
         *       (y + (-8.5 - ((4*heightAvg - 1)*0.125 + 0.2*S) * 4.25))
         *   - density(y) = lerp(noiseA, noiseB, t) - shaped(y), *4 if negative,
         *     y = 14..16 fade linearly toward -10.
         *
         * @param float[] $heights    out: 425 densities
         * @param int[]   $rawBiomes  10x10 biome grid (1:4 scale)
         * @param int     $x          chunkX * 4
         * @param int     $z          chunkZ * 4
         */
        private function fillHeights(array &$heights, array $rawBiomes, $x, $z){
                $fx = F32::i2f($x);
                $fz = F32::i2f($z);

                $noiseA = array_fill(0, 25, 0.0);
                $this->noiseSurfaceScale->getRegion2D($noiseA, $fx, $fz, 5, 5, 200.0, 200.0);

                $noise3 = array_fill(0, 425, 0.0);
                $this->noiseDetail->getRegion3D($noise3, $fx, 0.0, $fz, 5, 17, 5,
                        F32::f32(8.55515), F32::f32(4.277575), F32::f32(8.55515));

                $noise1 = array_fill(0, 425, 0.0);
                $this->noiseMin->getRegion3D($noise1, $fx, 0.0, $fz, 5, 17, 5,
                        F32::f32(684.412), F32::f32(855.515), F32::f32(684.412));

                $sScale = F32::fromBits(0x442b1a5e);
                $noise2 = array_fill(0, 425, 0.0);
                $this->noiseExtra->getRegion3D($noise2, $fx, 0.0, $fz, 5, 17, 5, $sScale, $sScale, $sScale);

                $rowA = self::$rowA;
                $rowB = self::$rowB;
                $rowC = self::$rowC;

                for($xn = 0; $xn < 5; ++$xn){
                        for($zn = 0; $zn < 5; ++$zn){
                                /*
                                 * 3x3 biome neighbourhood: cells (xn+1..3, zn+1..3)
                                 * of the 10x10 grid, own cell (xn+2, zn+2).
                                 */
                                $sumH = 0.0;
                                $sumW = 0.0;
                                $sumV = 0.0;

                                $ownH = Biome::getBiome($rawBiomes[($zn + 2) * 10 + ($xn + 2)])->getDepth();

                                for($k = 0; $k < 3; ++$k){
                                        $bA = Biome::getBiome($rawBiomes[($zn + 1) * 10 + ($xn + 1 + $k)]);
                                        $bB = Biome::getBiome($rawBiomes[($zn + 2) * 10 + ($xn + 1 + $k)]);
                                        $bC = Biome::getBiome($rawBiomes[($zn + 3) * 10 + ($xn + 1 + $k)]);

                                        $hA = $bA->getDepth();
                                        $hB = $bB->getDepth();
                                        $hC = $bC->getDepth();

                                        $wA = F32::f32($rowA[$k] / F32::f32($hA + 2.0));
                                        $wB = F32::f32($rowB[$k] / F32::f32($hB + 2.0));
                                        $wC = F32::f32($rowC[$k] / F32::f32($hC + 2.0));

                                        if($ownH < $hA){
                                                $wA = F32::f32($wA * 0.5);
                                        }
                                        if($ownH < $hB){
                                                $wB = F32::f32($wB * 0.5);
                                        }
                                        if($ownH < $hC){
                                                $wC = F32::f32($wC * 0.5);
                                        }

                                        /* ((wA*hA) + (wB*hB)) + (wC*hC) */
                                        $sumH = F32::f32($sumH + F32::f32($wA * $hA));
                                        $sumH = F32::f32($sumH + F32::f32($wB * $hB));
                                        $sumH = F32::f32($sumH + F32::f32($wC * $hC));

                                        /* ((sumW + wB) + wA) + wC - the game's order */
                                        $sumW = F32::f32($sumW + $wB);
                                        $sumW = F32::f32($sumW + $wA);
                                        $sumW = F32::f32($sumW + $wC);

                                        $vA = $bA->getScale();
                                        $vB = $bB->getScale();
                                        $vC = $bC->getScale();
                                        $sumV = F32::f32($sumV + F32::f32($wA * $vA));
                                        $sumV = F32::f32($sumV + F32::f32($wB * $vB));
                                        $sumV = F32::f32($sumV + F32::f32($wC * $vC));
                                }

                                $heightAvg = F32::f32($sumH / $sumW);
                                $variationAvg = F32::f32($sumV / $sumW);

                                /* surface scale S */
                                $s = $noiseA[$xn * 5 + $zn];
                                $s = F32::f32($s * 0.000125);
                                if($s < 0.0){
                                        $s = F32::f32(-(F32::f32($s * 0.3)));
                                }
                                $s = F32::f32(F32::f32($s * 3.0) - 2.0);
                                if($s < 0.0){
                                        $s = F32::f32($s * 0.5);
                                        if($s < -1.0){
                                                $s = -1.0;
                                        }
                                        $s = F32::f32($s * 0.35714287);
                                }else{
                                        if($s > 1.0){
                                                $s = 1.0;
                                        }
                                        $s = F32::f32($s * 0.125);
                                }

                                $c12 = F32::f32(12.0 / F32::f32(F32::f32($variationAvg * 0.9) + 0.1));
                                $hh = F32::f32(F32::f32(F32::f32($heightAvg * 4.0) - 1.0) * 0.125);
                                $hh = F32::f32($hh + F32::f32($s * 0.2));
                                /*
                                 * Ghidra: -8.5 - (((heightAvg*4) - 1)
                                 * *0.125 + s*0.2) * 4.25 - the 4.25
                                 * multiplies the bracket ONLY, it is
                                 * NOT applied to the -8.5. Applying it
                                 * to the whole expression pushed the
                                 * zero-crossing of the shaped term from
                                 * y~8 (= sea level 64) down to y~-36,
                                 * making the density positive at every
                                 * node and the entire world solid stone
                                 * from y=0 to y=127 (the flat-terrain
                                 * regression).
                                 */
                                $shapedBase = F32::f32(-8.5 - F32::f32($hh * 4.25));

                                $nIdx = ($xn * 5 + $zn) * 17;
                                $hIdx = $xn * 85 + $zn * 17;

                                for($y = 0; $y < 17; ++$y){
                                        $n3 = $noise3[$nIdx + $y];
                                        $n1 = $noise1[$nIdx + $y];
                                        $n2 = $noise2[$nIdx + $y];

                                        $t = F32::f32(F32::f32(F32::f32($n3 * 0.1) + 1.0) * 0.5);
                                        $a = F32::f32($n1 * 0.00390625);
                                        $b = F32::f32($n2 * 0.001953125);

                                        if($t >= 0.0){
                                                $d = ($t < 1.0) ? F32::f32($a + F32::f32($b - $a) * $t) : $b;
                                        }else{
                                                $d = $a;
                                        }

                                        /*
                                         * The *4 (0x00606940) applies to the
                                         * SHAPED term while it is negative -
                                         * before d is subtracted - not to the
                                         * finished density. This makes the
                                         * density 4x steeper below the
                                         * terrain base, exactly like the
                                         * original: shaping the world floor
                                         * instead of flattening everything.
                                         */
                                        $shaped = F32::f32($c12 * F32::f32(F32::i2f($y) + $shapedBase));
                                        if($shaped < 0.0){
                                                $shaped = F32::f32($shaped * 4.0);
                                        }
                                        $density = F32::f32($d - $shaped);

                                        if($y < 14){
                                                $heights[$hIdx + $y] = $density;
                                        }else{
                                                $tt = F32::f32(F32::i2f($y - 13) * 0.33333334);
                                                $heights[$hIdx + $y] = F32::f32(
                                                        F32::f32($tt * -10.0) +
                                                        F32::f32($density * F32::f32(1.0 - $tt))
                                                );
                                        }
                                }
                        }
                }
        }

        /**
         * RandomLevelSource::prepareHeights - addr 0x00636850.
         *
         * Trilinear expansion of the 5x5x17 density map to 16x16x128
         * blocks, in the exact operation order of the ARM loop nest:
         * per y-slab the four corner columns are y-lerped in 8 steps,
         * per y-sub the A/B columns are z-lerped in 4 quarter steps
         * (delta), and each step writes 4 x-blocks at z, z+1, z+2, z+3
         * with densities d, d+delta, d+2*delta, d+3*delta.
         *
         * density > 0 -> stone, else water below y = 63 and air above.
         * No bedrock here - that comes from buildSurfaces.
         *
         * @param \pocketmine\level\format\FullChunk $chunk
         * @param float[] $heights 425 densities (x*85 + z*17 + y)
         */
        private function prepareHeights($chunk, array $heights){
                for($xq = 0; $xq < 4; ++$xq){
                        $colA = $xq * 85;
                        $colC = ($xq + 1) * 85;
                        for($zq = 0; $zq < 4; ++$zq){
                                $iA = $colA + $zq * 17;
                                $iB = $iA + 17;
                                $iC = $colC + $zq * 17;
                                $iD = $iC + 17;

                                $bx = $xq * 4;
                                $bz = $zq * 4;

                                for($yn = 0; $yn < 16; ++$yn){
                                        $a0 = $heights[$iA + $yn];
                                        $b0 = $heights[$iB + $yn];
                                        $c0 = $heights[$iC + $yn];
                                        $d0 = $heights[$iD + $yn];

                                        $da = F32::f32($heights[$iA + $yn + 1] - $a0);
                                        $db = F32::f32($heights[$iB + $yn + 1] - $b0);
                                        $dc = F32::f32($heights[$iC + $yn + 1] - $c0);
                                        $dd = F32::f32($heights[$iD + $yn + 1] - $d0);

                                        $va = $a0; $vb = $b0; $vc = $c0; $vd = $d0;

                                        for($ys = 0; $ys < 8; ++$ys){
                                                $y = $yn * 8 + $ys;

                                                $za = $va;
                                                $zb = $vb;

                                                for($xs = 0; $xs < 4; ++$xs){
                                                        $delta = F32::f32(($zb - $za) * 0.25);
                                                        $x = $bx + $xs;

                                                        $dz = $za;
                                                        for($z = 0; $z < 4; ++$z){
                                                                if($dz > 0.0){
                                                                        $chunk->setBlockId($x, $y, $bz + $z, Block::STONE);
                                                                }elseif($y < 63){
                                                                        $chunk->setBlockId($x, $y, $bz + $z, Block::WATER);
                                                                }else{
                                                                        $chunk->setBlockId($x, $y, $bz + $z, Block::AIR);
                                                                }
                                                                $dz = F32::f32($dz + $delta);
                                                        }

                                                        $za = F32::f32($za + F32::f32($vc - $va) * 0.25);
                                                        $zb = F32::f32($zb + F32::f32($vd - $vb) * 0.25);
                                                }

                                                $va = F32::f32($va + F32::f32($da * 0.125));
                                                $vb = F32::f32($vb + F32::f32($db * 0.125));
                                                $vc = F32::f32($vc + F32::f32($dc * 0.125));
                                                $vd = F32::f32($vd + F32::f32($dd * 0.125));
                                        }
                                }
                        }
                }
        }

        /**
         * RandomLevelSource::buildSurfaces - addr 0x00636b7c.
         *
         * The per-chunk Random is seeded (in loadChunk) with
         *   chunkX * 0x14609048 + chunkZ * 0x7ebe2d5   (32-bit wrap)
         * and then the 16x16 PerlinSimplexNoise surface region is
         * sampled at (chunkMin, scale (0.125, 0.125)). Columns are
         * visited x outer / z inner (the draw order of the original).
         *
         * @param \pocketmine\level\format\FullChunk $chunk
         * @param int $chunkX
         * @param int $chunkZ
         */
        private function buildSurfaces($chunk, $chunkX, $chunkZ){
                $random = new MTRandom(0);
                $random->setSeed(
                        MTRandom::mul32($chunkX, 0x14609048)
                        + MTRandom::mul32($chunkZ, 0x7ebe2d5)
                );

                $blockX = $chunkX << 4;
                $blockZ = $chunkZ << 4;

                $noise = array_fill(0, 256, 0.0);
                $this->noiseSurface->getRegion2D(
                        $noise, F32::i2f($blockX), F32::i2f($blockZ),
                        16, 16, 0.125, 0.125, 1.0, 0.5
                );

                for($x = 0; $x < 16; ++$x){
                        for($z = 0; $z < 16; ++$z){
                                $biome = Biome::getBiome($chunk->getBiomeId($x, $z));
                                $this->buildSurfaceAt($chunk, $blockX + $x, $blockZ + $z, $biome, $random, $noise[$x + ($z << 4)], $blockX + $x, $blockZ + $z);
                        }
                }
        }

        /**
         * Biome::buildSurfaceAt + _placeBedrock - addr 0x00597ca0 / 0x00597870.
         *
         * Draw order per column: one genrand for the surface depth, one
         * for the bedrock thickness ((r & 3) + 2 layers), then the
         * top-down stone scan (one more genrand per sand->sandstone
         * switch). Bedrock is placed first, and the scan stops at it.
         *
         * @param \pocketmine\level\format\FullChunk $chunk
         * @param int      $x
         * @param int      $z
         * @param Biome    $biome
         * @param MTRandom $random
         * @param float    $noiseVal
         */
        private function buildSurfaceAt($chunk, $x, $z, Biome $biome, MTRandom $random, $noiseVal, $wx = null, $wz = null){
                $lx = $x;
                $lz = $z;
                if($wx !== null){
                        $lx = $x & 15;
                        $lz = $z & 15;
                }

                /*
                 * SwampBiome::buildSurfaceAt - addr 0x0059d668: the swamp
                 * pools. The biome noise (seed 0x929) sampled at
                 * (pos.x * 0.25, pos.z * 0.25) decides per column: when the
                 * water surface noise > 0 and the terrain top is exactly at
                 * y = 62, the block becomes still water (a shallow pool) and
                 * the milder band (noise < 0.12) gets a lily pad on top.
                 */
                $baseId = $biome->getBaseId() !== -1 ? $biome->getBaseId() : $biome->getId();
                if($baseId === Biome::SWAMP and $wx !== null){
                        $n = \pocketmine\level\generator\mcpe\FoliageColor::biomeNoise()->getValue2D(
                                F32::f32($wx * 0.25), F32::f32($wz * 0.25));

                        if($n > 0.0){
                                /* walk down to the terrain top */
                                $topY = 127;
                                while($topY > 0 and $chunk->getBlockId($lx, $topY, $lz) === Block::AIR){
                                        --$topY;
                                }

                                if($topY === 62){
                                        $blockAt62 = $chunk->getBlockId($lx, 62, $lz);
                                        if($blockAt62 !== Block::STILL_WATER and $blockAt62 !== Block::WATER){
                                                /* the shallow pool */
                                                $chunk->setBlockId($lx, 62, $lz, Block::WATER);

                                                if($n < 0.12 and $chunk->getBlockId($lx, 63, $lz) === Block::AIR){
                                                        /* the lily pad */
                                                        $chunk->setBlockId($lx, 63, $lz, Block::LILY_PAD);
                                                }
                                        }
                                }
                        }
                }

                $rand01 = F32::f32((float) $random->genrandInt32() * 2.3283064365386963e-10);
                $depth = (int) F32::f32(F32::f32(F32::f32($noiseVal * 0.33333334) + 3.0) + F32::f32($rand01 * 0.25));

                /* Biome::_placeBedrock - addr 0x00597870 */
                $thickness = ($random->genrandInt32() & 3) + 2;
                for($y = 0; $y < $thickness; ++$y){
                        $chunk->setBlockId($lx, $y, $lz, Block::BEDROCK);
                }

                $top = $biome->getTopBlock();
                $topData = $biome->getTopBlockData();
                $filler = $biome->getFillerBlock();
                $fillerData = $biome->getFillerBlockData();

                /* mesa banding is kept from the first reconstruction pass */
                $isMesa = $biome->getBiomeType() === Biome::TYPE_MESA;

                $remaining = -1;
                for($y = 127; $y >= 1; --$y){
                        $block = $chunk->getBlockId($lx, $y, $lz);

                        if($block === Block::BEDROCK){
                                return;
                        }

                        if($block === Block::AIR){
                                $remaining = -1;
                                continue;
                        }

                        if($block !== Block::STONE){
                                continue;
                        }

                        if($remaining === -1){
                                if($depth < 1){
                                        $curTop = Block::AIR;
                                        $curTopData = 0;
                                }else{
                                        $curTop = $top;
                                        $curTopData = $topData;
                                }

                                /* underwater floor without a real top: gravel in cold, else clay */
                                if($y < 63 and $curTop === Block::AIR){
                                        $curTop = $biome->getTemperature() < 0.15 ? Block::GRAVEL : Block::CLAY_BLOCK;
                                        $curTopData = 0;
                                }

                                $remaining = $depth;

                                if($isMesa){
                                        $band = ($y + (int) floor($this->noiseSurface->getValue2D($x * 0.0625, $z * 0.0625) * 2.0)) % 52;
                                        $curTop = Block::HARDENED_CLAY;
                                        $curTopData = ($band < 1) ? 0 : 14;
                                        $filler = Block::HARDENED_CLAY;
                                        $fillerData = ($band < 4) ? 14 : 0;
                                }

                                if($y < 62){
                                        if($y < 56 - $depth){
                                                $filler = Block::STONE;
                                                $fillerData = 0;
                                                $chunk->setBlockId($lx, $y, $lz, Block::GRAVEL);
                                        }else{
                                                $chunk->setBlockId($lx, $y, $lz, $filler);
                                                $chunk->setBlockData($lx, $y, $lz, $fillerData);
                                        }
                                }else{
                                        $chunk->setBlockId($lx, $y, $lz, $curTop);
                                        $chunk->setBlockData($lx, $y, $lz, $curTopData);
                                }
                        }elseif($remaining > 0){
                                $chunk->setBlockId($lx, $y, $lz, $filler);
                                $chunk->setBlockData($lx, $y, $lz, $fillerData);

                                if($remaining - 1 === 0 and $filler === Block::SAND){
                                        $r = $random->genrandInt32() & 3;
                                        if($y > 62){
                                                $r += $y - 63;
                                        }
                                        $filler = Block::SANDSTONE;
                                        $fillerData = 0;
                                        $remaining = $r;
                                }else{
                                        --$remaining;
                                }
                        }
                }
        }

        /**
         * RandomLevelSource::postProcess (decoration) - addr 0x00644528.
         *
         * The chunk Random is seeded with the vanilla scramble
         *
         *   worldSeed ^ (chunkX * A + chunkZ * B),
         *   A = (mt1 >> 2) * 2 + 1, B = (mt2 >> 2) * 2 + 1,
         *   mt1/mt2 = the first two genrand draws of MT19937(worldSeed)
         *
         * and vanilla re-seeds with the SAME value right before the biome
         * decorate (so the decoration stream never depends on the lakes or
         * monster rooms that ran before it). The port:
         *   1. water/lava lakes (LakeFeature) on the pre-decorate stream,
         *   2. the freeze pass (ice on still water in freezing biomes),
         *   3. re-seed -> the full BiomeDecorator port (per-biome features
         *      with the exact draw order of the original) which ends with
         *      the FoliageColor per-column biome colour blend.
         *
         * The 0.14.3 structure features (villages, strongholds, scattered
         * features, monster rooms) and the LargeCaveFeature are not ported
         * yet; they run on their own re-seeded randoms in postProcess, so
         * leaving them out does not change the decoration stream.
         *
         * @param int $chunkX
         * @param int $chunkZ
         */
        public function populateChunk($chunkX, $chunkZ){
                $seed32 = (int) ($this->level->getSeed() & 0xFFFFFFFF);

                $mixer = new MTRandom($seed32);
                $r1 = $mixer->genrandInt32();
                $r2 = $mixer->genrandInt32();

                $mix = MTRandom::mul32(($r1 >> 2) * 2, $chunkX) + $chunkX
                     + MTRandom::mul32(($r2 >> 2) * 2, $chunkZ) + $chunkZ;
                $chunkSeed = ($seed32 ^ ($mix & 0xFFFFFFFF)) & 0xFFFFFFFF;

                $random = new MTRandomCompat($chunkSeed);

                $baseX = $chunkX << 4;
                $baseZ = $chunkZ << 4;

                /* the biome at the chunk's max corner (the 1:1 map), like
                 * the desktop "pos.add(16, 0, 16)" rule */
                $cornerId = $this->biomeSource->getBiome($baseX + 16, $baseZ + 16);
                $baseCorner = $cornerId;
                $corner = Biome::getBiome($cornerId);
                if($corner !== null and $corner->getBaseId() !== -1){
                        $baseCorner = $corner->getBaseId();
                }

                /*
                 * RandomLevelSource::postProcess - the lakes
                 * (postProcess ~0x00654c20).  The biome of the chunk's
                 * max corner is compared by its OWN id (piVar8[0x25] ==
                 * desert->id), so mutated desert does NOT take the
                 * desert branch - unlike the decorate profile, no
                 * getBaseBiomeID resolution happens here.
                 *
                 * The +0x18 ctor flag (0 in INFINITE worlds - the
                 * level.dat Generator 1 path, cf. MakeInfiniteScreen;
                 * 1 in the old/finite Generator 0 worlds) gates the
                 * branches:
                 *   - flag == 0 (infinite): the 1-in-8 LAVA lake roll,
                 *     and water lakes at ANY y
                 *   - flag == 1 (old): no lava lakes, water only y > 59
                 * Normal2's layer-chain type 1 (the default) is the
                 * infinite chain -> flag 0.
                 */
                $flag = ($this->generatorType === 0) ? 1 : 0;
                if($cornerId === Biome::DESERT or $cornerId === Biome::DESERT_HILLS
                                or ($random->genrandInt32() & 3) !== 0){
                        if($flag === 0
                                        and ($random->genrandInt32() & 7) === 0){
                                /* the lava lake roll */
                                $xSeed = $random->genrandInt32();
                                $spanSeed = $random->genrandInt32();
                                $yNum = $random->genrandInt32();
                                $y = $yNum % (($spanSeed % 120) + 8);
                                $zSeed = $random->genrandInt32();
                                if($y > 0x3B and ($y < 0x40 or $random->genrandInt32() % 10 === 0)){
                                        $x = $baseX + ($xSeed % 9) + 3;
                                        $z = $baseZ + ($zSeed % 9) + 3;
                                        $lake = new LakeFeature(Block::LAVA);
                                        $lake->place($this->level, $random, $x, $y, $z);
                                }
                        }
                }else{
                        /* water lake roll: x-seed, y, z-seed in that order */
                        $xSeed = $random->genrandInt32();
                        $yRaw = $random->genrandInt32();
                        $zSeed = $random->genrandInt32();
                        $y = $yRaw & 0x7F;
                        if($y > 0x3B or $flag === 0){
                                $x = $baseX + ($xSeed % 9) + 3;
                                $z = $baseZ + ($zSeed % 9) + 3;
                                $lake = new LakeFeature(Block::WATER);
                                $lake->place($this->level, $random, $x, $y, $z);
                        }
                }

                /* the freeze pass: ice on top of still water in freezing biomes */
                $chunk = $this->level->getChunk($chunkX, $chunkZ);
                if($chunk !== null){
                        for($z = 0; $z < 16; ++$z){
                                for($x = 0; $x < 16; ++$x){
                                        $biome = Biome::getBiome($chunk->getBiomeId($x, $z));
                                        if($biome === null or !$biome->isSnowCovered()){
                                                continue;
                                        }
                                        for($y = 127; $y > 0; --$y){
                                                $id = $chunk->getBlockId($x, $y, $z);
                                                if($id === Block::AIR){
                                                        continue;
                                                }
                                                if($id === Block::STILL_WATER or $id === Block::WATER){
                                                        $chunk->setBlockId($x, $y, $z, Block::ICE);
                                                }
                                                break;
                                        }
                                }
                        }
                }

                /*
                 * The re-seed before the biome decorate (postProcess draws
                 * A/B from MT(worldSeed) again - the same values - so the
                 * decoration seed equals the chunk seed above) and the
                 * decoration itself: the BiomeDecorator port.
                 */
                $random = new MTRandomCompat($chunkSeed);

                /*
                 * the decorate bool flag: the ctor generator type bool
                 * (1 = infinite overworld, 0 = legacy "old" worlds)
                 */
                $decorator = new McpeBiomeDecorator($this->biomeSource, $this->generatorType === 0);
                $decorator->populate($this->level, $random, $chunkX, $chunkZ, $seed32);
        }

        /*
         * LakeFeature is now the faithful port in
         * generator/mcpe/object/LakeFeature.php (walk-down center,
         * validation pass, lava-only stone crust) - it replaced the
         * old hand-rolled placeLake() that carved floating
         * water/sphere artifacts.
         */


        /**
         * Spawn position: LevelData(LevelSettings) builds a temporary
         * BiomeSource from the seed and asks it for
         * BiomeSource::getSpawnPosition (addr 0x00581a2c) - the 10x10
         * 1:4-layer scan for a cell whose 3x3 neighbourhood is all
         * spawn-biome, retried along +x in 40-block steps (seed 999 in
         * vanilla lands at x=60, z=8).
         *
         * @return Vector3
         */
        public function getSpawn(){
                $pos = $this->biomeSource->getSpawnPosition();

                return new Vector3($pos[0] + 0.5, 128, $pos[2] + 0.5);
        }

        /**
         * @return BiomeSource
         */
        public function getBiomeSource(){
                return $this->biomeSource;
        }
}
