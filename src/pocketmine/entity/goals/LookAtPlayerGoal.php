<?php

/*
 * LookAtPlayerGoal - PHP port of the MCPE 0.14.3 LookAtPlayerGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   LookAtPlayerGoal::canContinueToUse() addr 0x004c6a64
 *   LookAtPlayerGoal::stop()               addr 0x004a4300
 *   LookAtPlayerGoal::tick()               addr 0x004d4630
 *   LookAtPlayerGoal::start()              addr 0x004b2308
 *   ctor(Mob&, float range, float probability)
 *
 * Zombie ctor addr 0x00541650: LookAtPlayerGoal(mob, 8.0f, 0.02f)
 *
 * tick: lookControl->setLookAt(target, 10, headLookRate)
 * canContinue: target alive, within range, lookTime > 0
 * start: lookTime = 40 + rand(40)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class LookAtPlayerGoal extends Goal{

        /** @var Creature */
        protected $mob;
        /** @var float */
        protected $range;
        /** @var float */
        protected $probability;
        /** @var Player|Creature|null */
        protected $target = null;
        /** @var int */
        protected $lookTime = 0;
        /** @var string */
        protected $lookClass;

        public function __construct(Creature $mob, $range = 8.0, $probability = 0.02){
                $this->mob = $mob;
                $this->range = (float) $range;
                $this->probability = (float) $probability;
                $this->lookClass = Player::class;
                $this->setRequiredControlFlags(Goal::FLAG_LOOK);
        }

        public function canUse(){
                if(mt_rand() / mt_getrandmax() >= $this->probability){
                        return false;
                }
                if($this->mob->getTarget() !== null){
                        return false;
                }
                $this->target = $this->findTarget();
                return $this->target !== null;
        }

        /**
		 * @return Player|Creature|null
		 */
        protected function findTarget(){
                $best = null;
                $bestDistSq = $this->range * $this->range;
                if($this->lookClass === Player::class){
                        foreach($this->mob->getLevel()->getPlayers() as $player){
                                if(!$player->isOnline()){
                                        continue;
                                }
                                $distSq = $player->distanceSquared($this->mob);
                                if($distSq < $bestDistSq){
                                        $bestDistSq = $distSq;
                                        $best = $player;
                                }
                        }
                        return $best;
                }
                foreach($this->mob->getLevel()->getEntities() as $entity){
                        if(!$entity instanceof $this->lookClass or !$entity->isAlive() or $entity === $this->mob){
                                continue;
                        }
                        $distSq = $entity->distanceSquared($this->mob);
                        if($distSq < $bestDistSq){
                                $bestDistSq = $distSq;
                                $best = $entity;
                        }
                }
                return $best;
        }

        public function canContinueToUse(){
                if($this->target === null or !$this->target->isAlive()){
                        return false;
                }
                if($this->mob->distanceSquared($this->target) > $this->range * $this->range){
                        return false;
                }
                return $this->lookTime > 0;
        }

        public function start(){
                $this->lookTime = 40 + mt_rand(0, 40);
        }

        public function stop(){
                $this->target = null;
        }

        public function tick(){
                $this->mob->getLookControl()->setLookAtEntity($this->target, 10.0, $this->getHeadLookRate());
                $this->lookTime--;
        }

        /**
		 * @return float
		 */
        protected function getHeadLookRate(){
                return 10.0;
        }

        public function appendDebugInfo(&$builder){
                $builder .= "look_at_player";
        }
}
