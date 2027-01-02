<?php

/*
 * ExtremeHillsPopulator - ExtremeHillsBiome::decorate tail - addr
 * 0x0059a23c: the AFTER-the-loop step (its draws must follow the
 * buildGrassColor pass, hence the postPopulate() hook): 3-8 emerald
 * ore + 7 silverfish monster-egg stone replacements.
 */

namespace pocketmine\level\generator\mcpe\populator;

use pocketmine\block\Block;
use pocketmine\level\generator\mcpe\BiomeDecorator;

class ExtremeHillsPopulator extends Populator{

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

                /* emerald ore */
                $r = $random->genrandInt32();
                $count = 3 + ($r % 6);
                for($i = 0; $i < $count; ++$i){
                        $x = $baseX + ($random->genrandInt32() & 0xF);
                        $z = $baseZ + ($random->genrandInt32() & 0xF);
                        $y = 4 + ($random->genrandInt32() % 28);
                        $level = $d->getLevel();
                        if($level->getBlockIdAt($x, $y, $z) === Block::STONE){
                                $level->setBlockIdAt($x, $y, $z, Block::EMERALD_ORE);
                        }
                }
                /* silverfish monster egg stone */
                for($i = 0; $i < 7; ++$i){
                        $x = $baseX + ($random->genrandInt32() & 0xF);
                        $z = $baseZ + ($random->genrandInt32() & 0xF);
                        $y = $random->genrandInt32() & 0x1F;
                        $level = $d->getLevel();
                        if($level->getBlockIdAt($x, $y, $z) === Block::STONE){
                                $level->setBlockIdAt($x, $y, $z, 97);
                                $level->setBlockDataAt($x, $y, $z, 0);
                        }
                }
        }
}
