<?php

/*
 * TaigaPopulator - TaigaBiome::decorate - addr 0x0059b1e8-ish:
 * the mega-taiga moss-stone boulders (0-2 per chunk) and the one
 * large fern every taiga gets.
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\level\generator\mcpe\BiomeDecorator;

class TaigaPopulator extends Populator{

        public function decorate(BiomeDecorator $d, array &$profile){
                $random = $d->getRandom();
                $baseX = $d->getBaseX();
                $baseZ = $d->getBaseZ();

                if($d->isMegaTaiga()){
                        $r = $random->genrandInt32();
                        if($r % 3 !== 0){
                                $count = $r % 3;
                                for($i = 0; $i < $count; ++$i){
                                        $x = $baseX + ($random->genrandInt32() & 0xF);
                                        $z = $baseZ + ($random->genrandInt32() & 0xF);
                                        $y = $d->heightAt($x, $z);
                                        $d->placeMossBlob($x, $y, $z);
                                }
                        }
                }
                /* the large fern (DoublePlantFeature type 3) */
                $x = $baseX + ($random->genrandInt32() & 0xF);
                $z = $baseZ + ($random->genrandInt32() & 0xF);
                $y = $d->heightAt($x, $z);
                $d->placeDoublePlant($x, $y, $z, 3);
        }
}
