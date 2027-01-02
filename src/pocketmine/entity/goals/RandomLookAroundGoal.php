<?php

/*
 * RandomLookAroundGoal - PHP port of the MCPE 0.14.3 RandomLookAroundGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   RandomLookAroundGoal::canContinueToUse() addr 0x0049e330 - lookTime >= 0
 *   RandomLookAroundGoal::tick()              addr 0x004d4728
 *   RandomLookAroundGoal::start()             addr 0x004bbdc8
 *   RandomLookAroundGoal::canUse()             addr 0x004b2028 (2% chance)
 *
 * start: dirX = cos(rand * 2pi), dirZ = sin(rand * 2pi), lookTime = 20 + rand(20)
 * tick:  lookControl->setLookAt(mob.x + dirX, mob.y + headHeight, mob.z + dirZ, 10, 10)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class RandomLookAroundGoal extends Goal{

        /** @var Creature */
        private $mob;
        /** @var float */
        private $dirX = 0.0;
        /** @var float */
        private $dirZ = 0.0;
        /** @var int */
        private $lookTime = 0;

        public function __construct(Creature $mob){
                $this->mob = $mob;
                $this->setRequiredControlFlags(Goal::FLAG_LOOK);
        }

        public function canUse(){
                return mt_rand() / mt_getrandmax() < 0.02;
        }

        public function canContinueToUse(){
                return $this->lookTime >= 0;
        }

        public function start(){
                $angle = mt_rand() / mt_getrandmax() * 2 * M_PI;
                $this->dirX = cos($angle);
                $this->dirZ = sin($angle);
                $this->lookTime = 20 + mt_rand(0, 19);
        }

        public function tick(){
                $this->lookTime--;
                $mob = $this->mob;
                $mob->getLookControl()->setLookAt(
                        $mob->x + $this->dirX,
                        $mob->y + $mob->getEyeHeight(),
                        $mob->z + $this->dirZ,
                        10.0, 10.0
                );
        }

        public function appendDebugInfo(&$builder){
                $builder .= "look_around";
        }
}
