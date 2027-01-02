<?php

/*
 * GroundBushFeature - faithful port of MCPE 0.14.3's GroundBushFeature
 * (libminecraftpe.so) - the jungle bush, the BiomeDecorator's JungleBiome
 * 0xa8 slot:
 *
 *   GroundBushFeature::GroundBushFeature(int, int)  addr 0x005ef694
 *     -> TreeFeature(false, 3 [jungle log data], 3 [jungle leaf data],
 *                    false)
 *     (the decorator allocates it as GroundBushFeature(3, 3))
 *   GroundBushFeature::place(source, pos, random)  addr 0x00608730
 *
 * place() semantics (fully intact in the decompile):
 *
 *   1. walk DOWN from pos.y while TreeFeature::_isFree holds (air /
 *      leaves material / grass / dirt) - the loop stops on the first
 *      non-free block (or y == 0); that y is the ground level.
 *   2. if the block at ground level is DIRT or GRASS (no farmland
 *      here, unlike FancyTreeFeature::_checkLocation):
 *        - a LOG goes AT ground level (it replaces the grass block),
 *          with data TreeFeature::_getLeafType() (the +0x10 leaf data
 *          field - for the vanilla jungle bush both are 3, so the log
 *          is a jungle log), then
 *        - three leaf layers at groundY+0/+1/+2 with radii 2/1/0;
 *          every cell that is not Block::isSolid gets LEAVES with the
 *          leaf data; the cells on the layer edge (|dx| == radius)
 *          roll a 50% genrand for the CORNER cells (|dz| == radius
 *          too) - the draw happens before the isSolid check, and the
 *          single centre cell of the radius-0 cap layer is also a
 *          "corner" and draws.
 *   3. returns TRUE always (even when nothing was placed).
 *
 * Draw sequence inside place(): 0 draws for the descent and ground
 * test; if the ground is dirt/grass, exactly 9 genrand_int32() draws:
 * 4 corner rolls (radius 2 layer) + 4 (radius 1) + 1 (radius 0 cap).
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class GroundBushFeature extends TreeFeature{

        /**
         * TreeFeature::_isFree(Material const&) - addr 0x006073e4: the
         * MATERIAL overload accepts air and leaves materials only
         * (unlike the BlockID overload - TreeFeature::isFreeBlock -
         * which also passes grass/dirt blocks).  The descent uses this
         * variant, so the bush stops ON the grass, not on the dirt
         * under it.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         *
         * @return bool
         */
        protected static function isFreeMaterial(ChunkManager $level, $x, $y, $z){
                $id = self::getBlock($level, $x, $y, $z);
                return $id === Block::AIR or $id === Block::LEAVES;
        }

        /**
         * GroundBushFeature::GroundBushFeature(int, int) - addr 0x005ef694.
         *
         * @param int $trunkData the TreeFeature +0xc log data
         * @param int $leafData  the TreeFeature +0x10 leaf data
         */
        public function __construct($trunkData = 3, $leafData = 3){
                parent::__construct(false, $trunkData, $leafData, false);
        }

        /**
         * GroundBushFeature::place - addr 0x00608730.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y position above the ground
         * @param int            $z
         *
         * @return bool always true (vanilla returns 1 on every path)
         */
        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                /*
                 * the descent (do { check free at y; if not free break; y--; }
                 * while (0 < checkedY)) - the ground is the first non-free
                 * block below (pos.y), or y 0 itself
                 */
                $groundY = $y;              /* iStack_3c - the last checked y */
                $probe = $y;                /* iVar5 - the next y to check */
                do{
                        $groundY = $probe;
                        if(!self::isFreeMaterial($level, $x, $groundY, $z)){
                                break;
                        }
                        $probe = $groundY - 1;
                }while(0 < $groundY);

                /* the block we landed on must be dirt or grass */
                $ground = self::getBlock($level, $x, $groundY, $z);
                if($ground !== Block::DIRT and $ground !== Block::GRASS){
                        return true;
                }

                /*
                 * the log - AT ground level, replacing the grass/dirt
                 * block.  The FullBlock the C builds is
                 * CONCAT11(getLeafType(), mLog) - the log DATA is the
                 * leaf-data field (+0x10), which is 3 for the vanilla
                 * jungle bush (jungle log species)
                 */
                $this->placeBlock($level, $x, $groundY, $z, Block::LOG, $this->leafData);

                /* three leaf layers: groundY+0 radius 2, +1 radius 1,
                 * +2 radius 0 (the cap) */
                $layerY = $groundY;
                $layer = 0;
                do{
                        $rad = 2 - $layer;         /* 2 - (iStack_3c + layer - groundY) */

                        for($bx = $x - $rad; $bx <= $x + $rad; ++$bx){
                                $adx = abs($bx - $x);

                                if($adx === $rad){
                                        /* the edge column - corner cells
                                         * (|dz| == radius) draw a 50% roll
                                         * BEFORE the isSolid check */
                                        for($bz = $z - $rad; $bz <= $z + $rad; ++$bz){
                                                $adz = abs($bz - $z);

                                                $place = true;
                                                if($adz === $rad){
                                                        /* the 50% corner roll
                                                         * (bit-31 test of the
                                                         * draw, per TreeFeature's
                                                         * identical canopy roll) */
                                                        $place = ($random->genrandInt32() & 0x80000000) !== 0;
                                                }
                                                if($place and !self::isSolid($level, $bx, $layerY, $bz)){
                                                        $this->placeBlock($level, $bx, $layerY, $bz, Block::LEAVES, $this->leafData);
                                                }
                                        }
                                }else{
                                        /* interior column - never draws */
                                        for($bz = $z - $rad; $bz <= $z + $rad; ++$bz){
                                                if(!self::isSolid($level, $bx, $layerY, $bz)){
                                                        $this->placeBlock($level, $bx, $layerY, $bz, Block::LEAVES, $this->leafData);
                                                }
                                        }
                                }
                        }

                        ++$layer;
                        ++$layerY;
                }while($layer !== 3);

                return true;
        }
}
