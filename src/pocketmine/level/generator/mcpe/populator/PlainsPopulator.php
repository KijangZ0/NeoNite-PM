<?php

/*
 * PlainsPopulator - PlainsBiome::decorate - addr 0x0059b068:
 * the flower-field noise gate (flowers 15 / grass 5 vs 4 / 10),
 * 7 double-plant tall-grass attempts, and the Sunflower Plains'
 * 10 sunflowers.
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\biome\Biome;
use pocketmine\level\generator\mcpe\BiomeDecorator;
use pocketmine\level\generator\mcpe\F32;
use pocketmine\level\generator\mcpe\FoliageColor;

class PlainsPopulator extends Populator{

        public function decorate(BiomeDecorator $d, array &$profile){
                $random = $d->getRandom();
                $baseX = $d->getBaseX();
                $baseZ = $d->getBaseZ();

                $n = FoliageColor::biomeNoise()->getValue2D(
                        F32::i2f($baseX + 8), F32::i2f($baseZ + 8));
                if($n < -0.8){
                        /* flower fields */
                        $profile[BiomeDecorator::F_FLOWERS] = 15;
                        $profile[BiomeDecorator::F_GRASS] = 5;
                }else{
                        $profile[BiomeDecorator::F_FLOWERS] = 4;
                        $profile[BiomeDecorator::F_GRASS] = 10;
                        /* 7 double-plant (tall grass) attempts */
                        for($i = 0; $i < 7; ++$i){
                                $x = $baseX + ($random->genrandInt32() & 0xF);
                                $z = $baseZ + ($random->genrandInt32() & 0xF);
                                $h = $d->heightAt($x, $z);
                                $y = $random->genrandInt32() % ($h + 32);
                                $d->placeDoublePlant($x, $y, $z, 2);    // tall grass
                        }
                }
                /* Sunflower Plains: 10 sunflowers */
                if($d->getBiomeId() === Biome::SUNFLOWER_PLAINS){
                        for($i = 0; $i < 10; ++$i){
                                $x = $baseX + ($random->genrandInt32() & 0xF);
                                $z = $baseZ + ($random->genrandInt32() & 0xF);
                                $h = $d->heightAt($x, $z);
                                $y = $random->genrandInt32() % ($h + 32);
                                $d->placeDoublePlant($x, $y, $z, 0);    // sunflower
                        }
                }
        }
}
