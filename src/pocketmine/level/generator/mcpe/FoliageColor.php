<?php

/*
 * FoliageColor - faithful port of MCPE 0.14.3's biome colour maths,
 * reconstructed from libminecraftpe.so:
 *
 *   FoliageColor::_getX(float, float)            addr 0x0052895c
 *   FoliageColor::_getY(float, float)            addr 0x00528984
 *   FoliageColor::getGrassColor(float, float)     addr 0x005289b0
 *   FoliageColor::getGrassColor(BlockSource&,
 *                               BlockPos const&) addr 0x00528c50
 *   FoliageColor::buildGrassColor(BlockPos const&, BlockPos const&,
 *                               BlockSource&, Random&) addr 0x00530ea0
 *   Biome::getGrassColor(BlockPos const&)        addr 0x005977f8
 *   SwampBiome::getGrassColor(BlockPos const&)   (noise override)
 *   MesaBiome::getGrassColor(BlockPos const&)    (constant override)
 *
 * The 0.14.3 client renders grass with the colour the SERVER sends in the
 * per-column biome-colour array of every chunk (LevelChunk::setGrassColor,
 * LevelDB "Data2D" record / FullChunkDataPacket). Vanilla computes those
 * colours with:
 *
 *   1. per-biome temperature/downfall -> a bilinear interpolation of the
 *      four CORNER COLOURS of the desktop grass.png colormap (256x256):
 *        x = saturate_u8((1 - temperature) * 255)     [_getX]
 *        y = saturate_u8((1 - temperature*downfall) * 255)   [PE's variant
 *             of the desktop "adjDownfall = downfall * adjTemp" formula]
 *      corner values extracted from the vanilla colormap texture:
 *        TOP_LEFT     0x47CD33   (hot+wet)
 *        TOP_RIGHT    0xFFFFFF   (cold+wet - the "never sampled" half)
 *        BOTTOM_LEFT  0xBFB755   (hot+dry - the desert corner)
 *        BOTTOM_RIGHT 0x80B497   (cold - the snowy corner)
 *      (verified: desert -> 0xBFB755, snowy biomes -> 0x80B497,
 *       plains -> ~0x9BC160, jungle -> ~0x59C93C, forest -> ~0x79C05A)
 *   2. a 5x5 grid blend (FoliageColor::getGrassColor(BlockSource,BlockPos)):
 *      the BIOME is sampled at (x+i*4, z+j*4) for i,j in -2..2, each sample's
 *      colour is weighted x4 and each channel divided by 96 (25*4=100, so the
 *      result is ~4% brighter than a plain average), channels masked &0xff.
 *   3. per-column noise jitter (buildGrassColor):
 *      delta = (char)(int)((floor(GRASS_NOISE(x,0,z)) - 30) * 0.5)
 *              + (genrand() & 7) - 4        added to R, G and B alike.
 *      The -30 shift is real (measured against a vanilla 0.14.3 screenshot:
 *      plains renders ~ (134,179,78), the blend alone gives ~ (155,193,96)),
 *      it uniformly darkens grass by ~15 per channel; the visible per-block
 *      variation is the (rand & 7) - 4 part.
 *
 * All float arithmetic is float32-exact (F32::f32) like the ARM build.
 */

namespace pocketmine\level\generator\mcpe;

class FoliageColor{

        /** grass colormap corners (hot+wet / cold+wet / hot+dry / cold) */
        const GRASS_TOP_LEFT     = 0x47CD33;
        const GRASS_TOP_RIGHT    = 0xFFFFFF;
        const GRASS_BOTTOM_LEFT  = 0xBFB755;
        const GRASS_BOTTOM_RIGHT = 0x80B497;

        /** foliage (leaf) colormap corners */
        const FOLIAGE_TOP_LEFT     = 0x48B518;
        const FOLIAGE_TOP_RIGHT    = 0x40A31F;
        const FOLIAGE_BOTTOM_LEFT  = 0xB0B57A;
        const FOLIAGE_BOTTOM_RIGHT = 0x5CA765;

        /**
         * FoliageColor::getDefaultColor() - addr 0x00528c30
         */
        const DEFAULT_COLOR = 0x48B518;

