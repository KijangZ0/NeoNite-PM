<?php

/*
 * Feature - the base class of the MCPE 0.14.3 decoration "Feature"
 * hierarchy (libminecraftpe.so: Feature / TreeFeature / OakFeature /
 * LakeFeature / SpringFeature / ...).
 *
 * The PMMP counterpart of this file is generator/object/Object.php -
 * this is the mcpe-exact reimplementation of the vanilla base:
 *
 *   Feature::Feature(bool manuallyPlaced)         vtable 0x729xxx
 *   Feature::_placeBlock(BlockSource&, BlockPos const&, FullBlock const&)
 *   BlockSource helpers re-implemented on the ChunkManager the
 *   BiomeDecorator receives.
 *
 * Every subclass implements
 *   place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z)
 * mirroring the virtual Feature::place(BlockSource&, BlockPos const&, Random&)
 * of the game - the exact number and order of genrand_int32() draws
 * inside place() is what keeps the per-chunk stream identical to the
 * vanilla 0.14.3 stream.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\MTRandomCompat;

abstract class Feature{

        /** @var bool the Feature "manually placed" flag (Feature+0x9) */
        protected $manuallyPlaced = false;

        /**
         * genrand_int32() as float32 [0,1) - the game's
         * (float)draw * 2.3283064365386963e-10 pattern
         * (VectorUnsignedToFloat + vmul by 2^-32).
         *
         * @param MTRandomCompat $random
         *
         * @return float
         */
        protected static function rand01(MTRandomCompat $random){
                $u = $random->genrandInt32() & 0xFFFFFFFF;
                return F32::f32(F32::f32((float) $u) * 2.3283064365386963e-10);
        }

        /**
         * The SIGNED variant (VCVT.F32.S32) - used by the z offset of
         * LakeFeature's ellipsoids, value in (-1, 1).
         *
         * @param MTRandomCompat $random
         *
         * @return float
         */
        protected static function rand01Signed(MTRandomCompat $random){
                $u = $random->genrandInt32();
                if($u & 0x80000000){
                        $u -= 4294967296;
                }
                return F32::f32((float) $u * 2.3283064365386963e-10);
        }

        /**
         * Feature::_placeBlock - place id/data at the position.
         *
         * @param ChunkManager $level
         * @param int           $x
         * @param int           $y
         * @param int           $z
         * @param int           $id
         * @param int           $data
         */
        protected function placeBlock(ChunkManager $level, $x, $y, $z, $id, $data = 0){
                if($y < 0 or $y > 127){
                        return;
                }
                $level->setBlockIdAt($x, $y, $z, $id);
                $level->setBlockDataAt($x, $y, $z, $data);
        }

        /**
         * BlockSource::getBlockID with the out-of-range behaviour of
         * the 0.14.3 BlockSource (0 = air outside the world).
         *
         * @param ChunkManager $level
         * @param int           $x
         * @param int           $y
         * @param int           $z
         *
         * @return int
         */
        protected static function getBlock(ChunkManager $level, $x, $y, $z){
                if($y < 0 or $y > 127){
                        return 0;
                }
                return $level->getBlockIdAt($x, $y, $z);
        }

        /**
         * BlockSource::isEmptyBlock - air or a replaceable plant.
         *
         * @param ChunkManager $level
         * @param int           $x
         * @param int           $y
         * @param int           $z
         *
         * @return bool
         */
        protected static function isEmpty(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                return $id === Block::AIR
                                or $id === Block::TALL_GRASS
                                or $id === Block::DEAD_BUSH
                                or $id === Block::DANDELION
                                or $id === Block::POPPY
                                or $id === Block::RED_MUSHROOM
                                or $id === Block::BROWN_MUSHROOM
                                or $id === Block::SAPLING
                                or $id === Block::REEDS
                                or $id === Block::VINES
                                or $id === Block::SNOW_LAYER;
        }

        /**
         * Material::isSolid approximation of the 0.14.3 materials
         * (everything buildable - stone/dirt/grass/sand/ores/logs/
         * leaves/... - the opposite set of isEmpty above minus the
         * liquids).
         *
         * @param ChunkManager $level
         * @param int           $x
         * @param int           $y
         * @param int           $z
         *
         * @return bool
         */
        protected static function isSolid(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                return !($id === Block::AIR
                                or $id === Block::WATER or $id === Block::STILL_WATER
                                or $id === Block::LAVA or $id === Block::STILL_LAVA
                                or $id === Block::TALL_GRASS
                                or $id === Block::DEAD_BUSH
                                or $id === Block::DANDELION
                                or $id === Block::POPPY
                                or $id === Block::RED_MUSHROOM
                                or $id === Block::BROWN_MUSHROOM
                                or $id === Block::SAPLING
                                or $id === Block::REEDS
                                or $id === Block::VINES
                                or $id === Block::SNOW_LAYER
                                or $id === Block::FIRE);
        }

        /**
         * Material::isLiquid - the two water and two lava ids.
         *
         * @param ChunkManager $level
         * @param int           $x
         * @param int           $y
         * @param int           $z
         *
         * @return bool
         */
        protected static function isLiquid(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                return $id === Block::WATER or $id === Block::STILL_WATER
                                or $id === Block::LAVA or $id === Block::STILL_LAVA;
        }

        /**
         * Id-based water test (flowing 8 or still 9) - the generator
         * now places only the flowing id, old chunks may still hold 9.
         *
         * @param int $id
         *
         * @return bool
         */
        protected static function isWater($id){
                return $id === Block::WATER or $id === Block::STILL_WATER;
        }

        /**
         * Id-based lava test (flowing 10 or still 11).
         *
         * @param int $id
         *
         * @return bool
         */
        protected static function isLava($id){
                return $id === Block::LAVA or $id === Block::STILL_LAVA;
        }

        /**
         * BlockSource::getHeightmap(x, z) - the y of the first free
         * block above the topmost non-air block of the column.
         *
         * @param ChunkManager $level
         * @param int           $x
         * @param int           $z
         *
         * @return int
         */
        protected static function heightmap(ChunkManager $level, $x, $z){
                for($y = 127; $y > 0; --$y){
                        if($level->getBlockIdAt($x, $y, $z) !== Block::AIR){
                                return $y + 1;
                        }
                }
                return 1;
        }

        /**
         * BlockSource::getTopSolidBlock(x, z) - the topmost non-air
         * block of the column (liquid counts).
         *
         * @param ChunkManager $level
         * @param int           $x
         * @param int           $z
         *
         * @return int
         */
        protected static function topSolid(ChunkManager $level, $x, $z){
                for($y = 127; $y > 0; --$y){
                        if($level->getBlockIdAt($x, $y, $z) !== Block::AIR){
                                return $y;
                        }
                }
                return 1;
        }

        /**
         * The feature entry point - the virtual
         * Feature::place(BlockSource&, BlockPos const&, Random&).
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         *
         * @return bool
         */
        abstract public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z);
}
