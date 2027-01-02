<?php

/*
 * IcePopulator - IceBiome::decorate - addr 0x0059a5c4:
 * the Ice Plains Spikes extras - 3 packed-ice spikes + 2 packed-ice
 * patches in the mutated biome only.
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\biome\Biome;
use pocketmine\level\generator\mcpe\BiomeDecorator;

class IcePopulator extends Populator{

        public function decorate(BiomeDecorator $d, array &$profile){
                if($d->getBiomeId() !== Biome::ICE_PLAINS_SPIKES){
                        return;
                }
                $random = $d->getRandom();
                $baseX = $d->getBaseX();
                $baseZ = $d->getBaseZ();

                for($i = 0; $i < 3; ++$i){
                        $x = $baseX + ($random->genrandInt32() & 0xF);
                        $z = $baseZ + ($random->genrandInt32() & 0xF);
                        $y = $d->heightAt($x, $z);
                        $d->placeIceSpike($x, $y, $z);
                }
                for($i = 0; $i < 2; ++$i){
                        $x = $baseX + ($random->genrandInt32() & 0xF);
                        $z = $baseZ + ($random->genrandInt32() & 0xF);
                        $y = $d->heightAt($x, $z);
                        $d->placeIcePatch($x, $y, $z);
                }
        }
}
