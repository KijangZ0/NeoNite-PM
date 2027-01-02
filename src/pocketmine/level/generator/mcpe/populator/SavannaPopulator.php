<?php

/*
 * SavannaPopulator - SavannaBiome::decorate - addr 0x0059b430:
 * one double-plant (tall grass) attempt.
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\mcpe\BiomeDecorator;

class SavannaPopulator extends Populator{

        public function decorate(BiomeDecorator $d, array &$profile){
                $random = $d->getRandom();
                $x = $d->getBaseX() + ($random->genrandInt32() & 0xF);
                $z = $d->getBaseZ() + ($random->genrandInt32() & 0xF);
                $y = $d->heightAt($x, $z);
                $d->placeDoublePlant($x, $y, $z, 2);    // tall grass
        }
}
