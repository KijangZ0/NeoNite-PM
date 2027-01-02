<?php

/*
 * ForestPopulator - ForestBiome::decorate - addr 0x005992e0-ish:
 *  - the roofed forest: the 9-cell tree grid (16 cell origins, 1-in-20
 *    huge mushrooms, a tall-grass patch under every tree)
 *  - forest/birch: the double-plant roll (lilac/peony/rose, count =
 *    rand%5 - 1 for birch / - 3 for oak forests, 5 tries each)
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\biome\Biome;
use pocketmine\level\generator\mcpe\BiomeDecorator;
use pocketmine\level\generator\mcpe\object\TreeFeature;

class ForestPopulator extends Populator{

        public function decorate(BiomeDecorator $d, array &$profile){
                $random = $d->getRandom();
                $baseX = $d->getBaseX();
                $baseZ = $d->getBaseZ();

                if($d->getBiomeId() === Biome::ROOFED_FOREST or $d->getBiomeId() === Biome::ROOFED_FOREST_M){
                        /* roofed forest: the 9-cell tree grid */
                        for($gx = 1; $gx <= 13; $gx += 4){
                                for($gz = 1; $gz <= 13; $gz += 4){
                                        $x = $baseX + $gx + ($random->genrandInt32() % 3);
                                        $z = $baseZ + $gz + ($random->genrandInt32() % 3);
                                        $y = $d->heightAt($x, $z);
                                        if($random->genrandInt32() % 20 === 0){
                                                $d->placeHugeMushroom($x, $y, $z);
                                        }else{
                                                $d->placeTree($d->getTreeFeature(), $x, $y, $z);
                                                /* TallGrassFeature(tallgrass, 1).place(20, 3) */
                                                $d->placeTallGrassPatch($x, $y, $z, 20, 3);
                                        }
                                }
                        }
                }else{
                        /* forest/birch: double plants (lilac/peony...) */
                        $isBirch = $d->isBirch();
                        $count = $random->genrandInt32() % 5 - ($isBirch ? 1 : 3);
                        if($count > 0){
                                for($i = 0; $i < $count; ++$i){
                                        $t = $random->genrandInt32();
                                        $type = ($t % 3 === 0) ? 1 : (($t % 3 === 1) ? 4 : 5);
                                        for($try = 0; $try < 5; ++$try){
                                                $x = $baseX + ($random->genrandInt32() & 0xF);
                                                $z = $baseZ + ($random->genrandInt32() & 0xF);
                                                $h = $d->heightAt($x, $z);
                                                $y = $random->genrandInt32() % ($h + 32);
                                                if($d->placeDoublePlant($x, $y, $z, $type)){
                                                        break;
                                                }
                                        }
                                }
                        }
                }
        }
}
