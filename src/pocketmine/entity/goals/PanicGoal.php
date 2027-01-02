<?php

/*
 * PanicGoal - PHP port of the MCPE 0.14.3 PanicGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 021:
 *   PanicGoal::canUse()            - hurt recently (lastHurt time) and finds a flee position
 *   PanicGoal::canContinueToUse()  - !nav.isDone() and still alive
 *   PanicGoal::start()             - nav.moveTo(pos, speed * 1.3), sets panicked
 *   PanicGoal::stop()              - clear panicked
 *   ctor(PathfinderMob&, float speed)
 *
 * Cow registration (Cow ctor): PanicGoal(mob, 2.0f) at priority 2.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

class PanicGoal extends Goal{

        /** @var Creature */
        private $mob;
        /** @var float */
        private $speed;
        /** @var Vector3|null */
        private $fleeTarget = null;

        public function __construct(Creature $mob, $speed){
                $this->mob = $mob;
                $this->speed = (float) $speed;
                $this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
        }

        public function canUse(){
                if(!$this->mob->isAlive()){
                        return false;
                }
                if(!$this->wasHurtRecently()){
                        return false;
                }
                // flee away from the attacker position (own position when unknown)
                $attacker = $this->mob->getLastHurtByMob();
                $avoid = $attacker !== null
                        ? new Vector3($attacker->x, $attacker->y, $attacker->z)
                        : new Vector3($this->mob->x, $this->mob->y, $this->mob->z);
                $this->fleeTarget = RandomPos::getPosAvoid($this->mob, 5, 4, $avoid);
                return $this->fleeTarget !== null;
        }

        /**
		 * @return bool
		 */
        protected function wasHurtRecently(){
                // Mob::mHurtTime equivalent - the engine's attackTime
                // (10 ticks = 0.5s after being hit) plus the last
                // attacker check from the goal's own decompiled logic
                return $this->mob->getLastHurtByMob() !== null or $this->mob->getAttackTime() > 0;
        }

        public function canContinueToUse(){
                return !$this->mob->getNavigation()->isDone() and $this->mob->isAlive();
        }

        public function start(){
                $this->mob->getNavigation()->moveTo($this->fleeTarget->x, $this->fleeTarget->y, $this->fleeTarget->z, $this->speed * 1.3);
        }

        public function stop(){
        }

        public function appendDebugInfo(&$builder){
                $builder .= "panic";
        }
}
