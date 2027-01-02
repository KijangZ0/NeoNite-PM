<?php

/*
 * RandomStrollGoal - PHP port of the MCPE 0.14.3 RandomStrollGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RandomStrollGoal::canContinueToUse() addr 0x004cf920 - !nav.isDone()
 *   RandomStrollGoal::start()            addr 0x004cf938 - nav.moveTo(vec, speed)
 *   RandomStrollGoal::canUse()           addr 0x004d7d6c
 *   RandomStrollGoal::ctor               addr 0x004d5e24 - flags MOVE|LOOK(3)
 *
 * canUse (PathfinderMob, xz/y search range):
 *   - noActionTime >= 100 -> false (idle mob)
 *   - level random % 120 == 0 gate (the hardcoded probability in the
 *     listing)
 *   - RandomPos::getPos(mob, xz, y) must find a target
 *
 * Zombie registration (Zombie ctor addr 0x00541650):
 *   RandomStrollGoal(mob, 1.0f, 10, 7)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class RandomStrollGoal extends Goal{

        /** @var Creature */
        private $mob;
        /** @var float */
        private $speed;
        /** @var int */
        private $xz;
        /** @var int */
        private $y;
        /** @var Vector3|null */
        private $target = null;

        public function __construct(Creature $mob, $speed, $xz = 10, $y = 7){
                $this->mob = $mob;
                $this->speed = (float) $speed;
                $this->xz = (int) $xz;
                $this->y = (int) $y;
                $this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
        }

        public function canUse(){
                if($this->mob->getNoActionTime() >= 100){
                        return false;
                }
                if(mt_rand(1, 120) !== 1){
                        return false;
                }
                $this->target = RandomPos::getPos($this->mob, $this->xz, $this->y);
                return $this->target !== null;
        }

        public function canContinueToUse(){
                return !$this->mob->getNavigation()->isDone();
        }

        public function start(){
                $this->mob->getNavigation()->moveTo($this->target->x, $this->target->y, $this->target->z, $this->speed);
        }

        public function appendDebugInfo(&$builder){
                $builder .= "stroll";
        }
}
