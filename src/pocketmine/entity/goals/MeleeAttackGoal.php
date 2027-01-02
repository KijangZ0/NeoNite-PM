<?php

/*
 * MeleeAttackGoal - PHP port of the MCPE 0.14.3 MeleeAttackGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   MeleeAttackGoal::canContinueToUse() addr 0x004d1584
 *   MeleeAttackGoal::_getAttackReachSqr()  addr 0x004c90f4
 *   MeleeAttackGoal::tick()               addr 0x004cf3b4-ish (0x004c9100 region)
 *   MeleeAttackGoal::start()/stop()        addr 0x004cf340 / 0x004cf378
 *   MeleeAttackGoal::canUse()             addr 0x004d078c
 *   ctor(MeleeAttackGoal(PathfinderMob&, float, bool, EntityType))
 *
 * ctor(PathfinderMob&, float speed, bool useLongMemory, EntityType)
 * Zombie ctor addr 0x00541650 registers MeleeAttackGoal(mob, 1.0, false, Player)
 *
 * tick (Java 1.8 EntityAIAttackMelee equivalent, which the listing matches):
 *   - look at the target (30, 30)
 *   - recompute the path towards the target with a 4/9/14 tick delay
 *     depending on squared distance (256 / 1024 thresholds), 5% skip
 *     chance when the target barely moved, +15 when no path was found
 *   - when within reach ((width*2)^2 + targetWidth) and the 20 tick
 *     attack cooldown expired: swing() and doHurtTarget(target)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class MeleeAttackGoal extends Goal{

        /** @var Creature */
        protected $mob;
        /** @var float */
        protected $speed;
        /** @var bool */
        protected $longMemory;
        /** @var string|null target class name filter, null = current target */
        protected $targetType;
        /** @var Creature|Player|null */
        protected $target = null;
        /** @var int */
        protected $delayCounter = 0;
        /** @var int */
        protected $attackCool = 0;
        /** @var float */
        protected $targetX = 0.0;
        protected $targetY = 0.0;
        protected $targetZ = 0.0;

        public function __construct(Creature $mob, $speed, $useLongMemory = false, $targetType = null){
                $this->mob = $mob;
                $this->speed = (float) $speed;
                $this->longMemory = (bool) $useLongMemory;
                $this->targetType = $targetType;
                $this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
        }

        public function canUse(){
                $target = $this->mob->getTarget();
                if($target === null){
                        return false;
                }
                // Note: the decompiled ctor takes an EntityType argument
                // (Zombie passes Player), but it is not a hard filter in
                // the binary - zombies attack the villagers their target
                // selector picks too. It is kept for documentation only.
                return $target->isAlive();
        }

        public function canContinueToUse(){
                $target = $this->mob->getTarget();
                return $target !== null and $target->isAlive()
                        and ($this->longMemory or $this->mob->getSensing()->canSee($target) or $this->hasPath());
        }

        protected function hasPath(){
                return !$this->mob->getNavigation()->isDone();
        }

        public function start(){
                /*
                 * The target may have been cleared between the goal
                 * selector's canUse() pass and this start() (a target
                 * goal stop() wipes it, possibly later in the same
                 * selector tick) - never dereference a null target.
                 */
                $target = $this->mob->getTarget();
                if($target === null){
                        return;
                }
                $this->mob->getNavigation()->moveTo($target->x, $target->y, $target->z, $this->speed);
                $this->attackCool = 0;
        }

        public function stop(){
                $this->mob->getNavigation()->stop();
        }

        protected function getAttackReachSqr($target){
                $w = $this->mob->width * 2.0;
                return $w * $w + $target->width;
        }

        public function tick(){
                $target = $this->mob->getTarget();
                if($target === null){
                        return;
                }

                $this->mob->getLookControl()->setLookAtEntity($target, 30.0, 30.0);
                $distSq = ($target->x - $this->mob->x) ** 2 + ($target->y - $this->mob->y) ** 2 + ($target->z - $this->mob->z) ** 2;

                $this->delayCounter--;

                if($this->longMemory or $this->mob->getSensing()->canSee($target)){
                        // path refresh bookkeeping
                        $movedSq = ($target->x - $this->targetX) ** 2 + ($target->y - $this->targetY) ** 2 + ($target->z - $this->targetZ) ** 2;
                        $moved = !($this->targetX === 0.0 and $this->targetY === 0.0 and $this->targetZ === 0.0);

                        if($moved and $movedSq < 1.0 and mt_rand() / mt_getrandmax() < 0.05){
                                return; // target barely moved - keep current path
                        }
                }

                if($this->delayCounter <= 0 or $this->hasPath()){
                        if($this->delayCounter <= 0){
                                $this->targetX = $target->x;
                                $this->targetY = $target->y;
                                $this->targetZ = $target->z;

                                $delay = mt_rand(0, 6);
                                if($distSq > 1024.0){
                                        $delay += 14;
                                }elseif($distSq > 256.0){
                                        $delay += 9;
                                }else{
                                        $delay += 4;
                                }

                                if(!$this->mob->getNavigation()->moveTo($target->x, $target->y, $target->z, $this->speed)){
                                        $delay += 15;
                                }
                                $this->delayCounter = $delay;
                        }
                }

                $this->attackCool = max(0, $this->attackCool - 1);

                if($distSq <= $this->getAttackReachSqr($target) and $this->attackCool === 0){
                        $this->attackCool = 20;
                        $this->mob->swing();
                        $this->attackTarget($target);
                }
        }

        /**
		 * Java/PE: mob->doHurtTarget(target) - overridden by Spider etc.
		 *
		 * @param Creature|Player $target
		 */
        protected function attackTarget($target){
                $this->mob->doHurtTarget($target);
        }

        public function appendDebugInfo(&$builder){
                $builder .= "melee_attack";
        }
}