        /** @var PerlinSimplexNoise|null the biome noise every Biome owns
         *  (seed 0x929 = 2345, one octave - Biome::Biome ctor). Used by the
         *  swamp grass colour and the plains flower-field decision. */
        private static $biomeNoise = null;

        /** @var PerlinSimplexNoise|null FoliageColor::GRASS_NOISE (static
         *  initializer not recovered; the seed only shifts the -30 term by
         *  +-1, so the constructor seed 2345/1 octave is a safe stand-in). */
        private static $grassNoise = null;

        private function __construct(){
        }

        /**
         * The shared biome noise (PerlinSimplexNoise(0x929, 1)).
         *
         * @return PerlinSimplexNoise
         */
        public static function biomeNoise(){
                if(self::$biomeNoise === null){
                        self::$biomeNoise = new PerlinSimplexNoise(new MTRandom(0x929), 1);
                }
                return self::$biomeNoise;
        }

        /**
         * @return PerlinSimplexNoise
         */
        public static function grassNoise(){
                if(self::$grassNoise === null){
                        self::$grassNoise = new PerlinSimplexNoise(new MTRandom(0x929), 1);
                }
                return self::$grassNoise;
        }

        /**
         * FoliageColor::_getX(float, float) - addr 0x0052895c.
         * The x axis is the temperature axis: hot -> 0, cold -> 255.
         *
         * @param float $temperature
         *
         * @return int
         */
        public static function getX($temperature){
                $v = F32::f32(F32::f32(1.0 - $temperature) * 255.0);
                $i = (int) $v;
                if($i < 0){
                        return 0;
                }
                if($i > 255){
                        return 255;
                }
                return $i;
        }

        /**
         * FoliageColor::_getY(float, float) - addr 0x00528984.
         * The y axis uses PE's 0.14.3 formula
         *   (1 - temperature * downfall) * 255
         * (the "adjDownfall" quirk - the cold+wet half of the colormap is
         * never sampled, and the cold end folds onto the dry end).
         *
         * @param float $temperature
         * @param float $downfall
         *
         * @return int
         */
        public static function getY($temperature, $downfall){
                $v = F32::f32(F32::f32(1.0 - F32::f32($temperature * $downfall)) * 255.0);
                $i = (int) $v;
                if($i < 0){
                        return 0;
                }
                if($i > 255){
                        return 255;
                }
                return $i;
        }

        /**
         * Bilinear corner interpolation shared by the grass and foliage
         * colormaps (FoliageColor::getGrassColor(float,float) - addr
         * 0x005289b0 / getFoliageColor - 0x00528ae4).
         *
         * @param int $tl  0xRRGGBB top-left  (x=0,   y=0)
         * @param int $tr  top-right          (x=255, y=0)
         * @param int $bl  bottom-left        (x=0,   y=255)
         * @param int $br  bottom-right       (x=255, y=255)
         * @param int $x
         * @param int $y
         *
         * @return int 0xRRGGBB
         */
        private static function corners($tl, $tr, $bl, $br, $x, $y){
                $fx = F32::f32(F32::i2f($x) * 0.00390625);   // /256
                $fy = F32::f32(F32::i2f($y) * 0.00390625);
                $gx = F32::f32(1.0 - $fx);
                $gy = F32::f32(1.0 - $fy);

                $r = F32::f32(F32::f32(F32::f32($fx * (($tr >> 16) & 0xFF)) + F32::f32($gx * (($tl >> 16) & 0xFF))) * $gy)
                        + F32::f32(F32::f32(F32::f32($fx * (($br >> 16) & 0xFF)) + F32::f32($gx * (($bl >> 16) & 0xFF))) * $fy);
                $g = F32::f32(F32::f32(F32::f32($fx * (($tr >> 8) & 0xFF)) + F32::f32($gx * (($tl >> 8) & 0xFF))) * $gy)
                        + F32::f32(F32::f32(F32::f32($fx * (($br >> 8) & 0xFF)) + F32::f32($gx * (($bl >> 8) & 0xFF))) * $fy);
                $b = F32::f32(F32::f32(F32::f32($fx * ($tr & 0xFF)) + F32::f32($gx * ($tl & 0xFF))) * $gy)
                        + F32::f32(F32::f32(F32::f32($fx * ($br & 0xFF)) + F32::f32($gx * ($bl & 0xFF))) * $fy);

                return (((int) $r & 0xFF) << 16) | (((int) $g & 0xFF) << 8) | ((int) $b & 0xFF);
        }

