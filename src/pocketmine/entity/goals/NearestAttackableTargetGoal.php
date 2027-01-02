<?php

/*
 * NearestAttackableTargetGoal - PHP port of the MCPE 0.14.3 goal.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   NearestAttackableTargetGoal::start()    addr 0x0049e358 - mob->setTarget(target)
 *   NearestAttackableTargetGoal::canUse()   addr 0x004d65b4
 *   ctor                                    addr 0x004d6270 - flags MOVE(1)
 *
 * ctor(PathfinderMob&, EntityType, float followDist, int randomInterval,
 *      bool mustSee, bool useReachCheck)
 *
 * Zombie postInit (addr 0x0052e490) registers:
 *   (1) HurtByTargetGoal(mob, false)
 *   (2) NearestAttackableTargetGoal(mob, Player, 16.0, 0, true, false)
 *   (2) NearestAttackableTargetGoal(mob, Villager(0x70f), 16.0, 0, true, false)
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\Player;

class NearestAttackableTargetGoal extends TargetGoal{

        const TYPE_PLAYER = "player";
        const TYPE_VILLAGER = "villager";

        /** @var string */
        private $targetClass;
        /** @var int */
        private $randomInterval;
        /** @var Creature|Player|null */
        private $target = null;

        public function __construct(Creature $mob, $targetClass, $followDistance = 16.0, $randomInterval = 0, $mustSee = true, $useReachCheck = false){
                parent::__construct($mob, $mustSee, $useReachCheck, $followDistance);
                $this->mob = $mob;
                $this->targetClass = $targetClass;
                $this->randomInterval = (int) $randomInterval;
                $this->setRequiredControlFlags(Goal::FLAG_MOVE);
        }

        public function canUse(){
                if($this->randomInterval > 0 and mt_rand(1, $this->randomInterval) !== 1){
                        return false;
                }

                $target = $this->findNearest();
                if(!$this->canAttack($target, $this->mustSee)){
                        return false;
                }

                if($this->targetClass === self::TYPE_PLAYER){
                        $this->mob->setPersistent();
                }

                $this->target = $target;
                return true;
        }

        public function start(){
                $this->mob->setTarget($this->target);
        }

        /**
		 * @return Creature|Player|null
		 */
        protected function findNearest(){
                $mob = $this->mob;
                $range = $this->getFollowDistance();
                $best = null;
                $bestDistSq = $range * $range;

                if($this->targetClass === self::TYPE_PLAYER){
                        foreach($mob->getLevel()->getPlayers() as $player){
                                if(!$player->isOnline() or !$player->isAlive() or $player->isCreative() or $player->isSpectator()){
                                        continue;
                                }
                                $distSq = ($player->x - $mob->x) ** 2 + ($player->y - $mob->y) ** 2 + ($player->z - $mob->z) ** 2;
                                if($distSq < $bestDistSq){
                                        $bestDistSq = $distSq;
                                        $best = $player;
                                }
                        }
                        return $best;
                }

                foreach($mob->getLevel()->getEntities() as $entity){
                        if(!$entity instanceof $this->targetClass or !$entity->isAlive() or $entity === $mob){
                                continue;
                        }
                        $distSq = ($entity->x - $mob->x) ** 2 + ($entity->y - $mob->y) ** 2 + ($entity->z - $mob->z) ** 2;
                        if($distSq < $bestDistSq){
                                $bestDistSq = $distSq;
                                $best = $entity;
                        }
                }
                return $best;
        }

        public function appendDebugInfo(&$builder){
                $builder .= "NearestAttackableTarget";
        }
}
