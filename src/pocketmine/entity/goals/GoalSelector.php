<?php

/*
 * GoalSelector - PHP port of the MCPE 0.14.3 goal selection engine.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   GoalSelector::removeGoal(Goal*)                       addr 0x004d50e0
 *   GoalSelector::_canCoExist(InternalGoal&, InternalGoal&) addr 0x004d51c8
 *   GoalSelector::_canUseInSystem(InternalGoal&)          addr 0x004d51e4
 *   GoalSelector::tick()                                  addr 0x004d5248
 *   GoalSelector::addGoal(int, Goal*)                     addr 0x004e8ad4
 *   GoalSelector::stopGoals()                             addr 0x004d5194
 *   GoalSelector::buildDebugInfo(string&) const            addr 0x004d53cc
 *   InternalGoal ctor/getters/setters                     addr 0x004d50b4...
 *
 * Mobs own two of these (goals at Mob+0xc60, target goals at Mob+0xc6c,
 * see Mob::_ctor addr 0x004ec044 and Mob::newServerAiStep addr
 * 0x004d5324): the target selector is ticked first, exactly like the
 * decompiled newServerAiStep does.
 *
 * The tick() algorithm below is a direct translation of the Ghidra
 * listing, including the two passes (flag/stop pass, then start+tick
 * pass) and the priority-aware _canUseInSystem check:
 *   - a goal may not run if a USED goal of higher priority does not
 *     co-exist with it (control flags overlap)
 *   - or if a used higher-priority goal refuses canBeReplacedBy()
 */

namespace pocketmine\entity\goals;

class GoalSelector{

        /** @var \stdClass[] list of InternalGoal objects: {goal, priority, used, toStart} */
        private $goals = [];

        public function __construct(){
        }

        /**
         * @param int  $priority
         * @param Goal $goal
         */
        public function addGoal($priority, Goal $goal){
                $entry = new \stdClass();
                $entry->goal = $goal;
                $entry->priority = (int) $priority;
                $entry->used = false;
                $entry->toStart = false;

                $this->goals[] = $entry;
        }

        /**
         * @param Goal $goal
         */
        public function removeGoal(Goal $goal){
                foreach($this->goals as $i => $entry){
                        if($entry->goal === $goal){
                                if($entry->used){
                                        $entry->goal->stop();
                                }
                                unset($this->goals[$i]);
                                $this->goals = array_values($this->goals);
                                return;
                        }
                }
        }

        /**
         * InternalGoal::getUsed() pass wrapper - stops every running goal.
         */
        public function stopGoals(){
                foreach($this->goals as $entry){
                        if($entry->used){
                                $entry->goal->stop();
                                $entry->used = false;
                        }
                }
        }

        /**
         * @param \stdClass $a
         * @param \stdClass $b
         *
         * @return bool
         */
        private function canCoExist(\stdClass $a, \stdClass $b){
                return ($b->goal->getRequiredControlFlags() & $a->goal->getRequiredControlFlags()) === 0;
        }

        /**
         * @param \stdClass $entry
         *
         * @return bool
         */
        private function canUseInSystem(\stdClass $entry){
                foreach($this->goals as $other){
                        if($other === $entry){
                                continue;
                        }
                        if(!$other->used){
                                continue;
                        }
                        if($other->priority <= $entry->priority){
                                // used goal of (higher or equal) priority must co-exist
                                if(!$this->canCoExist($entry, $other)){
                                        return false;
                                }
                        }else{
                                // used goal of lower priority value (= higher priority) may veto us
                                if(!$other->goal->canBeReplacedBy($entry->goal)){
                                        return false;
                                }
                        }
                }
                return true;
        }

        public function tick(){
                // pass 1 (addresses 0x004e5262-0x004e5300): start/stop decisions
                foreach($this->goals as $entry){
                        if(!$entry->used){
                                if($this->canUseInSystem($entry) and $entry->goal->canUse()){
                                        $entry->used = true;
                                        $entry->toStart = true;
                                }
                        }else{
                                if(!$this->canUseInSystem($entry)){
                                        $entry->goal->stop();
                                        $entry->used = false;
                                        // decompiled code falls through to the
                                        // canUse() check again for an instant restart
                                        if($this->canUseInSystem($entry) and $entry->goal->canUse()){
                                                $entry->used = true;
                                                $entry->toStart = true;
                                        }
                                }elseif(!$entry->goal->canContinueToUse()){
                                        // 0x004e5276 path: stop, then the same
                                        // fall-through re-check applies
                                        $entry->goal->stop();
                                        $entry->used = false;
                                        if($this->canUseInSystem($entry) and $entry->goal->canUse()){
                                                $entry->used = true;
                                                $entry->toStart = true;
                                        }
                                }
                        }
                }

                // pass 2 (addresses 0x004e52d0-0x004e5300): start + tick
                foreach($this->goals as $entry){
                        if($entry->toStart){
                                $entry->goal->start();
                                $entry->toStart = false;
                        }
                        if($entry->used){
                                $entry->goal->tick();
                        }
                }
        }

        /**
         * @param string $builder
         */
        public function buildDebugInfo(&$builder){
                $first = true;
                foreach($this->goals as $entry){
                        if($entry->used){
                                if(!$first){
                                        $builder .= ", ";
                                }
                                $first = false;
                                $entry->goal->appendDebugInfo($builder);
                        }
                }
        }

        /**
         * @return \stdClass[]
         */
        public function getGoals(){
                return $this->goals;
        }
}
