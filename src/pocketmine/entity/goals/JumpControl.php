<?php

/*
 * JumpControl - PHP port of the MCPE 0.14.3 JumpControl.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   JumpControl::jump()   addr 0x004d3cbc  -> sets the jump flag
 *   JumpControl::tick()   addr 0x004ce5e4  -> Mob::setJumping(flag); flag = false
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class JumpControl{

        /** @var Creature */
        private $mob;
        /** @var bool */
        private $jump = false;

        public function __construct(Creature $mob){
                $this->mob = $mob;
        }

        public function jump(){
                $this->jump = true;
        }

        public function tick(){
                $this->mob->setJumping($this->jump);
                $this->jump = false;
        }

        /**
         * @return bool
         */
        public function isJumping(){
                return $this->jump;
        }
}
