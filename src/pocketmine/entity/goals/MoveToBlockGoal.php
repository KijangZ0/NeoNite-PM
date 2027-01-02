<?php

/*
 * MoveToBlockGoal - PHP port of the MCPE 0.14.3 MoveToBlockGoal base.
 *
 * Reconstructed from libminecraftpe.so (Ghidra), job 021:
 *   MoveToBlockGoal::canContinueToUse()  - nav not done or reached target
 *   MoveToBlockGoal::tick()               - move control + look at block
 *   MoveToBlockGoal::_findNearestBlock()  - scans for a matching block
 *   MoveToBlockGoal::isReachedTarget() / _isTargetBlock(int, int, int)
 *   ctor(PathfinderMob&, float speed, int range)
 *
 * Subclasses (OcelotSitOnBlockGoal, SilverfishMergeWithStoneGoal,
 * EatBlockGoal...) override _isTargetBlock / isReachedTarget.
 */

namespace pocketmine\entity\goals;

use pocketmine\entity\Creature;
use pocketmine\math\Vector3;

abstract class MoveToBlockGoal extends Goal{

        /** @var Creature */
        protected $mob;
        /** @var float */
        protected $speed;
        /** @var int */
        protected $range;
        /** @var int search interval ticks */
        protected $searchDelay = 0;
        /** @var Vector3|null */
        protected $targetBlock = null;

        public function __construct(Creature $mob, $speed, $range){
                $this->mob = $mob;
                $this->speed = (float) $speed;
                $this->range = (int) $range;
                $this->setRequiredControlFlags(Goal::FLAG_MOVE_LOOK);
        }

        public function canUse(){
                if($this->searchDelay > 0){
                        $this->searchDelay--;
                        return false;
                }
                $found = $this->findNearestBlock();
                if($found !== null){
                        $this->targetBlock = $found;
                        return true;
                }
                $this->searchDelay = $this->getSearchInterval();
                return false;
        }

        /**
		 * @return int
		 */
        protected function getSearchInterval(){
                return 100;
        }

        public function canContinueToUse(){
                return !$this->mob->getNavigation()->isDone() or $this->isReachedTarget();
        }

        /**
		 * @return bool
		 */
        public function isReachedTarget(){
                if($this->targetBlock === null){
                        return false;
                }
                $dx = $this->mob->x - ($this->targetBlock->x + 0.5);
                $dy = $this->mob->y - $this->targetBlock->y;
                $dz = $this->mob->z - ($this->targetBlock->z + 0.5);
                return $dx * $dx + $dy * $dy + $dz * $dz < 0.3;
        }

        public function start(){
                $b = $this->targetBlock;
                $this->mob->getNavigation()->moveTo($b->x + 0.5, $b->y + 1, $b->z + 0.5, $this->speed);
        }

        public function stop(){
                $this->targetBlock = null;
        }

        public function tick(){
                if($this->targetBlock === null){
                        return;
                }
                if(!$this->isReachedTarget()){
                        $b = $this->targetBlock;
                        $this->mob->getNavigation()->moveTo($b->x + 0.5, $b->y + 1, $b->z + 0.5, $this->speed);
                }
        }

        /**
		 * @return Vector3|null
		 */
        protected function findNearestBlock(){
                $level = $this->mob->getLevel();
                $originX = (int) floor($this->mob->x);
                $originY = (int) floor($this->mob->y);
                $originZ = (int) floor($this->mob->z);

                for($y = 2; $y >= -2; $y--){
                        for($x = -$this->range; $x <= $this->range; $x++){
                                for($z = -$this->range; $z <= $this->range; $z++){
                                        $bx = $originX + $x;
                                        $by = $originY + $y;
                                        $bz = $originZ + $z;
                                        if($this->isTargetBlock($level, $bx, $by, $bz)){
                                                return new Vector3($bx, $by, $bz);
                                        }
                                }
                        }
                }
                return null;
        }

        /**
		 * Override in subclasses - the block test.
		 *
		 * @param \pocketmine\level\Level $level
		 * @param int                     $x
		 * @param int                     $y
		 * @param int                     $z
		 *
		 * @return bool
		 */
        abstract protected function isTargetBlock($level, $x, $y, $z);

        public function appendDebugInfo(&$builder){
                $builder .= "move_to_block";
        }
}
