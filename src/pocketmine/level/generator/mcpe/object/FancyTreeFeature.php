<?php

/*
 * FancyTreeFeature - faithful port of MCPE 0.14.3's FancyTreeFeature
 * (libminecraftpe.so) - the fancy oak (Java 1.8 WorldGenBigTree lineage),
 * the BiomeDecorator's 0x94 slot ("Biome::getTreeFeature: 10% fancy"):
 *
 *   FancyTreeFeature::FancyTreeFeature()                  addr 0x005ef640
 *     -> TreeFeature(false, 0 [oak log], 0 [oak leaves], false)
 *     and the shape fields (all set in the ctor, intact):
 *       +0x18 heightLimit       = 12
 *       +0x1c heightAttenuation  = 0.618034 (0x3f1e353f, the golden cut)
 *       +0x20 branchSlope        = 0.38103  (0x3ec3126f)
 *       +0x24 widthScale         = 1.0
 *       +0x28 leafDensity        = 1.0
 *       +0x2c trunkSize          = 1
 *       +0x30 foliageLayers     = 4  (also the check-line extension and
 *                                     the outer-loop start offset)
 *       +0x34 minimumHeight      = 6
 *   FancyTreeFeature::place(source, pos, random)         addr 0x0062ae18
 *   FancyTreeFeature::_checkLocation(source, pos, int&)  addr 0x00607750
 *   FancyTreeFeature::_checkLine(source, a, b)           addr 0x00607640
 *   FancyTreeFeature::_getSteps(delta)                   addr 0x005ed308
 *   FancyTreeFeature::_getTreeShape(h, level)            addr 0x005ed27c
 *   FancyTreeFeature::_getFoliageShape(layer)            addr 0x005ed334
 *   FancyTreeFeature::_trimBranches(h, level)            addr 0x005ed398
 *   FancyTreeFeature::_getLogFacingData(a, b)            addr 0x005ed368
 *   FancyTreeFeature::_makeFoliage(source, nodes)        addr 0x00608710
 *   FancyTreeFeature::_foliageCluster(source, node)      addr 0x006086a4
 *   FancyTreeFeature::_crossection(source, pos, r, id)   addr 0x006085a8
 *   FancyTreeFeature::_makeTrunk(source, pos, top)       addr 0x005eda10
 *   FancyTreeFeature::_makeBranches(source, nodes, ...) addr 0x005edb14
 *   FancyTreeFeature::_limb(source, from, to, id)       addr 0x005ed914
 *   FancyTreeFeature::FoliageCoords + getBranchBase      addr 0x005ed264/78
 *
 * NOTE on the FoliageCoords: FancyTreeFeature_FoliageCoords.cpp holds
 * the runtime struct (BlockPos + int branchBase) and its accessor - it
 * is NOT a static data table.  The node list is built at place() time;
 * here each node is a 4-tuple [x, y, z, branchBase].
 *
 * place() semantics (intact in the decompile):
 *
 *   height = 5 + draw % 12 (the heightLimit field), then
 *   _checkLocation: the block below must be dirt/grass/farmland and the
 *   vertical line pos -> pos.y+height-1 must be free; if it is blocked
 *   at step i >= 6 (minimumHeight) the height is REDUCED to i (still
 *   true), blocked below 6 => false.
 *
 *   the node list: one node at (x, y+height-4, z) with branchBase
 *   y+(int)(height*0.618) (the trunk top), then for level = height-4
 *   down to 0 (node y = y + level - 1): while _getTreeShape(height,
 *   level) >= 0 - the ellipse profile level < height*0.3 gives -1, the
 *   cap levels 0 give 0 - draw
 *     radius = shape * widthScale * (rand01 + 0.328)   [DRAW]
 *     angle  = rand01 * 65536                           [DRAW]
 *   and try the node at (x + (int)(r*sin+0.5), y+level-1,
 *   z + (int)(r*cos+0.5)); it is accepted when BOTH _checkLines are
 *   clear: the vertical node -> node+4 line and the branch line
 *   (x, branchBase, z) -> node, where branchBase =
 *   min((int)(nodeY - sqrt(dx^2+dz^2)*branchSlope), trunk top).
 *
 *   then _makeFoliage (4 layers of radii 2/3/3/2 per node),
 *   _makeTrunk (the central limb up to (int)(height*0.618)), and
 *   _makeBranches (a limb from the trunk to every node whose
 *   branchBase-y >= height*0.2 - _trimBranches).
 *
 * Draw sequence inside place():
 *   1. genrand_int32() % heightLimit + 5   (height, 1 draw)
 *   2. per accepted shape level: clusters = max(1,
 *      (int)((leafDensity*height/13)^2 + 1.382)) nodes, each exactly
 *      2 draws (radius rand01, angle rand01) - the draws happen before
 *      the _checkLine tests, so rejected nodes still consume them
 *   3. _makeFoliage/_makeTrunk/_makeBranches: 0 draws
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class FancyTreeFeature extends TreeFeature{

        /** @var int the +0x18 field */
        private $heightLimit = 12;
        /** @var float the +0x1c field, 0x3f1e353f */
        private $heightAttenuation;
        /** @var float the +0x20 field, 0x3ec3126f */
        private $branchSlope;
        /** @var float the +0x24 field */
        private $widthScale;
        /** @var float the +0x28 field */
        private $leafDensity;
        /** @var int the +0x2c field (2 = the unused 2x2 mega trunk) */
        private $trunkSize = 1;
        /** @var int the +0x30 field */
        private $foliageLayers = 4;
        /** @var int the +0x34 field */
        private $minimumHeight = 6;

        public function __construct(){
                parent::__construct(false, 0, 0, false);
                /* the ctor float immediates, kept bit-exact */
                $this->heightAttenuation = F32::fromBits(0x3f1e353f);       /* 0.618034 */
                $this->branchSlope = F32::fromBits(0x3ec3126f);             /* 0.38103  */
                $this->widthScale = 1.0;
                $this->leafDensity = 1.0;
        }

        /**
         * Math::mSin - the 0.14.3 65536-entry float32 sine table
         * (index i = angle / (2*pi) * 65536); the cos entries are
         * mSin[(i + 16384) & 0xffff].
         *
         * @param int $i index, wrapped & 0xffff
         *
         * @return float
         */
        private static function mSin($i){
                return F32::f32(sin(($i & 0xffff) * (M_PI * 2.0) / 65536.0));
        }

        /**
         * TreeFeature::_isFree(Material const&) - addr 0x006073e4: the
         * MATERIAL overload accepts air and leaves materials only
         * (unlike the BlockID overload - TreeFeature::isFreeBlock - which
         * also passes grass/dirt blocks).  _crossection places leaves
         * through this variant.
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
         * FancyTreeFeature::place - addr 0x0062ae18.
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
                /* the height: 5 + draw % heightLimit (12) - 1 draw */
                $height = 5;
                if($this->heightLimit != 0){
                        $height = 5 + $random->genrandInt32() % $this->heightLimit;
                }

                /* _checkLocation may reduce $height (the int& arg) */
                if(!$this->checkLocation($level, $x, $y, $z, $height)){
                        return false;
                }

                $hf = F32::i2f($height);

                /* iStack_a0: the trunk top offset (int)(height * 0.618) */
                $trunkTop = (int) F32::f32($hf * $this->heightAttenuation);

                /* fVar12: leafDensity * (1/13) * height */
                $leafVar = F32::f32(F32::f32($this->leafDensity * F32::f32(0.07692308)) * $hf);

                /* the never-taken clamp of the Java original */
                if($height <= $trunkTop){
                        $trunkTop = $height - 1;
                }

                /* the node list - the trunk-top FoliageCoords first */
                $topY = $y + $trunkTop;                 /* iVar9 */
                $nodes = [];
                $nodes[] = [$x, $y + $height - $this->foliageLayers, $z, $topY];

                /* iVar15: (int)(leafVar^2 + 1.382), min 1 */
                $clusters = (int) F32::f32(F32::f32($leafVar * $leafVar) + F32::f32(1.382));
                if($clusters < 1){
                        $clusters = 1;
                }

                $level0 = $height - $this->foliageLayers;      /* iVar8 */
                if(-1 < $level0){
                        $topYf = F32::i2f($topY);              /* fVar12 */
                        do{
                                $next = $level0 - 1;           /* iStack_c8 */
                                $shape = $this->getTreeShape($height, $level0);

                                if(0.0 <= $shape){
                                        for($n = 0; $n < $clusters; ++$n){
                                                /* DRAW: the node radius */
                                                $r01 = self::rand01($random);
                                                $radius = F32::f32(
                                                                F32::f32($shape * $this->widthScale) *
                                                                F32::f32($r01 + F32::f32(0.328))
                                                );
                                                /* DRAW: the node angle */
                                                $angle = F32::f32(self::rand01($random) * 65536.0);

                                                $nx = $x + (int) F32::f32(F32::f32($radius * self::mSin((int) $angle & 0xffff)) + 0.5);
                                                $nz = $z + (int) F32::f32(F32::f32($radius * self::mSin((int) F32::f32($angle + 16384.0) & 0xffff)) + 0.5);
                                                $ny = $y + $next;

                                                /* the vertical node -> node+4 line */
                                                if($this->checkLine($level, $nx, $ny, $nz, $nx, $ny + $this->foliageLayers, $nz) === -1){
                                                        /* the branch base, capped at the trunk top */
                                                        $d2 = ($x - $nx) * ($x - $nx) + ($z - $nz) * ($z - $nz);
                                                        $branchF = F32::f32(
                                                                        F32::i2f($ny) -
                                                                        F32::f32(sqrt(F32::i2f($d2)) * $this->branchSlope)
                                                        );
                                                        if($branchF <= $topYf){
                                                                $branchBase = (int) $branchF;
                                                        }else{
                                                                $branchBase = $topY;
                                                        }

                                                        /* the branch line trunk -> node */
                                                        if($this->checkLine($level, $x, $branchBase, $z, $nx, $ny, $nz) === -1){
                                                                $nodes[] = [$nx, $ny, $nz, $branchBase];
                                                        }
                                                }
                                        }
                                }
                                $level0 = $next;
                        }while(-1 < $next);
                }

                $this->makeFoliage($level, $nodes);
                $this->makeTrunk($level, $x, $y, $z, $trunkTop);
                $this->makeBranches($level, $nodes, $x, $y, $z, $height);
                return true;
        }

        /**
         * FancyTreeFeature::_checkLocation - addr 0x00607750: the
         * ground block (dirt/grass/farmland) and the free vertical
         * trunk line; a blocked line at step >= minimumHeight (6)
         * shortens the tree instead of failing it.
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param int          $height (in/out - may be reduced)
         *
         * @return bool
         */
        protected function checkLocation(ChunkManager $level, $x, $y, $z, &$height){
                $below = self::getBlock($level, $x, $y - 1, $z);
                if($below !== Block::DIRT and $below !== Block::GRASS and $below !== Block::FARMLAND){
                        return false;
                }

                $blocked = $this->checkLine($level, $x, $y, $z, $x, $y + $height - 1, $z);
                if($blocked === -1){
                        return true;
                }
                if($this->minimumHeight <= $blocked){
                        $height = $blocked;
                        return true;
                }
                return false;
        }

        /**
         * FancyTreeFeature::_checkLine - addr 0x00607640: sample the
         * from -> to line every Chebyshev step; returns the step of the
         * first non-free block, or -1 when the whole line is free.
         *
         * @param ChunkManager $level
         * @param int          $x1
         * @param int          $y1
         * @param int          $z1
         * @param int          $x2
         * @param int          $y2
         * @param int          $z2
         *
         * @return int
         */
        protected function checkLine(ChunkManager $level, $x1, $y1, $z1, $x2, $y2, $z2){
                $dx = $x2 - $x1;
                $dy = $y2 - $y1;
                $dz = $z2 - $z1;

                $steps = $this->getSteps($dx, $dy, $dz);
                if($steps === -1){
                        return -1;
                }
                if($steps === 0){
                        /*
                         * from == to (a node that landed on the trunk
                         * column at its own branch base): the ARM
                         * pipeline computes 1/0 = +inf and samples the
                         * single t=0 step at NaN offsets, which VCVT
                         * turns into out-of-world coordinates;
                         * BlockSource reads those as AIR - the line is
                         * free
                         */
                        return -1;
                }

                $fx = F32::i2f($dx);
                $inv = F32::f32(1.0 / F32::i2f($steps));
                $fy = F32::i2f($dy);
                $fz = F32::i2f($dz);

                for($t = 0; $t <= $steps; ++$t){
                        $ft = F32::i2f($t);
                        $bx = $x1 + (int) F32::f32(0.5 + F32::f32(F32::f32($ft * $inv) * $fx));
                        $by = $y1 + (int) F32::f32(0.5 + F32::f32(F32::f32($ft * $inv) * $fy));
                        $bz = $z1 + (int) F32::f32(0.5 + F32::f32(F32::f32($ft * $inv) * $fz));

                        if(!$this->isFreeBlock($level, $bx, $by, $bz)){
                                return $t;
                        }
                }
                return -1;
        }

        /**
         * FancyTreeFeature::_getSteps - addr 0x005ed308: the Chebyshev
         * length max(|dx|, |dy|, |dz|) of the line delta.
         *
         * @param int $dx
         * @param int $dy
         * @param int $dz
         *
         * @return int
         */
        protected function getSteps($dx, $dy, $dz){
                $ax = abs($dx);
                $ay = abs($dy);
                $az = abs($dz);

                /* the larger of |dx|,|dy| - whichever arm reaches |dz| */
                $m = ($ay < $az) ? $ax : $ay;
                if($m >= $az){
                        return ($ay < $ax) ? $ax : $ay;
                }
                return $az;
        }

        /**
         * FancyTreeFeature::_getTreeShape - addr 0x005ed27c: the canopy
         * radius profile - -1 below 30% of the height, then
         * sqrt((h/2)^2 - (h/2 - level)^2) / 2 (h/4 at the equator).
         *
         * @param int $height
         * @param int $level
         *
         * @return float
         */
        protected function getTreeShape($height, $level){
                $hf = F32::i2f($height);
                $lf = F32::i2f($level);

                if($lf < F32::f32($hf * F32::f32(0.3))){
                        return -1.0;
                }

                $f = F32::f32($hf * 0.5);           /* height / 2 */
                $f1 = F32::f32($f - $lf);           /* height/2 - level */

                if($f1 == 0.0){
                        return F32::f32($f * 0.5);
                }
                if($f <= abs($f1)){
                        return 0.0;
                }
                return F32::f32(
                                F32::f32(sqrt(F32::f32(F32::f32($f * $f) - F32::f32($f1 * $f1)))) * 0.5
                );
        }

        /**
         * FancyTreeFeature::_makeFoliage - addr 0x00608710: one
         * _foliageCluster per node.
         *
         * @param ChunkManager $level
         * @param array        $nodes
         */
        protected function makeFoliage(ChunkManager $level, array $nodes){
                foreach($nodes as $node){
                        $this->foliageCluster($level, $node);
                }
        }

        /**
         * FancyTreeFeature::_foliageCluster - addr 0x006086a4: the 4
         * crossection discs of one node (radii 2/3/3/2).
         *
         * @param ChunkManager $level
         * @param array        $node
         */
        protected function foliageCluster(ChunkManager $level, array $node){
                if($this->foliageLayers == 0){
                        return;
                }
                for($layer = 0; $layer < $this->foliageLayers; ++$layer){
                        $shape = $this->getFoliageShape($layer);
                        $this->crossection($level, $node[0], $node[1] + $layer, $node[2], $shape, Block::LEAVES);
                }
        }

        /**
         * FancyTreeFeature::_getFoliageShape - addr 0x005ed334: 2.0f on
         * the bottom and top layer, 3.0f between, -1.0f out of range.
         *
         * @param int $layer
         *
         * @return float
         */
        protected function getFoliageShape($layer){
                if($layer >= 0 and $layer < $this->foliageLayers){
                        if($layer === 0){
                                return 2.0;
                        }
                        if($this->foliageLayers - 1 === $layer){
                                return 2.0;
                        }
                        return 3.0;
                }
                return -1.0;
        }

        /**
         * FancyTreeFeature::_crossection - addr 0x006085a8: a disc of
         * radius+0.618 around the position; a cell gets the block when
         * (|dx|+0.5)^2 + (|dz|+0.5)^2 <= radius^2 and its material is
         * free.  The leaves go in with data 0 (uStack_4f = 0 in the
         * decompile; the ctor zeroed leafData anyway).
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param float        $radius
         * @param int          $id
         */
        protected function crossection(ChunkManager $level, $x, $y, $z, $radius, $id){
                $i = (int) F32::f32($radius + F32::f32(0.618));
                $lower = -$i;
                $upper = $i + 1;

                if($lower === $upper){
                        return;
                }

                for($dx = $lower; $dx !== $upper; ++$dx){
                        $axf = F32::i2f(abs($dx));
                        $a = F32::f32($axf + 0.5);
                        $a2 = F32::f32($a * $a);
                        for($dz = $lower; $dz !== $upper; ++$dz){
                                $azf = F32::i2f(abs($dz));
                                $b = F32::f32($azf + 0.5);
                                $b2 = F32::f32($b * $b);

                                $d2 = F32::f32($a2 + $b2);
                                $r2 = F32::f32($radius * $radius);

                                if($d2 <= $r2 and self::isFreeMaterial($level, $x + $dx, $y, $z + $dz)){
                                        $this->placeBlock($level, $x + $dx, $y, $z + $dz, $id, 0);
                                }
                        }
                }
        }

        /**
         * FancyTreeFeature::_makeTrunk - addr 0x005eda10: the central
         * limb from the ground position up to pos.y + topOffset; the
         * 2x2 variant only exists for trunkSize == 2 (never - the fancy
         * oak is trunkSize 1).
         *
         * @param ChunkManager $level
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param int          $topOffset
         */
        protected function makeTrunk(ChunkManager $level, $x, $y, $z, $topOffset){
                $this->limb($level, $x, $y, $z, $x, $y + $topOffset, $z, Block::LOG);
                if($this->trunkSize !== 2){
                        return;
                }
                $this->limb($level, $x + 1, $y, $z, $x + 1, $y + $topOffset, $z, Block::LOG);
                $this->limb($level, $x + 1, $y, $z + 1, $x + 1, $y + $topOffset, $z + 1, Block::LOG);
                $this->limb($level, $x, $y, $z + 1, $x, $y + $topOffset, $z + 1, Block::LOG);
        }

        /**
         * FancyTreeFeature::_makeBranches - addr 0x005edb14: a limb from
         * the trunk (pos.x, branchBase, pos.z) to every node that
         * passes _trimBranches (its level >= height * 0.2).
         *
         * @param ChunkManager $level
         * @param array        $nodes
         * @param int          $x
         * @param int          $y
         * @param int          $z
         * @param int          $height
         */
        protected function makeBranches(ChunkManager $level, array $nodes, $x, $y, $z, $height){
                foreach($nodes as $node){
                        $branchBase = $node[3];             /* FoliageCoords::getBranchBase */
                        if(!$this->trimBranches($height, $branchBase - $y)){
                                continue;
                        }
                        $this->limb($level, $x, $branchBase, $z, $node[0], $node[1], $node[2], Block::LOG);
                }
        }

        /**
         * FancyTreeFeature::_trimBranches - addr 0x005ed398: keep the
         * branch when height * 0.2 <= level (cut the bottom fifth).
         *
         * @param int $height
         * @param int $level
         *
         * @return bool
         */
        protected function trimBranches($height, $level){
                return F32::f32(F32::i2f($height) * F32::f32(0.2)) <= F32::i2f($level);
        }

        /**
         * FancyTreeFeature::_limb - addr 0x005ed914: draw the from -> to
         * line of logs, one block per Chebyshev step; each block's data
         * is its axis metadata relative to the limb start
         * (0 vertical / 4 x-dominant / 8 z-dominant).
         *
         * @param ChunkManager $level
         * @param int          $x1
         * @param int          $y1
         * @param int          $z1
         * @param int          $x2
         * @param int          $y2
         * @param int          $z2
         * @param int          $id
         */
        protected function limb(ChunkManager $level, $x1, $y1, $z1, $x2, $y2, $z2, $id){
                $dx = $x2 - $x1;
                $dy = $y2 - $y1;
                $dz = $z2 - $z1;

                $steps = $this->getSteps($dx, $dy, $dz);

                if($steps === -1){
                        return;
                }
                if($steps === 0){
                        /*
                         * from == to: the game's 1/0 = +inf NaN
                         * pipeline pushes the single log out of world
                         * (or onto the branch base inside the trunk,
                         * which the trunk limb already covers) - the
                         * limb places nothing visible
                         */
                        return;
                }

                $fx = F32::i2f($dx);
                $inv = F32::f32(1.0 / F32::i2f($steps));
                $fy = F32::i2f($dy);
                $fz = F32::i2f($dz);

                for($t = 0; $t <= $steps; ++$t){
                        $ft = F32::i2f($t);
                        $by = $y1 + (int) F32::f32(F32::f32(F32::f32($ft * $inv) * $fy) + 0.5);
                        $bz = $z1 + (int) F32::f32(F32::f32(F32::f32($ft * $inv) * $fz) + 0.5);
                        $bx = $x1 + (int) F32::f32(F32::f32(F32::f32($ft * $inv) * $fx) + 0.5);

                        $this->placeBlock($level, $bx, $by, $bz, $id, $this->getLogFacingData($x1, $y1, $z1, $bx, $by, $bz));
                }
        }

        /**
         * FancyTreeFeature::_getLogFacingData - addr 0x005ed368: the
         * log axis metadata of the to -> from direction (0 when the
         * line is vertical, 4 when |dx| >= |dz|, 8 when |dz| wins).
         *
         * @param int $x1
         * @param int $y1
         * @param int $z1
         * @param int $x2
         * @param int $y2
         * @param int $z2
         *
         * @return int
         */
        protected function getLogFacingData($x1, $y1, $z1, $x2, $y2, $z2){
                $ax = abs($x2 - $x1);
                $az = abs($z2 - $z1);
                if($ax < $az){
                        return 8;
                }
                if($ax === 0){
                        return 0;
                }
                return 4;
        }
}
