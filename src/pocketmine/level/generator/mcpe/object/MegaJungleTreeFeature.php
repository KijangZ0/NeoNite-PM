<?php

/*
 * MegaJungleTreeFeature - faithful port of MCPE 0.14.3's
 * MegaJungleTreeFeature (libminecraftpe.so) - the huge 2x2 jungle tree,
 * the BiomeDecorator's JungleBiome 0xb0 slot (Sapling 2x2 jungle saplings
 * grow it too, with manuallyPlaced = true):
 *
 *   MegaJungleTreeFeature::MegaJungleTreeFeature(bool, int, int, int, int)
 *                                                addr 0x005ef71c
 *     -> MegaTreeFeature(bool, int baseHeight, int heightInterval,
 *                        int trunkType, int leafType)
 *     the decorator allocates it as (false, 10, 0x14 [20], 3, 3):
 *     base height 10, interval 20, jungle log/leaf data 3
 *   MegaJungleTreeFeature::_placeVine(source, pos, random, data)
 *                                                addr 0x005ee6f8
 *   MegaJungleTreeFeature::_placeVines(source, pos, random, h, d1, d2)
 *                                                addr 0x00607404
 *   MegaJungleTreeFeature::_createCrown(source, pos, height)
 *                                                addr 0x00608a30
 *   MegaJungleTreeFeature::place(source, pos, random)
 *                                                addr 0x00608e10
 *
 * place() semantics (intact in the decompile):
 *
 *   height  = MegaTreeFeature::_calcTreeHeigth (2 draws: +rand%3, and
 *             +rand%heightInterval [20] when the interval is > 1)
 *   prepareTree -> the space check + the dirt floor (no draws)
 *   createCrown(pos + (0, height, 0), 2): three _placeDoubleTrunkLeaves
 *             discs at dy -2/-1/0 with radii 5/4/3
 *   j = pos.y + height - 2 - (draw & 3);  while (pos.y + height/2 < j):
 *             a diagonal 5-log branch is grown at a random angle
 *             (radius grows 0..4 with the step, y rises j-3 .. j-1),
 *             then _placeSingleTrunkLeaves discs down the branch tip
 *             (radius (draw&1)+2 shrinking to 1 as y climbs to j+1);
 *             j -= (draw & 3) + 2   - 3 draws per branch
 *   the trunk vines: for i in 0..height-1 the four 2x2 trunk columns
 *             each place their log (when free) and, for i > 0, two
 *             _placeVine rolls (draw%3 != 0 => 2-in-3) on the two
 *             outward faces - the 2x2 profile gives up to 8 draws per
 *             trunk level
 *
 * Vine data constants (VineBlock::VINE_*): the metadata are the
 * attachment BIT flags (the VinesFeature decompile shows
 * 1 << FACING_DIRECTION[...]): east=8, west=2, south=1, north=4
 * - a vine at x-1 hangs on the trunk's east face, etc.
 *
 * Draw sequence inside place(): 2 (height) + 1 (first j) + 3 per branch
 * iteration (angle rand01, leaves y/radius &1, loop decrement &3) +
 * up to 8 per trunk level (i > 0: two _placeVine draws per placed
 * column - i.e. only when the column block was free).
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class MegaJungleTreeFeature extends MegaTreeFeature{

        /** VineBlock::VINE_EAST  - the vine placed at x-1 */
        const VINE_EAST = 8;
        /** VineBlock::VINE_WEST  - the vine placed at x+1 */
        const VINE_WEST = 2;
        /** VineBlock::VINE_SOUTH - the vine placed at z-1 */
        const VINE_SOUTH = 1;
        /** VineBlock::VINE_NORTH - the vine placed at z+1 */
        const VINE_NORTH = 4;

        /**
         * MegaJungleTreeFeature::MegaJungleTreeFeature(bool, int, int, int, int)
         * - addr 0x005ef71c.
         *
         * @param bool $manuallyPlaced
         * @param int  $baseHeight
         * @param int  $heightInterval
         * @param int  $trunkType
         * @param int  $leafType
         */
        public function __construct($manuallyPlaced = false, $baseHeight = 10, $heightInterval = 0x14, $trunkType = 3, $leafType = 3){
                parent::__construct($manuallyPlaced, $baseHeight, $heightInterval, $trunkType, $leafType);
        }

        /**
         * Math::mSin - the 0.14.3 65536-entry float32 sine table
         * (index i = angle / (2*pi) * 65536); cos(angle) = mSin[i + 16384].
         *
         * @param int $i index, wrapped & 0xffff
         *
         * @return float
         */
        private static function mSin($i){
                return F32::f32(sin(($i & 0xffff) * (M_PI * 2.0) / 65536.0));
        }

        /**
         * MegaTreeFeature::_calcTreeHeigth - addr 0x005eebb4, called as
         * the first thing place() does.  The mangled symbol carries
         * Mojang's "Heigth" typo; TREES-A's MegaTreeFeature port may
         * have normalized the name to calcTreeHeight - accept either.
         *
         * @param MTRandomCompat $random
         *
         * @return int
         */
        protected function calcTreeHeight(MTRandomCompat $random){
                if(method_exists($this, "calcTreeHeigth")){
                        return $this->calcTreeHeigth($random);
                }
                return parent::calcTreeHeight($random);
        }

        /**
         * MegaJungleTreeFeature::place - addr 0x00608e10.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         *
         * @return bool
         */
        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                $height = $this->calcTreeHeight($random);

                $ok = $this->prepareTree($level, $x, $y, $z, $height);
                if(!$ok){
                        return false;
                }

                /* _createCrown(source, pos.up(height), 2) */
                $this->createCrown($level, $x, $y + $height, $z, 2);

                /* the branches: j = pos.y + height - 2 - (draw & 3) */
                $j = $y + $height - 2 - ($random->genrandInt32() & 3);

                $halfHeight = $y + intdiv($height, 2);
                while($halfHeight < $j){
                        /* the branch angle: rand01 * 65536 (sin table units) */
                        $angle = F32::f32(self::rand01($random) * 65536.0);

                        /*
                         * the 5-log diagonal: step n (0..4) at
                         *  x + (int)(n*cos(angle) + 1.5),
                         *  z + (int)(n*sin(angle) + 1.5),
                         *  y = j - 3 + (n >> 1)
                         * (the x arm uses the cos entry mSin[idx+16384],
                         *  the z arm the sin entry mSin[idx])
                         */
                        $tipX = $x;
                        $tipZ = $z;
                        for($n = 0; $n < 5; ++$n){
                                $nf = F32::i2f($n);
                                $tipX = $x + (int) F32::f32(F32::f32($nf * self::mSin((int) F32::f32($angle + 16384.0) & 0xffff)) + 1.5);
                                $tipZ = $z + (int) F32::f32(F32::f32($nf * self::mSin((int) $angle & 0xffff)) + 1.5);
                                $this->placeBlock($level, $tipX, $j - 3 + ($n >> 1), $tipZ, Block::LOG, $this->getTrunkType());
                        }

                        /* leaves down the branch tip: one draw gives both
                         * the y start (j - ((draw&1)+1)) and the starting
                         * radius ((draw&1)+2), shrinking as y climbs */
                        $r = $random->genrandInt32();
                        $ly = $j - (($r & 1) + 1);
                        $radius = ($r & 1) + 2;
                        do{
                                $this->placeSingleTrunkLeaves($level, $tipX, $ly, $tipZ, $radius);
                                ++$ly;
                                --$radius;
                        }while($j + 1 !== $ly);

                        /* j -= (draw & 3) + 2 */
                        $j -= ($random->genrandInt32() & 3) + 2;
                }

                /*
                 * the trunk vines: level i of the 2x2 trunk - the four
                 * columns get their log (when the block is free) and,
                 * for i > 0, the two outward-face vine rolls
                 */
                for($i = 0; $i < $height; ++$i){
                        $this->placeVines($level, $random, $x, $y + $i, $z, $i, self::VINE_EAST, self::VINE_SOUTH);
                        if($i < $height - 1){
                                $this->placeVines($level, $random, $x + 1, $y + $i, $z, $i, self::VINE_WEST, self::VINE_SOUTH);
                                $this->placeVines($level, $random, $x + 1, $y + $i, $z + 1, $i, self::VINE_WEST, self::VINE_NORTH);
                                $this->placeVines($level, $random, $x, $y + $i, $z + 1, $i, self::VINE_EAST, self::VINE_NORTH);
                        }
                }

                return true;
        }

        /**
         * MegaJungleTreeFeature::_placeVine - addr 0x005ee6f8: one
         * genrand draw; the vine is placed when draw % 3 != 0 (2-in-3)
         * and the target block is empty.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         * @param int            $data vine facing data
         */
        protected function placeVine(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $data){
                $r = $random->genrandInt32() & 0xFFFFFFFF;
                if($r % 3 !== 0 and self::isEmpty($level, $x, $y, $z)){
                        $this->placeBlock($level, $x, $y, $z, Block::VINES, $data);
                }
        }

        /**
         * MegaJungleTreeFeature::_placeVines - addr 0x00607404: place
         * the trunk column log (when the material is free) and hang two
         * vines - one on the vineA side (x-1 for VINE_EAST else x+1) and
         * one on the vineB side (z+1 for VINE_NORTH else z-1); both only
         * when h > 0.
         *
         * @param ChunkManager   $level
         * @param MTRandomCompat $random
         * @param int            $x
         * @param int            $y
         * @param int            $z
         * @param int            $h     the trunk level (0 = no vines)
         * @param int            $vineA
         * @param int            $vineB
         */
        protected function placeVines(ChunkManager $level, MTRandomCompat $random, $x, $y, $z, $h, $vineA, $vineB){
                if(!$this->isFreeBlock($level, $x, $y, $z)){
                        return;
                }
                $this->placeBlock($level, $x, $y, $z, Block::LOG, $this->getTrunkType());
                if(0 >= $h){
                        return;
                }
                $ax = ($vineA === self::VINE_EAST) ? $x - 1 : $x + 1;
                $bz = ($vineB === self::VINE_NORTH) ? $z + 1 : $z - 1;
                $this->placeVine($level, $random, $ax, $y, $z, $vineA);
                $this->placeVine($level, $random, $x, $y, $bz, $vineB);
        }

        /**
         * MegaJungleTreeFeature::_createCrown - addr 0x00608a30: three
         * _placeDoubleTrunkLeaves discs at dy -2/-1/0 above the crown
         * base with radius (height+1) - dy.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y the crown base (trunk top)
         * @param int          $z
         * @param int          $height the crown parameter (2 from place)
         */
        protected function createCrown(ChunkManager $level, $x, $y, $z, $height){
                for($dy = -2; $dy < 1; ++$dy){
                        $this->placeDoubleTrunkLeaves($level, $x, $y + $dy, $z, ($height + 1) - $dy);
                }
        }
}
