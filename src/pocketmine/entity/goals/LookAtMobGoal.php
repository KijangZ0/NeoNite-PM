<?php

/*
 * LookAtMobGoal - PHP port of the MCPE 0.14.3 LookAtMobGoal
 * (LookAtPlayerGoal with an entity class filter).
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 020:
 *   LookAtMobGoal ctor (Mob&, EntityType, float, float)
 *   LookAtMobGoal::tick() / canContinueToUse() / start() / stop()
 *   - identical structure to LookAtPlayerGoal.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class LookAtMobGoal extends LookAtPlayerGoal{

        public function __construct(Creature $mob, $lookClass, $range = 8.0, $probability = 0.02){
                parent::__construct($mob, $range, $probability);
                $this->lookClass = $lookClass;
        }

        public function appendDebugInfo(&$builder){
                $builder .= "look_at_mob";
        }
}