        /**
         * FoliageColor::getGrassColor(float, float) - addr 0x005289b0.
         *
         * @param float $temperature clamped to [0, 1] by the caller
         * @param float $downfall    clamped to [0, 1] by the caller
         *
         * @return int 0xRRGGBB
         */
        public static function grassColor($temperature, $downfall){
                $x = self::getX($temperature);
                $y = self::getY($temperature, $downfall);
                return self::corners(self::GRASS_TOP_LEFT, self::GRASS_TOP_RIGHT,
                        self::GRASS_BOTTOM_LEFT, self::GRASS_BOTTOM_RIGHT, $x, $y);
        }

        /**
         * FoliageColor::getFoliageColor(float, float) - addr 0x00528ae4.
         *
         * @param float $temperature
         * @param float $downfall
         *
         * @return int 0xRRGGBB
         */
        public static function foliageColor($temperature, $downfall){
                $x = self::getX($temperature);
                $y = self::getY($temperature, $downfall);
                return self::corners(self::FOLIAGE_TOP_LEFT, self::FOLIAGE_TOP_RIGHT,
                        self::FOLIAGE_BOTTOM_LEFT, self::FOLIAGE_BOTTOM_RIGHT, $x, $y);
        }

        /**
         * FoliageColor::getBirchColor() - addr 0x00528c24.
         */
        public static function birchColor(){
                return 0x80A755;
        }

        /**
         * The 5x5 grid blend of FoliageColor::getGrassColor(BlockSource,
         * BlockPos) - addr 0x00528c50.
         *
         * $colorAt($x, $z) must return the BIOME ID at that column (the
         * 1:1 Voronoi map), $biomeColor($biomeId, $x, $z) the biome's
         * grass colour at the fine offset (swamp noise uses the fine pos).
         *
         * @param callable $biomeAt    function(int $x, int $z) : int
         * @param callable $biomeColor function(int $biomeId, int $x, int $z) : int
         * @param int      $x          column x
         * @param int      $z          column z
         *
         * @return int 0xRRGGBB blended colour
         */
        public static function blendGrass(callable $biomeAt, callable $biomeColor, $x, $z){
                $r = 0;
                $g = 0;
                $b = 0;

                for($j = -2; $j <= 2; ++$j){
                        for($i = -2; $i <= 2; ++$i){
                                /* the biome is sampled on the 4-stride grid,
                                 * the colour function gets the 1-stride offset */
                                $biomeId = $biomeAt($x + $i * 4, $z + $j * 4);
                                $c = $biomeColor($biomeId, $x + $i, $z + $j);

                                $r += (($c >> 16) & 0xFF) * 4;
                                $g += (($c >> 8) & 0xFF) * 4;
                                $b += ($c & 0xFF) * 4;
                        }
                }

                /* divide by 96 (25 samples * 4 = 100 -> ~4% brighter than an
                 * average), then mask to 8 bits like the original */
                return (((int) ($r / 96) & 0xFF) << 16)
                        | (((int) ($g / 96) & 0xFF) << 8)
                        | ((int) ($b / 96) & 0xFF);
        }

        /**
         * The per-column jitter of FoliageColor::buildGrassColor - addr
         * 0x00530ea0. Consumes ONE genrand draw from the decorating Random.
         *
         * @param MTRandomCompat $random the chunk decoration Random
         * @param int            $x      column x
         * @param int            $z      column z
         *
         * @return int the signed delta added to every channel
         */
        public static function grassJitter(MTRandomCompat $random, $x, $z){
                $noise = self::grassNoise()->getValue3D(F32::i2f($x), 0.0, F32::i2f($z));
                $n = (int) floor(F32::f32($noise));
                $base = (int) F32::f32(F32::i2f($n - 30) * 0.5);
                $delta = $base + ($random->genrandInt32() & 7) - 4;
                return $delta;
        }
}
