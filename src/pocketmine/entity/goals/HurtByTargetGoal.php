<?php

/*
 * HurtByTargetGoal - PHP port of the MCPE 0.14.3 HurtByTargetGoal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   HurtByTargetGoal::alertOther(PathfinderMob*, Mob*) addr 0x0049e348
 *   HurtByTargetGoal::start()                     addr 0x004c809c
 *   HurtByTargetGoal::canUse()                    addr 0x004d6598
 *   HurtByTargetGoal ctor (PathfinderMob&, bool alertOthers)
 *
 * start(): mob->setTarget(mob->getLastHurtByMob()); when alertOthers
 * is set, every mob of the same class within a 12-block grown AABB
 * whose current target is empty gets the attacker as target too.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;

class HurtByTargetGoal extends TargetGoal{

        /** @var bool */
        private $alertOthers;

        public function __construct(Creature $mob, $alertOthers = false){
                // mustSee = false, useReachCheck = false, followDistance = 16.0
                parent::__construct($mob, false, false, 16.0);
                $this->mob = $mob;
                $this->alertOthers = (bool) $alertOthers;
                $this->setRequiredControlFlags(Goal::FLAG_MOVE);
        }

        public function canUse(){
                $target = $this->mob->getLastHurtByMob();
                if($target === null){
                        return false;
                }
                if(!$this->checkCanAttack($this->mob, $target, false)){
                        return false;
                }
                if(!$this->mob->isWithinRestriction(new \pocketmine\math\Vector3($this->mob->x, $this->mob->y, $this->mob->z))){
                        return true;
                }
                return $this->canAttack($target, false);
        }

        public function start(){
                $this->mob->setTarget($this->mob->getLastHurtByMob());
                $this->alertOthers();
        }

        protected function alertOthers(){
                if(!$this->alertOthers){
                        return;
                }
                $attacker = $this->mob->getLastHurtByMob();
                if($attacker === null){
                        return;
                }

                $class = get_class($this->mob);
                foreach($this->mob->getLevel()->getEntities() as $entity){
                        if(!$entity instanceof $class or $entity === $this->mob or !$entity->isAlive()){
                                continue;
                        }
                        if($entity->getTarget() !== null){
                                continue;
                        }
                        $dx = $entity->x - $this->mob->x;
                        $dy = $entity->y - $this->mob->y;
                        $dz = $entity->z - $this->mob->z;
                        if($dx * $dx + $dy * $dy + $dz * $dz > 144.0){ // 12 block grown AABB
                                continue;
                        }
                        if($entity->canAttack($attacker)){
                                $entity->setTarget($attacker);
                        }
                }
        }

        public function appendDebugInfo(&$builder){
                $builder .= "HurtByTarget";
        }
}
