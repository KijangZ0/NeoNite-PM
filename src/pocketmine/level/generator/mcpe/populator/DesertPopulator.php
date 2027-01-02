<?php

/*
 * DesertPopulator - DesertBiome::decorate tail - addr 0x0059a080:
 * the AFTER-the-loop 1-in-500 desert well (its draws follow the
 * buildGrassColor pass, hence the postPopulate() hook).
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\mcpe\BiomeDecorator;

class DesertPopulator extends Populator{

        public function decorate(BiomeDecorator $d, array &$profile){
                /* unused for the post pass */
        }

        /**
         * The post-loop tail.
         *
         * @param BiomeDecorator $d
         *
         * @return void
         */
        public function postPopulate(BiomeDecorator $d){
                $random = $d->getRandom();
                $baseX = $d->getBaseX();
                $baseZ = $d->getBaseZ();

                $r = $random->genrandInt32();
                if($r % 500 === 0){
                        $x = $baseX + ($r & 0xF);
                        $z = $baseZ + ($random->genrandInt32() & 0xF);
                        $y = $d->heightAt($x, $z);
                        $d->placeDesertWell($x, $y, $z);
                }
        }
}
