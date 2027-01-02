<?php

/*
 * TargetGoal - PHP port of the MCPE 0.14.3 TargetGoal base class.
 *
 * Reconstructed from libminecraftpe.so (Ghidra):
 *   TargetGoal::TargetGoal(PathfinderMob&, bool, bool, float) addr 0x004d61c4
 *     (mustSee -> +0x0c, useReachCheck -> +0x0d, followDistance -> +0x08,
 *      reachResult -> +0x10, reachTimer -> +0x14, unseenTimer -> +0x18)
 *   TargetGoal::_canAttack(PathfinderMob*, Mob*, bool, bool) addr 0x004fc15c
 *   TargetGoal::_canAttack(Mob*, bool)                     addr 0x004d646c
 *   TargetGoal::canContinueToUse()                         addr 0x004fc0a0
 *   TargetGoal::start() / stop()                           0x0049e36c / 0x0049e394
 *   TargetGoal::_canReach(Entity&)                          addr 0x004d6388
 *   TargetGoal::getFollowDistance() const                  addr 0x004d6360
 *
 * canContinueToUse:
 *   - target alive, not the same tamable owner, within follow range,
 *     seen recently enough (60 unseen ticks) and not a creative player
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\entity\Tameable;
use pocketmine\Player;

abstract class TargetGoal extends Goal{

        /** @var Creature */
        protected $mob;
        /** @var bool */
        protected $mustSee;
        /** @var bool */
        protected $useReachCheck;
        /** @var float */
        protected $followDistance;
        /** @var int 0 = unknown, 1 = can reach, 2 = cannot reach */
        protected $reachResult = 0;
        /** @var int */
        protected $reachTimer = 0;
        /** @var int */
        protected $unseenTicks = 0;

        public function __construct(Creature $mob, $mustSee, $useReachCheck, $followDistance){
                $this->mob = $mob;
                $this->mustSee = (bool) $mustSee;
                $this->useReachCheck = (bool) $useReachCheck;
                $this->followDistance = (float) $followDistance;
        }

        public function start(){
                $this->reachResult = 0;
                $this->reachTimer = 0;
                $this->unseenTicks = 0;
        }

        public function stop(){
                $this->mob->setTarget(null);
        }

        public function canContinueToUse(){
                $target = $this->mob->getTarget();

                if($target === null or !$target->isAlive()){
                        return false;
                }

                // same-owner tamables never fight each other
                if($this->mob instanceof Tameable and $target instanceof Tameable
                        and method_exists($this->mob, "getOwnerId") and method_exists($target, "getOwnerId")){
                        $mine = $this->mob->getOwnerId();
                        $theirs = $target->getOwnerId();
                        if($mine !== null and $mine === $theirs){
                                return false;
                        }
                }

                if($this->getDistanceSqToTarget() <= $this->getFollowDistance() ** 2){
                        if($this->mustSee){
                                if(!$this->mob->getSensing()->canSee($target)){
                                        $this->unseenTicks++;
                                        if($this->unseenTicks > 60){
                                                return false;
                                        }
                                }else{
                                        $this->unseenTicks = 0;
                                }
                        }
                        if($target instanceof Player){
                                return !$target->isCreative() and !$target->isSpectator();
                        }
                        return true;
                }
                return false;
        }

        /**
		 * @return float
		 */
        protected function getDistanceSqToTarget(){
                $target = $this->mob->getTarget();
                if($target === null){
                        return INF;
                }
                $dx = $target->x - $this->mob->x;
                $dy = $target->y - $this->mob->y;
                $dz = $target->z - $this->mob->z;
                return $dx * $dx + $dy * $dy + $dz * $dz;
        }

        /**
		 * @return float
		 */
        public function getFollowDistance(){
                return $this->followDistance;
        }

        /**
		 * TargetGoal::_canAttack(Mob*, bool) - checks reachability timer.
		 *
		 * @param Creature|null $target
		 * @param bool          $useSight
		 *
		 * @return bool
		 */
        protected function canAttack($target, $useSight){
                $result = $this->checkCanAttack($this->mob, $target, $useSight);
                if(!$result){
                        return false;
                }
                if(!$this->mob->isWithinRestriction(new \pocketmine\math\Vector3($this->mob->x, $this->mob->y, $this->mob->z))){
                        return true; // unrestricted mobs skip the reach bookkeeping
                }
                if($this->useReachCheck){
                        $this->reachTimer--;
                        if($this->reachTimer < 1){
                                $this->reachResult = $this->canReach($target) ? 1 : 2;
                        }
                        if($this->reachResult !== 0){
                                return $this->reachResult !== 2;
                        }
                }
                return $result;
        }

        /**
		 * TargetGoal::_canAttack(PathfinderMob*, Mob*, bool, bool)
		 *
		 * @param Creature      $attacker
		 * @param Creature|null $target
		 * @param bool          $useSight
		 *
		 * @return bool
		 */
        protected function checkCanAttack(Creature $attacker, $target, $useSight){
                if($target === null or $target === $attacker or !$target->isAlive()){
                        return false;
                }
                if(!$attacker->canAttack($target)){
                        return false;
                }
                if($useSight and !$attacker->getSensing()->canSee($target)){
                        return false;
                }
                return true;
        }

        /**
		 * TargetGoal::_canReach(Entity&) addr 0x004d6388 - compute a path
		 * and check that its end is within 1.5 blocks of the target.
		 *
		 * @param Creature $target
		 *
		 * @return bool
		 */
        protected function canReach(Creature $target){
                $this->reachTimer = mt_rand(0, 4) + 10;
                $navigation = $this->mob->getNavigation();
                $found = $navigation->moveTo($target->x, $target->y, $target->z, $navigation->getSpeed());
                return $found;
        }

        public function appendDebugInfo(&$builder){
                $builder .= "Target";
        }
}
