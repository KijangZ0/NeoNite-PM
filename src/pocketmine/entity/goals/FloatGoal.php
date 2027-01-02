<?php

/*
 * FloatGoal - PHP port of the MCPE 0.14.3 FloatGoal (swim up).
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   FloatGoal::tick()      addr 0x004d3e80 - 80% do nothing, else jump
 *   FloatGoal::canUse()    addr 0x004a130c - inWater || inLava
 *   FloatGoal::ctor        addr 0x004d6958 - control flags JUMP(4),
 *                          navigation->setCanFloat(true)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class FloatGoal extends Goal{

        /** @var Creature */
        private $mob;

        public function __construct(Creature $mob){
                $this->mob = $mob;
                $this->setRequiredControlFlags(Goal::FLAG_JUMP);
                $mob->getNavigation()->setCanFloat(true);
        }

        public function canUse(){
                if($this->mob->isInsideOfWater()){
                        return true;
                }
                // handleLavaMovement() equivalent
                $id = $this->mob->getLevel()->getBlockIdAt((int) floor($this->mob->x), (int) floor($this->mob->y), (int) floor($this->mob->z));
                return $id === 10 or $id === 11;
        }

        public function tick(){
                // 80% of ticks: nothing. Otherwise: request a jump.
                if(mt_rand() / mt_getrandmax() < 0.8){
                        return;
                }
                $this->mob->getJumpControl()->jump();
        }

        public function appendDebugInfo(&$builder){
                $builder .= "Float";
        }
}
