<?php

/*
 * JunglePopulator - JungleBiome::decorate - addr 0x0059a8d4:
 * one melon, then 50 VinesFeature attempts at y = 64 (the faithful
 * vine walker places real vines; the old placeholder never did).
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\mcpe\BiomeDecorator;

class JunglePopulator extends Populator{

        public function decorate(BiomeDecorator $d, array &$profile){
                $random = $d->getRandom();
                $baseX = $d->getBaseX();
                $baseZ = $d->getBaseZ();

                /* one melon */
                $x = $baseX + ($random->genrandInt32() & 0xF);
                $z = $baseZ + ($random->genrandInt32() & 0xF);
                $h = $d->heightAt($x, $z);
                $y = ($h * 2 !== 0) ? $random->genrandInt32() % ($h * 2) : 0;
                $d->placeMelon($x, $y, $z);

                /* 50 vines at y = 64 */
                for($i = 0; $i < 50; ++$i){
                        $x = $baseX + ($random->genrandInt32() & 0xF) + 8;
                        $z = $baseZ + ($random->genrandInt32() & 0xF) + 8;
                        $d->placeVines($x, 64, $z);
                }
        }
}
