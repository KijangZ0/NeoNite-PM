<?php

/*
 * SwampTreeFeature - faithful port of MCPE 0.14.3's SwampTreeFeature
 * (libminecraftpe.so) - addr 0x0060b1c4 / _addVine 0x0060a1fc:
 *
 * The swamp oak.  Semantics from the decompile:
 *
 *  1. ONE draw: height = 5 + (draw & 3); the draw's low bits are
 *     reused later for the "not too high up" check
 *     (base < 122 - (draw & 3)).
 *  2. the ground search walks DOWN through WATER (material 5) and
 *     existing LOG blocks; base = ground + 1.
 *  3. the space scan: base..base+height+1, radius 0 at the base, 1 in
 *     the middle, 3 for the top 3 layers; log/air/leaves pass, water
 *     passes ONLY on the base layer, anything else cancels the tree.
 *  4. the ground block must be grass/dirt; it becomes DIRT.
 *  5. the trunk grows through free/water blocks (max `height` logs).
 *  6. the canopy: four layers at base+height-3 .. base+height with
 *     radii 3/3/2/2; corner cells draw on EVERY layer (50% place on
 *     the lower three, the top layer never places its corners), into
 *     non-solid-blocking blocks.
 *  7. the vine pass: a second scan of the canopy - every LEAVES cell
 *     gets 4 draws (25% each side): a vine with the matching
 *     attachment bit when the side block is air (x-1 -> east, x+1 ->
 *     west, z-1 -> south, z+1 -> north), extending up to 4 blocks
 *     down while air.
 *
 * Draw totals: 1 (height) + up to 16 (canopy corners) + 4 per
 * leaves-material canopy cell (vines).
 */

namespace pocketmine\level\generator\mcpe\object;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\mcpe\MTRandomCompat;

class SwampTreeFeature extends Feature{

        public function place(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                $draw = $random->genrandInt32();
                $height = ($draw & 3) + 5;

                /* 2. the ground search: down through water and logs */
                $ground = $y;
                do{
                        do{
                                --$ground;
                                $id = self::getBlock($level, $x, $ground, $z);
                        }while($id === Block::WATER or $id === Block::STILL_WATER);
                        $id = self::getBlock($level, $x, $ground, $z);
                }while($id === Block::LOG);
                $base = $ground + 1;

                if($base <= 0 or $base + $height >= 128){
                        return false;
                }

                /* 3. the space scan */
                $ok = true;
                for($ly = $base; $ly <= $base + $height + 1; ++$ly){
                        if($ly === $base){
                                $rad = 0;
                        }elseif($ly < $base + $height - 1){
                                $rad = 1;
                        }else{
                                $rad = 3;
                        }
                        for($lx = $x - $rad; $lx <= $x + $rad; ++$lx){
                                for($lz = $z - $rad; $lz <= $z + $rad; ++$lz){
                                        $id = self::getBlock($level, $lx, $ly, $lz);
                                        if($id === Block::LOG or $id === Block::LEAVES){
                                                continue;
                                        }
                                        if($id === Block::AIR){
                                                continue;
                                        }
                                        if(($id === Block::WATER or $id === Block::STILL_WATER)
                                                        and $ly === $base){
                                                continue;
                                        }
                                        $ok = false;
                                        break 3;
                                }
                        }
                }
                if(!$ok){
                        return false;
                }

                /* 4. the ground block */
                $groundId = self::getBlock($level, $x, $ground, $z);
                if(($groundId !== Block::GRASS and $groundId !== Block::DIRT)
                                or $base >= 122 - ($draw & 3)){
                        return false;
                }
                $this->placeBlock($level, $x, $ground, $z, Block::DIRT, 0);

                /* 5. the trunk through free/water blocks */
                for($i = 0; $i < $height; ++$i){
                        $ty = $base + $i;
                        $id = self::getBlock($level, $x, $ty, $z);
                        $placeable = ($id === Block::AIR or $id === Block::LEAVES
                                        or $id === Block::WATER or $id === Block::STILL_WATER);
                        if(!$placeable){
                                continue;
                        }
                        $this->placeBlock($level, $x, $ty, $z, Block::LOG, 0);
                }

                /* 6. the canopy: 4 layers, radii 3/3/2/2 */
                $trunkTop = $base + $height;
                for($off = -3; $off <= 0; ++$off){
                        $ly = $trunkTop + $off;
                        $rad = 2 - intdiv($off, 2);      /* 3,3,2,2 */
                        $isTop = ($off === 0);
                        for($lx = $x - $rad; $lx <= $x + $rad; ++$lx){
                                for($lz = $z - $rad; $lz <= $z + $rad; ++$lz){
                                        $corner = (abs($lx - $x) === $rad and abs($lz - $z) === $rad);
                                        if($corner){
                                                /* drawn on every layer */
                                                $bit = ($random->genrandInt32() & 0x80000000) !== 0;
                                                if($isTop or !$bit){
                                                        continue;
                                                }
                                        }
                                        if(!self::isSolid($level, $lx, $ly, $lz)){
                                                $this->placeBlock($level, $lx, $ly, $lz, Block::LEAVES, 0);
                                        }
                                }
                        }
                }

                /* 7. the vine pass over the canopy */
                for($off = -3; $off <= 0; ++$off){
                        $ly = $trunkTop + $off;
                        $rad = 2 - intdiv($off, 2);
                        for($lx = $x - $rad; $lx <= $x + $rad; ++$lx){
                                for($lz = $z - $rad; $lz <= $z + $rad; ++$lz){
                                        if(self::getBlock($level, $lx, $ly, $lz) !== Block::LEAVES){
                                                continue;
                                        }
                                        $this->rollSwampVines($level, $random, $lx, $ly, $lz);
                                }
                        }
                }

                return true;
        }

        /**
         * The four 25% vine rolls of the swamp canopy cell, in the
         * vanilla order east, west, south, north.
         */
        private function rollSwampVines(ChunkManager $level, MTRandomCompat $random, $x, $y, $z){
                $sides = [[-1, 0, 0, 8], [1, 0, 0, 2], [0, -1, 0, 1], [0, 1, 0, 4]];
                foreach($sides as $s){
                        if(($random->genrandInt32() & 3) === 0
                                        and self::getBlock($level, $x + $s[0], $y, $z + $s[1]) === Block::AIR){
                                $this->addSwampVine($level, $x + $s[0], $y, $z + $s[1], $s[3]);
                        }
                }
        }

        /**
         * SwampTreeFeature::_addVine - addr 0x0060a1fc: the vine plus
         * up to 4 extensions down while the material is air.
         */
        private function addSwampVine(ChunkManager $level, $x, $y, $z, $data){
                $this->placeBlock($level, $x, $y, $z, Block::VINES, $data);
                $count = 5;
                --$y;
                while(self::getBlock($level, $x, $y, $z) === Block::AIR and --$count !== 0){
                        $this->placeBlock($level, $x, $y, $z, Block::VINES, $data);
                        --$y;
                }
        }
}
