<?php

/*
 * SpruceFeature - faithful port of MCPE 0.14.3's SpruceFeature
 * (libminecraftpe.so) - the cone-shaped spruce (desktop Java's
 * WorldGenTaiga2):
 *
 *   SpruceFeature::SpruceFeature(bool manuallyPlaced)
 *                                              addr 0x005ef7e8
 *     -> TreeFeature(bool, 0 [oak/spruce log data], 1 [spruce leaf
 *        data], false)
 *   SpruceFeature::place(BlockSource&, BlockPos const&, Random&) const
 *                                              addr 0x00607aac
 *
 * The genrand_int32() draw sequence of place() (vanilla order):
 *
 *   1. h       = (d1 & 3) + 6        the total tree height
 *      - TreeFeature::_prepareSpawn(source, pos, h)   - no draws
 *   2. d2      (kept for the layer bound: the cone runs layer 0
 *              through h - ((d2 & 1) + 1), so the lowest ring sits
 *              at y + (d2 & 1) + 1)
 *   3. maxR    = (d3 & 1) + 2        the biggest ring radius (2 or 3)
 *   4. trunkH  = h - (d4 % 3)        the _placeTrunk height
 *      - TreeFeature::_placeTrunk(source, pos, random, trunkH) - its
 *        own draws in the base class: the fallen-trunk %80 roll, then
 *        the %12 vine roll (spruce is trunkData 0, jungleFlag false),
 *        then 4 rand01 per trunk block when the vine roll passes
 *   5. r0      = d5 & 1              the first ring radius - drawn
 *              ONLY when the trunk placed; the fallen-trunk variant
 *              returns the _prepareSpawn result early and skips the
 *              cone (and this draw) entirely
 *
 * The cone itself draws nothing: rings from the tip (y + h) downward;
 * the radius grows 1-by-1 up to a "peak" that itself grows by 1 per
 * cycle (capped at maxR) and then restarts at 1 - except the very
 * first restart, which uses the uStack_44 initial value 0 (the
 * vanilla quirk that drops a 0-radius tip into the sequence).
 * Edge columns skip their corner cells; an r == 0 layer is the single
 * tip leaf.
 *
 * Note place() places NO dirt under the trunk (unlike
 * TreeFeature::place - the decompile contains no _placeBlock(mDirt)
 * call) and adds no jungle extras.
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class SpruceFeature extends TreeFeature{

        /**
         * SpruceFeature::SpruceFeature(bool) - addr 0x005ef7e8:
         * TreeFeature(bool, 0, 1, false).
         *
         * @param bool $manuallyPlaced
         */
        public function __construct($manuallyPlaced = false){
                parent::__construct($manuallyPlaced, 0, 1, false);
        }

        /**
         * SpruceFeature::place - addr 0x00607aac.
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
                /* draw 1: the total height */
                $d1 = $random->genrandInt32();
                $h = ($d1 & 3) + 6;                         /* 6..9 */

                if(!$this->prepareSpawn($level, $x, $y, $z, $h)){
                        return false;
                }

                /* draws 2-4 (the ARM code loads all three before the
                 * _placeTrunk call) */
                $d2 = $random->genrandInt32();
                $d3 = $random->genrandInt32();
                $d4 = $random->genrandInt32();

                if(!$this->placeTrunk($level, $random, $x, $y, $z, $h - ($d4 % 3))){
                        /* the fallen-trunk variant: vanilla returns the
                         * _prepareSpawn result (true) - the cone and its
                         * draw are skipped entirely */
                        return true;
                }

                /* draw 5: the first ring radius (only on a placed trunk) */
                $d5 = $random->genrandInt32();

                $maxR = ($d3 & 1) + 2;                       /* 2 or 3 */
                $lastLayer = $h - (($d2 & 1) + 1);

                $r = $d5 & 1;                               /* current ring radius */
                $peak = 1;                                   /* iStack_4c */
                $restart = 0;                                /* uStack_44 */

                for($layer = 0; $layer <= $lastLayer; ++$layer){
                        $ly = $y + $h - $layer;

                        for($lx = $x - $r; $lx <= $x + $r; ++$lx){
                                if(abs($lx - $x) === $r){
                                        if($r === 0){
                                                /* the single-leaf tip */
                                                $this->placeLeaf($level, $x, $ly, $z);
                                        }else{
                                                /* edge column minus the corners */
                                                for($lz = $z - $r; $lz <= $z + $r; ++$lz){
                                                        if(abs($lz - $z) !== $r){
                                                                $this->placeLeaf($level, $lx, $ly, $lz);
                                                        }
                                                }
                                        }
                                }else{
                                        /* full row - reconstructed bound:
                                         * Ghidra printed this copy of the
                                         * loop with the merged r == 0
                                         * block's bound ("z'+1 <= z");
                                         * the real bound is z + r, as the
                                         * edge-column loop above and the
                                         * intact PineFeature::place
                                         * (0x005ed454) both show */
                                        for($lz = $z - $r; $lz <= $z + $r; ++$lz){
                                                $this->placeLeaf($level, $lx, $ly, $lz);
                                        }
                                }
                        }

                        /* the ring update:
                         *  - while r < peak it grows by 1
                         *  - at the peak the peak itself grows by 1
                         *    (capped at maxR) and the next ring
                         *    restarts at the uStack_44 value (0 for the
                         *    first restart, 1 afterwards) */
                        $next = $restart;
                        if($r < $peak){
                                $next = $r + 1;
                        }else{
                                $peak = min($peak + 1, $maxR);
                                $restart = 1;
                        }
                        $r = $next;
                }

                return true;
        }
}
