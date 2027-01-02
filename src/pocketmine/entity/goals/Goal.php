<?php

/*
 * Goal - PHP port of the MCPE 0.14.3 goal base class.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   Goal::canInterrupt()                  addr 0x0049e278  -> returns true
 *   Goal::canContinueToUse()              addr 0x0049e26c  -> calls canUse()
 *   Goal::setRequiredControlFlags(int)   addr 0x004d4ee0
 *   Goal::getRequiredControlFlags() const addr 0x004d5054
 *   Goal::start()/stop()/tick()           addr 0x0049e27c/0x0049e280/0x0049e288 (empty)
 *
 * The virtual layout (decompiled vtables of every goal implementation):
 *   +0x00/+0x04  destructors
 *   +0x08        canUse()
 *   +0x0c        canContinueToUse()
 *   +0x10        canBeReplacedBy(Goal*)
 *   +0x14        start()
 *   +0x18        stop()
 *   +0x1c        tick()
 *   +0x20        appendDebugInfo(string&)
 *
 * Control flags (bitmask of goals running simultaneously - see
 * GoalSelector::_canCoExist): MOVE|LOOK for movement goals,
 * JUMP for the float/swim goal, 0 for targeting goals.
 */

namespace pocketmine\entity\goals;

abstract class Goal{

        const FLAG_MOVE = 1;
        const FLAG_LOOK = 2;
        const FLAG_JUMP = 4;
        const FLAG_MOVE_LOOK = 3; // MOVE | LOOK

        /** @var int */
        private $requiredControlFlags = 0;

        /**
         * @return bool
         */
        public function canUse(){
                return false;
        }

        /**
         * @return bool
         */
        public function canContinueToUse(){
                return $this->canUse();
        }

        /**
         * Called on a RUNNING lower-importance goal when a more important
         * goal wants to start. Returning false vetoes the newcomer.
         *
         * @param Goal $other
         *
         * @return bool
         */
        public function canBeReplacedBy(Goal $other){
                return true;
        }

        public function start(){
        }

        public function stop(){
        }

        public function tick(){
        }

        /**
         * @return bool
         */
        public function canInterrupt(){
                return true;
        }

        /**
         * @param int $flags
         */
        final public function setRequiredControlFlags($flags){
                $this->requiredControlFlags = $flags;
        }

        /**
         * @return int
         */
        final public function getRequiredControlFlags(){
                return $this->requiredControlFlags;
        }

        /**
         * @param string $builder
         */
        public function appendDebugInfo(&$builder){
                $builder .= $this->getGoalName();
        }

        /**
         * @return string
         */
        public function getGoalName(){
                $class = get_class($this);
                $pos = strrpos($class, "\\");
                return $pos === false ? $class : substr($class, $pos + 1);
        }
}
